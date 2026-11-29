"""Project the existing GAzie ledger onto the annual ETS schedules."""
import hashlib
import json
from collections import defaultdict
from datetime import date
from decimal import Decimal

from .annual_schemas import (A_LINES, AREAS, ASSETS, B_GROUPS, B_LINES, D_GROUPS, D_LINES,
                             LIABILITIES, MATURITY_LINES, RESULT, patrimonial_number)
from .finance import binding, execute
from .models import AnnualWorksheet, ClosingAsset, ClosingEntry, Volunteer

ZERO = Decimal('0.00')


def fingerprint(value):
    return hashlib.sha256(json.dumps(value, sort_keys=True, ensure_ascii=False, default=str).encode()).hexdigest()


def mapping_row(rows, key, label, options, amount, period, mapping, proposal=''):
    row = rows.setdefault(key, {'key': key, 'label': label, 'options': list(options.items()),
                               'target': mapping.get(key, proposal), 'amounts': [ZERO, ZERO]})
    row['amounts'][period] += amount
    return row['target']


def move_detail(details, key, label, options, net, period, mapping, fallback, values, sign_for):
    """An exception can split one native line across two compatible statement lines."""
    part = mapping.get(key)
    selected = part if isinstance(part, list) else []
    details.append({'key': key, 'label': label, 'net': net, 'period': period, 'target': fallback,
                    'options': list(options.items()), 'first': selected[0] if selected else '',
                    'second': selected[1] if len(selected) > 1 else ''})
    if selected and all(code in options for code, _ in selected):
        total = sum((Decimal(amount) for _, amount in selected), ZERO)
        if total == abs(net):
            direction = 1 if net >= 0 else -1
            for code, amount in selected:
                values[code][period] += Decimal(amount) * direction * sign_for(code)
            return True
    if fallback in options and not selected:
        values[fallback][period] += net * sign_for(fallback)
        return True
    return False


def cash_defaults(row, area, value):
    cause = row['caucon']
    if area == 'A' and cause in ('QAS', 'SQA'):
        return 'A.I.1'
    if area == 'A' and row.get('gift'):
        return 'A.I.4'
    if area == 'C' and row.get('classification_reason') == 'Raccolta fondi occasionale':
        return 'C.I.2' if value > 0 or row.get('gift') else 'C.U.2'
    if area == 'F' and cause in ('PRE', 'RPR'):
        return 'F.I.4' if cause == 'PRE' else 'F.U.4'
    if area in ('A', 'B', 'E') and cause in ('ZV2',):
        return f'{area}.U.5'
    return ''


def flow_tables(values, groups, schema):
    def get(code):
        return values.get(code, [ZERO, ZERO])

    def total(rows):
        return [sum((r[period] for r in rows), ZERO) for period in range(2)]

    sections, all_costs, all_income = [], [], []
    for area, (costs, income) in groups.items():
        left = [(n, label, get(f'{area}.U.{n}')) for n, label in enumerate(costs, 1)]
        right = [(n, label, get(f'{area}.I.{n}')) for n, label in enumerate(income, 1)]
        out = total([values for _, _, values in left]); inc = total([values for _, _, values in right])
        net = [p - c for p, c in zip(inc, out)]
        if area != 'F':
            all_costs.append(out); all_income.append(inc)
        sections.append({'title': f'{area} · {AREAS.get(area, "Investimenti, disinvestimenti e finanziamenti")}',
                         'out': out, 'inc': inc, 'net': net, 'area': area, 'left': left, 'right': right})
    out, inc = total(all_costs), total(all_income)
    before = [p - c for p, c in zip(inc, out)]
    after = [v - t for v, t in zip(before, get('T'))]
    summary = [('Totale costi di gestione' if schema == 'ABC' else 'Totale uscite di gestione', out),
               ('Totale proventi di gestione' if schema == 'ABC' else 'Totale entrate di gestione', inc),
               ('Avanzo o disavanzo prima delle imposte', before), ('Imposte della gestione', get('T')),
               ('Avanzo o disavanzo dopo le imposte', after)]
    net = after
    if 'F' in groups:
        investment = [v - t for v, t in zip(sections[-1]['net'], get('TF'))]
        net = [v + inv for v, inv in zip(after, investment)]
        summary.extend([('Imposte su investimenti e finanziamenti', get('TF')),
                        ('Risultato da investimenti, disinvestimenti e finanziamenti', investment),
                        ('Avanzo o disavanzo complessivo', net)])
    return sections, summary, net


def cash_projection(year, live, cash_data, mapping):
    values = defaultdict(lambda: [ZERO, ZERO])
    mappings, details = {}, []
    for row in cash_data['lines']:
        actual = Decimal(row['flow'])
        period = year - int(row['datreg'][:4])
        if not actual:
            continue
        for area, flow in (row['parts'] or {row['effective_category']: actual}).items():
            if area == '?':
                continue
            if area in ('T', 'TF'):
                values[area][period] -= flow
                continue
            options = {key: label for key, label in D_LINES.items() if key.startswith(f'{area}.')}
            if not options:
                continue
            direction = 'I' if flow > 0 else 'U'
            occurrence = ':occasional' if area == 'C' and row.get('classification_reason') == 'Raccolta fondi occasionale' else ''
            key = f'D:{area}:{row["caucon"]}:{row["codcon"]}:{direction}{occurrence}'
            label = f'{area} · {row["account"] or row["codcon"]} · {row["caucon"]} · {"Entrata" if flow > 0 else "Uscita"}'
            target = mapping_row(mappings, key, label, options, flow, period, mapping, cash_defaults(row, area, flow))
            detail_key = f'DL:{row["id_rig"]}:{area}'
            detail_label = f'{row["datreg"]} · Prima nota {row["id_tes"]} · {row.get("descri", "")} · {area}'
            if not move_detail(details, detail_key, detail_label, options, flow, period, mapping, target, values,
                               lambda code: 1 if '.I.' in code else -1):
                mappings[key]['unresolved'] = True
    groups, summary, net = flow_tables(values, D_GROUPS, 'D')
    issues = []
    if not live['statement']['ready']:
        issues.append('Completa associazioni per area e quadrature di cassa per entrambi gli esercizi.')
    if any(n != c['flow'] for n, c in zip(net, live['statement']['checks'])):
        issues.append('Il dettaglio Modello D deve quadrare con i movimenti netti di cassa.')
    return {'groups': groups, 'summary': summary, 'net': net, 'mappings': mappings, 'details': details, 'issues': issues}


def balance_tables(values, maturity):
    tables = []
    for side, groups in (('AT', ASSETS), ('PA', LIABILITIES)):
        sections, sum_side = [], [ZERO, ZERO]
        for prefix, title, names in groups:
            entries, sum_group = [], [ZERO, ZERO]
            for n, name in enumerate(names, 1):
                code = f'{side}.{prefix}.{n}'
                pair = values[code]
                terms = maturity.get(code, ['0.00', '0.00'])
                disclose = code in MATURITY_LINES and any(pair)
                for index, value in enumerate(pair):
                    sum_group[index] += value
                entries.append({'code': code, 'label': name, 'number': patrimonial_number(side, prefix, n), 'values': pair, 'terms': terms,
                                'disclose': disclose, 'term_label': 'Entro l’esercizio successivo' if prefix == 'BIII' else 'Oltre l’esercizio successivo'})
            sum_side = [a + b for a, b in zip(sum_side, sum_group)]
            sections.append({'code': prefix, 'title': title, 'entries': entries, 'total': sum_group})
        totals = ({'BIII': ('Totale immobilizzazioni', ('BI', 'BII', 'BIII')),
                   'CIV': ('Totale attivo circolante', ('CI', 'CII', 'CIII', 'CIV'))} if side == 'AT'
                  else {'AIV': ('Totale patrimonio netto', ('AI', 'AII', 'AIII', 'AIV'))})
        all_sections = {section['code']: section for section in sections}
        for after, (label, codes) in totals.items():
            all_sections[after]['subtotal'] = (label, [sum((all_sections[code]['total'][i] for code in codes), ZERO) for i in range(2)])
        tables.append({'title': 'Attivo' if side == 'AT' else 'Passivo e patrimonio netto',
                       'sections': sections, 'total': sum_side})
    return tables


def accrual_projection(data, year, mapping, disclosures):
    mappings, details = {}, []
    values = defaultdict(lambda: [ZERO, ZERO])
    balance = defaultdict(lambda: [ZERO, ZERO])
    issues = []
    for period, y in enumerate((year, year - 1)):
        report = data['reports'][str(y)]
        if report['unbalanced']:
            issues.append(f'{y}: prime note non quadrate ({", ".join(str(r["entry"]) for r in report["unbalanced"][:5])}).')
        for row in report['balances']:
            account, amount = int(row['account']), Decimal(row['amount'])
            if account == int(data['cash_account']):
                proposal = 'AT.CIV.3'
            elif account // 1000000 == int(data['bank_prefix']) and amount > 0:
                proposal = 'AT.CIV.1'
            else:
                proposal = ''
            # Include the sign so that a bank overdraft may be disclosed as a liability.
            key = f'A:{account}:{"D" if amount > 0 else "A"}'
            options = {code: label for code, label in A_LINES.items() if code != RESULT}
            target = mapping_row(mappings, key, f'{account} · {row["label"] or "Conto patrimoniale"}', options, amount, period, mapping, proposal)
            if target in options:
                balance[target][period] += amount if target.startswith('AT.') else -amount
            else:
                mappings[key]['unresolved'] = True
        for row in report['flows']:
            account, amount = int(row['account']), Decimal(row['amount'])
            cost = account // 100000000 == 3
            options = {code: label for code, label in B_LINES.items() if ('.U.' in code or code == 'T') == cost}
            key = f'B:{account}:{row["cause"]}'
            target = mapping_row(mappings, key, f'{account} · {row["label"] or "Conto economico"} · {row["cause"]}', options, amount, period, mapping)
            detail_key = f'BL:{row["line"]}'
            label = f'{row["day"]} · Prima nota {row["entry"]} · {account} · {row["label"] or "Conto economico"}'
            if not move_detail(details, detail_key, label, options, amount, period, mapping, target, values, lambda _: 1 if cost else -1):
                mappings[key]['unresolved'] = True
    groups, summary, net = flow_tables(values, B_GROUPS, 'ABC')
    balance[RESULT] = net
    maturity = disclosures.get('maturity', {})
    tables = balance_tables(balance, maturity)
    if tables[0]['total'] != tables[1]['total']:
        issues.append('Il totale dell’attivo deve coincidere con passivo e patrimonio netto in entrambi gli esercizi.')
    for code in MATURITY_LINES:
        pair = balance[code]
        if any(pair) and code not in maturity:
            issues.append(f'{code} · indica gli importi per scadenza, anche se pari a zero.')
        elif any(Decimal(v) > max(total, ZERO) for v, total in zip(maturity.get(code, []), pair)):
            issues.append(f'{code} · gli importi per scadenza superano il saldo della voce.')
    return {'groups': groups, 'summary': summary, 'net': net, 'balances': tables, 'mappings': mappings, 'details': details, 'issues': issues}


def mission_facts(org, year, live, profile):
    from django.db.models import Q
    from .annual_filing import euro
    from .finance import book_display_name
    first, last = date(year, 1, 1), date(year, 12, 31)
    candidates = Volunteer.objects.filter(organization_id=org, started__lte=last, occasional=False)
    volunteers = candidates.filter(Q(ended__isnull=True) | Q(ended__gte=first)).count()
    assets = ClosingAsset.objects.filter(organization_id=org, in_service__lte=last).filter(Q(retired__isnull=True) | Q(retired__gte=first))
    adjustments = ClosingEntry.objects.filter(organization_id=org, end=last, status='done').exclude(reversals__status='done')
    from .closing_adjustments import DEFERRALS, KINDS
    return {
        1: [f'Anagrafica contabile: {book_display_name(live["issuer"], live["tax_code"])} · CF {live["tax_code"]}.',
            f'Iscrizione RUNTS indicata nel profilo: {profile.payload["registration"]}.' if profile else ''],
        4: [f'{a.title} · valore iscritto {euro(a.cost)} € · prima nota {a.origin_entry}' for a in assets.order_by('title', 'pk')],
        7: [f'{KINDS[e.kind]} · {e.reference} · prima nota {e.result["entry"]}' for e in adjustments.filter(kind__in=DEFERRALS).order_by('pk')],
        11: [f'{label} · {euro(values[0])} €' for label, values in live['summary']],
        13: [f'Registro SHUB: {volunteers} volontari non occasionali con periodo di iscrizione sovrapposto all’esercizio.'],
        17: [f'Avanzo o disavanzo dal Modello B: {euro(live["net"][0])} €.'],
        24: [f'{r["campaign"].title} · entrate e proventi {euro(r["income"])} € · spese {euro(r["expense"])} €' for r in live['campaigns']],
    }


def project_annual(member, year, schema):
    from .annual_filing import books
    worksheet = AnnualWorksheet.objects.filter(organization_id=member.organization_id, year=year, schema=schema).first()
    rules = AnnualWorksheet.objects.filter(organization_id=member.organization_id, schema=schema, year__lte=year)
    mapping = {}
    for row in rules.order_by('year').values_list('mapping', flat=True):
        mapping.update(row)
    disclosures = worksheet.disclosures if worksheet else {}
    live = books(member, year, include_cash_data=True)
    cash_data = live.pop('cash_data')
    if schema == 'D':
        projection = cash_projection(year, live, cash_data, mapping)
        native_signature = live['digest']
    else:
        native = execute(binding(member.organization_id), {'action': 'annual_accrual', 'year': year,
                         'actor': member.user.get_username()[:20]})
        projection = accrual_projection(native, year, mapping, disclosures)
        native_signature = (native, live['digest'])
        from .closing_adjustments import asset_rows
        if ClosingEntry.objects.filter(organization=member.organization, end__year__lte=year, status='pending').exists():
            projection['issues'].append('Completa gli assestamenti in attesa di esito contabile.')
        if any(row['quota'] > 0 and not row['entry'] and not row['asset'].retired
               for row in asset_rows(member.organization, date(year, 12, 31))):
            projection['issues'].append('Completa le quote previste nel registro cespiti.')
    missing = [r for r in projection['mappings'].values() if r.get('unresolved')]
    if missing:
        projection['issues'].append(f'{len(missing)} origini in attesa di una voce dello schema.')
    projection['ready'] = not projection['issues']
    if schema == 'ABC':
        from .ets_rules import current_profile
        profile = current_profile(member.organization_id, year)
        projection['facts'] = mission_facts(member.organization_id, year, {**live, **projection}, profile)
    projection['digest'] = fingerprint([schema, native_signature, mapping, disclosures, projection.get('facts'),
                                        worksheet.revision if worksheet else 0])
    return {**live, **projection, 'schema': schema, 'disclosures': disclosures, 'worksheet': worksheet}
