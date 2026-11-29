"""Fiscal workbench. Freeze source-based workpapers before recording external outcomes."""
import csv
import io
import json
import re
import zipfile
from datetime import date
from subprocess import TimeoutExpired
from urllib.parse import urlencode

from django import forms
from django.db import IntegrityError, transaction
from django.http import FileResponse, Http404, HttpResponseBadRequest, HttpResponseForbidden
from django.shortcuts import get_object_or_404, redirect, render
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods

from .access import membership_for, session_required
from .annual_projection import fingerprint
from .closing_adjustments import check_owner
from .documents import storage
from .fiscal_calc import lipe_due, payroll_projection, payroll_workpaper, vat_projection
from .fiscal_forms import DeductionForm, FiscalOutcomeForm, PayrollFactsForm, PeriodInputForm, VatSettingsForm
from .fiscal_models import FiscalDeduction, FiscalFile, FiscalFileEvent, FiscalSettings, FiscalVatInput, PayrollFiscalFact
from .models import AuditEvent, Organization

VAT_TYPES = {'lipe': 'Dati per LIPE', 'annual_vat': 'Riepilogo IVA annuale', 'f24_iva': 'Righe F24 — IVA'}
WORK_TYPES = {'cu': 'Dati per Certificazione Unica', '770': 'Ritenute e versamenti per 770', 'uniemens': 'Dati per UniEmens',
              'f24_personale': 'Righe F24 — personale'}
TITLES = VAT_TYPES | WORK_TYPES
PORTALS = {
    'Agenzia delle Entrate': 'https://www.agenziaentrate.gov.it/portale/',
    'INPS · Invio UniEmens': 'https://www.inps.it/it/it/dettaglio-scheda.it.schede-servizio-strumento.schede-servizi.50252.trasmissione-uniemens-per-datori-di-lavoro-di-aziende-private.html',
}


def selected_year(request, today):
    raw = request.GET.get('year', str(today.year))
    if len(raw) != 4 or not raw.isascii() or not raw.isdigit() or not 2026 <= int(raw) <= min(today.year, 9998):
        raise ValueError('Anno non valido.')
    return int(raw)


def on_page(request, year, **query):
    return redirect(request.path + '?' + urlencode({'year': year, **query}))


def read_organization_year(model, member, year):
    return model.objects.filter(organization_id=member.organization_id, year=year)


def clean(form):
    if not form.is_valid():
        raise ValueError(' '.join(str(error) for errors in form.errors.values() for error in errors))
    return form.cleaned_data


def with_version(member, year, kind, period, payload):
    dimensions = {'organization_id': member.organization_id, 'year': year, 'kind': kind, 'period': period}
    serial = json.loads(json.dumps(payload, default=str, ensure_ascii=False))
    return FiscalFile.objects.get_or_create(**dimensions, digest=fingerprint(serial), defaults={'payload': serial, 'author': member.user})[0]


def save_outcome(member, file, data, today):
    if not timezone.localtime(file.created_at).date() <= data['date'] <= today:
        raise ValueError('La data dell’esito deve essere compresa fra la preparazione della versione e oggi.')
    if data['outcome'] == 'rejected' and not data['note']:
        raise ValueError('Indica la ragione dello scarto o dell’integrazione.')
    if file.events.filter(outcome='accepted').exists():
        raise ValueError('Questa versione ha già un esito positivo.')
    if not storage().exists(data['evidence'].storage_key):
        raise ValueError('Ricevuta non disponibile nell’archivio.')
    return FiscalFileEvent.objects.create(file=file, author=member.user, **{k:v for k,v in data.items() if k != 'confirmed'})


def create_vat_file(member, year, action, index, state):
    if state['issue'] or not state['periods']:
        raise ValueError(state['issue'] or 'Configura la periodicità IVA.')
    if action == 'lipe':
        periods = [row for row in state['periods'] if row['quarter'] == index]
    elif action == 'annual_vat':
        periods = state['periods']
    else:
        periods = [row for row in state['periods'] if row['period'] == index and row['pay']]
    if not periods or any(not p['closed'] or p['errors'] for p in periods):
        raise ValueError('Il periodo deve essere chiuso e i movimenti verificati.')
    if action == 'lipe' and not any(p['count'] or p['vp7'] or p['vp8'] or p['vp9'] or p['vp13'] for p in periods):
        raise ValueError('Non risultano movimenti o riporti IVA nel trimestre selezionato.')
    due = ''
    if action == 'f24_iva':
        row = periods[0]
        due = row['due']
        rows = [{'sezione': 'Erario', 'codice': row['code'], 'anno': year, 'scadenza': due, 'importo': row['pay']}]
    else:
        rows = [{key: value for key, value in p.items() if key not in ('errors', 'closed', 'count')} for p in periods]
        if action == 'lipe':
            due = lipe_due(year, index).isoformat()
    return with_version(member, year, action, index, {'title': TITLES[action], 'rows': rows, 'due': due,
        'issuer': state['issuer'], 'profile': state['profile'].revision, 'frequency': state['settings'].vat_frequency,
        'settings_revision': state['settings'].revision, 'source_digest': state['token']})


def change_vat(member, year, form, state, action):
    settings = state['settings']
    d = clean(form)
    if action == 'configure':
        if d['vat_frequency'] != 'none' and state['issue']:
            raise ValueError(state['issue'])
        if d['vat_frequency'] == 'none' and d['opening_credit']:
            raise ValueError('Per il percorso non applicabile, lascia il credito a zero.')
        if settings is None:
            settings = FiscalSettings(organization_id=member.organization_id, year=year)
        if settings.pk and settings.vat_frequency != d['vat_frequency'] and (
            settings.period_inputs.exists() or read_organization_year(FiscalFile,member,year).filter(kind__in=VAT_TYPES).exists()
        ):
            raise ValueError('La periodicità è già usata negli assestamenti o in un fascicolo. Verifica la transizione separatamente.')
        for k, val in d.items():
            if k != 'confirmed':
                setattr(settings, k, val)
    else:
        if settings is None or settings.vat_frequency == 'none' or state['issue']:
            raise ValueError('Conferma prima la configurazione IVA del periodo.')
        if action == 'deduction':
            row = next((r for r in state['rows'] if r['line'] == d['line'] and r['side'] == 'purchase'
                        and r['vat_kind'] == 'I' and r['issue'] in ('', 'Detraibilità da confermare')), None)
            if not row or settings.deduction_mode != 'individual':
                raise ValueError('Riga non compatibile con una detrazione individuale.')
            FiscalDeduction.objects.update_or_create(settings=settings, line=d['line'], defaults={
                'ratio': d['ratio'], 'source_digest': row['digest'], 'explanation': d['explanation']})
        else:
            index = d['period']
            last = 12 if settings.vat_frequency == 'month' else 4
            if not 1 <= index <= last or d['advance'] and index != last:
                raise ValueError('Periodo non valido per credito e acconto.')
            FiscalVatInput.objects.update_or_create(settings=settings, number=index,
                defaults={k:v for k,v in d.items() if k != 'period'})
    settings.revision += 1
    settings.author = member.user
    settings.save()


def prepare_payroll(member, year, action, index, state, today):
    if action in ('cu', '770'):
        if year >= today.year or index != 0:
            raise ValueError('I dati annuali si preparano dopo la fine dell’anno.')
    elif not 1 <= index <= 12:
        raise ValueError('Mese non valido.')
    if action == 'uniemens' and (year, index) >= (today.year, today.month):
        raise ValueError('Prepara i dati UniEmens dopo la fine del mese di competenza.')
    rows, issues = payroll_workpaper(state, year, action, index)
    if issues:
        raise ValueError('Completa i dati richiesti nel prospetto prima di preparare il fascicolo.')
    if not rows:
        raise ValueError('Nessun dato utile per il fascicolo selezionato.')
    return with_version(member, year, action, index, {'title': TITLES[action], 'rows': rows,
        'issuer': state['issuer'], 'source_digest': state['token']})


def safe_cell(value):
    if isinstance(value, (dict,list)):
        value = json.dumps(value, ensure_ascii=False)
    if isinstance(value, str) and value.lstrip().startswith(('=', '+', '-', '@')) and not re.fullmatch(r'-?\d+(\.\d+)?', value):
        return "'" + value
    return value


def zip_file(file):
    if fingerprint(file.payload) != file.digest:
        raise ValueError('L’impronta dei dati conservati non coincide.')
    rows = file.payload['rows']
    output, flat = io.BytesIO(), io.StringIO(newline='')
    writer = csv.DictWriter(flat, fieldnames=list(dict.fromkeys(k for row in rows for k in row)), delimiter=';')
    writer.writeheader()
    writer.writerows({key: safe_cell(value) for key,value in row.items()} for row in rows)
    with zipfile.ZipFile(output, 'w', compression=zipfile.ZIP_DEFLATED) as archive:
        archive.writestr('prospetto.csv', '\ufeff' + flat.getvalue())
        archive.writestr('indice.json', json.dumps({'year':file.year,'period':file.period,'digest':file.digest,
                                                 **file.payload}, ensure_ascii=False, indent=2))
        archive.writestr('istruzioni.txt', 'Usa il prospetto come base dati per il servizio ufficiale o l’intermediario. Verifica integrazioni, dichiarazione e ricevuta relativa a questa versione.')
    output.seek(0)
    return FileResponse(output, filename=f'{file.kind}-{file.year}-{file.period}-v{file.pk}.zip', as_attachment=True)


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def fiscal_workspace(request, organization_id, area='iva'):
    member = membership_for(request, organization_id)
    org, today = member.organization, timezone.localdate()
    if area not in ('iva','personale'):
        raise Http404
    owner = member.role == 'owner'
    if request.method == 'POST' and not owner:
        return HttpResponseForbidden()
    try:
        year = selected_year(request, today)
        index = forms.IntegerField(min_value=0,max_value=12).clean(request.GET.get('period', str(today.month)))
    except (ValueError, forms.ValidationError) as exc:
        return HttpResponseBadRequest(str(exc))
    vat = area == 'iva'
    types = VAT_TYPES if vat else WORK_TYPES
    selected_kind = request.GET.get('kind', 'uniemens') if not vat else ''
    if not vat and selected_kind not in types:
        return HttpResponseBadRequest('Prospetto non riconosciuto.')
    files = read_organization_year(FiscalFile, member, year).filter(kind__in=types).order_by('-pk')
    if request.GET.get('download'):
        if request.method != 'GET':
            return HttpResponseBadRequest('Richiesta non valida.')
        try:
            identifier = forms.IntegerField(min_value=1, max_value=2**63-1).clean(request.GET['download'])
            return zip_file(get_object_or_404(files, pk=identifier))
        except (ValueError, forms.ValidationError) as exc:
            return HttpResponseBadRequest(str(exc))
    loader = (lambda: vat_projection(member, year, today)) if vat else (lambda: payroll_projection(member, year))
    error, state = '', {}
    try:
        state = loader()
    except (ValueError, OSError, TimeoutExpired, Http404):
        error = 'Registri contabili indisponibili per questo ente.'
    source = request.GET.get('source', '')
    items = state.get('items', [])
    item = next((i for i in items if i['key'] == source), None)
    settings = state.get('settings')
    settings_form = VatSettingsForm(initial={k:getattr(settings,k) for k in ('vat_frequency','deduction_mode','opening_credit','vat_notes')} if settings else {'opening_credit':0})
    input_fields = PeriodInputForm(initial={'period': max(index, 1), 'annual_credit': 0, 'advance': 0})
    outcome_form = FiscalOutcomeForm(org=org)
    facts_form = PayrollFactsForm(item=item, initial=item['fact']) if item else None
    action = request.POST.get('action', '')
    status = 200
    if request.method == 'POST':
        try:
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk)
                check_owner(member)
                if action == 'outcome':
                    form = outcome_form = FiscalOutcomeForm(request.POST, org=org)
                    identifier = forms.IntegerField(min_value=1, max_value=2**63-1).clean(request.POST.get('file'))
                    target = get_object_or_404(files, pk=identifier)
                    save_outcome(member, target, clean(form), today)
                else:
                    fresh = loader()
                    if request.POST.get('revision') != fresh['token']:
                        raise ValueError('I dati sono cambiati. Ricarica e verifica le fonti aggiornate.')
                    if vat and action in ('configure','input','deduction'):
                        if action == 'configure':
                            form = settings_form = VatSettingsForm(request.POST)
                        elif action == 'input':
                            form = input_fields = PeriodInputForm(request.POST)
                        else:
                            form = DeductionForm(request.POST)
                        change_vat(member, year, form, fresh, action)
                    elif not vat and action == 'facts':
                        if not item:
                            raise ValueError('Prospetto non disponibile.')
                        chosen = next((i for i in fresh['items'] if i['key'] == source), None)
                        if not chosen:
                            raise ValueError('La fonte è stata stornata.')
                        form = facts_form = PayrollFactsForm(request.POST, item=chosen)
                        values = {k:v for k,v in clean(form).items() if k != 'confirmed'}
                        PayrollFiscalFact.objects.update_or_create(organization=org, batch=chosen['batch'], tax_code=chosen['person']['tax_code'],
                            defaults={'payload':json.loads(json.dumps(values,default=str)), 'source_digest':chosen['source_digest'], 'author':member.user})
                    elif action in types:
                        period = forms.IntegerField(min_value=0,max_value=12).clean(request.POST.get('period'))
                        if vat:
                            if action == 'annual_vat' and period != 0:
                                raise ValueError('Il riepilogo annuale non ha un singolo periodo.')
                            create_vat_file(member, year, action, period, fresh)
                        else:
                            prepare_payroll(member, year, action, period, fresh, today)
                    else:
                        raise ValueError('Operazione non disponibile.')
                AuditEvent.objects.create(organization=org, actor=member.user, action='fiscal.' + action, target=f'{year}:{area}')
            return on_page(request, year, period=index, **({'kind': selected_kind} if not vat else {}))
        except (ValueError, forms.ValidationError, IntegrityError, OSError, TimeoutExpired) as exc:
            error, status = ('Esito già presente.' if isinstance(exc,IntegrityError) else str(exc)), 400
    display_rows, display_issues = (payroll_workpaper(state, year, selected_kind, index) if state and not vat else ([], []))
    columns = list(display_rows[0]) if display_rows else []
    frozen = list(files.prefetch_related('events__evidence__document')[:50])
    for file in frozen:
        file.stale = bool(state and file.payload.get('source_digest') != state['token'])
        file.latest = max(file.events.all(), key=lambda event: event.pk, default=None)
    row_query = request.GET.get('search', '').strip()[:80].casefold()
    vat_rows = state.get('rows', [])
    if row_query:
        vat_rows = [r for r in vat_rows if row_query in f'{r["number"]} {r["entry"]} {r["registered"]}'.casefold()]
    else:
        vat_rows = sorted(vat_rows, key=lambda r: not bool(r['issue']))
    return render(request, 'core/fiscal.html', {'org':org,'year':year,'today':today,'owner':owner,'state':state,'vat':vat,
        'index':index,'kind':selected_kind,'types':types,'files':frozen,'action':action,'error':error,
        'settings_form':settings_form,'input_form':input_fields,'outcome_form':outcome_form,'facts_form':facts_form,'item':item,
        'awaiting_outcome':[file for file in frozen if not file.latest or file.latest.outcome != 'accepted'],
        'display_headers':[key.removesuffix('_gazie').replace('_',' ').capitalize() for key in columns],
        'display_rows':[[row.get(key) for key in columns] for row in display_rows[:60]],'display_count':len(display_rows),
        'display_issues':display_issues,'vat_rows':vat_rows[:60],'row_count':len(vat_rows),
        'revision':request.POST.get('revision','') if status != 200 else state.get('token',''), 'portals':PORTALS},status=status)
