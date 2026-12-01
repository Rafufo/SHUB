"""Assemble an immutable RUNTS upload package and record actual portal outcomes."""
import hashlib
import io
import json
import zipfile
from datetime import date, timedelta

from django import forms
from django.db import IntegrityError, transaction
from django.http import FileResponse, Http404, HttpResponseBadRequest, HttpResponseForbidden
from django.shortcuts import get_object_or_404, redirect, render
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods
from pypdf import PdfReader
from pypdf.errors import PdfReadError

from .access import membership_for, session_required
from .annual_filing import Deposit, pdf
from .annual_projection import fingerprint
from .closing_adjustments import check_owner
from .documents import storage
from .ets_rules import assess, current_profile, scope_issue
from .models import AnnualDepositEvent, AnnualDepositPackage, AnnualFiling, AuditEvent, DocumentVersion, Organization, SocialReport

PORTAL = 'https://servizi.lavoro.gov.it/runts/'
MANUAL = 'https://servizi.lavoro.gov.it/Runts/Manuali/ManualeRUNTS.pdf'
MAX_FILE = 8 * 1024 * 1024
ATTACHMENTS = {
    'control': ('Relazione organo di controllo', 'relazione-organo-controllo.pdf'),
    'audit': ('Relazione del revisore legale', 'relazione-revisore.pdf'),
    'external_campaign': ('Rendiconti raccolte fondi predisposti all’esterno', 'raccolte-fondi-esterne.pdf'),
    'external_resolution': ('Delibera di approvazione già sottoscritta', 'delibera-sottoscritta.pdf'),
}
DECISIONS = [('yes', 'Applicabile'), ('no', 'Non applicabile')]


class PackageForm(forms.Form):
    control_exists = forms.ChoiceField(label='Organo di controllo istituito', choices=[('', 'Seleziona'), *DECISIONS])
    audit_exists = forms.ChoiceField(label='Revisore legale nominato', choices=[('', 'Seleziona'), *DECISIONS])
    campaigns_exists = forms.ChoiceField(label='Raccolte occasionali con rendiconto esterno', choices=[('', 'Seleziona'), *DECISIONS])
    confirmed = forms.BooleanField(label='Ho verificato classificazione degli allegati, approvazione e soggetto abilitato al deposito.')

    def __init__(self, *args, org, **kwargs):
        super().__init__(*args, **kwargs)
        documents = DocumentVersion.objects.filter(document__organization=org, original_name__iendswith='.pdf').select_related('document')
        for name, (label, _) in ATTACHMENTS.items():
            self.fields[name] = forms.ModelChoiceField(label=label, required=False, queryset=documents)
            self.fields[name].label_from_instance = lambda v: f'{v.document.title} · {v.original_name} · {v.created_at:%d/%m/%Y %H:%M}'
        self.order_fields(['control_exists', 'control', 'audit_exists', 'audit', 'campaigns_exists', 'external_campaign', 'external_resolution', 'confirmed'])

    def clean(self):
        data = super().clean()
        for decision, document in (('control_exists', 'control'), ('audit_exists', 'audit'), ('campaigns_exists', 'external_campaign')):
            if data.get(decision) and bool(data.get(document)) != (data[decision] == 'yes'):
                self.add_error(document, 'Seleziona il documento quando l’allegato è applicabile.')
        ids = [data[key].pk for key in ATTACHMENTS if data.get(key)]
        if len(ids) != len(set(ids)):
            raise forms.ValidationError('Ogni allegato deve avere una propria classe documentale.')
        return data


class OutcomeForm(Deposit):
    outcome = forms.ChoiceField(label='Esito del portale', choices=[('deposited', 'Deposito eseguito'), ('rejected', 'Richiesta respinta o da integrare')])
    note = forms.CharField(label='Nota sull’esito', max_length=1000, required=False)
    confirmed = forms.BooleanField(label='Confermo che la ricevuta si riferisce ai documenti di questa versione del fascicolo.')


def archive_pdf(doc):
    try:
        with storage().open(doc.storage_key, 'rb') as handle:
            data = handle.read(MAX_FILE + 1)
    except OSError as exc:
        raise ValueError('L’originale in archivio non è disponibile.') from exc
    if len(data) != doc.size or hashlib.sha256(data).hexdigest() != doc.sha256:
        raise ValueError('Il documento in archivio è troppo grande o ha un’impronta diversa dall’originale registrato.')
    return data


def check_pdf(content, label):
    if len(content) > MAX_FILE or not content.startswith(b'%PDF-'):
        raise ValueError(f'{label}: serve un PDF/A entro 8 MB.')
    try:
        report = PdfReader(io.BytesIO(content), strict=True)
        metadata = report.xmp_metadata
        pdfa_marker = bool(metadata and metadata.stream.get_data() and b'http://www.aiim.org/pdfa/ns/id/' in metadata.stream.get_data())
        if report.is_encrypted or not report.pages or not pdfa_marker:
            raise ValueError
    except (PdfReadError, ValueError, KeyError, TypeError, AttributeError) as exc:
        raise ValueError(f'{label}: il file deve essere leggibile e dichiarare il profilo PDF/A nei metadati.') from exc


def bundle_token(filing, profile, social):
    return fingerprint([filing.pk, filing.statement_hash, filing.approval_date, filing.filing_date, filing.manifest.get('report_hash'),
                        profile.pk if profile else 0, social.pdf_sha256 if social and social.approval_date else ''])


def build_package(member, filing, profile, social, values):
    if not filing.approval_date or not filing.report_pdf or not filing.minutes_pdf:
        raise ValueError('Approva prima il bilancio e completa il verbale.')
    if not profile or scope_issue(profile.payload) or profile.payload.get('current_revenue') is None:
        raise ValueError('Conferma nel profilo l’iscrizione RUNTS e le entrate dell’esercizio chiuso.')
    if profile.payload['ends'] != f'{filing.year}-12-31' or profile.payload['starts'] != f'{filing.year}-01-01':
        raise ValueError('Il periodo del profilo deve coincidere con il fascicolo approvato.')
    if filing.campaigns_note and values.get('external_campaign') is None:
        raise ValueError('Nel bilancio sono annotate raccolte esterne: seleziona i relativi rendiconti di archivio.')
    checks = assess(profile)
    social_required = any(c['code'] == 'social' and c['status'] == 'required' for c in checks)
    if social_required and not (social and social.approval_date):
        raise ValueError('Il profilo richiede il bilancio sociale. Approvalo prima di preparare il fascicolo.')
    report = bytes(filing.report_pdf)
    if filing.manifest.get('report_hash') and hashlib.sha256(report).hexdigest() != filing.manifest['report_hash']:
        raise ValueError('L’impronta del bilancio approvato non coincide.')
    files = []

    def add(name, label, data, portal=True):
        check_pdf(data, label)
        files.append(({'name': name, 'type': label, 'size': len(data), 'sha256': hashlib.sha256(data).hexdigest(),
                       'portal': portal}, data))

    add(f'bilancio-{filing.schema}-{filing.year}.pdf', 'Bilancio d’esercizio', report)
    external_resolution = values.get('external_resolution')
    if external_resolution:
        add('delibera-sottoscritta.pdf', 'Delibera di approvazione', archive_pdf(external_resolution))
    add('verbale-approvazione.pdf', 'Delibera di approvazione', bytes(filing.minutes_pdf),
        portal=profile.payload['entity_form'] == 'foundation' and not external_resolution)
    # The individual campaign reports are frozen in, and deposited with, the approved annual PDF.
    for key, (label, name) in ATTACHMENTS.items():
        if key != 'external_resolution' and values.get(key):
            add(name, label, archive_pdf(values[key]))
    if social and social.approval_date:
        document = bytes(social.report_pdf or b'')
        if hashlib.sha256(document).hexdigest() != social.pdf_sha256:
            raise ValueError('Verifica l’integrità del bilancio sociale approvato.')
        add(f'bilancio-sociale-{filing.year}.pdf', 'Bilancio sociale', document)
    manifest = {'year': filing.year, 'schema': filing.schema, 'organization': str(filing.organization_id),
                'profile_revision': profile.revision, 'files': [meta for meta, _ in files]}
    digest = fingerprint(manifest)
    known = AnnualDepositPackage.objects.filter(filing=filing, digest=digest).first()
    if known:
        return known
    output = io.BytesIO()
    with zipfile.ZipFile(output, 'w', compression=zipfile.ZIP_DEFLATED) as archive:
        for meta, content in files:
            archive.writestr(meta['name'], content)
        archive.writestr('indice.json', json.dumps(manifest, ensure_ascii=False, indent=2))
        archive.writestr('istruzioni.txt', 'Apri sul RUNTS una pratica Deposito Bilancio. Trasferisci i singoli PDF indicati con portal=true nell’indice. Verifica firme, PDF/A ed eventuali integrazioni con il portale. Conserva e registra la ricevuta in SHUB. Lo ZIP è un fascicolo di lavoro.')
    manifest['zip_sha256'] = hashlib.sha256(output.getvalue()).hexdigest()
    return AnnualDepositPackage.objects.create(filing=filing, manifest=manifest, digest=digest, archive=output.getvalue(), author=member.user)


def record_outcome(member, filing, package, values):
    if filing.filing_date:
        raise ValueError('Il deposito è già registrato.')
    if not filing.approval_date <= values['filed'] <= timezone.localdate():
        raise ValueError('Data dell’esito precedente all’approvazione o futura.')
    if not package.created_at.date() <= values['filed']:
        raise ValueError('La ricevuta precede la preparazione del fascicolo indicato.')
    if values['outcome'] == 'rejected' and not values['note']:
        raise ValueError('Indica il motivo del rigetto o dell’integrazione.')
    receipt = values['receipt']
    content = receipt.read()
    if not content:
        raise ValueError('La ricevuta è vuota.')
    AnnualDepositEvent.objects.create(package=package, outcome=values['outcome'], effective_on=values['filed'],
        protocol=values['protocol'], note=values['note'], receipt=content, receipt_name=receipt.name, author=member.user)
    if values['outcome'] == 'deposited':
        filing.filing_date, filing.protocol = values['filed'], values['protocol']
        filing.receipt, filing.receipt_name = content, receipt.name
        filing.save(update_fields=['filing_date', 'protocol', 'receipt', 'receipt_name'])


@never_cache
@session_required
@require_http_methods(['GET', 'POST'])
def annual_deposit(request, organization_id):
    member = membership_for(request, organization_id)
    org = member.organization
    owner = member.role == 'owner'
    raw = request.GET.get('year', str(max(2026, timezone.localdate().year - 1)))
    if len(raw) != 4 or not raw.isascii() or not raw.isdigit() or not 2026 <= int(raw) <= 9998:
        return HttpResponseBadRequest('Esercizio non valido.')
    year = int(raw)
    if request.method == 'POST' and not owner:
        return HttpResponseForbidden()
    filing = AnnualFiling.objects.filter(organization=org, year=year, approval_date__isnull=False).first()
    if not filing:
        if request.method == 'POST' or any(key in request.GET for key in ('zip', 'ricevuta')):
            raise Http404
        return render(request, 'core/annual_deposit.html', {'org': org, 'year': year})
    packages = AnnualDepositPackage.objects.filter(filing=filing).defer('archive').order_by('-pk')
    events = AnnualDepositEvent.objects.filter(package__filing=filing).defer('receipt').select_related('package').order_by('-pk')
    if request.method == 'GET' and 'zip' in request.GET:
        try:
            identifier = forms.IntegerField(min_value=1, max_value=2**63 - 1).clean(request.GET['zip'])
        except forms.ValidationError:
            return HttpResponseBadRequest('Versione non valida.')
        package = get_object_or_404(packages, pk=identifier)
        archive = bytes(package.archive)
        if hashlib.sha256(archive).hexdigest() != package.manifest['zip_sha256']:
            return HttpResponseBadRequest('L’integrità del pacchetto non è verificata.')
        return FileResponse(io.BytesIO(archive), as_attachment=True, filename=f'fascicolo-runts-{year}-{package.pk}.zip')
    if request.method == 'GET' and 'ricevuta' in request.GET:
        try:
            identifier = forms.IntegerField(min_value=1, max_value=2**63 - 1).clean(request.GET['ricevuta'])
        except forms.ValidationError:
            return HttpResponseBadRequest('Ricevuta non valida.')
        event = get_object_or_404(events, pk=identifier)
        return FileResponse(io.BytesIO(bytes(event.receipt)), as_attachment=True, filename=event.receipt_name, content_type='application/octet-stream')
    profile = current_profile(org.pk, year)
    social = SocialReport.objects.filter(organization=org, year=year).defer('report_pdf').first()
    action = request.POST.get('action')
    package_form = PackageForm(request.POST if action == 'package' else None, org=org)
    outcome_form = OutcomeForm(request.POST if action == 'outcome' else None, request.FILES if action == 'outcome' else None)
    error = ''
    if request.method == 'POST':
        try:
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk)
                check_owner(member)
                filing = AnnualFiling.objects.select_for_update().get(pk=filing.pk, organization=org)
                profile = current_profile(org.pk, year)
                social = SocialReport.objects.filter(organization=org, year=year).first()
                if request.POST.get('revision') != bundle_token(filing, profile, social):
                    raise ValueError('Il fascicolo o il profilo è cambiato. Ricarica prima di procedere.')
                if action == 'package' and package_form.is_valid():
                    if filing.filing_date:
                        raise ValueError('Il deposito è già conservato con la sua ricevuta.')
                    package = build_package(member, filing, profile, social, package_form.cleaned_data)
                elif action == 'outcome' and outcome_form.is_valid():
                    package = get_object_or_404(packages, pk=forms.IntegerField(min_value=1).clean(request.POST.get('package')))
                    record_outcome(member, filing, package, outcome_form.cleaned_data)
                else:
                    raise ValueError('Controlla i campi indicati.')
                AuditEvent.objects.create(organization=org, actor=member.user, action=f'annual_deposit.{action}', target=str(package.pk))
            return redirect(f'{request.path}?year={year}')
        except (ValueError, forms.ValidationError, IntegrityError) as exc:
            error = 'Ricevuta già registrata.' if isinstance(exc, IntegrityError) else str(exc)
    return render(request, 'core/annual_deposit.html', {'org': org, 'year': year, 'owner': owner, 'filing': filing,
        'profile': profile, 'social': social, 'packages': packages, 'events': events, 'package_form': package_form,
        'outcome_form': outcome_form, 'error': error, 'action': action, 'portal': PORTAL, 'manual': MANUAL,
        'deadline': date(year, 12, 31) + timedelta(days=180),
        'revision': request.POST.get('revision', '') if error else bundle_token(filing, profile, social)}, status=400 if error else 200)
