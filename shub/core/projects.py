import hashlib
import json
import subprocess
from decimal import Decimal
from django.core.exceptions import ValidationError
from django.core.serializers.json import DjangoJSONEncoder
from django.db import transaction
from django.http import HttpResponse,HttpResponseForbidden
from django.shortcuts import get_object_or_404,redirect,render
from django.template.loader import render_to_string
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods
from .access import membership_for,session_required
from .finance import binding,execute
from .models import Organization,CulturalProject,ProjectSource,ProjectBudget,ProjectAllocation,ProjectReport,ProjectChange,AuditEvent
from .project_forms import Plan,Budget,Allocate,Observation
from .project_finance import project_state,source_map,validate_allocation,amount,volunteer_cost_sources


def read_catalog(member):
    catalog = execute(binding(member.organization_id), {'action':'project_costs','actor':member.user.get_username()[:20]})
    catalog['sources'].extend(volunteer_cost_sources(member.organization_id, catalog.pop('volunteer_claims', [])))
    return catalog


def json_value(value):return json.loads(json.dumps(value,cls=DjangoJSONEncoder))


def history(member,project,action,reason):
    ProjectChange.objects.create(project=project,action=action,reason=reason or 'Registrazione iniziale',author=member.user,
        snapshot=json_value({'project':{k:getattr(project,k) for k in Plan.Meta.fields},'completed':project.completed,
            'budgets':list(project.budget_lines.values('id','title','amount','conditions','require_paid')),
            'sources':list(project.sources.values('kind','external_id'))}))
    AuditEvent.objects.create(organization=member.organization,actor=member.user,action='project.'+action,target=str(project.pk))


def report_data(project,state):
    return json_value({**{k:getattr(project,k) for k in Plan.Meta.fields},'generated':timezone.now(),'state':state,
        'observations':list(project.observations.order_by('-observed','-pk').values('observed','value','evidence'))})


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def projects(request,organization_id,project_id=None):
    member=membership_for(request,organization_id);org=member.organization;owner=member.role=='owner';editable=member.role in ('owner','editor')
    project=get_object_or_404(CulturalProject,organization=org,pk=project_id) if project_id else None
    action=request.POST.get('action','') if request.method=='POST' else ''
    if request.method=='POST' and (not editable or (action not in ('create','observe') and not owner)):return HttpResponseForbidden()
    if request.method=='GET' and project and request.GET.get('version'):
        try:version=get_object_or_404(ProjectReport,project=project,pk=int(request.GET['version']))
        except ValueError:return HttpResponse('Versione non valida.',status=400)
        if hashlib.sha256(version.html.encode()).hexdigest()!=version.digest:return HttpResponse('Integrità della versione non verificata.',status=409)
        response=HttpResponse(version.html,content_type='text/html; charset=utf-8');response['Content-Disposition']=f'attachment; filename="rendiconto-progetto-{project.pk}-v{version.pk}.html"';return response
    error='';catalog=None
    if project:
        try:catalog=read_catalog(member)
        except (ValueError,subprocess.TimeoutExpired,OSError) as exc:error='Fonti contabili non disponibili: '+str(exc)
    edit_budget=None
    if action=='budget' and request.POST.get('budget_id'):
        try:edit_budget=get_object_or_404(ProjectBudget,project=project,pk=int(request.POST['budget_id']))
        except ValueError:return HttpResponse('Voce non valida.',status=400)
    forms={'plan':Plan(request.POST if action in ('create','edit') else None,instance=project),
           'budget':Budget(request.POST if action=='budget' else None,instance=edit_budget,auto_id='budget_%s'),
           'observation':Observation(request.POST if action=='observe' else None,auto_id='observation_%s')}
    if project and catalog:forms['allocation']=Allocate(request.POST if action=='allocate' else None,project=project,catalog=catalog,auto_id='allocation_%s')
    if action:
        try:
            selected=forms.get({'create':'plan','edit':'plan','budget':'budget','observe':'observation','allocate':'allocation'}.get(action))
            if selected and not selected.is_valid():raise ValueError('Controlla i campi evidenziati.')
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk)
                if not project:
                    if action!='create':raise ValueError('Crea prima il progetto.')
                    project=selected.save(commit=False);project.organization=org;project.save();history(member,project,'created','Avvio progetto')
                    return redirect('project-detail',organization_id=org.pk,project_id=project.pk)
                project=CulturalProject.objects.select_for_update().get(pk=project.pk,organization=org)
                if str(project.revision)!=request.POST.get('revision'):raise ValueError('Il progetto è cambiato. Ricarica prima di continuare.')
                if project.completed and action!='reopen':raise ValueError('Riapri il progetto prima di modificarlo.')
                catalog=read_catalog(member)
                reason=request.POST.get('reason','').strip()
                if action in ('edit','reopen','withdraw','detach') or (action=='budget' and edit_budget):
                    if not 1<=len(reason)<=300:raise ValueError('Indica il motivo della variazione (massimo 300 caratteri).')
                if action=='edit':
                    values=selected.cleaned_data
                    if amount(project.budget_lines.all())>values['budget']:raise ValueError('Il budget complessivo non copre le voci definite.')
                    for k in Plan.Meta.fields:setattr(project,k,values[k])
                    project.save(update_fields=Plan.Meta.fields)
                    if any('fuori periodo' in issue for issue in project_state(project,catalog)['issues']):raise ValueError('Il nuovo periodo esclude costi già imputati.')
                elif action=='budget':
                    values=selected.cleaned_data
                    used=amount(edit_budget.allocations.filter(withdrawn_at__isnull=True)) if edit_budget else Decimal(0)
                    if values['amount']<used:raise ValueError('Il budget non copre le quote già imputate.')
                    others=project.budget_lines.exclude(pk=edit_budget.pk) if edit_budget else project.budget_lines.all()
                    if amount(others)+values['amount']>project.budget:raise ValueError('La somma delle voci supera il budget complessivo.')
                    item=selected.save(commit=False);item.project=project;item.save()
                elif action in ('attach','detach'):
                    kind=request.POST.get('kind');key=int(request.POST.get('source','0'))
                    if kind not in ('grant','activity') or not any(int(s['id'])==key for s in catalog[kind]):raise ValueError('Fonte non disponibile.')
                    if action=='attach':
                        if kind=='grant' and ProjectSource.objects.filter(project__organization=org,kind=kind,external_id=key).exclude(project=project).exists():raise ValueError('Contributo già collegato a un altro progetto.')
                        ProjectSource.objects.get_or_create(project=project,kind=kind,external_id=key)
                    else:
                        link=project.sources.filter(kind=kind,external_id=key).first()
                        if link and link.agreements.exists():raise ValueError('Il contributo ha convenzioni o fascicoli da conservare nello storico.')
                        if kind=='grant' and ProjectAllocation.objects.filter(budget__project=project,award=key,withdrawn_at__isnull=True).exists():raise ValueError('Ritira prima le quote associate al contributo.')
                        project.sources.filter(kind=kind,external_id=key).delete()
                elif action in ('allocate','adopt'):
                    legacy=None
                    if action=='allocate':
                        if not selected:raise ValueError('Fonti non disponibili.')
                        values=selected.cleaned_data;kind,key=values['source'].split('|',1);award=int(values['award']) or None
                        budget=get_object_or_404(ProjectBudget,project=project,pk=values['budget']);value=values['amount'];basis=values['basis']
                    else:
                        if request.POST.get('eligible')!='on':raise ValueError('Conferma la verifica delle condizioni della voce.')
                        legacy=next((r for r in catalog['legacy'] if str(r['id'])==request.POST.get('legacy')),None)
                        if not legacy:raise ValueError('Imputazione originaria non disponibile.')
                        kind='invoice';key=str(legacy['doc']);award=int(legacy['award']);value=Decimal(legacy['amount'])
                        budget=get_object_or_404(ProjectBudget,project=project,pk=request.POST.get('budget'))
                        basis=request.POST.get('basis','').strip()
                        if not 1<=len(basis)<=600:raise ValueError('Indica il criterio di attribuzione e la verifica svolta.')
                    source=source_map(catalog).get((kind,key))
                    if not source:raise ValueError('Origine non più disponibile.')
                    validate_allocation(project,budget,source,value,award,catalog,legacy)
                    ProjectAllocation.objects.create(budget=budget,kind=kind,source_key=key,amount=value,award=award,
                        legacy_id=legacy['id'] if legacy else None,basis=basis,source_snapshot=source,author=request.user)
                elif action=='withdraw':
                    allocation=get_object_or_404(ProjectAllocation,budget__project=project,pk=request.POST.get('allocation'),withdrawn_at__isnull=True)
                    if allocation.timesheet_id:raise ValueError('La quota deriva dalle ore: riapri il timesheet per rettificare insieme ore e costi.')
                    allocation.withdrawn_at=timezone.now();allocation.withdraw_reason=reason;allocation.save(update_fields=['withdrawn_at','withdraw_reason'])
                elif action=='observe':
                    observation=selected.save(commit=False)
                    if not project.starts<=observation.observed<=project.ends:raise ValueError('Rilevazione fuori dal periodo del progetto.')
                    observation.project=project;observation.author=request.user;observation.save()
                elif action=='complete':
                    if request.POST.get('confirmed')!='on':raise ValueError('Conferma la verifica delle condizioni e dei giustificativi.')
                    state=project_state(project,catalog)
                    if state['issues']:raise ValueError('Risolvi prima i controlli aperti: '+'; '.join(state['issues']))
                    payload=report_data(project,state)
                    html=render_to_string('core/project_report.html',{'org':org,'report':payload,'verified':True})
                    ProjectReport.objects.create(project=project,payload=payload,html=html,digest=hashlib.sha256(html.encode()).hexdigest(),author=request.user)
                    project.completed=True;project.save(update_fields=['completed'])
                elif action=='reopen':project.completed=False;project.save(update_fields=['completed'])
                else:raise ValueError('Operazione non disponibile.')
                project.revision+=1;project.save(update_fields=['revision']);history(member,project,action,reason or 'Operazione '+action)
            return redirect(request.path)
        except (ValueError,ValidationError,subprocess.TimeoutExpired,OSError) as exc:error=str(exc)
    if project:project.refresh_from_db()
    state=project_state(project,catalog) if project and catalog else None
    linked=set(project.sources.values_list('kind','external_id')) if project else set()
    available={k:[s for s in catalog[k] if (k,int(s['id'])) not in linked] for k in ('grant','activity')} if catalog else {}
    linked_sources={k:[s for s in catalog[k] if (k,int(s['id'])) in linked] for k in ('grant','activity')} if catalog else {}
    if project and request.method=='GET' and request.GET.get('export')=='preview':
        if not state:return HttpResponse('Fonti contabili non disponibili.',status=503)
        response=render(request,'core/project_report.html',{'org':org,'report':report_data(project,state),'verified':False})
        response['Content-Disposition']=f'attachment; filename="bozza-progetto-{project.pk}.html"';return response
    budgets=list(project.budget_lines.order_by('pk')) if project else []
    for b in budgets:b.form=Budget(instance=b,auto_id=f'budget_{b.pk}_%s')
    return render(request,'core/projects.html',dict(org=org,owner=owner,editable=editable,project=project,forms=forms,error=error,
        state=state,budgets=budgets,edit_budget=edit_budget,linked=linked_sources,available=available,catalog=catalog,
        withdrawn=ProjectAllocation.objects.filter(budget__project=project,withdrawn_at__isnull=False).order_by('-withdrawn_at') if project else [],
        projects=CulturalProject.objects.filter(organization=org).order_by('-starts','title') if not project else []),status=400 if action and error else 200)
