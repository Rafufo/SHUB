import hashlib
import uuid
from datetime import timedelta
from xml.etree import ElementTree as ET

from django import forms
from django.db import transaction
from django.http import HttpResponseForbidden
from django.shortcuts import redirect, render
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods

from .access import membership_for, session_required
from .closing_adjustments import check_owner
from .fiscal import clean
from .fiscal_models import SdiChannel, SdiEvent, SdiTransmission
from .member_operations import actor_audit
from .models import Organization
from .sdi_clients import MAX_XML, TransportError, acube_receipt, acube_send, credentials, pec_send

TERMINAL=('delivered','unavailable','rejected')


class ChannelForm(forms.ModelForm):
    pec_recipient=forms.RegexField(r'^[a-zA-Z0-9._-]{1,64}@pec\.fatturapa\.it$',required=False,
        label='Indirizzo PEC di SdI',help_text='Per il primo invio usa sdi01@pec.fatturapa.it. Usa l’indirizzo indicato da SdI per gli invii successivi.')
    confirmed=forms.BooleanField(label='Confermo il canale e l’ambiente per l’ente.')

    class Meta:
        model=SdiChannel
        fields=('method','environment','pec_recipient')
        labels={'method':'Canale di invio','environment':'Ambiente A-Cube'}

    def clean_pec_recipient(self):
        return self.cleaned_data['pec_recipient'].lower() or 'sdi01@pec.fatturapa.it'


class SendForm(forms.Form):
    channel=forms.ChoiceField(choices=[('acube:sandbox','A-Cube Sandbox'),('acube:production','A-Cube Produzione'),('pec','PEC')])
    confirmed=forms.BooleanField(label='Confermo l’invio del file con il canale indicato.')


class RecoveryForm(forms.Form):
    proof=forms.ModelChoiceField(queryset=None,label='Prova del mancato invio in archivio')
    note=forms.CharField(max_length=320,label='Riferimento e motivo')
    confirmed=forms.BooleanField(label='Ho verificato sul canale che il tentativo non è stato preso in carico e autorizzo il nuovo invio.')

    def __init__(self,*args,org,**kwargs):
        from .member_operations import documents
        super().__init__(*args,**kwargs)
        self.fields['proof'].queryset=documents(org)
        self.fields['proof'].label_from_instance=lambda row:f'{row.document.title} · {row.original_name}'


def selection(channel):
    return f'acube:{channel.environment}' if channel.method=='acube' else channel.method


def sandbox_selected(channel):
    return channel.method=='acube' and channel.environment=='sandbox'


def can_recover(transport):
    return bool(transport and (transport.state=='unknown' or transport.state=='sending' and
                              transport.updated<=timezone.now()-timedelta(minutes=2)))


def can_send(channel,transport,event):
    return (channel.method in ('acube','pec') and (not event or sandbox_selected(channel))
            and (not transport or transport.state=='failed'))


def invoice_identity(content):
    try:
        decoded=bytes(content).decode('utf-8-sig')
        if '<!DOCTYPE' in decoded.upper() or '<!ENTITY' in decoded.upper():
            raise ValueError
        invoice=ET.fromstring(decoded)
        if invoice.tag.rsplit('}',1)[-1]!='FatturaElettronica':
            raise ValueError
        for element in invoice.iter():
            element.tag=element.tag.rsplit('}',1)[-1]
        head=invoice.find('FatturaElettronicaHeader')
        issuer=head.findtext('CedentePrestatore/DatiAnagrafici/IdFiscaleIVA/IdCodice')
        client=head.findtext('CessionarioCommittente/DatiAnagrafici/IdFiscaleIVA/IdCodice') or head.findtext(
            'CessionarioCommittente/DatiAnagrafici/CodiceFiscale')
        bodies=tuple(tuple(row.findtext(key) for key in ('TipoDocumento','Data','Numero'))
                     for row in invoice.findall('FatturaElettronicaBody/DatiGenerali/DatiGeneraliDocumento'))
        if not issuer or not client or not bodies or any(not all(body) for body in bodies):
            raise ValueError
        return issuer,client,bodies
    except (ET.ParseError,UnicodeError,AttributeError,ValueError) as exc:
        raise ValueError('Identità del file trasmesso non leggibile.') from exc


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def configure_channel(request,organization_id):
    member=membership_for(request,organization_id)
    if member.role!='owner':
        return HttpResponseForbidden()
    org=member.organization
    config=SdiChannel.objects.filter(organization=org).first()
    form=ChannelForm(request.POST if request.method=='POST' else None,instance=config)
    error=''
    if request.method=='POST':
        try:
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk)
                check_owner(member)
                config=SdiChannel.objects.filter(organization=org).first()
                form=ChannelForm(request.POST,instance=config)
                values=clean(form)
                SdiChannel.objects.update_or_create(organization=org,defaults={key:values[key] for key in ChannelForm.Meta.fields})
                actor_audit(member,'sdi.channel',selection(form.instance))
            return redirect('sdi-workspace',org.pk)
        except ValueError as exc:
            error=str(exc)
    return render(request,'core/sdi_channel.html',{'org':org,'form':form,'error':error},status=400 if error else 200)


def reserve(member,attempt,event,channel,values,issued):
    if values['channel']!=selection(channel):
        raise ValueError('Il canale è cambiato. Ricarica la fattura.')
    content=bytes(attempt.xml)
    if not content or len(content)>MAX_XML or hashlib.sha256(content).hexdigest()!=attempt.sha256:
        raise ValueError('Verifica dimensione e impronta del file XML.')
    if issued>timezone.localdate():
        raise ValueError('La fattura ha una data futura.')
    sandbox=sandbox_selected(channel)
    pending=attempt.transmissions.filter(sandbox=sandbox).first()
    if not can_send(channel,pending,event):
        raise ValueError('C’è già un tentativo da verificare o un esito. Aggiorna la pratica prima di inviare.')
    config=credentials(member.organization_id,channel.method,channel.environment)
    opts={'method':channel.method,'author':member.user,'state':'sending','report':'',
          'recipient':channel.pec_recipient if channel.method=='pec' else '',
          'reference':f'<shub-{uuid.uuid4().hex}@{config["address"].rsplit("@",1)[1]}>' if channel.method=='pec' else ''}
    transport,_=SdiTransmission.objects.update_or_create(attempt=attempt,sandbox=sandbox,defaults=opts)
    return transport,config,channel.environment,content


def transmit(member,operation,issued):
    transport,config,environment,content=operation
    claim=SdiTransmission.objects.filter(pk=transport.pk,state='sending',updated=transport.updated)
    try:
        if transport.method=='pec':
            reference=pec_send(config,transport.recipient,transport.reference,transport.attempt.filename,content)
        else:
            reference=acube_send(member.organization_id,config,environment,content)
    except TransportError as exc:
        claim.update(state='unknown' if exc.uncertain else 'failed',report=str(exc),updated=timezone.now())
        return
    with transaction.atomic():
        Organization.objects.select_for_update().get(pk=member.organization_id)
        changed=claim.update(state='submitted',reference=reference,updated=timezone.now())
        if changed and not transport.sandbox:
            SdiEvent.objects.get_or_create(attempt=transport.attempt,outcome='submitted',
                defaults={'author':member.user,'protocol':reference,'effective_on':max(issued,timezone.localdate()),
                          'payload':{'transport':transport.method}})


def receive(member,transport,issued,parse_receipt):
    environment='sandbox' if transport.sandbox else 'production'
    config=credentials(member.organization_id,'acube',environment)
    filename,receipt,original,marking,kind=acube_receipt(member.organization_id,config,environment,transport.reference)
    fields={'remote_filename':filename,'report':f'Stato A-Cube · {marking}' if marking else ''}
    outcome=None
    if receipt:
        canonical=filename[:-4] if filename.lower().endswith('.p7m') else filename
        outcome,protocol,day,payload=parse_receipt(receipt,canonical,issued,timezone.localdate())
        if outcome!={'NS':'rejected','RC':'delivered','MC':'unavailable'}.get(kind):
            raise ValueError('L’esito dell’XML non coincide con il tipo di notifica.')
        fields.update(state=outcome,receipt=receipt,receipt_sha256=hashlib.sha256(receipt).hexdigest())
        if original:
            if filename.lower().endswith('.p7m'):
                if not original.startswith(b'\x30'):
                    raise ValueError('Il file firmato non corrisponde all’estensione comunicata dal provider.')
            elif invoice_identity(original)!=invoice_identity(transport.attempt.xml):
                raise ValueError('Il file trasmesso contiene una fattura diversa da quella del tentativo.')
            fields.update(original=original,original_sha256=hashlib.sha256(original).hexdigest())
    with transaction.atomic():
        Organization.objects.select_for_update().get(pk=member.organization_id)
        check_owner(member)
        changed=SdiTransmission.objects.filter(pk=transport.pk,state='submitted',reference=transport.reference).update(
            **fields,updated=timezone.now())
        if changed and outcome and not transport.sandbox:
            existing=transport.attempt.events.filter(outcome__in=TERMINAL).first()
            if existing and (existing.outcome!=outcome or existing.protocol!=protocol):
                raise ValueError('È già presente un esito diverso. Verifica la pratica.')
            if not existing:
                SdiEvent.objects.create(attempt=transport.attempt,outcome=outcome,protocol=protocol,effective_on=day,
                    payload={**payload,'transport':'acube'},author=member.user)
            actor_audit(member,'sdi.received',str(transport.attempt.invoice_id))


def recover(member,transport,values):
    from .sdi import bytes_from_archive
    if not can_recover(transport):
        raise ValueError('Il tentativo non è in attesa di verifica.')
    proof=values['proof']
    bytes_from_archive(proof,proof.size)
    transport.state='failed'
    transport.report=values['note']
    transport.save(update_fields=['state','report','updated'])
    actor_audit(member,'sdi.not_dispatched',f'{transport.pk}:{proof.pk}')
