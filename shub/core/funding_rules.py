from decimal import Decimal, ROUND_DOWN

from .funding_models import FundingAgreement


def agreements_for(project):
    versions = FundingAgreement.objects.filter(source__project=project, source__kind='grant').select_related('source').order_by('-version')
    current = {}
    for agreement in versions:
        current.setdefault(agreement.source.external_id, agreement)
    return current


def cost_problem(agreement, budget, source):
    rule = agreement.rules.get(str(budget))
    if not rule or source['kind'] not in rule['kinds']:
        return 'Voce o tipo di costo escluso dalla convenzione'
    if not agreement.starts.isoformat() <= source['starts'] <= source['ends'] <= agreement.ends.isoformat():
        return 'Costo fuori dal periodo ammissibile della convenzione'
    if rule['paid'] and not source['paid']:
        return 'La convenzione richiede il saldo del costo'
    return ''


def ceilings(agreement, rows, sources):
    awarded = agreement.source.external_id
    issues = []
    eligible, funding = Decimal(0), Decimal(0)
    by_line = {}
    for row in rows:
        source = sources.get((row['kind'],row['source_key']))
        charge = row['award'] == awarded
        value = Decimal(row['amount'])
        if charge:
            funding += value
            key = str(row['budget_id'])
            by_line[key] = by_line.get(key,Decimal(0)) + value
        if source and not row['errors'] and not cost_problem(agreement,row['budget_id'],source):
            eligible += value
    for key, value in by_line.items():
        rule = agreement.rules.get(key)
        if rule and value > Decimal(rule['limit']):
            issues.append(f'{rule["label"]}: massimale della convenzione superato.')
    maximum = (eligible*agreement.rate/100).quantize(Decimal('.01'), rounding=ROUND_DOWN)
    if funding > maximum:
        issues.append(f'Copertura pari a {funding:.2f} €, sopra il limite di {maximum:.2f} € sui costi ammissibili attribuiti.')
    return {'eligible':eligible,'funding':funding,'maximum':maximum,'issues':issues}
