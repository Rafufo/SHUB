from django.db import transaction
from django.http import JsonResponse, FileResponse
from django.shortcuts import get_object_or_404
from django.views.decorators.http import require_http_methods, require_POST
import hashlib
import json
import tempfile
import zipfile
from pathlib import PurePosixPath
from django.utils import timezone
from .documents import storage
from .access import membership_for, session_required
from .models import Case, CaseItem, DocumentVersion, AuditEvent
from .views import body


def serialize(case):
    return {'id': str(case.id), 'title': case.title, 'status': case.status,
            'items': [{'id': item.id, 'label': item.label, 'checked': item.checked,
                       'version_id': str(item.version_id) if item.version_id else None,
                       'pdf': bool(item.version_id and item.version.original_name.casefold().endswith('.pdf'))}
                      for item in case.items.select_related('version').order_by('id')],
            'history': [{'action': e.action, 'actor': e.actor.username, 'at': e.created_at.isoformat()}
                        for e in AuditEvent.objects.filter(organization=case.organization, target=str(case.id)).select_related('actor').order_by('-created_at')[:50]]}


@require_http_methods(['GET', 'POST'])
@session_required
def cases(request, organization_id):
    member = membership_for(request, organization_id)
    if request.method == 'GET':
        return JsonResponse({'cases': [serialize(c) for c in Case.objects.filter(
            organization_id=organization_id).order_by('-created_at')[:200]]})
    if member.role not in ('owner', 'editor'):
        return JsonResponse({'error': 'Accesso in sola lettura.'}, status=403)
    data = body(request)
    title = data.get('title') if data else None
    if not isinstance(title, str) or not 1 <= len(title.strip()) <= 200:
        return JsonResponse({'error': 'Inserisci il titolo della pratica.'}, status=400)
    with transaction.atomic():
        case = Case.objects.create(organization_id=organization_id, title=title.strip())
        AuditEvent.objects.create(organization_id=organization_id, actor=request.user,
                                 action='case.created', target=str(case.id))
    return JsonResponse(serialize(case), status=201)


@require_http_methods(['GET', 'POST'])
@session_required
def detail(request, organization_id, case_id):
    member = membership_for(request, organization_id)
    with transaction.atomic():
        case = get_object_or_404(Case.objects.select_for_update(), pk=case_id, organization_id=organization_id)
        if request.method == 'GET':
            return JsonResponse(serialize(case))
        if member.role not in ('owner', 'editor'):
            return JsonResponse({'error': 'Accesso in sola lettura.'}, status=403)
        data = body(request)
        action = data.get('action') if data else None
        if action == 'reopen':
            if case.status != 'approved' or member.role != 'owner':
                return JsonResponse({'error': 'Solo il responsabile può riaprire una pratica verificata.'}, status=403)
            case.status = 'draft'
        elif case.status == 'approved':
            return JsonResponse({'error': 'Riapri la pratica prima di modificarla.'}, status=409)
        elif action == 'rename':
            title = data.get('title')
            if not isinstance(title, str) or not 1 <= len(title.strip()) <= 200:
                return JsonResponse({'error': 'Titolo non valido.'}, status=400)
            case.title = title.strip()
            case.status = 'draft'
        elif action == 'remove_item':
            if type(data.get('item_id')) is not int:
                return JsonResponse({'error': 'Voce non valida.'}, status=400)
            get_object_or_404(CaseItem, pk=data['item_id'], case=case).delete()
            case.status = 'draft'
        elif action == 'add_item':
            label = data.get('label')
            if not isinstance(label, str) or not 1 <= len(label.strip()) <= 200:
                return JsonResponse({'error': 'Descrivi il documento richiesto.'}, status=400)
            CaseItem.objects.create(case=case, label=label.strip())
            case.status = 'draft'
        elif action == 'update_item':
            item_id = data.get('item_id')
            if type(item_id) is not int:
                return JsonResponse({'error': 'Voce non valida.'}, status=400)
            item = get_object_or_404(CaseItem, pk=item_id, case=case)
            version_id = data.get('version_id')
            if not isinstance(version_id, str):
                return JsonResponse({'error': 'Seleziona una versione.'}, status=400)
            from uuid import UUID
            try:
                version_id = UUID(version_id)
            except ValueError:
                return JsonResponse({'error': 'Versione non valida.'}, status=400)
            version = get_object_or_404(DocumentVersion, pk=version_id,
                                       document__organization_id=organization_id)
            checked = data.get('checked', False)
            if type(checked) is not bool:
                return JsonResponse({'error': 'Verifica non valida.'}, status=400)
            if item.version_id != version.pk:
                item.report_key = None
            item.version = version
            item.checked = checked
            item.save()
            case.status = 'draft'
        elif action in ('review', 'approve'):
            items = case.items.all()
            if not items.exists() or items.filter(version__isnull=True).exists() or items.filter(checked=False).exists():
                return JsonResponse({'error': 'Collega e verifica ogni documento della checklist.'}, status=409)
            if action == 'approve':
                if member.role != 'owner':
                    return JsonResponse({'error': 'La verifica finale spetta al responsabile.'}, status=403)
                if case.status != 'review':
                    return JsonResponse({'error': 'Prima invia la pratica alla revisione.'}, status=409)
                case.status = 'approved'
            else:
                case.status = 'review'
        else:
            return JsonResponse({'error': 'Azione non valida.'}, status=400)
        case.save(update_fields=['status', 'title'])
        AuditEvent.objects.create(organization_id=organization_id, actor=request.user,
                                 action='case.'+action, target=str(case.id))
    return JsonResponse(serialize(case))


@require_POST
@session_required
def export(request, organization_id, case_id):
    membership_for(request, organization_id)
    output = tempfile.TemporaryFile()
    try:
        with transaction.atomic():
            case = get_object_or_404(Case.objects.select_for_update(), pk=case_id, organization_id=organization_id)
            if case.status != 'approved':
                output.close()
                return JsonResponse({'error': 'Verifica internamente la pratica prima di esportarla.'}, status=409)
            entries = list(case.items.select_related('version__document').order_by('id'))
            if not entries or any(not i.checked or not i.version_id or i.version.document.organization_id != case.organization_id for i in entries):
                output.close()
                return JsonResponse({'error': 'Checklist incompleta o incoerente.'}, status=409)
            manifest = {'schema': 1, 'case_id': str(case.id), 'title': case.title,
                        'organization': case.organization.name, 'exported_at': timezone.now().isoformat(),
                        'status': 'verified_internally',
                        'notice': 'Verifica interna. Non attesta conformità, deposito o conservazione a norma.',
                        'documents': []}
            with zipfile.ZipFile(output, 'w', compression=zipfile.ZIP_DEFLATED) as archive:
                for index, item in enumerate(entries, 1):
                    version = item.version
                    # User filenames are metadata only; never become archive paths.
                    suffix = PurePosixPath(version.original_name).suffix.lower()
                    if suffix not in ('.pdf', '.txt', '.csv', '.xml', '.docx', '.xlsx', '.png', '.jpg', '.jpeg', '.odt', '.ods'):
                        suffix = '.bin'
                    archive_path = f'documenti/{index:03d}-{version.id}{suffix}'
                    digest = hashlib.sha256()
                    size = 0
                    with storage().open(version.storage_key, 'rb') as source, archive.open(archive_path, 'w') as target:
                        for chunk in iter(lambda: source.read(1024 * 1024), b''):
                            digest.update(chunk)
                            size += len(chunk)
                            target.write(chunk)
                    if digest.hexdigest() != version.sha256 or size != version.size:
                        raise ValueError('File integrity mismatch')
                    manifest['documents'].append({'requirement': item.label, 'path': archive_path,
                        'original_name': version.original_name, 'version_id': str(version.id),
                        'sha256': version.sha256, 'size': version.size})
                archive.writestr('indice.json', json.dumps(manifest, ensure_ascii=False, indent=2))
                lines = [manifest['title'], manifest['organization'], manifest['notice'], '']
                for item in manifest['documents']:
                    lines.extend([item['requirement'], f"File originale: {item['original_name']}",
                                  f"Nel pacchetto: {item['path']}", f"SHA-256: {item['sha256']}", ''])
                archive.writestr('LEGGIMI.txt', '\n'.join(lines))
            AuditEvent.objects.create(organization_id=organization_id, actor=request.user,
                                     action='case.exported', target=str(case.id))
        output.seek(0)
        response = FileResponse(output, as_attachment=True, filename=f'fascicolo-{case.id}.zip', content_type='application/zip')
        response['Cache-Control'] = 'private, no-store'
        return response
    except (OSError, ValueError):
        output.close()
        return JsonResponse({'error': 'Esportazione interrotta: un originale manca o non corrisponde alla sua impronta. Nessun fascicolo prodotto.'}, status=409)
    except Exception:
        output.close()
        raise
