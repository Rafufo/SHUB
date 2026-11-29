"""Deterministic workpapers over the native VAT register and payroll journal."""
import calendar
from collections import defaultdict
from datetime import date, timedelta
from decimal import Decimal, ROUND_HALF_UP

from .annual_projection import fingerprint
from .ets_rules import current_profile
from .finance import binding, execute
from .fiscal_models import FiscalDeduction, FiscalSettings, PayrollFiscalFact

ZERO = Decimal('0.00')
CENT = Decimal('0.01')
THRESHOLD = Decimal('100.00')
VAT_KINDS = {'I', 'D'}
VAT_REGISTERS = {'2', '6'}
ORDINARY_OPERATIONS = {'', 'AMERCI', 'SERVIZ', 'LOCAZI', 'BENAMM', 'BENOAM', 'BENLEA', 'FABIMP', 'ANOVEN'}
TERMS = {1: (5, 31), 2: (9, 30), 3: (11, 30)}


def money(value):
    return Decimal(value).quantize(CENT, rounding=ROUND_HALF_UP)


def book(member, year, action):
    return execute(binding(member.organization_id), {'action': action, 'year': year, 'actor': member.user.get_username()[:20]})


def vat_scope(organization, year):
    profile = current_profile(organization, year)
    if not profile:
        return None, 'Conferma prima il profilo fiscale dell’ente per l’anno.'
    p = profile.payload
    if p['runts_status'] != 'registered' or p.get('tax_status') == 'unknown':
        return profile, 'Conferma iscrizione e qualifica fiscale dell’ente.'
    if p.get('tax_regime') == 'art86':
        return profile, 'Il profilo dichiara il regime art. 86. Verifica gli eventuali obblighi IVA residui fuori dalla liquidazione ordinaria.'
    if p.get('tax_regime') not in ('ordinary', 'art80') or not p.get('regime_since'):
        return profile, 'Conferma il regime. Il regime art. 80 riguarda il reddito e la periodicità IVA va verificata separatamente.'
    if p['regime_since'] > f'{year}-01-01':
        return profile, 'La decorrenza in corso d’anno richiede la verifica del periodo e del regime precedente.'
    return profile, ''


def easter(year):
    # Gregorian computus, used for the movable Easter Monday bank holiday.
    a, b = year % 19, year // 100
    c = year % 100
    d, e = divmod(b, 4)
    g = (b - (b + 8) // 25 + 1) // 3
    h = (19 * a + b - d - g + 15) % 30
    i, k = divmod(c, 4)
    l = (32 + 2 * e + 2 * i - h - k) % 7
    m = (a + 11 * h + 22 * l) // 451
    month, day = divmod(h + l - 7 * m + 114, 31)
    return date(year, month, day + 1)


def working_day(day):
    fixed = {(1,1), (1,6), (4,25), (5,1), (6,2), (8,15), (11,1), (12,8), (12,25), (12,26)}
    while day.weekday() >= 5 or (day.month, day.day) in fixed or day == easter(day.year) + timedelta(days=1):
        day += timedelta(days=1)
    return day


def lipe_due(year, quarter):
    return working_day(date(year, *TERMS[quarter]) if quarter in TERMS else date(year + 1, 2, calendar.monthrange(year + 1, 2)[1]))


def payment_due(year, frequency, index):
    if frequency == 'month':
        if index == 12:
            return working_day(date(year + 1, 1, 16))
        month = index + 1
        return working_day(date(year, month, 20 if month == 8 else 16))
    return working_day(date(year, {1:5, 2:8, 3:11}[index], 20 if index == 2 else 16))


def vat_rows(data, settings):
    deductions = {x.line: x for x in FiscalDeduction.objects.filter(settings=settings)} if settings else {}
    for row in data['lines']:
        row = dict(row)
        row['digest'] = fingerprint(row)
        row['tax'] = money(row['tax']); row['base'] = money(row['base'])
        row['side'] = 'purchase' if str(row['register']) == '6' else 'sale'
        row['issue'] = ''
        row['deductible'] = ZERO
        row['ratio'] = None
        try:
            row['day'] = date.fromisoformat(row['period_date'])
        except (TypeError, ValueError):
            row['day'] = None
        if not row['day'] or row['day'].year < 2005:
            row['issue'] = 'Data di liquidazione mancante'
        elif (str(row['register']) not in VAT_REGISTERS or row['vat_kind'] not in VAT_KINDS
                or str(row['operation']) not in ('1', '2') or int(row['reverse_link'] or 0)
                or (row['operation_type'] or '') not in ORDINARY_OPERATIONS
                or Decimal(row['rate']) <= 0 or (row['vat_kind'] == 'D' and row['side'] != 'purchase')):
            row['issue'] = 'Registro, natura IVA o operazione da trattare separatamente'
        elif row['side'] == 'purchase':
            if row['vat_kind'] == 'D':
                row['ratio'] = ZERO
            elif settings and settings.deduction_mode == 'full':
                row['ratio'] = Decimal('100')
            else:
                item = deductions.get(row['line'])
                if not item or item.source_digest != row['digest']:
                    row['issue'] = 'Detraibilità da confermare'
                else:
                    row['ratio'] = item.ratio
            if row['ratio'] is not None:
                row['deductible'] = money(row['tax'] * row['ratio'] / 100)
        yield row


def calculate_vat(year, frequency, rows, inputs, opening_credit, today):
    monthly = frequency == 'month'
    quantity = 12 if monthly else 4
    grouped = defaultdict(list)
    unplaced = []
    for row in rows:
        if not row['day'] or row['day'].year != year:
            unplaced.append(row)
        else:
            grouped[row['day'].month if monthly else (row['day'].month + 2)//3].append(row)
    modules, warnings = [], []
    credit = debt = ZERO
    remaining_credit = opening_credit
    prior_invalid = bool(unplaced)
    for index in range(1, quantity + 1):
        members = grouped[index]
        month = index if monthly else index * 3
        end = date(year, month, calendar.monthrange(year, month)[1])
        supplied = inputs.get(index, {})
        annual = supplied.get('annual_credit', ZERO)
        advance = supplied.get('advance', ZERO)
        remaining_credit -= annual
        errors = []
        if prior_invalid:
            errors.append('Dati incompleti da periodi precedenti o data di liquidazione assente.')
        if any(r['issue'] for r in members):
            errors.append('Ci sono movimenti da verificare in questo periodo.')
        if remaining_credit < 0:
            errors.append('Il credito annuale applicato supera il credito disponibile dichiarato.')
        if advance and index != quantity:
            errors.append('L’acconto può essere riferito solo all’ultimo periodo.')

        sales = [r for r in members if r['side'] == 'sale' and not r['issue']]
        purchases = [r for r in members if r['side'] == 'purchase' and not r['issue']]
        vp2 = sum((r['base'] for r in sales), ZERO)
        vp3 = sum((r['base'] for r in purchases), ZERO)
        vp4 = sum((r['tax'] for r in sales), ZERO)
        vp5 = sum((r['deductible'] for r in purchases), ZERO)
        delta = vp4 - vp5
        annual_close = not monthly and index == 4
        before_interest = delta + debt - credit - annual
        interest = money(max(ZERO, delta - credit - annual) / 100) if not monthly and not annual_close else ZERO
        net = before_interest + interest - advance
        defer = ZERO < net <= THRESHOLD and index < (11 if monthly else 3)
        pay = net if net > 0 and not defer and not annual_close else ZERO
        due = payment_due(year, frequency, index) if pay else None
        code = str(6000 + index if monthly else 6030 + index) if pay else ''
        quarter = (index + 2) // 3 if monthly else index
        result = {'period': index, 'quarter': quarter, 'end': end.isoformat(), 'closed': end < today,
                  'vp1': index if not annual_close else 5, 'vp2': vp2, 'vp3': vp3, 'vp4': vp4, 'vp5': vp5,
                  'vp6_debit': max(delta, ZERO), 'vp6_credit': max(-delta, ZERO), 'vp7': debt, 'vp8': credit,
                  'vp9': annual, 'vp12': interest, 'vp13': advance, 'vp14_debit': max(net, ZERO),
                  'vp14_credit': max(-net, ZERO), 'pay': pay, 'code': code,
                  'due': due.isoformat() if due else '', 'annual_close': annual_close,
                  'deferred': net if defer else ZERO, 'errors': errors, 'count': len(members),
                  'inputs_note': supplied.get('explanation', '')}
        if annual_close:
            result.update(vp12=None, vp14_debit=None, vp14_credit=None, annual_balance_before_adjustments=net)
        modules.append(result)
        prior_invalid = bool(errors)
        credit = max(-net, ZERO)
        debt = net if defer else ZERO
    if unplaced:
        warnings.append('Ci sono movimenti senza data di liquidazione utilizzabile: rettifica le scritture contabili.')
    return modules, warnings


def vat_projection(member, year, today):
    profile, issue = vat_scope(member.organization_id, year)
    settings = FiscalSettings.objects.filter(organization_id=member.organization_id, year=year).first()
    data = book(member, year, 'fiscal_register')
    rows = list(vat_rows(data, settings))
    periods, warnings = [], []
    if settings and settings.vat_frequency != 'none' and not issue:
        inputs = {r.number: {'annual_credit': r.annual_credit, 'advance': r.advance, 'explanation': r.explanation}
                  for r in settings.period_inputs.all()}
        periods, warnings = calculate_vat(year, settings.vat_frequency, rows, inputs, settings.opening_credit, today)
    return {'profile': profile, 'issue': issue, 'settings': settings, 'issuer': {k:v for k,v in data.items() if k != 'lines'},
            'rows': rows, 'periods': periods, 'warnings': warnings,
            'token': fingerprint([profile.pk if profile else None, settings.revision if settings else 0, data])}


def payroll_projection(member, year):
    data = book(member, year, 'fiscal_payroll')
    saved = {(str(f.batch), f.tax_code): f for f in PayrollFiscalFact.objects.filter(organization_id=member.organization_id)}
    items = []
    for batch in data['batches']:
        by_person = defaultdict(dict)
        payments = defaultdict(list)
        for debt in batch['dues']:
            by_person[debt['tax_code']][debt['kind']] = debt
        for payment in batch['payments']:
            payments[payment['due_id']].append(payment)
        for row in batch['lines']:
            dues = by_person[row['tax_code']]
            paid = {kind: payments[d['id']] for kind, d in dues.items()}
            net = dues.get('net')
            net_months = {p['posted'][:7] for p in paid.get('net', [])}
            payment_month = next(iter(net_months)) if net and not Decimal(net['remaining']) and len(net_months) == 1 else ''
            # Accounting balances/payment reversals affect workpapers and 770, not the confirmed bases themselves.
            recognition = {kind: {k:v for k,v in d.items() if k != 'remaining'} for kind,d in dues.items()}
            basis = fingerprint([batch['entry_id'], batch['period'], row, recognition, paid.get('net', [])])
            annotation = saved.get((batch['id'], row['tax_code']))
            valid = bool(annotation and annotation.source_digest == basis)
            items.append({'batch': batch['id'], 'reference': batch['reference'], 'entry': batch['entry_id'],
                          'month': batch['period'][:7], 'person': row, 'dues': dues, 'paid': paid, 'payment_month': payment_month,
                          'key': f'{batch["id"]}:{row["tax_code"]}', 'source_digest': basis,
                          'fact': annotation.payload if valid else {}, 'stale': bool(annotation and not valid)})
    return {'items': items, 'issuer': {k:v for k,v in data.items() if k != 'batches'},
            'token': fingerprint([data, [(i['key'], i['fact']) for i in items]])}


def payroll_workpaper(projection, year, kind, period):
    result, issues = [], []
    month = f'{year}-{period:02d}'
    for item in projection['items']:
        p, facts = item['person'], item['fact']
        tax, social = item['dues'].get('tax'), item['dues'].get('social')
        label = f'{p["name"]} · {item["month"]} · prima nota {item["entry"]}'
        if kind == 'uniemens':
            if item['month'] != month:
                continue
            if (facts.get('insurance_base') is None or facts.get('worker_contribution') is None
                    or not facts.get('position') or not facts.get('contract')):
                issues.append(label + ': verifica i dati previdenziali.')
                continue
            result.append({'codice_fiscale': p['tax_code'], 'nominativo': p['name'], 'rapporto': p['kind'],
                           'competenza': month, 'posizione': facts['position'], 'contratto_tipo': facts['contract'],
                           'imponibile_previdenziale': facts['insurance_base'], 'contributi_lavoratore': facts['worker_contribution'],
                           'debito_contributivo_gazie': p['social'], 'prima_nota': item['entry']})
        elif kind == 'f24_personale':
            if not any(d and d['due'][:7] == month and Decimal(d['remaining']) for d in (tax, social)):
                continue
            if tax and tax['due'][:7] == month and Decimal(tax['remaining']):
                if not facts.get('withholding_month') or not facts.get('withholding_code'):
                    issues.append(label + ': verifica mese della ritenuta e codice tributo.')
                else:
                    ref = facts['withholding_month']
                    result.append({'sezione': 'Erario', 'codice': facts['withholding_code'], 'sede': '', 'posizione': '',
                                   'periodo_dal': ref, 'periodo_al': ref, 'scadenza': tax['due'],
                                   'importo': tax['remaining'], 'debito_gazie': tax['id']})
            if social and social['due'][:7] == month and Decimal(social['remaining']):
                if not facts.get('office') or not facts.get('contribution_code') or not facts.get('position'):
                    issues.append(label + ': verifica il riparto contributivo e i dati INPS.')
                else:
                    result.append({'sezione': 'INPS', 'codice': facts['contribution_code'], 'sede': facts['office'],
                                   'posizione': facts['position'], 'periodo_dal': item['month'], 'periodo_al': item['month'],
                                   'scadenza': social['due'], 'importo': social['remaining'], 'debito_gazie': social['id']})
        elif kind == 'cu':
            if facts.get('income_year') != year:
                if not facts.get('income_year') and (item['month'][:4] == str(year)
                        or any(p['posted'][:4] == str(year) for p in item['paid'].get('net', []))):
                    issues.append(label + ': conferma anno e imponibile fiscale.')
                continue
            if not item['payment_month'] or facts.get('taxable_income') is None or facts.get('worker_contribution') is None:
                issues.append(label + ': completa pagamento netto e dati fiscali.')
                continue
            result.append({'anno': year, 'codice_fiscale': p['tax_code'], 'nominativo': p['name'], 'rapporto': p['kind'],
                           'pagamento': item['payment_month'], 'imponibile_fiscale': facts['taxable_income'],
                           'ritenute_gazie': p['tax'], 'contributi_lavoratore': facts['worker_contribution'],
                           'prima_nota': item['entry']})
        elif kind == '770' and tax:
            ref = facts.get('withholding_month', '')
            settled = [p for p in item['paid'].get('tax', []) if p['posted'][:4] == str(year)]
            if not ref and (settled or item['month'][:4] == str(year)):
                issues.append(label + ': verifica il riferimento fiscale delle ritenute.')
                continue
            if not (ref.startswith(f'{year}-') or settled):
                continue
            if not facts.get('withholding_code'):
                issues.append(label + ': manca il codice tributo.')
                continue
            paid = item['paid'].get('tax', [])
            result.append({'periodo_ritenuta': ref, 'codice_tributo': facts['withholding_code'], 'trattenuto': tax['amount'],
                           'versato': str(sum((Decimal(p['amount']) for p in paid), ZERO)), 'residuo': tax['remaining'],
                           'versamenti': ', '.join(f'{p["posted"]} / {p["amount"]} / PN {p["entry_id"]}' for p in paid),
                           'debito_gazie': tax['id']})
    if kind == 'f24_personale':
        grouped = {}
        for row in result:
            amount, source = row.pop('importo'), row.pop('debito_gazie')
            line = grouped.setdefault(tuple(row.values()), {**row, 'importo': ZERO, 'debiti_gazie': []})
            line['importo'] += Decimal(amount)
            line['debiti_gazie'].append(source)
        result = list(grouped.values())
    return result, issues
