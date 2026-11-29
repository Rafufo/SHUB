"""An agenda projection: money and settlement state always come from GAzie."""
import hashlib
import json
from datetime import date
from decimal import Decimal
from django.utils import timezone
from .finance import binding,execute
from .models import AgendaTask,AgendaFollowup,VolunteerClaim,CulturalProject,ContactInteraction,Opportunity
from .fiscal_models import FiscalFile
from .funding_models import FundingAgreement, FundingPackage

KINDS={'compliance':'Adempimenti ETS','invoice':'Fatture','fee':'Quote soci','grant':'Contributi','loan':'Prestiti',
       'staff':'Personale','volunteer':'Rimborsi volontari','project':'Progetti','fiscal':'Fisco','operations':'Gestione ente',
       'crm':'CRM culturale','manual':'Attività dell’ente'}
FINANCIAL={'invoice','fee','grant','loan','staff','volunteer'}
STATES={'open':'Aperta','done':'Completata','cancelled':'Annullata','closed_source':'Non più aperta alla fonte','unknown':'Fonte non verificabile'}


def read_book(member):
    return execute(binding(member.organization_id),dict(action='agenda',actor=member.user.get_username()[:20]))


def fingerprint(row):
    keys=('key','title','due','amount','direction','state','phase','reference','url')
    return hashlib.sha256(json.dumps({k:row.get(k) for k in keys},sort_keys=True,ensure_ascii=False,default=str).encode()).hexdigest()


def source_rows(org,book):
    from .ets_rules import agenda_rows
    from .coordination import operational_rows
    base=f'/organizations/{org}/';result=[]
    def add(kind,identifier,title,due,url,amount=None,direction='',phase='',reference=''):
        result.append(dict(key=f'{kind}:{identifier}',kind=kind,title=title,due=str(due),url=base+url,
            amount=str(Decimal(amount).quantize(Decimal('.01'))) if amount is not None else None,
            direction=direction,state='open',phase=phase,reference=reference))
    if book is not None:
        for r in book['invoice']:
            add('invoice',r['installment'],f"Fattura {r['numfat']} · {r['partner']}",r['expiry'],f"fatture/?documento={r['id_tes']}",r['residual'],'in' if r['tipdoc']=='FAI' else 'out','Da incassare' if r['tipdoc']=='FAI' else 'Da pagare')
        for r in book['fee']:
            add('fee',r['id'],f"Quota {r['yr']} · {r['name']}",r['due'],f"quote/?year={r['yr']}",r['residual'],'in','Da incassare',r['decision_ref'])
        for r in book['grant']:
            add('grant',r['id'],f"{r['project']} · {r['label']} · {r['funder']}",r['due'],'contributi/',r['residual'],'in','Tranche da incassare',r['act_ref'])
        for r in book['loan']:
            add('loan',r['id'],f"Rata {r['seq']} · {r['lender']}",r['due'],'prestiti/',Decimal(r['capital_due'])+Decimal(r['interest_due']),'out','Capitale e interessi',r['contract_ref'])
        staff={'net':'Netto','tax':'Ritenute','social':'Contributi'}
        for r in book['staff']:
            add('staff',r['id'],f"{staff.get(r['kind'],r['kind'])} · {r['name']}",r['due'],f"personale/{r['batch']}/",r['remaining'],'out','Debito del prospetto')
        claims={str(c.pk):c for c in VolunteerClaim.objects.filter(volunteer__organization_id=org).select_related('volunteer')}
        for r in book['volunteer']:
            claim=claims.get(r['id']);name=claim.volunteer.name if claim else 'Volontario'
            add('volunteer',r['id'],f"{r['label']} · {name}",r['due'],f"volontari/{r['volunteer']}/rimborsi/{r['id']}/",r['remaining'],'out','Rimborso da liquidare')
    for c in VolunteerClaim.objects.filter(volunteer__organization_id=org,status__in=['submitted','posting']).select_related('volunteer'):
        # Same key survives the transition to an approved, posted reimbursement.
        if any(r['key']==f'volunteer:{c.pk}' for r in result):continue
        add('volunteer',c.pk,f'{c.activity} · {c.volunteer.name}',c.due,f'volontari/{c.volunteer_id}/rimborsi/{c.pk}/',phase='Da approvare' if c.status=='submitted' else 'Esito contabile da verificare')
    for p in CulturalProject.objects.filter(organization_id=org,completed=False):
        add('project',p.pk,p.title,p.ends,f'progetti/{p.pk}/',phase='Fine del progetto',reference=p.objective)
    agreements={}
    for agreement in FundingAgreement.objects.filter(source__project__organization_id=org).select_related(
        'source__project'
    ).order_by('-version'):
        agreements.setdefault(agreement.source_id,agreement)
    balances={}
    for packet in FundingPackage.objects.filter(agreement__source_id__in=agreements,stage='saldo').select_related(
        'agreement'
    ).prefetch_related('outcomes').order_by('-pk'):
        event=max(packet.outcomes.all(),key=lambda event:event.pk,default=None)
        if event and event.status in ('sent','accepted'):
            balances.setdefault(packet.agreement.source_id,event)
    for agreement in agreements.values():
        source=agreement.source
        event=balances.get(source.pk)
        phase='Saldo da rendicontare' if event is None else 'In attesa di esito'
        add('project',f'funder-{source.pk}',f'Saldo · {source.project.title}',agreement.deadline,
            f'progetti/{source.project_id}/finanziatori/{source.external_id}/',phase=phase,reference=agreement.reference)
        if event and event.status=='accepted':
            result[-1].update(state='done',phase='Saldo accolto',outcome=event.reference)
    latest = {}
    for file in FiscalFile.objects.filter(organization_id=org,kind__in=('lipe','f24_iva')).order_by('-pk').prefetch_related('events'):
        latest.setdefault((file.kind,file.year,file.period),file)
    for (kind,year,period),file in latest.items():
        title = 'Comunicazione LIPE' if kind == 'lipe' else 'Versamento IVA con F24'
        accepted = next((event for event in file.events.all() if event.outcome == 'accepted'),None)
        add('fiscal',f'{kind}-{year}-{period}',f'{title} · {year}/{period}',file.payload['due'],
            f'adempimenti/iva/?year={year}&period={period}',phase='Esito registrato' if accepted else 'Prospetto disponibile',
            reference=f'Versione {file.pk}')
        if accepted:
            result[-1].update(state='done',outcome=accepted.protocol)
    for t in AgendaTask.objects.filter(organization_id=org):
        add('manual',t.pk,t.title,t.due,'agenda/?item=manual:'+str(t.pk),phase='Attività pianificata',reference=t.reference)
        result[-1]['state']=t.status;result[-1]['outcome']=t.outcome
    for task in ContactInteraction.objects.filter(contact__organization_id=org,due__isnull=False).select_related('contact'):
        add('crm',task.pk,f'{task.title} · {task.contact.name}',task.due,
            f'crm/{task.contact_id}/#interazione-{task.pk}',phase='Prossima azione')
        if task.completed:
            result[-1].update(state='done',phase='Riscontro registrato',outcome=task.outcome)
    for item in Opportunity.objects.filter(organization_id=org).exclude(stage='archived'):
        path=f'crm/opportunita/{item.pk}/'
        if item.due:
            add('crm',f'opportunity-{item.pk}',item.title,item.due,path,phase='Prossima azione')
        if item.kind=='funding' and item.verified_at and item.deadline:
            add('crm',f'funding-{item.pk}',f'Bando · {item.title}',item.deadline,path,phase='Scadenza sulla fonte')
    return result + agenda_rows(org) + operational_rows(org)


def enrich(org,book):
    result=source_rows(org,book);keys={r['key'] for r in result}
    followups={f.key:f for f in AgendaFollowup.objects.filter(organization_id=org).select_related('assignee__user')}
    for key,f in followups.items():
        if key in keys:continue
        if not f.snapshot:continue
        row=dict(f.snapshot)
        row.update(state='unknown' if (book is None and row['kind'] in FINANCIAL) or row['kind']=='compliance' else 'closed_source',amount=None)
        result.append(row)
    today=timezone.localdate()
    for r in result:
        r['date']=date.fromisoformat(r['due']);r['overdue']=r['state']=='open' and r['date']<today
        r['kind_label']=KINDS[r['kind']];r['state_label']=STATES[r['state']]
        r['digest']=fingerprint(r);f=followups.get(r['key']);r['followup']=f;r['revision']=f.revision if f else 0
        m=f.assignee if f and f.assignee_id else r.get('source_assignee')
        r['assignee']=m.pk if m else None;r['note']=f.note if f else ''
        r['assignee_label']=m.user.get_username() if m else 'Da assegnare'
        if m and (not m.active or not m.user.is_active or m.role=='viewer'):
            r['assignee_label']+=' · da riassegnare';r['needs_assignment']=True
        else:r['needs_assignment']=not bool(m)
    return sorted(result,key=lambda r:(r['date'],r['key']))


def snapshot(row):
    return {k:v for k,v in row.items() if k in ('key','kind','title','due','amount','direction','state','phase','reference','url','outcome')}
