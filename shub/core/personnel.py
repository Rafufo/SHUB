"""Validated payroll summaries to native GAzie costs, liabilities and settlements."""
import csv
import io
import json
import subprocess
import uuid
from datetime import date
from decimal import Decimal
from django.db import IntegrityError,transaction
from django.core.exceptions import ValidationError
from django.core.files.uploadedfile import SimpleUploadedFile
from django.http import HttpResponse,HttpResponseForbidden
from django.shortcuts import get_object_or_404,render,redirect
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods
from .access import session_required,membership_for
from .models import Organization,AuditEvent,PersonnelBatch,PersonnelLine,PersonnelCommand,PersonnelSource,DocumentVersion
from .finance import binding,execute
from .document_reading import TABLE_FIELDS,ready_table
from . import documents
from .volunteers import verify_file
from .personnel_forms import BatchForm,LineForm,PostingForm,PaymentForm,ReversalForm,parse_csv,COLUMNS,COMPONENTS,KINDS

STATES={'draft':'Da verificare','posting':'Registrazione da recuperare','posted':'Contabilizzato','cancelled':'Stornato'}
FINANCIAL=('post','pay','bulk','reverse','cancel','resume')


def audit(member,action,target):
    AuditEvent.objects.create(organization=member.organization,actor=member.user,action='personnel.'+action,target=str(target))


def serial(values):
    return {k:str(v) if isinstance(v,(Decimal,date)) else v for k,v in values.items()}


def finish(command,member):
    if command.status!='pending':return
    try:result=execute(binding(member.organization_id),command.payload)
    except (subprocess.TimeoutExpired,json.JSONDecodeError,OSError,KeyError):
        raise ValueError('Esito contabile da verificare: riprendi la stessa registrazione per recuperare il risultato senza duplicare le scritture.') from None
    except ValueError as exc:
        with transaction.atomic():
            command.status='failed';command.error=str(exc)[:500];command.save(update_fields=['status','error'])
            if command.payload['action']=='staff_post':PersonnelBatch.objects.filter(pk=command.batch_id,status='posting').update(status='draft')
            audit(member,'failed',command.pk)
        raise
    with transaction.atomic():
        command=PersonnelCommand.objects.select_for_update().get(pk=command.pk)
        if command.status=='done':return
        command.status='done';command.result=result;command.save(update_fields=['status','result'])
        if command.payload['action']=='staff_post':PersonnelBatch.objects.filter(pk=command.batch_id).update(status='posted')
        if command.payload['action']=='staff_cancel':PersonnelBatch.objects.filter(pk=command.batch_id).update(status='cancelled')
        audit(member,'done',command.pk)


def csv_template():
    out=io.StringIO(newline='');w=csv.writer(out,delimiter=';');w.writerow(COLUMNS)
    response=HttpResponse('\ufeff'+out.getvalue(),content_type='text/csv; charset=utf-8')
    response['Content-Disposition']='attachment; filename="modello-personale.csv"';return response


def read_payroll_pdf(organization, reading_id, area):
    job = ready_table(organization,reading_id,'payroll')
    output = io.StringIO(newline='')
    writer = csv.DictWriter(output,fieldnames=COLUMNS,delimiter=';',extrasaction='ignore')
    writer.writeheader()
    rows = [row for row in job.result['rows'] if TABLE_FIELDS['payroll'].keys() <= row.keys()]
    if not rows:
        raise ValueError('Completa i dati mancanti delle singole persone prima di aggiungerle al prospetto.')
    writer.writerows({**row,'area':area} for row in rows)
    csv_upload = SimpleUploadedFile('riepilogo-paghe.csv',output.getvalue().encode('utf-8'))
    return parse_csv(csv_upload), job.version


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def personnel(request,organization_id,batch_id=None):
    member=membership_for(request,organization_id);org=member.organization
    owner=member.role=='owner';editable=member.role in ('owner','editor')
    action=request.POST.get('action','') if request.method=='POST' else ''
    if request.method=='POST' and (not editable or (action in FINANCIAL and not owner)):return HttpResponseForbidden()
    batch=get_object_or_404(PersonnelBatch,pk=batch_id,organization=org) if batch_id else None
    if request.method=='GET' and request.GET.get('export')=='template':return csv_template()
    cfg=binding(org.pk);catalog=None;detail={'batch':None,'payments':[]};error=''
    try:
        catalog=execute(cfg,{'action':'staff_catalog','actor':request.user.get_username()[:20]})
        if batch and batch.status!='draft':detail=execute(cfg,{'action':'staff_detail','batch':str(batch.pk),'actor':request.user.get_username()[:20]})
    except (ValueError,subprocess.TimeoutExpired,json.JSONDecodeError,OSError) as exc:error='Contabilità non disponibile: '+str(exc)
    dues=[d for d in catalog['dues'] if not batch or d['batch']==str(batch.pk)] if catalog else []
    for d in dues:d['label']=KINDS[d['kind']];d['overdue']=date.fromisoformat(d['due'])<timezone.localdate()
    data=request.POST if action else None
    forms={'create':BatchForm(data if action=='create' else None),
        'line':LineForm(data if action=='line' else None),
        'reverse':ReversalForm(data if action=='reverse' else None,auto_id='reverse_%s',initial={'date':timezone.localdate()}),
        'cancel':ReversalForm(data if action=='cancel' else None,auto_id='cancel_%s',initial={'date':timezone.localdate()})}
    if catalog:
        forms['post']=PostingForm(data if action=='post' else None,catalog=catalog,auto_id='post_%s',initial={**catalog.get('defaults',{}),'date':timezone.localdate()})
        for key in ('pay','bulk'):forms[key]=PaymentForm(data if action==key else None,catalog=catalog,dues=dues,bulk=key=='bulk',auto_id=key+'_%s',initial={'date':timezone.localdate()})
    if action:
        try:
            if action not in ('create','line','remove','import','import_pdf',*FINANCIAL):raise ValueError('Operazione non disponibile.')
            form=forms.get(action)
            if form and not form.is_valid():raise ValueError('Controlla i campi evidenziati.')
            imported=None;source=None
            if action=='line' and request.POST.get('line_reading_id'):
                source=ready_table(org,request.POST['line_reading_id'],'payroll').version
            if action in ('import','import_pdf'):
                if not batch or batch.status!='draft':raise ValueError('Si può importare solo in un prospetto da verificare.')
                if action=='import_pdf':
                    imported,source=read_payroll_pdf(org,request.POST.get('reading_id'),request.POST.get('area',''))
                else:
                    if not request.FILES.get('file'):raise ValueError('Seleziona il CSV.')
                    imported=parse_csv(request.FILES['file'])
                existing=set(batch.lines.values_list('tax_code',flat=True))
                if any(row['tax_code'] in existing for row in imported):raise ValueError('Il file contiene persone già inserite nel prospetto.')
                if batch.lines.count()+len(imported)>100:raise ValueError('Massimo 100 persone per prospetto.')
                if source is None:
                    response=documents.upload(request,org.pk);content=json.loads(response.content)
                    if response.status_code!=201:raise ValueError(content.get('error','Originale non archiviato.'))
                    source=get_object_or_404(DocumentVersion,pk=content['version']['id'],document__organization=org)
            command=None
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk)
                if action=='create':
                    batch=PersonnelBatch.objects.create(organization=org,created_by=request.user,**form.cleaned_data)
                    audit(member,'created',batch.pk)
                    return redirect(f'/organizations/{org.pk}/personale/{batch.pk}/')
                if not batch:raise ValueError('Apri prima un prospetto.')
                batch=PersonnelBatch.objects.select_for_update().get(pk=batch.pk,organization=org)
                if action=='resume':command=get_object_or_404(PersonnelCommand,pk=request.POST.get('command'),batch=batch)
                else:
                    if batch.commands.filter(status='pending').exists():raise ValueError('Riprendi prima la registrazione con esito da verificare.')
                    if str(batch.revision)!=request.POST.get('revision'):raise ValueError('Il prospetto è cambiato: ricarica la pagina.')
                    if action in ('line','remove','import','import_pdf'):
                        if batch.status!='draft':raise ValueError('I dati contabilizzati non sono modificabili.')
                        if action=='line':
                            if batch.lines.count()>=100:raise ValueError('Massimo 100 persone per prospetto.')
                            line=form.save(commit=False);line.batch=batch;line.save()
                            if source and not batch.sources.filter(document=source).exists():
                                PersonnelSource.objects.create(batch=batch,document=source)
                        elif action=='remove':get_object_or_404(PersonnelLine,pk=request.POST.get('line'),batch=batch).delete()
                        else:
                            if batch.lines.count()+len(imported)>100:raise ValueError('Massimo 100 persone per prospetto.')
                            existing=set(batch.lines.values_list('tax_code',flat=True))
                            if any(row['tax_code'] in existing for row in imported):raise ValueError('Il file contiene persone già inserite nel prospetto.')
                            for row in imported:PersonnelLine.objects.create(batch=batch,**row)
                            if not batch.sources.filter(document=source).exists():
                                PersonnelSource.objects.create(batch=batch,document=source)
                        batch.revision+=1;batch.save(update_fields=['revision']);audit(member,action,batch.pk)
                    elif action in FINANCIAL:
                        if not catalog:raise ValueError('Contabilità non disponibile.')
                        values=serial(form.cleaned_data);values.pop('confirmed',None)
                        token=str(uuid.UUID(request.POST.get('command','')))
                        values.update(key=token,actor=request.user.get_username()[:20],batch=str(batch.pk))
                        if action=='post':
                            if batch.status!='draft':raise ValueError('Prospetto già inviato in contabilità.')
                            lines=list(batch.lines.order_by('pk').values(*COLUMNS))
                            if not lines:raise ValueError('Inserisci almeno una persona.')
                            if form.cleaned_data['date']<batch.period:raise ValueError('La registrazione precede il periodo di competenza.')
                            for source in batch.sources.select_related('document'):verify_file(source.document)
                            values.update(action='staff_post',period=str(batch.period),reference=batch.reference,
                                lines=[serial(row) for row in lines],sources=[{'id':str(s.document_id),'sha256':s.document.sha256} for s in batch.sources.select_related('document')])
                            batch.status='posting'
                        elif action in ('pay','bulk'):
                            if batch.status!='posted':raise ValueError('Contabilizza prima il prospetto.')
                            selected=[d for d in dues if (str(d['id'])==values.get('due') if action=='pay' else d['kind']==values['kind']) and Decimal(d['remaining'])>0]
                            if not selected:raise ValueError('Nessun debito aperto selezionato.')
                            values.update(action='staff_pay',payments=[{'due':d['id'],'amount':values['amount'] if action=='pay' else d['remaining'],'expected':d['remaining']} for d in selected])
                        else:
                            if batch.status!='posted':raise ValueError('Il prospetto non è disponibile per lo storno.')
                            values['action']='staff_'+action
                            if action=='reverse':
                                payment=next((p for p in detail['payments'] if str(p['id'])==request.POST.get('payment') and not p['reversal']),None)
                                if not payment:raise ValueError('Pagamento non disponibile.')
                                values['payment']=payment['id']
                        command=PersonnelCommand.objects.create(id=token,batch=batch,payload=values,author=request.user)
                        batch.revision+=1;batch.save(update_fields=['status','revision']);audit(member,'queued',command.pk)
            if command:finish(command,member)
            return redirect(request.path)
        except IntegrityError:error='Riferimento, persona o richiesta già presenti. Ricarica il prospetto prima di riprovare.'
        except (ValueError,ValidationError) as exc:error=str(exc)
    if batch:batch.refresh_from_db();batch.state_label=STATES[batch.status]
    batches=list(PersonnelBatch.objects.filter(organization=org).order_by('-period','-created_at')) if not batch else []
    for b in batches:b.state_label=STATES[b.status]
    lines=list(batch.lines.order_by('name')) if batch else []
    totals={k:sum((getattr(line,k) for line in lines),Decimal('0')) for k in COMPONENTS}
    for p in detail['payments']:p['label']=KINDS[p['kind']]
    context=dict(org=org,batch=batch,batches=batches,lines=lines,totals=totals,cost=totals['gross']+totals['employer'],
        dues=dues,open_dues=[d for d in dues if Decimal(d['remaining'])>0],forms=forms,owner=owner,editable=editable,
        catalog=catalog,detail=detail,error=error,token=uuid.uuid4(),pending=batch.commands.filter(status='pending') if batch else [],
        remaining=sum((Decimal(d['remaining']) for d in dues),Decimal('0')) if catalog else None)
    context['residuals']=[{'label':label,'amount':sum((Decimal(d['remaining']) for d in dues if d['kind']==kind),Decimal('0'))} for kind,label in KINDS.items()] if catalog else []
    if request.method=='GET' and request.GET.get('export')=='report' and batch:
        response=render(request,'core/personnel_report.html',context)
        response['Content-Disposition']=f'attachment; filename="prospetto-personale-{batch.pk}.html"';return response
    return render(request,'core/personnel.html',context,status=400 if action and error else 200)
