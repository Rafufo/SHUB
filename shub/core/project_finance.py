"""Cost allocation controls; allocations do not create accounting journal entries."""
from datetime import date
from decimal import Decimal
from uuid import UUID
from django.db.models import Sum
from .models import ProjectAllocation,FiveMilleExpense,ProjectSource,TimeSheet,TimeEntry,VolunteerClaim
from .funding_rules import agreements_for, ceilings, cost_problem


def allocations(org):
    return ProjectAllocation.objects.filter(budget__project__organization_id=org,withdrawn_at__isnull=True)


def amount(query):return query.aggregate(n=Sum('amount'))['n'] or Decimal(0)


def source_map(catalog):return {(s['kind'],str(s['key'])):s for s in catalog['sources']}


def volunteer_cost_sources(org, native_claims):
    """Join approved expense dates and evidence to the native cost and its live settlements."""
    if not native_claims:
        return
    claims = VolunteerClaim.objects.filter(
        volunteer__organization_id=org, status='approved', pk__in=[row['id'] for row in native_claims],
    ).in_bulk()
    for row in native_claims:
        claim = claims.get(UUID(row['id']))
        if claim is None:
            continue
        snapshot = claim.approved_snapshot
        expenses = snapshot.get('expenses', [])
        if not expenses or str(claim.volunteer_id) != row['volunteer']:
            continue
        if Decimal(snapshot.get('total', '0')) != Decimal(row['amount']):
            continue
        dates = [e['spent'] for e in expenses]
        yield {
            'kind': 'volunteer', 'key': row['id'], 'label': 'Rimborso · ' + row['label'],
            'starts': min(dates), 'ends': max(dates), 'amount': row['amount'], 'legacy': '0.00',
            'paid': Decimal(row['remaining']) == 0, 'entry': row['entry_id'],
            'volunteer': str(claim.volunteer_id), 'settlements': row['settlements'],
        }


def in_period(project, source):
    starts = date.fromisoformat(source['starts'])
    ends = date.fromisoformat(source['ends'])
    if source['kind'] == 'volunteer':
        return project.starts <= starts <= ends <= project.ends
    return ends >= project.starts and starts <= project.ends


def source_url(org, allocation, source):
    base = f'/organizations/{org}/'
    if allocation.kind == 'invoice':
        return base + f'fatture/?documento={allocation.source_key}'
    if allocation.kind == 'volunteer':
        volunteer = (source or allocation.source_snapshot)['volunteer']
        return base + f'volontari/{volunteer}/rimborsi/{allocation.source_key}/'
    return base + f'personale/{allocation.source_key.split(":", 1)[0]}/'


def five_reservations(org,catalog):
    """A sole full bank payment may share the invoice net base without allocating VAT twice."""
    amounts = dict(FiveMilleExpense.objects.filter(grant__organization_id=org).values_list('entry').annotate(n=Sum('amount')))
    sources = source_map(catalog)
    reserved, blocked = {}, set()
    for payment in catalog['payments']:
        entry = int(payment['entry'])
        if entry not in amounts:
            continue
        key = payment['kind'], str(payment['source_key'])
        if sources.get(key, {}).get('shared_payment') == entry and key[0] == 'invoice':
            reserved[key] = amounts[entry]
        else:
            blocked.add(key)
    return reserved, blocked


def source_usage(org):
    return {(r['kind'],r['source_key']):r['n'] for r in allocations(org).filter(legacy_id__isnull=True).values('kind','source_key').annotate(n=Sum('amount'))}


def award_usage(org):
    return {r['award']:r['n'] for r in allocations(org).filter(legacy_id__isnull=True,award__isnull=False).values('award').annotate(n=Sum('amount'))}


def validate_allocation(project,budget,source,value,award,catalog,legacy=None,timesheet=None):
    org=project.organization_id;key=(source['kind'],str(source['key']))
    if source['kind']=='staff':
        sheets=TimeSheet.objects.filter(organization_id=org,source_key=source['key']).exclude(status='cancelled')
        if sheets.exclude(pk=timesheet.pk if timesheet else None).exists():raise ValueError('Questa fonte è gestita da un timesheet. Le quote si generano approvando le ore.')
    if value<=0:raise ValueError('La quota deve essere positiva.')
    if amount(budget.allocations.filter(withdrawn_at__isnull=True))+value>budget.amount:
        raise ValueError('La quota supera il residuo della voce di budget.')
    reserved, blocked = five_reservations(org,catalog)
    if key in blocked:raise ValueError('Origine già utilizzata nel cinque per mille. Risolvi l’imputazione prima di usarla nel progetto.')
    used=source_usage(org).get(key,Decimal(0))+Decimal(source['legacy'])+reserved.get(key,Decimal(0))
    if used+(Decimal(0) if legacy else value)>Decimal(source['amount']):raise ValueError('Costo disponibile insufficiente dopo le altre imputazioni e le rettifiche.')
    if not in_period(project, source):
        if source['kind'] == 'volunteer':
            raise ValueError('Tutte le spese della richiesta devono ricadere nel periodo del progetto.')
        raise ValueError('Costo fuori dal periodo del progetto.')
    if budget.require_paid and not source['paid']:raise ValueError('La voce richiede il saldo della fonte: risultano debiti ancora aperti.')
    if award:
        if not ProjectSource.objects.filter(project=project,kind='grant',external_id=award).exists():raise ValueError('Collega prima il contributo al progetto.')
        grant=next((g for g in catalog['grant'] if int(g['id'])==award),None)
        if not grant:raise ValueError('Contributo non disponibile.')
        total=award_usage(org).get(award,Decimal(0))+Decimal(grant['costs'])+(Decimal(0) if legacy else value)
        if total>Decimal(grant['amount']):raise ValueError('Le imputazioni superano l’importo concesso dal finanziatore.')
        agreement=agreements_for(project).get(award)
        if agreement:
            problem=cost_problem(agreement,budget.pk,source)
            if problem:raise ValueError(problem)
            used=amount(budget.allocations.filter(withdrawn_at__isnull=True,award=award))
            if used+value>Decimal(agreement.rules[str(budget.pk)]['limit']):
                raise ValueError('La quota supera il massimale della convenzione per questa voce.')
    if legacy and allocations(org).filter(legacy_id=int(legacy['id'])).exists():raise ValueError('Imputazione del contributo già classificata in un progetto.')


def project_state(project,catalog):
    org=project.organization_id;sources=source_map(catalog);usage=source_usage(org);awards=award_usage(org);reserved,five=five_reservations(org,catalog)
    legacy={int(r['id']):r for r in catalog['legacy']}
    grant_ids=set(project.sources.filter(kind='grant').values_list('external_id',flat=True))
    grants=[{**g,'project_reserved':str(awards.get(int(g['id']),Decimal(0)))} for g in catalog['grant'] if int(g['id']) in grant_ids]
    agreements=agreements_for(project)
    rows=[];issues=[];budget_rows=[];total=Decimal(0);adopted=set()
    for b in project.budget_lines.order_by('pk'):
        used=Decimal(0)
        for a in b.allocations.filter(withdrawn_at__isnull=True).order_by('pk'):
            key=(a.kind,a.source_key);s=sources.get(key);errors=[];used+=a.amount
            if not s:errors.append('Origine assente o stornata')
            else:
                if usage.get(key,Decimal(0))+Decimal(s['legacy'])+reserved.get(key,Decimal(0))>Decimal(s['amount']):errors.append('Costo ridotto sotto le quote imputate')
                if key in five:errors.append('Origine presente anche nel cinque per mille')
                if not in_period(project, s):errors.append('Origine fuori periodo')
                if b.require_paid and not s['paid']:errors.append('Saldo della fonte da completare o pagamento stornato')
                if any(str(s.get(k))!=str(a.source_snapshot.get(k)) for k in ('amount','starts','ends','entry')):errors.append('Origine modificata: ritirare e verificare nuovamente la quota')
                if a.award in agreements:
                    problem=cost_problem(agreements[a.award],b.pk,s)
                    if problem:errors.append(problem)
            if a.legacy_id:
                adopted.add(a.legacy_id);old=legacy.get(a.legacy_id)
                if not old or str(old['doc'])!=a.source_key or Decimal(old['amount'])!=a.amount or int(old['award'])!=a.award:errors.append('Imputazione originaria del contributo ritirata o modificata')
            if a.award not in grant_ids and a.award:errors.append('Contributo non più collegato')
            if a.timesheet_id and (a.timesheet.status!='approved' or a.timesheet.source_key!=a.source_key):errors.append('Timesheet non più approvato o fonte cambiata')
            label=s['label'] if s else a.source_snapshot.get('label','Origine non disponibile')
            rows.append({'id':a.pk,'budget':b.title,'budget_id':b.pk,'label':label,'kind':a.kind,'source_key':a.source_key,'amount':str(a.amount),
                'award':a.award,'basis':a.basis,'paid':bool(s and s['paid']),'legacy':a.legacy_id,'errors':errors,
                'entry':s['entry'] if s else a.source_snapshot.get('entry'),
                'timesheet':str(a.timesheet_id) if a.timesheet_id else None,'time_basis':a.time_basis,
                'source_url':source_url(org,a,s), 'settlements':s.get('settlements', []) if s else []})
            issues.extend(f'{label}: {e}' for e in errors)
        total+=used;budget_rows.append({'id':b.pk,'title':b.title,'amount':str(b.amount),'used':str(used),'remaining':str(b.amount-used),'conditions':b.conditions,'require_paid':b.require_paid})
        if used>b.amount:issues.append(b.title+': budget superato')
    unclassified=[r for r in catalog['legacy'] if int(r['award']) in grant_ids and int(r['id']) not in adopted]
    if unclassified:issues.append('Classifica le imputazioni già presenti nei contributi collegati.')
    planned=sum((Decimal(b['amount']) for b in budget_rows),Decimal(0))
    if not budget_rows:issues.append('Definisci almeno una voce di budget.')
    if planned!=project.budget:issues.append('La somma delle voci deve coincidere con il budget complessivo.')
    for g in grants:
        if Decimal(g['costs'])+awards.get(int(g['id']),Decimal(0))>Decimal(g['amount']):issues.append(g['title']+': importo concesso superato')
        agreement=agreements.get(int(g['id']))
        if agreement:
            issues.extend(g['title']+': '+row for row in ceilings(agreement,rows,sources)['issues'])
    if len(grants)!=len(grant_ids):issues.append('Un contributo collegato non è più disponibile.')
    times=TimeEntry.objects.filter(budget__project=project).exclude(sheet__status='cancelled')
    if times.exclude(sheet__status='approved').exists():issues.append('Ore nei timesheet ancora da completare o approvare.')
    if times.filter(day__lt=project.starts).exists() or times.filter(day__gt=project.ends).exists():issues.append('Ore timesheet fuori periodo del progetto.')
    activities=set(project.sources.filter(kind='activity').values_list('external_id',flat=True))
    return {'rows':rows,'budgets':budget_rows,'total':str(total),'remaining':str(project.budget-total),'planned':str(planned),
        'activities':[a for a in catalog['activity'] if int(a['id']) in activities],
        'grants':grants,'unclassified':unclassified,'issues':sorted(set(issues))}


def other_funding(org,row,additional=Decimal(0)):
    shared=row.get('shared_invoice')
    if shared:
        project=source_usage(org).get(('invoice',str(shared['key'])),Decimal(0))
        combined=project+Decimal(shared['legacy'])
        if not combined:
            return False
        already=amount(FiveMilleExpense.objects.filter(grant__organization_id=org,entry=row['entry']))
        return combined+already+additional>Decimal(shared['amount'])
    if row.get('other_funding'):return True
    for s in row.get('source_keys',[]):
        if allocations(org).filter(kind=s['kind'],source_key=str(s['source_key'])).exists():return True
    return False


def grant_operation(member,config,command,execute):
    from django.db import transaction
    from .models import Organization
    with transaction.atomic():
        Organization.objects.select_for_update().get(pk=member.organization_id)
        if command['action']=='grant_cost':
            award=int(command.get('award',0))
            if ProjectSource.objects.filter(project__organization_id=member.organization_id,kind='grant',external_id=award,agreements__isnull=False).exists():
                raise ValueError('Attribuisci il costo dal progetto per applicare le regole della convenzione.')
            catalog=execute(config,{'action':'project_costs','actor':command['actor']})
            key=('invoice',str(command.get('doc','')))
            reserved, blocked=five_reservations(member.organization_id,catalog)
            if key in blocked:raise ValueError('Fattura già utilizzata nel cinque per mille: risolvi prima l’imputazione.')
            command['project_reserved']=str(source_usage(member.organization_id).get(key,Decimal(0))+reserved.get(key,Decimal(0)))
            command['project_award_reserved']=str(award_usage(member.organization_id).get(int(command.get('award',0)),Decimal(0)))
        return execute(config,command)
