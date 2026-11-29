import hashlib
import uuid
from pathlib import PurePosixPath
from django.conf import settings
from django.core.files.storage import FileSystemStorage
from django.db import transaction
from django.http import JsonResponse, FileResponse, Http404
from django.shortcuts import get_object_or_404
from django.views.decorators.http import require_http_methods, require_GET
from .access import membership_for, session_required
from .models import Document, DocumentVersion, AuditEvent


def storage():
    return FileSystemStorage(location=settings.PRIVATE_DOCUMENT_ROOT)


def version_data(version):
    return {'id': str(version.id), 'filename': version.original_name,
            'sha256': version.sha256, 'size': version.size,
            'pdf': version.original_name.casefold().endswith('.pdf'),
            'created_at': version.created_at.isoformat()}


def upload(request, organization_id, document_id=None):
    member = membership_for(request, organization_id)
    if member.role not in ('owner', 'editor'):
        return JsonResponse({'error': 'Il ruolo lettore non può caricare documenti.'}, status=403)
    # Check scope before accepting or storing any bytes.
    document = None
    if document_id:
        document = get_object_or_404(Document, pk=document_id, organization_id=organization_id)
    files = request.FILES.getlist('file')
    if len(files) != 1 or len(request.FILES) != 1:
        return JsonResponse({'error': 'Seleziona un singolo file.'}, status=400)
    file = files[0]
    if not 0 < file.size <= settings.DOCUMENT_MAX_BYTES:
        return JsonResponse({'error': 'Il file deve contenere dati e non superare 20 MB.'}, status=400)
    name = PurePosixPath(file.name.replace('\\', '/')).name
    if not name or len(name) > 255 or any(ord(c) < 32 for c in name):
        return JsonResponse({'error': 'Nome del file non valido.'}, status=400)
    title = request.POST.get('title', name).strip()
    if document is None and not 1 <= len(title) <= 200:
        return JsonResponse({'error': 'Il titolo deve contenere da 1 a 200 caratteri.'}, status=400)
    digest = hashlib.sha256()
    for chunk in file.chunks():
        digest.update(chunk)
    file.seek(0)
    header = file.read(5)
    file.seek(0)
    pdf = name.casefold().endswith('.pdf') and header == b'%PDF-'
    profile = request.POST.get('reading_profile','archive')
    from .document_reading import PROFILES, queue_reading
    if profile not in PROFILES or profile != 'archive' and not pdf:
        return JsonResponse({'error':'Carica un PDF valido per la lettura selezionata.'},status=400)
    document_id = document.id if document else uuid.uuid4()
    key = f'{organization_id}/{document_id}/{uuid.uuid4().hex}'
    saved_key = None
    try:
        with transaction.atomic():
            if document is None:
                document = Document.objects.create(id=document_id, organization_id=organization_id, title=title)
            saved_key = storage().save(key, file)
            version = DocumentVersion.objects.create(document=document, original_name=name,
                storage_key=saved_key, sha256=digest.hexdigest(), size=file.size, uploaded_by=request.user)
            AuditEvent.objects.create(organization_id=organization_id, actor=request.user,
                action='document.version_uploaded', target=str(version.id))
            reading = queue_reading(version,profile,request.user) if pdf else None
    except Exception:
        if saved_key:
            storage().delete(saved_key)
        raise
    payload = {'document_id': str(document.id), 'version': version_data(version)}
    if reading:
        payload['reading'] = reading.pk
    return JsonResponse(payload, status=201)


@require_http_methods(['GET', 'POST'])
@session_required
def documents(request, organization_id):
    membership_for(request, organization_id)
    if request.method == 'POST':
        return upload(request, organization_id)
    query = request.GET.get('q', '').strip()[:200]
    docs = Document.objects.filter(organization_id=organization_id, title__icontains=query).order_by('-created_at')
    return JsonResponse({'documents': [{'id': str(doc.id), 'title': doc.title,
        'created_at': doc.created_at.isoformat()} for doc in docs[:200]], 'limit': 200})


@require_http_methods(['GET', 'POST'])
@session_required
def versions(request, organization_id, document_id):
    membership_for(request, organization_id)
    document = get_object_or_404(Document, pk=document_id, organization_id=organization_id)
    if request.method == 'POST':
        return upload(request, organization_id, document.id)
    return JsonResponse({'id': str(document.id), 'title': document.title,
                         'versions': [version_data(v) for v in document.versions.all()]})


@require_GET
@session_required
def download(request, organization_id, document_id, version_id):
    membership_for(request, organization_id)
    version = get_object_or_404(DocumentVersion, pk=version_id, document_id=document_id,
                               document__organization_id=organization_id)
    try:
        file = storage().open(version.storage_key, 'rb')
    except FileNotFoundError:
        raise Http404
    response = FileResponse(file, as_attachment=True, filename=version.original_name,
                            content_type='application/octet-stream')
    response['Cache-Control'] = 'private, no-store'
    return response
