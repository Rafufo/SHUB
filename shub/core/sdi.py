"""Assisted SdI delivery and preservation evidence bound to the exact XML bytes."""
import base64
import hashlib
import re
import uuid
from datetime import date, timedelta
from subprocess import TimeoutExpired
from xml.etree import ElementTree as ET

from django import forms
from django.db import IntegrityError, transaction
from django.http import Http404, HttpResponse, HttpResponseBadRequest, HttpResponseForbidden
from django.shortcuts import get_object_or_404, render
from django.utils import timezone
from django.utils.http import content_disposition_header
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods

from .access import membership_for, session_required
from .annual_projection import fingerprint
from .closing_adjustments import check_owner
from .documents import storage
from .finance import IssuerForm, binding, execute
from .fiscal import clean, on_page, selected_year
from .fiscal_calc import book, vat_scope
from .fiscal_models import SdiAttempt, SdiChannel, SdiEvent, SdiTransmission, TaxConservation
from .models import AuditEvent, DocumentVersion, Organization, SalesXmlProfile
from .sdi_transport import (RecoveryForm, SendForm, can_recover, can_send, receive, recover, reserve,
                            sandbox_selected, selection, transmit)

LABELS = {'prepared':'Pronto per l’invio', 'submitted':'Invio attestato, esito atteso', 'delivered':'Consegnato',
          'unavailable':'Messo a disposizione', 'rejected':'Scartato'}
RECEIPTS = {'RicevutaConsegna':'delivered','NotificaScarto':'rejected','NotificaMancataConsegna':'unavailable',
            'RicevutaImpossibilitaRecapito':'unavailable', 'RicevutaImpossibilitaConsegna':'unavailable'}
PORTAL = 'https://ivaservizi.agenziaentrate.gov.it/portale/'
MAX_RECEIPT = 512 * 1024
DATE_WIDGET = forms.DateInput(attrs={'type':'date'},format='%Y-%m-%d')


class Prepare(forms.Form):
    destination = forms.RegexField(r'^[A-Z0-9]{7}$', label='Codice destinatario (7 caratteri)', required=False)
    confirmed = forms.BooleanField(label='Confermo i dati di emissione e il perimetro ordinario.')


class EvidenceForm(forms.Form):
    evidence = forms.ModelChoiceField(label='Documento di riscontro già archiviato', queryset=DocumentVersion.objects.none())
    confirmed = forms.BooleanField(label='Confermo la provenienza del riscontro e la corrispondenza con il file.')

    def __init__(self, *args, org, xml=False, **kwargs):
        super().__init__(*args, **kwargs)
        scope = DocumentVersion.objects.filter(document__organization=org)
        if xml:
            scope = scope.filter(original_name__iendswith='.xml',size__lte=MAX_RECEIPT)
        self.fields['evidence'].queryset = scope.select_related('document')
        self.fields['evidence'].label_from_instance = lambda o: f'{o.document.title} · {o.original_name}'
        if isinstance(self,Dispatch):
            self.fields['evidence'].widget.attrs['data-document-profile']='fiscal_receipt'
        elif isinstance(self,Preserve):
            self.fields['evidence'].widget.attrs['data-document-profile']='preservation'


class Dispatch(EvidenceForm):
    date = forms.DateField(label='Data invio al SdI',widget=DATE_WIDGET)
    protocol = forms.CharField(label='Riferimento del canale',max_length=120)


class Preserve(EvidenceForm):
    date = forms.DateField(label='Data presa in carico in conservazione',widget=DATE_WIDGET)
    service = forms.CharField(label='Servizio di conservazione',max_length=140)
    reference = forms.CharField(label='Identificativo del rapporto o del pacchetto sul servizio',max_length=140)


def call(member, action, document, **values):
    return execute(binding(member.organization_id), {'action':action,'id':document,'actor':member.user.get_username()[:20],**values})


def native_xml(member, row):
    payload = call(member,'original_xml',row['id'])
    return get_xml(payload)


def get_xml(payload):
    filename = payload['filename']
    if not re.fullmatch(r'[A-Za-z0-9_\-]{1,75}\.xml',filename,re.IGNORECASE):
        raise ValueError('Nome del file XML non compatibile con il percorso.')
    content = base64.b64decode(payload['xml'],validate=True)
    return filename, content, hashlib.sha256(content).hexdigest()


def bytes_from_archive(version, limit):
    if version.size > limit:
        raise ValueError('Il file supera il limite consentito.')
    try:
        with storage().open(version.storage_key,'rb') as handle:
            data = handle.read(limit+1)
    except OSError as exc:
        raise ValueError('Il documento non è disponibile nell’archivio.') from exc
    if len(data) != version.size or hashlib.sha256(data).hexdigest() != version.sha256:
        raise ValueError('L’impronta del documento archiviato non coincide.')
    return data


def parse_receipt(content, filename, issued_on, today):
    try:
        text = content.decode('utf-8-sig')
        if '<!DOCTYPE' in text.upper() or '<!ENTITY' in text.upper():
            raise ValueError
        root = ET.fromstring(text)
    except (UnicodeError, ET.ParseError, ValueError) as exc:
        raise ValueError('Ricevuta XML SdI non leggibile.') from exc
    name = lambda tag: tag.rsplit('}',1)[-1]
    outcome = RECEIPTS.get(name(root.tag))
    fields = {name(item.tag): (item.text or '').strip() for item in root}
    if not outcome or fields.get('NomeFile') not in (filename, filename + '.p7m'):
        raise ValueError('La ricevuta non riconosce il tipo di esito o non si riferisce al nome del file selezionato.')
    protocol = fields.get('IdentificativoSdI','')
    if not re.fullmatch(r'[0-9]{1,30}',protocol):
        raise ValueError('Identificativo SdI assente o non valido.')
    moment = fields.get('DataOraConsegna') or fields.get('DataMessaADisposizione') or fields.get('DataOraRicezione') or ''
    try:
        occurred = date.fromisoformat(moment[:10])
    except ValueError as exc:
        raise ValueError('La ricevuta non contiene una data valida.') from exc
    if not issued_on <= occurred <= today:
        raise ValueError('Data della ricevuta incompatibile con la data della fattura o con oggi.')
    errors = []
    for element in root.iter():
        if name(element.tag) == 'Errore':
            detail = {name(x.tag): (x.text or '').strip() for x in element}
            errors.append({'code':detail.get('Codice','')[:10], 'description':detail.get('Descrizione','')[:500]})
    if outcome == 'rejected' and not errors:
        raise ValueError('Nella notifica di scarto mancano gli errori SdI.')
    return outcome, protocol, occurred, {'filename':fields['NomeFile'],'errors':errors[:50]}


def last_event(attempt):
    return max(attempt.events.all(), key=lambda event: event.pk, default=None)


def retry_progress(org, document, attempts):
    alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ'
    n = (document * 37 + attempts * 311) % (36**4)
    used = set(SdiAttempt.objects.filter(organization=org).values_list('filename',flat=True))
    for offset in range(36**4):
        value = (n + offset) % (36**4)
        digits = [alphabet[value // 36**j % 36] for j in (3,2,1,0)]
        progress = 'Z' + ''.join(digits)
        if not any(f'_{progress}.xml' == filename[-10:] for filename in used):
            return progress
    raise ValueError('Progressivi di invio disponibili esauriti.')


def prepare_attempt(member, document, delivery, attempts, data, year):
    if document['tipdoc'] not in ('FAI','FNC'):
        raise ValueError('L’invio riguarda i documenti di vendita.')
    if attempts and delivery != 'rejected':
        raise ValueError('Il documento ha già un file attivo. Il nuovo tentativo segue uno scarto registrato.')
    identifier = document['id']
    if not attempts and document['has_xml']:
        filename, content, checksum = native_xml(member, document)
    else:
        _, issue = vat_scope(member.organization_id, year)
        if issue:
            raise ValueError(issue)
        destination = data['destination']
        if not destination or destination == 'XXXXXXX':
            raise ValueError('Indica il codice destinatario privati o 0000000.')
        issuer = SalesXmlProfile.objects.filter(organization_id=member.organization_id).values(*IssuerForm.Meta.fields).first() or {}
        if attempts:
            payload = call(member,'sdi_retry_xml',identifier,destination=destination,issuer_profile=issuer,
                           progress=retry_progress(member.organization,identifier,len(attempts)))
            filename, content, checksum = get_xml(payload)
        else:
            call(member,'export_xml',identifier,destination=destination,issuer_profile=issuer,key=str(uuid.uuid4()))
            filename, content, checksum = native_xml(member, document)
    return SdiAttempt.objects.create(organization=member.organization,invoice_id=identifier,filename=filename,
                                     xml=content,sha256=checksum,author=member.user)


def save_sdi_event(member, attempt, previous, action, data, document, today):
    issued = date.fromisoformat(document['datfat'])
    state = previous.outcome if previous else 'prepared'
    if state not in ('prepared','submitted'):
        raise ValueError('Il tentativo ha già un esito definitivo. Per uno scarto puoi preparare un nuovo file.')
    if action == 'dispatch':
        if state != 'prepared' or not issued <= data['date'] <= today:
            raise ValueError('Stato o data d’invio incoerente.')
        outcome, protocol, occurred, payload = 'submitted',data['protocol'],data['date'],{}
    else:
        content = bytes_from_archive(data['evidence'], MAX_RECEIPT)
        transport=attempt.transmissions.filter(sandbox=False).first()
        filename=transport.remote_filename if transport and transport.remote_filename else attempt.filename
        filename=filename[:-4] if filename.lower().endswith('.p7m') else filename
        outcome, protocol, occurred, payload = parse_receipt(content,filename,issued,today)
        if previous and occurred < previous.effective_on:
            raise ValueError('La ricevuta precede l’invio attestato.')
    return SdiEvent.objects.create(attempt=attempt,outcome=outcome,effective_on=occurred,protocol=protocol,
                                   evidence=data['evidence'],payload=payload,author=member.user)


def invoice_in(records, identifier):
    if not identifier:
        return None
    row = next((r for r in records if int(r['id']) == identifier),None)
    if not row:
        raise Http404
    return row


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def sdi_workspace(request, organization_id):
    member = membership_for(request,organization_id)
    org, today = member.organization, timezone.localdate()
    owner = member.role == 'owner'
    if request.method == 'POST' and not owner:
        return HttpResponseForbidden()
    try:
        year = selected_year(request,today)
        number = forms.IntegerField(min_value=1,max_value=2**31-1,required=False).clean(request.GET.get('invoice'))
    except (ValueError,forms.ValidationError) as exc:
        return HttpResponseBadRequest(str(exc))
    channel=SdiChannel.objects.filter(organization=org).first() or SdiChannel(organization=org)
    try:
        records = book(member, year, 'fiscal_invoices')
    except Http404:
        if request.method != 'GET' or any(key in request.GET for key in ('download', 'transport')):
            raise
        return render(request, 'core/sdi.html', {
            'org': org, 'owner': owner, 'channel': channel, 'portal': PORTAL, 'unlinked': True,
        })
    except (ValueError,OSError,TimeoutExpired):
        return HttpResponse('Registro contabile non disponibile.',status=503)
    row = invoice_in(records, number)
    attempts = list(SdiAttempt.objects.filter(organization=org,invoice_id=number).prefetch_related('events__evidence__document').order_by('-pk')) if row else []
    current = attempts[0] if attempts else None
    last = last_event(current) if current else None
    delivery = last.outcome if last else 'prepared' if current else ''
    incoming = bool(row and row['tipdoc'] in ('AFA','AFC'))
    configured_choice=selection(channel)
    if request.method=='GET' and 'transport' in request.GET and row:
        identifier=forms.IntegerField(min_value=1,max_value=2**63-1,required=False)
        try:
            transport=get_object_or_404(SdiTransmission,attempt__in=[attempt.pk for attempt in attempts],
                pk=identifier.clean(request.GET['transport']))
        except forms.ValidationError:
            return HttpResponseBadRequest('Tentativo non valido.')
        what=request.GET.get('file')
        if what not in ('receipt','original'):
            raise Http404
        payload=getattr(transport,what)
        if not payload:
            raise Http404
        data=bytes(payload)
        if hashlib.sha256(data).hexdigest()!=getattr(transport,what+'_sha256'):
            return HttpResponseBadRequest('L’impronta del file non coincide.')
        filename=f'ricevuta-{transport.pk}.xml' if what=='receipt' else transport.remote_filename
        response=HttpResponse(data,content_type='application/octet-stream')
        response['Content-Disposition']=content_disposition_header(True,filename)
        return response
    if request.method == 'GET' and 'download' in request.GET:
        try:
            wanted = forms.IntegerField(min_value=1,max_value=2**63-1).clean(request.GET['download'])
        except forms.ValidationError:
            return HttpResponseBadRequest('Tentativo non valido.')
        attempt = next((a for a in attempts if a.pk == wanted),None)
        if not attempt:
            raise Http404
        data = bytes(attempt.xml)
        if hashlib.sha256(data).hexdigest() != attempt.sha256:
            return HttpResponseBadRequest('L’impronta del file non coincide.')
        response = HttpResponse(data,content_type='application/xml')
        response['Content-Disposition'] = content_disposition_header(True,attempt.filename)
        return response
    action = request.POST.get('action','')
    revision = fingerprint([row, current.pk if current else 0,last.pk if last else 0])
    forms_ = {'prepare':Prepare(initial={'destination':'0000000'},auto_id='prepare_%s'),
              'dispatch':Dispatch(org=org,auto_id='dispatch_%s'),
              'receipt':EvidenceForm(org=org,xml=True,auto_id='receipt_%s'),
              'preserve':Preserve(org=org,auto_id='preserve_%s'),
              'send':SendForm(initial={'channel':configured_choice},auto_id='send_%s'),
              'recover':RecoveryForm(org=org,auto_id='recover_%s')}
    forms_['send'].fields['channel'].widget=forms.HiddenInput()
    error = ''
    if request.method == 'POST':
        if not row or action not in (*forms_,'refresh_transport'):
            return HttpResponseBadRequest('Documento o azione non disponibile.')
        try:
            dispatch_plan=None
            refresh=None
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk)
                check_owner(member)
                fresh = list(SdiAttempt.objects.filter(organization=org,invoice_id=number).prefetch_related('events').order_by('-pk'))
                latest = fresh[0] if fresh else None
                event = last_event(latest) if latest else None
                live_row = invoice_in(book(member, year, 'fiscal_invoices'), number)
                if request.POST.get('revision') != fingerprint([live_row,latest.pk if latest else 0,event.pk if event else 0]):
                    raise ValueError('Documento o esito cambiato. Ricarica prima di continuare.')
                live_transport=latest.transmissions.filter(sandbox=False).first() if latest else None
                issued=date.fromisoformat(live_row['datfat'])
                if action == 'prepare':
                    forms_['prepare'] = Prepare(request.POST,auto_id='prepare_%s')
                    prepare_attempt(member,live_row,event.outcome if event else '',fresh,clean(forms_['prepare']),year)
                elif action in ('send','refresh_transport','recover'):
                    if not latest or incoming:
                        raise ValueError('Prepara prima il file di vendita.')
                    if action=='send':
                        config=SdiChannel.objects.filter(organization=org).first() or SdiChannel(organization=org)
                        dispatch_plan=reserve(member,latest,event,config,clean(SendForm(request.POST)),issued)
                    else:
                        transport_id=forms.IntegerField(min_value=1,max_value=2**63-1).clean(request.POST.get('transport'))
                        transport=get_object_or_404(latest.transmissions,pk=transport_id)
                        if action=='recover':
                            if event and not transport.sandbox:
                                raise ValueError('Il tentativo ha già una prova di invio o un esito.')
                            forms_['recover']=RecoveryForm(request.POST,org=org,auto_id='recover_%s')
                            recover(member,transport,clean(forms_['recover']))
                        elif transport.method=='acube' and transport.state=='submitted' and transport.reference:
                            refresh=transport
                        else:
                            raise ValueError('Il canale non ha una notifica da aggiornare.')
                elif action == 'preserve':
                    forms_['preserve'] = Preserve(request.POST,org=org,auto_id='preserve_%s')
                    values = clean(forms_['preserve'])
                    bytes_from_archive(values['evidence'], values['evidence'].size)
                    if incoming and live_row['has_xml']:
                        _, _, sha = native_xml(member,live_row)
                        first_day = date.fromisoformat(live_row['datfat'])
                    elif latest and event and event.outcome in ('delivered','unavailable'):
                        sha, first_day = latest.sha256,event.effective_on
                        if live_transport and live_transport.method=='acube' and live_transport.state!='failed':
                            if not live_transport.original_sha256:
                                raise ValueError('Recupera prima il file trasmesso da A-Cube.')
                            sha=live_transport.original_sha256
                    else:
                        raise ValueError('Serve un originale ricevuto o un esito SdI positivo.')
                    if not first_day <= values['date'] <= today:
                        raise ValueError('Data di conservazione incompatibile con il documento o l’esito.')
                    TaxConservation.objects.create(organization=org,invoice_id=number,sha256=sha,deposited=values['date'],
                        author=member.user,**{k:v for k,v in values.items() if k not in ('confirmed','date')})
                else:
                    if not latest or incoming:
                        raise ValueError('Prepara prima il file del tentativo.')
                    form = Dispatch(request.POST,org=org,auto_id='dispatch_%s') if action == 'dispatch' else EvidenceForm(request.POST,org=org,xml=True,auto_id='receipt_%s')
                    forms_[action] = form
                    if live_transport and live_transport.state=='sending' and not can_recover(live_transport):
                        raise ValueError('Attendi la conclusione dell’invio in corso.')
                    result=save_sdi_event(member,latest,event,action,clean(form),live_row,today)
                    if action=='receipt' and live_transport and live_transport.method=='pec':
                        live_transport.state=result.outcome
                        live_transport.save(update_fields=['state','updated'])
                AuditEvent.objects.create(organization=org,actor=member.user,action=f'sdi.{action}',target=str(number))
            if dispatch_plan:
                transmit(member,dispatch_plan,issued)
            if refresh:
                receive(member,refresh,issued,parse_receipt)
            return on_page(request,year,invoice=number)
        except (ValueError,forms.ValidationError,IntegrityError,OSError,TimeoutExpired) as exc:
            error = 'Il riscontro risulta già registrato.' if isinstance(exc,IntegrityError) else str(exc)
    for attempt in attempts:
        event = last_event(attempt)
        attempt.label = LABELS[event.outcome if event else 'prepared']
        attempt.channels=list(attempt.transmissions.defer('receipt','original').order_by('sandbox','pk'))
        for transport in attempt.channels:
            transport.recoverable=owner and can_recover(transport) and (transport.sandbox or not event)
    chosen_transport=next((item for item in current.channels if item.sandbox==sandbox_selected(channel)),None) if current else None
    send_allowed=bool(current and owner and not incoming and can_send(channel,chosen_transport,last))
    search = request.GET.get('q','').strip()[:100].casefold()
    visible = [r for r in records if search in f'{r["numfat"]} {r.get("partner") or ""}'.casefold()]
    conservation = TaxConservation.objects.filter(organization=org,invoice_id=number).select_related('evidence__document') if row else []
    return render(request,'core/sdi.html',{'org':org,'today':today,'year':year,'owner':owner,'records':visible[:80],
        'result_count':len(visible),'row':row,'attempts':attempts,'current':current,'forms':forms_,'incoming':incoming,
        'delivery':delivery,'error':error,'revision':request.POST.get('revision') if error else revision,
        'conservation':conservation,'portal':PORTAL,'action':action,'channel':channel,'send_allowed':send_allowed,
        'sandbox_selected':sandbox_selected(channel)},status=400 if error else 200)
