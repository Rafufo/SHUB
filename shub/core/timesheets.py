import hashlib
import subprocess
from datetime import date
from decimal import Decimal
from django.db import transaction,IntegrityError
from django.core.exceptions import ValidationError
from django.http import HttpResponse,HttpResponseForbidden
from django.shortcuts import get_object_or_404,redirect,render
from django.template.loader import render_to_string
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods
from .access import membership_for,session_required
from .models import Organization,TimeSheet,TimeEntry,TimeSheetVersion,ProjectAllocation,ProjectBudget,CulturalProject,AuditEvent
from .projects import read_catalog,history,json_value
from .project_finance import source_map,validate_allocation
from .timesheet_forms import SheetForm,EntryForm,duration
from .timesheet_service import source_identity,check_basis,no_manual_allocations,add_entries,distribution,check_sheet

STATES={'draft':'In compilazione','submitted':'Da approvare','approved':'Approvato','cancelled':'Annullato'}


def audit(member,sheet,action):
    AuditEvent.objects.create(organization=member.organization,actor=member.user,action='timesheet.'+action,target=str(sheet.pk))


def current_source(sheet,catalog):
    source=source_map(catalog).get(('staff',sheet.source_key))
    if not source:raise ValueError('Prospetto del personale assente o stornato. Riapri la scheda e collega il prospetto rettificato della stessa persona e mese.')
    return source


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def timesheets(request,organization_id,sheet_id=None):
    member=membership_for(request,organization_id);org=member.organization
    owner=member.role=='owner';editable=member.role in ('owner','editor')
    action=request.POST.get('action','') if request.method=='POST' else ''
    if request.method=='POST' and (not editable or action in ('approve','reopen','cancel') and not owner):return HttpResponseForbidden()
    sheet=get_object_or_404(TimeSheet,organization=org,pk=sheet_id) if sheet_id else None
    if sheet and request.method=='GET' and request.GET.get('version'):
        try:version=get_object_or_404(TimeSheetVersion,sheet=sheet,pk=int(request.GET['version']))
        except ValueError:return HttpResponse('Versione non valida.',status=400)
        if hashlib.sha256(version.html.encode()).hexdigest()!=version.digest:return HttpResponse('Integrità della versione non verificata.',status=409)
        response=HttpResponse(version.html,content_type='text/html; charset=utf-8');response['Content-Disposition']=f'attachment; filename="timesheet-{sheet.pk}-v{version.pk}.html"';return response
    catalog=None;error=''
    try:catalog=read_catalog(member)
    except (ValueError,subprocess.TimeoutExpired,OSError) as exc:error='Fonti contabili non disponibili: '+str(exc)
    forms={}
    if catalog:
        initial={'source':sheet.source_key,'hours':duration(sheet.period_minutes),'criterion':sheet.criterion} if sheet else {}
        forms['sheet']=SheetForm(request.POST if action in ('create','settings') else None,catalog=catalog,initial=initial,auto_id='sheet_%s')
        forms['entry']=EntryForm(request.POST if action=='entry' else None,organization=org,catalog=catalog,auto_id='entry_%s',initial={'weekdays':['0','1','2','3','4'],'award':'0'})
    if action:
        try:
            if action not in ('create','settings','entry','remove','submit','approve','reopen','cancel'):raise ValueError('Operazione non disponibile.')
            form=forms.get('sheet' if action in ('create','settings') else 'entry' if action=='entry' else '')
            if form and not form.is_valid():raise ValueError('Controlla i campi evidenziati.')
            if action in ('create','settings','entry') and not form:raise ValueError('Fonti contabili non disponibili.')
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk)
                if action=='create':
                    if sheet:raise ValueError('Scheda già aperta.')
                    catalog=read_catalog(member);values=form.cleaned_data;source=source_map(catalog).get(('staff',values['source']))
                    if not source:raise ValueError('Fonte non disponibile.')
                    tax,period=check_basis(None,source,values['hours']);no_manual_allocations(org.pk,source)
                    sheet=TimeSheet.objects.create(organization=org,tax_code=tax,period=period,source_key=source['key'],source_snapshot=source,
                        period_minutes=values['hours'],criterion=values['criterion'],author=request.user)
                    audit(member,sheet,'created');return redirect(f'/organizations/{org.pk}/timesheet/{sheet.pk}/')
                if not sheet:raise ValueError('Apri prima una scheda mensile.')
                sheet=TimeSheet.objects.select_for_update().get(pk=sheet.pk,organization=org)
                if str(sheet.revision)!=request.POST.get('revision'):raise ValueError('La scheda è cambiata. Ricarica prima di continuare.')
                if sheet.status!='draft' and action not in ('approve','reopen'):raise ValueError('Riapri la scheda prima di modificarla.')
                if action=='reopen':
                    reason=request.POST.get('reason','').strip()
                    if not 1<=len(reason)<=300:raise ValueError('Indica il motivo della riapertura o restituzione.')
                    if sheet.status not in ('submitted','approved','cancelled'):raise ValueError('La scheda è già in compilazione.')
                    active=sheet.allocations.filter(withdrawn_at__isnull=True)
                    projects=list(CulturalProject.objects.select_for_update().filter(pk__in=active.values('budget__project_id')).order_by('pk'))
                    if any(p.completed for p in projects):raise ValueError('Riapri prima i progetti già verificati che contengono queste quote.')
                    if sheet.status=='cancelled':
                        if ProjectAllocation.objects.filter(budget__project__organization=org,kind='staff',source_key=sheet.source_key,withdrawn_at__isnull=True,timesheet__isnull=True).exists():raise ValueError('Ritira prima le quote manuali registrate dopo l’annullamento.')
                    active.update(withdrawn_at=timezone.now(),withdraw_reason='Riapertura timesheet: '+reason[:270])
                    for p in projects:p.revision+=1;p.save(update_fields=['revision']);history(member,p,'timesheet_reopened',reason)
                    sheet.status='draft';sheet.review_note=reason
                elif action=='cancel':
                    reason=request.POST.get('reason','').strip()
                    if not 1<=len(reason)<=300:raise ValueError('Indica il motivo dell’annullamento.')
                    sheet.status='cancelled';sheet.review_note=reason
                elif action in ('remove','entry','settings'):
                    if action=='remove':get_object_or_404(TimeEntry,sheet=sheet,pk=request.POST.get('entry')).delete()
                    elif action=='entry':add_entries(sheet,form.cleaned_data,request.user)
                    else:
                        catalog=read_catalog(member);values=form.cleaned_data;source=source_map(catalog).get(('staff',values['source']))
                        if not source:raise ValueError('Fonte non disponibile.')
                        if not values.get('reason'):raise ValueError('Indica il motivo della rettifica.')
                        check_basis(sheet,source,values['hours']);no_manual_allocations(org.pk,source)
                        if sum(sheet.entries.values_list('minutes',flat=True))>values['hours']:raise ValueError('La base oraria non copre le ore già registrate.')
                        sheet.source_key=source['key'];sheet.source_snapshot=source;sheet.period_minutes=values['hours'];sheet.criterion=values['criterion'];sheet.review_note=values['reason']
                elif action in ('submit','approve'):
                    if request.POST.get('confirmed')!='on':raise ValueError('Conferma la verifica delle attività e del criterio di riparto.')
                    if (action=='submit' and sheet.status!='draft') or (action=='approve' and sheet.status!='submitted'):raise ValueError('Stato della scheda non compatibile con l’operazione.')
                    catalog=read_catalog(member);source=current_source(sheet,catalog);data=check_sheet(sheet,source)
                    if action=='submit':sheet.source_snapshot=source;sheet.status='submitted'
                    else:
                        if any(str(source[k])!=str(sheet.source_snapshot[k]) for k in ('key','amount','entry','starts','ends')):raise ValueError('Il prospetto è cambiato dopo l’invio: restituisci la scheda per una nuova verifica.')
                        project_ids=sorted({g['project_id'] for g in data['groups'] if g['project_id']})
                        projects={p.pk:p for p in CulturalProject.objects.select_for_update().filter(pk__in=project_ids,organization=org).order_by('pk')}
                        payload=json_value({'source':source,'period':sheet.period,'tax_code':sheet.tax_code,'criterion':sheet.criterion,'generated':timezone.now(),**data})
                        html=render_to_string('core/timesheet_report.html',dict(org=org,report=payload,verified=True))
                        version=TimeSheetVersion.objects.create(sheet=sheet,payload=payload,html=html,digest=hashlib.sha256(html.encode()).hexdigest(),author=request.user)
                        for g in data['groups']:
                            if not g['budget_id']:continue
                            budget=ProjectBudget.objects.select_related('project').get(pk=g['budget_id'],project__organization=org)
                            validate_allocation(budget.project,budget,source,Decimal(g['amount']),g['award'],catalog,timesheet=sheet)
                            ProjectAllocation.objects.create(budget=budget,kind='staff',source_key=source['key'],amount=g['amount'],award=g['award'],author=request.user,
                                source_snapshot=source,timesheet=sheet,time_basis={'minutes':g['minutes'],'hours':g['hours'],'period_hours':data['period_hours'],
                                    'period_minutes':sheet.period_minutes,'hourly':data['hourly'],'version':version.pk},
                                basis=f"Timesheet {sheet.period:%m/%Y}: {g['hours']} ore su {data['period_hours']}. "+sheet.criterion[:480])
                        for p in projects.values():p.revision+=1;p.save(update_fields=['revision']);history(member,p,'timesheet_approved',f'Timesheet {sheet.period:%m/%Y} verificato')
                        sheet.status='approved'
                sheet.revision+=1;sheet.save();audit(member,sheet,action)
            return redirect(request.path)
        except IntegrityError:error='Esiste già una scheda per questa persona e mese. Aprila dall’elenco; se annullata, puoi riaprirla.'
        except (ValueError,ValidationError,subprocess.TimeoutExpired,OSError) as exc:error=str(exc)
    data=None;source=None
    if sheet:
        sheet.refresh_from_db();sheet.state_label=STATES[sheet.status]
        if catalog:
            try:source=current_source(sheet,catalog);data=distribution(sheet,source)
            except ValueError as exc:error=error or str(exc)
        if sheet.status=='approved' and source and any(str(source[k])!=str(sheet.source_snapshot[k]) for k in ('key','amount','entry','starts','ends')):error=error or 'Fonte cambiata dopo l’approvazione: verifica e riapri la scheda.'
    if request.method=='GET' and sheet and request.GET.get('export')=='preview':
        if not source or not data:return HttpResponse('Fonte contabile non disponibile.',status=409)
        payload=json_value({'source':source,'period':sheet.period,'tax_code':sheet.tax_code,'criterion':sheet.criterion,'generated':timezone.now(),**data})
        response=render(request,'core/timesheet_report.html',dict(org=org,report=payload,verified=False));response['Content-Disposition']=f'attachment; filename="bozza-timesheet-{sheet.pk}.html"';return response
    sheets=list(TimeSheet.objects.filter(organization=org).order_by('-period','created_at')) if not sheet else []
    for s in sheets:s.state_label=STATES[s.status];s.hours=duration(s.period_minutes)
    entries=list(sheet.entries.select_related('budget__project').order_by('day','started','pk')) if sheet else []
    for entry in entries:entry.hours=duration(entry.minutes)
    return render(request,'core/timesheets.html',dict(org=org,sheet=sheet,sheets=sheets,entries=entries,data=data,source=source,
        forms=forms,error=error,owner=owner,editable=editable,catalog=catalog),status=400 if action and error else 200)
