"""L.124/2017, art.1 comma 125: native receipts -> reviewed public statement.

No journal writes here. Supplements represent benefits absent from the grant register.
Snapshots preserve the public artifact and internal provenance separately.
"""
import csv
import hashlib
import io
import json
import re
from datetime import date
from decimal import Decimal

from django import forms
from django.db import IntegrityError, transaction
from django.core.validators import URLValidator
from django.http import HttpResponse, HttpResponseBadRequest, HttpResponseForbidden
from django.shortcuts import get_object_or_404, redirect, render
from django.template.loader import render_to_string
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods

from .access import membership_for, session_required
from .finance import binding, execute
from .models import AuditEvent, FiveMilleGrant, PublicBenefit, PublicDisclosure

SCOPES = {
    'public': 'Da pubblicare · contributo pubblico specifico',
    'private': 'Escluso · erogante privato fuori dal perimetro della norma',
    'general': 'Escluso · beneficio di carattere generale',
    'consideration': 'Escluso · corrispettivo, retribuzione o restituzione',
    'five_mille': 'Escluso · cinque per mille',
    'void': 'Escluso · registrazione errata stornata, nessun beneficio ricevuto',
}
ORIGINS = {'native': 'Incasso da contabilità', 'in_kind': 'Beneficio in natura', 'legacy': 'Incasso fuori dal registro contributi'}
SOURCE = 'https://www.lavoro.gov.it/documenti-e-norme/normative/Documents/2021/Circolare-ministeriale-6-del-25062021.pdf'
DATE_INPUT = forms.DateInput(format='%Y-%m-%d', attrs={'type':'date'})
THRESHOLD = Decimal('10000.00')


def fingerprint(value):
    return hashlib.sha256(json.dumps(value, sort_keys=True, ensure_ascii=False, separators=(',', ':')).encode()).hexdigest()


def valid_tax(value):
    value = value.strip().upper()
    if not re.fullmatch(r'(?:[0-9]{11}|[A-Z0-9]{16})', value):
        raise forms.ValidationError('Indica un codice fiscale di 11 cifre oppure 16 caratteri alfanumerici.')
    return value


class BenefitForm(forms.ModelForm):
    scope = forms.ChoiceField(label='Trattamento per la trasparenza', choices=SCOPES.items())
    origin = forms.ChoiceField(label='Tipo di integrazione', choices=[(k,v) for k,v in ORIGINS.items() if k!='native'])
    same_award = forms.BooleanField(required=False, label='Usa questa verifica anche per gli altri incassi non ancora verificati dello stesso contributo, in questa annualità (esclusi storni e cinque per mille).')
    checked = forms.BooleanField(label='Ho verificato l’erogante e la natura del beneficio. Per un’integrazione ho verificato che non duplichi incassi già presenti.')

    class Meta:
        model = PublicBenefit
        fields = ['origin', 'received', 'amount', 'scope', 'payer', 'payer_tax', 'purpose', 'evidence']
        labels = {'received':'Data di effettiva percezione / fruizione', 'amount':'Importo o valore del beneficio (€)',
                  'payer':'Denominazione dell’erogante', 'payer_tax':'Codice fiscale dell’erogante',
                  'purpose':'Causale da pubblicare', 'evidence':'Motivazione o riferimento di verifica (solo interno)'}
        widgets = {'received': DATE_INPUT, 'purpose': forms.Textarea(attrs={'rows':2}),
                   'evidence': forms.Textarea(attrs={'rows':2})}

    def __init__(self, *args, native=None, year=None, **kwargs):
        self.native, self.year = native, year
        super().__init__(*args, **kwargs)
        if native:
            for field in ('origin', 'received', 'amount'):
                self.fields.pop(field)
        else:
            self.fields.pop('same_award')
            self.fields['scope'].choices = [(k,v) for k,v in SCOPES.items() if k!='void']

    def clean_payer_tax(self):
        value = self.cleaned_data['payer_tax']
        return valid_tax(value) if value else ''

    def clean(self):
        values = super().clean()
        if values.get('scope') == 'public' and not values.get('payer_tax'):
            self.add_error('payer_tax', 'Il prospetto pubblico richiede il codice fiscale dell’erogante.')
        if (not self.native or values.get('scope') != 'public' or self.native.get('reversal')) and not values.get('evidence'):
            self.add_error('evidence', 'Indica il riferimento della valutazione, dell’esclusione o dello storno.')
        if values.get('scope') == 'void' and (not self.native or not self.native.get('reversal')):
            self.add_error('scope', 'L’esclusione per errore richiede una registrazione stornata.')
        if not self.native:
            if values.get('amount') is not None and values['amount'] <= 0:
                self.add_error('amount', 'L’importo deve essere positivo.')
            if values.get('received') and (values['received'].year != self.year or values['received'] > timezone.localdate()):
                self.add_error('received', 'La data deve appartenere all’anno selezionato e non essere futura.')
        return values


class PublishForm(forms.Form):
    public_url = forms.URLField(label='Indirizzo della pagina pubblica', max_length=500, validators=[URLValidator(schemes=['http','https'])])
    published_on = forms.DateField(label='Data effettiva di pubblicazione', widget=DATE_INPUT)
    checked = forms.BooleanField(label='Ho pubblicato questa versione e verificato che sia consultabile senza accesso riservato.')

    def clean_published_on(self):
        value = self.cleaned_data['published_on']
        if value > timezone.localdate():
            raise forms.ValidationError('La pubblicazione non può avere una data futura.')
        return value


def native_ledger(member, year):
    return execute(binding(member.organization_id), {'action':'public_support', 'year':year,
                                                   'actor':member.user.get_username()[:20]})


def statement(org, year, data):
    decisions = {x.source_id:x for x in PublicBenefit.objects.filter(organization=org, source_id__isnull=False)}
    five = {x.credit_line:x for x in FiveMilleGrant.objects.filter(organization=org, received__year=year)}
    rows = []
    for source in data['rows']:
        row_id = int(source['id'])
        record = decisions.get(row_id)
        source_hash = fingerprint(source)
        credit = five.get(int(source.get('bank_line') or 0))
        automatic = bool(credit and not source.get('reversal') and int(source.get('ledger_ok',0))
                         and str(credit.received)==source['paid'] and credit.amount==Decimal(source['amount']))
        current = record is not None and record.source_hash == source_hash
        scope = 'five_mille' if automatic else record.scope if current else ''
        issue = '' if automatic or current else 'Da classificare' if not record else 'Incasso cambiato: verifica di nuovo'
        if not int(source.get('ledger_ok',0)):
            issue = 'Incasso non coerente con la prima nota'
        if date.fromisoformat(source['paid']) > timezone.localdate():
            issue = 'Data di incasso futura'
        rows.append({'key':f'n:{row_id}', 'source':source, 'source_hash':source_hash,
                     'received':source['paid'], 'amount':str(source['amount']), 'scope':scope,
                     'payer':record.payer if record else source['funder'],
                     'payer_tax':record.payer_tax if record else '',
                     'purpose':record.purpose if record else f"{source['project']} · {source['act_ref']}",
                     'evidence':record.evidence if record else '', 'origin':'native',
                     'issue':issue, 'automatic':automatic, 'entry':source['entry_id'],
                     'reversed':bool(source.get('reversal'))})
    present = {int(row['id']) for row in data['rows']}
    for record in decisions.values():
        if record.received.year == year and record.source_id not in present:
            rows.append({'key':f'n:{record.source_id}', 'source_hash':record.source_hash,
                         'received':str(record.received), 'amount':str(record.amount), 'scope':'',
                         'payer':record.payer, 'payer_tax':record.payer_tax, 'purpose':record.purpose,
                         'evidence':record.evidence, 'origin':'native', 'issue':'Incasso non più presente: verifica la contabilità o la nuova annualità',
                         'automatic':False, 'reversed':False, 'missing':True})
    for record in PublicBenefit.objects.filter(organization=org, source_id__isnull=True, received__year=year).order_by('received','pk'):
        rows.append({'key':f'm:{record.pk}', 'source_hash':'', 'received':str(record.received),
                     'amount':str(record.amount), 'scope':record.scope, 'payer':record.payer,
                     'payer_tax':record.payer_tax, 'purpose':record.purpose, 'evidence':record.evidence,
                     'origin':record.origin, 'issue':'', 'automatic':False, 'reversed':False})
    rows.sort(key=lambda r:(r['received'],r['key']))
    public = [r for r in rows if r['scope']=='public' and not r['issue']]
    amount = sum((Decimal(r['amount']) for r in public), Decimal('0.00'))
    pending = sum(bool(r['issue']) for r in rows)
    excluded = sum((Decimal(r['amount']) for r in rows if r['scope'] not in ('public','') and not r['issue']), Decimal('0.00'))
    payload = {'year':year, 'issuer':data['issuer'], 'rows':rows, 'total':str(amount), 'rules':'L124-125-v1'}
    digest = fingerprint(payload)
    issuer_ok = bool(data['issuer'].get('name'))
    try:
        valid_tax(data['issuer'].get('tax',''))
    except forms.ValidationError:
        issuer_ok = False
    return {'payload':payload, 'rows':rows, 'public_rows':public, 'total':amount, 'excluded':excluded,
            'pending':pending, 'required':amount>=THRESHOLD, 'digest':digest,
            'issuer_ok':issuer_ok, 'closed':year<timezone.localdate().year,
            'deadline':date(year+1,6,30)}


def public_html(report, draft=False):
    return render_to_string('core/public_disclosure.html', {'year':report['payload']['year'],
        'issuer':report['payload']['issuer'], 'rows':report['public_rows'], 'total':report['total'],
        'draft':draft, 'source':SOURCE})


def safe_cell(value):
    text = str(value)
    # Prevent formula execution when the public CSV is opened in spreadsheet software.
    return "'"+text if text.lstrip().startswith(('=','+','-','@','\t','\r','\n')) else text


def csv_report(payload):
    buf = io.StringIO(newline='')
    writer = csv.writer(buf, delimiter=';')
    writer.writerow(['Anno','Beneficiario','CF beneficiario','Erogante','CF erogante','Data percezione','Importo EUR','Natura','Causale'])
    for row in payload['rows']:
        if row['scope']=='public' and not row['issue']:
            writer.writerow([payload['year'], safe_cell(payload['issuer']['name']), payload['issuer']['tax'],
                safe_cell(row['payer']), row['payer_tax'], row['received'], row['amount'].replace('.',','),
                ORIGINS[row['origin']], safe_cell(row['purpose'])])
    return '\ufeff'+buf.getvalue()


def attachment(body, name, content_type):
    response = HttpResponse(body, content_type=content_type)
    response['Content-Disposition'] = f'attachment; filename="{name}"'
    return response


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def public_support(request, organization_id):
    member = membership_for(request, organization_id)
    org = member.organization
    owner = member.role == 'owner'
    if request.method == 'POST' and not owner:
        return HttpResponseForbidden('Solo il responsabile può approvare il prospetto.')
    try:
        year = int(request.GET.get('year', timezone.localdate().year-1))
        if not 2018 <= year <= timezone.localdate().year:
            raise ValueError()
    except (ValueError,TypeError):
        return HttpResponseBadRequest('Anno non valido.')
    # An archived version remains downloadable even when the accounting engine is offline.
    if request.method == 'GET' and 'download' in request.GET:
        try:
            version_id = int(request.GET['download'])
        except (ValueError,TypeError):
            return HttpResponseBadRequest('Versione non valida.')
        snapshot = get_object_or_404(PublicDisclosure, pk=version_id, organization=org, year=year)
        if request.GET.get('format') == 'csv':
            return attachment(csv_report(snapshot.payload), f'trasparenza-{year}-v{snapshot.pk}.csv', 'text/csv; charset=utf-8')
        return attachment(snapshot.html, f'trasparenza-{year}-v{snapshot.pk}.html', 'text/html; charset=utf-8')
    error = ''
    try:
        data = native_ledger(member, year)
    except (ValueError, RuntimeError) as exc:
        return render(request,'core/public_support.html',{'org':org,'year':year,'error':str(exc),'unavailable':True},status=503)
    report = statement(org, year, data)
    form = None
    selected = None
    publish_form = PublishForm()
    key = request.POST.get('key', '') if request.method=='POST' else request.GET.get('edit','')
    if key:
        selected = next((row for row in report['rows'] if row['key']==key), None)
        if not selected or selected.get('missing'):
            return HttpResponseBadRequest('Beneficio non disponibile per questo ente e anno.')
    if selected or request.GET.get('new')=='1' or request.POST.get('action')=='add':
        native = selected.get('source') if selected else None
        instance = None
        if selected:
            if native:
                instance = PublicBenefit.objects.filter(organization=org,source_id=native['id']).first()
            else:
                instance = get_object_or_404(PublicBenefit, organization=org, pk=key[2:], source_id__isnull=True)
        initial = {} if instance else {'origin':'in_kind', 'received':date(year,1,1), 'scope':'public'}
        if native and not instance:
            initial.update(payer=selected['payer'],purpose=selected['purpose'])
        form = BenefitForm(request.POST if request.method=='POST' and request.POST.get('action') in ('save','add') else None,
                           native=native,year=year,instance=instance,initial=initial)
    if request.method=='POST':
        action = request.POST.get('action')
        try:
            with transaction.atomic():
                if action in ('save','add','remove') and request.POST.get('digest') != report['digest']:
                    raise ValueError('I dati sono cambiati durante la compilazione. Riapri la verifica.')
                if action in ('save','add'):
                    if not form or not form.is_valid():
                        raise ValueError('Controlla i campi evidenziati.')
                    if selected and selected.get('automatic'):
                        raise ValueError('Questo accredito è già identificato nel modulo Cinque per mille.')
                    if selected and selected.get('source'):
                        if request.POST.get('source_hash') != selected['source_hash']:
                            raise ValueError('L’incasso è cambiato mentre compilavi. Riapri la verifica.')
                        if not int(selected['source']['ledger_ok']):
                            raise ValueError('Correggi prima l’incoerenza dell’incasso in contabilità.')
                    item = form.save(commit=False)
                    item.organization = org
                    if selected and selected.get('source'):
                        item.source_id = selected['source']['id']
                        item.origin = 'native'
                        item.received = date.fromisoformat(selected['received'])
                        item.amount = Decimal(selected['amount'])
                        item.source_hash = selected['source_hash']
                    item.save()
                    if selected and selected.get('source') and form.cleaned_data.get('same_award'):
                        if selected['reversed']:
                            raise ValueError('Una decisione su un incasso stornato va verificata singolarmente.')
                        for sibling in report['rows']:
                            src = sibling.get('source')
                            if (src and sibling['key'] != selected['key']
                                and src['award'] == selected['source']['award']
                                and sibling['issue'] == 'Da classificare' and not sibling['reversed']
                                and not sibling['automatic']):
                                linked, _ = PublicBenefit.objects.update_or_create(organization=org,source_id=src['id'],
                                    defaults=dict(origin='native',source_hash=sibling['source_hash'],
                                        received=date.fromisoformat(sibling['received']),amount=Decimal(sibling['amount']),
                                        scope=item.scope,payer=item.payer,payer_tax=item.payer_tax,
                                        purpose=item.purpose,evidence=item.evidence))
                                AuditEvent.objects.create(organization=org,actor=request.user,
                                    action='public_support.associate',target=f'benefit:{linked.pk}')
                    target = f'benefit:{item.pk}'
                elif action=='remove':
                    if not selected or selected.get('source'):
                        raise ValueError('Si possono rimuovere solo le integrazioni. Gli incassi restano in contabilità.')
                    PublicBenefit.objects.filter(organization=org,pk=selected['key'][2:],source_id__isnull=True).delete()
                    target = selected['key']
                elif action=='snapshot':
                    if request.POST.get('digest') != report['digest']:
                        raise ValueError('I dati sono cambiati. Controlla il prospetto aggiornato.')
                    if report['pending'] or not report['issuer_ok'] or not report['closed']:
                        raise ValueError('Completa le verifiche e i dati fiscali dell’ente. La versione annuale si prepara dopo il 31 dicembre.')
                    if request.POST.get('complete') != 'on':
                        raise ValueError('Conferma il perimetro dell’ente e la completezza dei benefici ricevuti.')
                    snapshot, _ = PublicDisclosure.objects.get_or_create(organization=org,year=year,digest=report['digest'],
                        defaults={'payload':report['payload'],'html':public_html(report),'author':request.user})
                    target = f'disclosure:{snapshot.pk}'
                elif action=='publish':
                    snapshot = get_object_or_404(PublicDisclosure.objects.select_for_update(), organization=org,
                                               year=year,pk=request.POST.get('version'))
                    publish_form = PublishForm(request.POST)
                    if not publish_form.is_valid():
                        raise ValueError('Controlla la data e l’indirizzo di pubblicazione.')
                    if snapshot.digest != report['digest'] or report['pending']:
                        raise ValueError('La versione non corrisponde più ai dati correnti. Prepara il prospetto aggiornato.')
                    if snapshot.published_on:
                        raise ValueError('Questa pubblicazione è già registrata.')
                    if publish_form.cleaned_data['published_on'] < timezone.localtime(snapshot.created_at).date():
                        raise ValueError('La pubblicazione deve essere successiva o coincidente alla preparazione di questa versione.')
                    snapshot.public_url = publish_form.cleaned_data['public_url']
                    snapshot.published_on = publish_form.cleaned_data['published_on']
                    snapshot.save(update_fields=['public_url','published_on'])
                    target = f'disclosure:{snapshot.pk}'
                else:
                    raise ValueError('Azione non riconosciuta.')
                AuditEvent.objects.create(organization=org,actor=request.user,action=f'public_support.{action}',target=target)
            return redirect(f'{request.path}?year={year}')
        except IntegrityError:
            error = 'Un altro utente ha aggiornato questi dati. Riapri la verifica.'
        except ValueError as exc:
            error = str(exc)
    if request.GET.get('preview')=='1' and request.method=='GET':
        return attachment(public_html(report,draft=True),f'BOZZA-trasparenza-{year}.html','text/html; charset=utf-8')
    for row in report['rows']:
        row['status'] = row['issue'] or SCOPES[row['scope']]
        row['origin_label'] = ORIGINS[row['origin']]
    versions = list(PublicDisclosure.objects.filter(organization=org,year=year).order_by('-created_at'))
    for version in versions:
        version.current = version.digest == report['digest']
    return render(request,'core/public_support.html',{'org':org,'year':year,'owner':owner,'report':report,
        'form':form,'selected':selected,'publish_form':publish_form,'versions':versions,'error':error,'source':SOURCE,
        'overdue':timezone.localdate()>report['deadline']},status=400 if error else 200)
