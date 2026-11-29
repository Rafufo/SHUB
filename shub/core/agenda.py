"""Unified operational agenda. Never marks native financial positions as paid."""
import csv
import io
import json
import subprocess
from datetime import timedelta,timezone as utc
from decimal import Decimal
from django.db import transaction
from django.http import HttpResponse,HttpResponseForbidden,Http404
from django.core.paginator import Paginator
from django.shortcuts import render,redirect,get_object_or_404
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods
from .access import session_required,membership_for
from .models import Organization,AgendaTask,AgendaFollowup,AgendaEvent,AuditEvent
from .agenda_sources import KINDS,STATES,read_book,enrich,snapshot
from .agenda_forms import TaskForm,FollowupForm,FilterForm


def load_book(member):
    try:return read_book(member),''
    except Http404:return None,'Contabilità non collegata: le scadenze economiche non sono disponibili.'
    except (ValueError,OSError,subprocess.TimeoutExpired,json.JSONDecodeError):
        return None,'Contabilità non disponibile. Residui e scadenze economiche non sono verificabili. Nessuna voce viene considerata saldata.'


def filtered(rows,data,member):
    today=timezone.localdate();state=data.get('state') or 'open';result=[]
    for r in rows:
        if state in ('open','overdue','soon') and r['state'] not in ('open','unknown'):continue
        if state=='closed' and r['state'] in ('open','unknown'):continue
        if state=='overdue' and not r['overdue']:continue
        if state=='soon' and not today<=r['date']<=today+timedelta(days=30):continue
        if data.get('kind') and r['kind']!=data['kind']:continue
        if data.get('direction')=='task' and r['amount'] is not None:continue
        if data.get('direction') in ('in','out') and r['direction']!=data['direction']:continue
        if data.get('assigned')=='me' and r['assignee']!=member.pk:continue
        if data.get('assigned')=='none' and not r['needs_assignment']:continue
        if data.get('q') and data['q'].casefold() not in (r['title']+' '+r['reference']+' '+r['note']).casefold():continue
        if data.get('since') and r['date']<data['since']:continue
        if data.get('until') and r['date']>data['until']:continue
        result.append(r)
    return result


def csv_cell(value):
    text='' if value is None else str(value)
    return "'"+text if text.lstrip().startswith(('=','+','-','@')) or text.startswith(('\t','\r','\n')) else text


def export_csv(rows):
    out=io.StringIO(newline='');writer=csv.writer(out,delimiter=';')
    writer.writerow(['Scadenza','Origine','Attività','Stato','Fase','Flusso','Residuo EUR','Responsabile','Nota','Riferimento','Riscontro'])
    for r in rows:writer.writerow([csv_cell(v) for v in [r['due'],r['kind_label'],r['title'],r['state_label'],r['phase'],{'in':'Entrata','out':'Uscita','':''}[r['direction']],r['amount'],r['assignee_label'],r['note'],r['reference'],r.get('outcome','')]])
    return HttpResponse('\ufeff'+out.getvalue(),content_type='text/csv; charset=utf-8')


def ics_text(value):
    return str(value).replace('\\','\\\\').replace('\r\n','\n').replace('\r','\n').replace('\n','\\n').replace(';','\\;').replace(',','\\,')


def fold_ics(line):
    # RFC 5545: fold at 75 octets, keeping UTF-8 code points intact.
    result=[];part=''
    for char in line:
        if len((part+char).encode('utf-8'))>75:result.append(part);part=' '
        part+=char
    result.append(part);return '\r\n'.join(result)


def export_calendar(rows,org):
    import hashlib
    stamp=timezone.now().astimezone(utc.utc).strftime('%Y%m%dT%H%M%SZ')
    lines=['BEGIN:VCALENDAR','VERSION:2.0','PRODID:-//SHUB//Agenda ETS//IT','CALSCALE:GREGORIAN']
    for r in rows:
        if r['state']!='open':continue
        identity=hashlib.sha256((str(org.pk)+':'+r['key']).encode()).hexdigest()
        description=f"{org.name}\n{r['kind_label']} · {r['phase']}\nResponsabile: {r['assignee_label']}\n{r['reference']}\n{r['note']}"
        if r['amount'] is not None:description+=f"\nResiduo: {r['amount']} EUR"
        description+='\nEsportazione statica: verificare aggiornamenti e pagamenti in SHUB.'
        lines+=['BEGIN:VEVENT','UID:'+identity+'@shub.local','DTSTAMP:'+stamp,'DTSTART;VALUE=DATE:'+r['date'].strftime('%Y%m%d'),
            'SUMMARY:'+ics_text(r['title']),'DESCRIPTION:'+ics_text(description),'CLASS:PRIVATE','TRANSP:TRANSPARENT','END:VEVENT']
    lines+=['END:VCALENDAR']
    return HttpResponse('\r\n'.join(fold_ics(line) for line in lines)+'\r\n',content_type='text/calendar; charset=utf-8')


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def agenda(request,organization_id):
    member=membership_for(request,organization_id);org=member.organization
    editable=member.role in ('owner','editor');owner=member.role=='owner'
    if request.method=='POST' and not editable:return HttpResponseForbidden()
    book,warning=load_book(member);rows=enrich(org.pk,book)
    key=request.POST.get('key') if request.method=='POST' else request.GET.get('item')
    selected=next((r for r in rows if r['key']==key),None) if key else None
    if key and not selected:raise Http404
    action=request.POST.get('action') if request.method=='POST' else '';error=''
    task_form=TaskForm(auto_id='task_%s');follow_form=None
    if action:
        try:
            if action not in ('create','assign','edit','complete','cancel','reopen'):raise ValueError('Operazione non disponibile.')
            if action in ('cancel','reopen') and not owner:return HttpResponseForbidden()
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk)
                member=membership_for(request,organization_id)
                if member.role not in ('owner','editor') or action in ('cancel','reopen') and member.role!='owner':return HttpResponseForbidden()
                if action=='create':
                    task_form=TaskForm(request.POST,auto_id='task_%s')
                    if not task_form.is_valid():raise ValueError('Controlla i campi dell’attività.')
                    task=AgendaTask.objects.create(organization=org,author=request.user,**task_form.cleaned_data)
                    key='manual:'+str(task.pk);selected=next(r for r in enrich(org.pk,book) if r['key']==key)
                    follow=AgendaFollowup.objects.create(organization=org,key=key)
                    reason=''
                else:
                    # Reread sources and revision under the same org lock used by team updates.
                    fresh_book,fresh_warning=load_book(member);warning=fresh_warning
                    selected=next((r for r in enrich(org.pk,fresh_book) if r['key']==key),None)
                    if not selected or selected['state'] in ('closed_source','unknown'):raise ValueError('La fonte non è più aperta o non è verificabile. Ricarica l’agenda.')
                    if request.POST.get('digest')!=selected['digest']:raise ValueError('La scadenza o il residuo sono cambiati. Ricarica prima di salvare.')
                    follow=AgendaFollowup.objects.select_for_update().filter(organization=org,key=key).first()
                    if request.POST.get('revision')!=str(follow.revision if follow else 0):raise ValueError('L’attività è stata aggiornata da un altro operatore. Ricarica.')
                    if not follow:follow=AgendaFollowup.objects.create(organization=org,key=key)
                    reason=request.POST.get('reason','').strip()
                    if action=='assign':
                        reason=''
                        if selected['state']!='open':raise ValueError('Riapri l’attività prima di modificarne l’assegnazione.')
                        follow_form=FollowupForm(request.POST,org=org.pk,auto_id='follow_%s')
                        if not follow_form.is_valid():raise ValueError('Scegli un operatore attivo dell’ente e verifica la nota.')
                        follow.assignee=follow_form.cleaned_data['assignee'];follow.note=follow_form.cleaned_data['note']
                    else:
                        if selected['kind']!='manual':raise ValueError('Questa scadenza si aggiorna nel modulo di origine: non può essere modificata o chiusa manualmente in agenda.')
                        if not 1<=len(reason)<=1000:raise ValueError('Indica il motivo o il riscontro dell’operazione (massimo 1000 caratteri).')
                        task=get_object_or_404(AgendaTask,organization=org,pk=key.split(':',1)[1])
                        if action=='reopen':
                            if task.status=='open':raise ValueError('Attività già aperta.')
                            task.status='open';task.outcome=''
                        else:
                            if task.status!='open':raise ValueError('Riapri prima l’attività.')
                            if action=='edit':
                                task_form=TaskForm(request.POST,auto_id='task_%s')
                                if not task_form.is_valid():raise ValueError('Controlla i campi dell’attività.')
                                for field,value in task_form.cleaned_data.items():setattr(task,field,value)
                            else:task.status='done' if action=='complete' else 'cancelled';task.outcome=reason
                        task.save()
                        selected=next(r for r in enrich(org.pk,fresh_book) if r['key']==key)
                follow.snapshot=snapshot(selected);follow.revision+=1;follow.save()
                AgendaEvent.objects.create(followup=follow,action=action,reason=reason,author=request.user,snapshot={
                    **follow.snapshot,'assignee':follow.assignee_id,'assignee_name':follow.assignee.user.get_username() if follow.assignee else '',
                    'note':follow.note,'revision':follow.revision})
                AuditEvent.objects.create(organization=org,actor=request.user,action='agenda.'+action,target=key)
            return redirect(request.path+'?item='+key)
        except ValueError as exc:error=str(exc)
        rows=enrich(org.pk,book);selected=next((r for r in rows if r['key']==key),None)
    if selected:
        if follow_form is None:follow_form=FollowupForm(org=org.pk,initial={'assignee':selected['assignee'],'note':selected['note']},auto_id='follow_%s')
        if not task_form.is_bound and selected['kind']=='manual':task_form=TaskForm(initial={k:selected[k] for k in ('title','due','reference')},auto_id='task_%s')
    filters=FilterForm(request.GET or {'state':'open'},auto_id='filter_%s')
    filters.fields['kind'].choices=[('','Tutte le origini'),*KINDS.items()]
    valid=filters.is_valid();visible=filtered(rows,filters.cleaned_data,member) if valid else []
    if not valid:error=error or 'Controlla i filtri.'
    if request.method=='GET' and request.GET.get('export'):
        if error or warning:return HttpResponse(error or warning,status=409)
        format=request.GET['export']
        if format not in ('csv','ics'):return HttpResponse('Formato non disponibile.',status=400)
        response=export_csv(visible) if format=='csv' else export_calendar(visible,org)
        response['Content-Disposition']=f'attachment; filename="agenda-{org.pk}.{format}"';return response
    totals={k:sum((Decimal(r['amount']) for r in visible if r['state']=='open' and r['direction']==k and r['amount'] is not None),Decimal(0)) for k in ('in','out')}
    params=request.GET.copy()
    for k in ('page','export','item'):params.pop(k,None)
    events=list(selected['followup'].events.select_related('author').order_by('-pk')) if selected and selected['followup'] else []
    labels={'create':'Attività pianificata','assign':'Assegnazione aggiornata','edit':'Attività modificata','complete':'Attività completata','cancel':'Attività annullata','reopen':'Attività riaperta'}
    for event in events:
        event.action_label=labels.get(event.action,event.action)
        event.state_label=STATES.get(event.snapshot.get('state'),'')
    return render(request,'core/agenda.html',dict(org=org,owner=owner,editable=editable,selected=selected,task_form=task_form,follow_form=follow_form,
        error=error,warning=warning,filters=filters,totals=totals,count=len(visible),overdue=sum(r['overdue'] for r in visible),
        page=Paginator(visible,50).get_page(request.GET.get('page')),params=params.urlencode(),
        events=events),status=400 if error else 200)
