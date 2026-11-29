from collections import defaultdict
from datetime import date,timedelta
from decimal import Decimal
from django.db.models import Sum
from django.utils import timezone
from .models import TimeEntry,ProjectSource,ProjectBudget
from .project_finance import allocations,validate_allocation
from .timesheet_forms import duration


def source_identity(source):
    period=date.fromisoformat(source['starts']);end=date.fromisoformat(source['ends'])
    if source['kind']!='staff' or ':' not in source['key']:raise ValueError('Seleziona una fonte del personale.')
    return source['key'].split(':',1)[1],period,end


def check_basis(sheet,source,minutes):
    tax,period,end=source_identity(source)
    if sheet and (tax!=sheet.tax_code or period!=sheet.period):raise ValueError('La fonte sostitutiva deve riguardare la stessa persona e lo stesso mese.')
    if not 0<minutes<=(end-period).days*1440+1440:raise ValueError('La base oraria supera la durata del mese o non è positiva.')
    if Decimal(source['amount'])<=0:raise ValueError('Il prospetto non contiene un costo positivo.')
    return tax,period


def no_manual_allocations(org,source):
    if allocations(org).filter(kind='staff',source_key=source['key'],timesheet__isnull=True).exists():
        raise ValueError('Questa fonte ha quote manuali attive nei progetti. Ritirale prima di utilizzare il riparto per ore.')


def add_entries(sheet,values,user):
    day=values['day'];last=values.get('until') or day;budget=values.get('budget');award=int(values['award']) or None
    if budget:budget=ProjectBudget.objects.select_related('project').get(pk=budget.pk,project__organization=sheet.organization)
    start=values['started'];end=values['ended'];minutes=(end.hour-start.hour)*60+end.minute-start.minute
    if not budget and award:raise ValueError('Un finanziatore richiede una voce di progetto.')
    if budget and award and not ProjectSource.objects.filter(project=budget.project,kind='grant',external_id=award).exists():raise ValueError('Il contributo non è collegato al progetto selezionato.')
    days=[]
    while day<=last:
        if values.get('until') is None or values['until']==values['day'] or str(day.weekday()) in values['weekdays']:days.append(day)
        day+=timedelta(days=1)
    if not days:raise ValueError('Nessun giorno corrisponde alla ripetizione scelta.')
    total=sheet.entries.aggregate(n=Sum('minutes'))['n'] or 0
    if total+minutes*len(days)>sheet.period_minutes:raise ValueError('Le ore superano la base mensile dichiarata.')
    for day in days:
        if (day.year,day.month)!=(sheet.period.year,sheet.period.month):raise ValueError('Le attività devono ricadere nel mese della scheda.')
        if day>timezone.localdate():raise ValueError('Non registrare ore future.')
        if budget and (budget.project.completed or not budget.project.starts<=day<=budget.project.ends):raise ValueError('Progetto chiuso o attività fuori dal suo periodo.')
        if TimeEntry.objects.filter(sheet__organization=sheet.organization,sheet__tax_code=sheet.tax_code,day=day,started__lt=end,ended__gt=start).exclude(sheet__status='cancelled').exists():
            raise ValueError(f'{day:%d/%m/%Y}: intervallo sovrapposto a ore già registrate.')
    TimeEntry.objects.bulk_create([TimeEntry(sheet=sheet,day=day,started=start,ended=end,minutes=minutes,budget=budget,award=award,description=values['description'],author=user) for day in days])


def distribution(sheet,source):
    entries=list(sheet.entries.select_related('budget__project').order_by('day','started','pk'))
    total=sum(e.minutes for e in entries)
    if sheet.period_minutes<=0 or total>sheet.period_minutes:raise ValueError('Totale ore non coerente con la base mensile.')
    groups=defaultdict(int);budget_map={}
    for e in entries:
        groups[(e.budget_id or 0,e.award or 0)]+=e.minutes
        if e.budget_id:budget_map[e.budget_id]=e.budget
    # The residual bucket is non-project work, including hours still missing in a draft.
    groups[(0,0)]+=sheet.period_minutes-total
    cents=int(Decimal(source['amount'])*100);floors={};remainders={}
    for key,minutes in groups.items():
        floors[key],remainders[key]=divmod(cents*minutes,sheet.period_minutes)
    for key in sorted(groups,key=lambda k:(-remainders[k],k))[:cents-sum(floors.values())]:floors[key]+=1
    result=[]
    for key in sorted(groups):
        if not groups[key]:continue
        b=budget_map.get(key[0]);result.append({'budget_id':key[0] or None,'project_id':b.project_id if b else None,
            'project':b.project.title if b else ('Fuori progetto / ore da completare' if total<sheet.period_minutes else 'Altre attività dell’ente'),'budget':b.title if b else 'Non imputato ai progetti',
            'award':key[1] or None,'minutes':groups[key],'hours':duration(groups[key]),'amount':str(Decimal(floors[key])/100)})
    return {'groups':result,'minutes':total,'hours':duration(total),'missing':sheet.period_minutes-total,
        'missing_hours':duration(sheet.period_minutes-total),'period_minutes':sheet.period_minutes,'period_hours':duration(sheet.period_minutes),
        'cost':source['amount'],'hourly':str((Decimal(source['amount'])*60/sheet.period_minutes).quantize(Decimal('.000001'))),
        'entries':[{'day':str(e.day),'started':e.started.strftime('%H:%M'),'ended':e.ended.strftime('%H:%M'),'minutes':e.minutes,'hours':duration(e.minutes),
            'project':e.budget.project.title if e.budget else 'Altre attività dell’ente','budget':e.budget.title if e.budget else '',
            'project_id':e.budget.project_id if e.budget else None,'award':e.award,'description':e.description,'author':e.author_id} for e in entries]}


def check_sheet(sheet,source):
    check_basis(sheet,source,sheet.period_minutes);no_manual_allocations(sheet.organization_id,source)
    data=distribution(sheet,source)
    if data['missing']:raise ValueError('Completa tutte le ore del periodo, comprese le attività fuori progetto.')
    entries=list(sheet.entries.select_related('budget__project').order_by('day','started','pk'))
    for i,e in enumerate(entries):
        if e.day>timezone.localdate() or (e.day.year,e.day.month)!=(sheet.period.year,sheet.period.month):raise ValueError('Data delle ore non valida.')
        if e.minutes!=(e.ended.hour-e.started.hour)*60+e.ended.minute-e.started.minute or e.minutes<=0:raise ValueError('Durata delle ore non valida.')
        if i and entries[i-1].day==e.day and entries[i-1].ended>e.started:raise ValueError('Sono presenti ore sovrapposte.')
        if e.budget:
            p=e.budget.project
            if p.organization_id!=sheet.organization_id or p.completed or not p.starts<=e.day<=p.ends:raise ValueError('Progetto chiuso, non disponibile o data fuori periodo.')
            if e.award and not p.sources.filter(kind='grant',external_id=e.award).exists():raise ValueError('Contributo non più collegato al progetto.')
        elif e.award:raise ValueError('Copertura non coerente con attività fuori progetto.')
    if any(Decimal(g['amount'])<=0 for g in data['groups'] if g['budget_id']):raise ValueError('Una quota di progetto è inferiore a un centesimo: verifica il raggruppamento delle ore.')
    return data
