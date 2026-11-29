"""Volunteer register and reimbursement workflow. GAzie owns all financial balances."""
import csv
import hashlib
import io
import json
import subprocess
import uuid
from collections import defaultdict
from datetime import date
from decimal import Decimal

from django.db import IntegrityError, transaction
from django.db.models import Max, Sum, Q
from django.http import HttpResponse, HttpResponseBadRequest, HttpResponseForbidden
from django.shortcuts import get_object_or_404, redirect, render
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods
from django.template.loader import render_to_string

from . import documents
from .access import membership_for, session_required
from .finance import binding, execute
from .models import (Organization, DocumentVersion, AuditEvent, Volunteer, VolunteerInsurance, VolunteerPolicy,
                     VolunteerClaim, VolunteerExpense, VolunteerAccountingCommand, VolunteerRegisterEvent)
from .volunteer_forms import VolunteerForm, InsuranceForm, PolicyForm, ClaimForm, ExpenseForm, AccountingForm

STATUSES={'draft':'In preparazione','submitted':'Da approvare','posting':'Registrazione da verificare',
          'approved':'Approvata','cancelled':'Annullata'}
FINANCIAL=('approve','payment','advance','offset','return','reverse','cancel')


def audit(member, action, target):
    AuditEvent.objects.create(organization=member.organization,actor=member.user,action='volunteers.'+action,target=str(target))


def read_book(member, volunteer):
    return execute(binding(member.organization_id),dict(action='volunteers',volunteer=str(volunteer.pk),actor=member.user.get_username()[:20]))


def open_claims(member):
    """One organization-scoped book read, without copying GAzie balances."""
    claims=list(VolunteerClaim.objects.filter(volunteer__organization=member.organization,
        status__in=['submitted','posting','approved']).select_related('volunteer').annotate(
        requested=Sum('expenses__amount')).order_by('due','created_at'))
    native={};error=''
    if any(c.status=='approved' for c in claims):
        try:
            result=execute(binding(member.organization_id),dict(action='volunteer_overview',actor=member.user.get_username()[:20]))
            native={c['id']:c for c in result['claims']}
        except (ValueError,subprocess.TimeoutExpired,json.JSONDecodeError,OSError) as exc:
            error='Residui contabili non disponibili: '+str(exc)
    result=[]
    for claim in claims:
        claim.book=native.get(str(claim.pk));claim.state_label=STATUSES[claim.status]
        if claim.status=='approved' and claim.book:
            if Decimal(claim.book['remaining'])<=0:continue
            claim.state_label='Da liquidare'
        claim.overdue=claim.due<timezone.localdate()
        result.append(claim)
    return result,error


def verify_file(version):
    try:
        with documents.storage().open(version.storage_key,'rb') as f:
            digest=hashlib.file_digest(f,'sha256').hexdigest()
        if digest!=version.sha256:raise ValueError('Un giustificativo è stato alterato: ripristina l’originale.')
    except FileNotFoundError:
        raise ValueError('Un giustificativo non è disponibile in archivio.') from None


def evidence(request, form, org):
    if form.cleaned_data.get(form.evidence_field):return form.cleaned_data[form.evidence_field]
    response=documents.upload(request,org.pk)
    content=json.loads(response.content)
    if response.status_code!=201:raise ValueError(content.get('error','Caricamento non riuscito.'))
    return DocumentVersion.objects.get(pk=content['version']['id'],document__organization=org)


def claim_total(claim):
    return claim.expenses.aggregate(n=Sum('amount'))['n'] or Decimal('0.00')


def validate_claim(claim):
    v=claim.volunteer;today=timezone.localdate();expenses=list(claim.expenses.select_related('evidence'))
    if not expenses:raise ValueError('Aggiungi almeno una spesa effettiva.')
    if not v.started<=claim.performed<=min(v.ended or today,today):
        raise ValueError('L’attività deve rientrare nel periodo di volontariato e non essere futura.')
    if not v.insurance.filter(starts__lte=claim.performed,ends__gte=claim.performed).exists():
        raise ValueError('Manca una copertura assicurativa verificata per la data dell’attività.')
    verify_file(claim.policy.document)
    covered=v.insurance.filter(starts__lte=claim.performed,ends__gte=claim.performed).first()
    verify_file(covered.document)
    # Reserve self-declared amounts at submission, also across multiple requests/months.
    other=VolunteerExpense.objects.filter(claim__volunteer=v,claim__status__in=['submitted','posting','approved'],kind='self').exclude(claim=claim)
    days=defaultdict(Decimal);months=defaultdict(Decimal)
    for e in [*other,*expenses]:
        if e.kind=='self':
            days[e.spent]+=e.amount;months[e.spent.strftime('%Y-%m')]+=e.amount
    if any(x>10 for x in days.values()) or any(x>150 for x in months.values()):
        raise ValueError('Autocertificazione: superati 10 € giornalieri o 150 € mensili, considerando anche le altre richieste del volontario.')
    active=VolunteerExpense.objects.filter(claim__volunteer__organization=v.organization,
        claim__status__in=['submitted','posting','approved']).exclude(claim=claim)
    for e in expenses:
        if not claim.policy.decided<=e.spent<=today:
            raise ValueError('La spesa deve essere successiva o coincidente alla delibera preventiva e non futura.')
        if e.kind=='self' and not claim.policy.self_declaration:
            raise ValueError('Il regolamento scelto non ammette autocertificazioni.')
        if active.filter(evidence__sha256=e.evidence.sha256).exists():
            raise ValueError('Questo giustificativo è già collegato a un’altra richiesta inviata o approvata.')
        verify_file(e.evidence)
    if claim_total(claim)>=Decimal('100000000'):
        raise ValueError('Totale fuori dal limite supportato.')
    return expenses


def snapshot(claim):
    return {'volunteer':claim.volunteer.name,'tax_code':claim.volunteer.tax_code,
            'activity':claim.activity,'performed':str(claim.performed),'policy':claim.policy.reference,
            'policy_date':str(claim.policy.decided),'conditions':claim.policy.conditions,
            'total':str(claim_total(claim)), 'expenses':[dict(spent=str(e.spent),description=e.description,
            amount=str(e.amount),kind=e.kind,evidence=str(e.evidence_id),hash=e.evidence.sha256)
            for e in claim.expenses.select_related('evidence').order_by('spent','pk')]}


def finish_command(command,member):
    """Persist before calling PHP. An uncertain outcome is replayed with the same payload/key."""
    if command.status!='pending':return
    try:
        result=execute(binding(member.organization_id),command.payload)
    except (subprocess.TimeoutExpired,json.JSONDecodeError,OSError,KeyError):
        raise ValueError('Esito contabile non accertato. Usa Riprendi registrazione: verrà riutilizzata la stessa richiesta, senza duplicare le scritture.') from None
    except ValueError as exc:
        with transaction.atomic():
            command.status='failed';command.error=str(exc)[:500];command.save(update_fields=['status','error'])
            if command.payload['action']=='volunteer_approve':
                VolunteerClaim.objects.filter(pk=command.claim_id,status='posting').update(status='submitted',approved_snapshot={})
            audit(member,'accounting_failed',command.pk)
        raise
    with transaction.atomic():
        command=VolunteerAccountingCommand.objects.select_for_update().get(pk=command.pk)
        command.status='done';command.result=result;command.error='';command.save(update_fields=['status','result','error'])
        if command.payload['action']=='volunteer_approve':
            VolunteerClaim.objects.filter(pk=command.claim_id).update(status='approved')
        elif command.payload['action']=='volunteer_cancel':
            VolunteerClaim.objects.filter(pk=command.claim_id).update(status='cancelled')
        audit(member,'accounting_done',command.pk)


def register_csv(org):
    out=io.StringIO(newline='');writer=csv.writer(out,delimiter=';')
    writer.writerow(['Numero','Nome e cognome','Codice fiscale','Nascita','Luogo di nascita','Residenza/domicilio','Inizio','Fine','Occasionale'])
    def safe(value):
        text=str(value or '')
        return "'"+text if text.lstrip().startswith(('=','+','-','@')) else text
    for v in Volunteer.objects.filter(organization=org).order_by('number'):
        writer.writerow([safe(x) for x in (v.number,v.name,v.tax_code,v.birth_date,v.birth_place,v.residence,v.started,v.ended,'Sì' if v.occasional else 'No')])
    response=HttpResponse('\ufeff'+out.getvalue(),content_type='text/csv; charset=utf-8')
    response['Content-Disposition']='attachment; filename="registro-operativo-volontari.csv"'
    return response


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def volunteers(request,organization_id,volunteer_id=None,claim_id=None):
    member=membership_for(request,organization_id);org=member.organization;owner=member.role=='owner';editable=member.role in ('owner','editor')
    if request.method=='POST' and not editable:return HttpResponseForbidden()
    volunteer=get_object_or_404(Volunteer,pk=volunteer_id,organization=org) if volunteer_id else None
    claim=get_object_or_404(VolunteerClaim,pk=claim_id,volunteer=volunteer) if claim_id else None
    action=request.POST.get('action','') if request.method=='POST' else ''
    if action in (*FINANCIAL,'resume','policy','profile','insurance') and not owner:return HttpResponseForbidden()
    if request.GET.get('export')=='register' and request.method=='GET':return register_csv(org)
    error='';catalog=None
    if volunteer:
        try:catalog=read_book(member,volunteer)
        except (ValueError,subprocess.TimeoutExpired,json.JSONDecodeError,OSError) as exc:error='Contabilità non disponibile: '+str(exc)
        if catalog:
            labels={'payment':'Pagamento rimborso','advance':'Anticipo','return':'Restituzione anticipo','offset':'Utilizzo anticipo'}
            for move in catalog['moves']:move['label']=labels[move['kind']]
    current=next((c for c in catalog['claims'] if c['id']==str(claim.pk)),None) if catalog and claim else None
    form_data=request.POST if request.method=='POST' else None
    forms={
        'profile':VolunteerForm(form_data if action=='profile' else None,instance=volunteer),
        'insurance':InsuranceForm(form_data if action=='insurance' else None,request.FILES if action=='insurance' else None,organization=org),
        'policy':PolicyForm(form_data if action=='policy' else None,request.FILES if action=='policy' else None,organization=org),
        'claim':ClaimForm(form_data if action=='claim' else None,organization=org,instance=claim),
        'expense':ExpenseForm(form_data if action=='expense' else None,request.FILES if action=='expense' else None,organization=org),
    }
    kinds=['advance','return'] if volunteer and not claim else ['approve','payment','offset','cancel','reverse'] if claim else []
    if volunteer and not claim:kinds.append('reverse')
    if catalog:
        for kind in kinds:
            forms[kind]=AccountingForm(form_data if action==kind else None,kind=kind,catalog=catalog,auto_id=f'id_{kind}_%s',initial={'date':timezone.localdate()})
    command_to_run=None
    if action:
        try:
            if action=='resume':
                command_to_run=get_object_or_404(VolunteerAccountingCommand,pk=request.POST.get('command'),volunteer=volunteer)
            else:
                selected=forms.get(action)
                if selected and not selected.is_valid():raise ValueError('Controlla i campi evidenziati.')
                # Uploaded evidence is an independent archived original, reusable if a later validation fails.
                attached=evidence(request,selected,org) if action in ('insurance','policy','expense') else None
                with transaction.atomic():
                    Organization.objects.select_for_update().get(pk=org.pk)
                    if volunteer:volunteer=Volunteer.objects.select_for_update().get(pk=volunteer.pk,organization=org)
                    if claim:
                        claim=VolunteerClaim.objects.select_for_update().get(pk=claim.pk,volunteer=volunteer)
                        if str(claim.revision)!=request.POST.get('revision'):
                            raise ValueError('La richiesta è cambiata. Riaprila prima di continuare.')
                    pending=volunteer.commands.filter(status='pending').exists() if volunteer else False
                    if pending:raise ValueError('Riprendi prima la registrazione contabile con esito da verificare.')
                    if action=='profile':
                        item=selected.save(commit=False);item.organization=org
                        if volunteer:
                            if volunteer.claims.exclude(status__in=['draft','cancelled']).filter(Q(performed__lt=item.started)|Q(performed__gt=item.ended or date.max)).exists():
                                raise ValueError('Le date escludono un’attività con rimborso già inviato o approvato.')
                        else:item.number=(Volunteer.objects.filter(organization=org).aggregate(n=Max('number'))['n'] or 0)+1
                        item.save()
                        VolunteerRegisterEvent.objects.create(volunteer=item,reason=selected.cleaned_data['reason'],author=request.user,
                            snapshot={k:str(getattr(item,k) or '') for k in ('number','name','tax_code','birth_date','birth_place','residence','started','ended','occasional')})
                        audit(member,'register',item.pk)
                        return redirect(f'/organizations/{org.pk}/volontari/{item.pk}/')
                    elif action=='insurance' and volunteer:
                        item=selected.save(commit=False);item.volunteer=volunteer;item.document=attached;item.save();audit(member,'insurance',item.pk)
                    elif action=='policy':
                        item=selected.save(commit=False);item.organization=org;item.document=attached;item.save();audit(member,'policy',item.pk)
                    elif action=='claim' and volunteer:
                        if claim and claim.status!='draft':raise ValueError('La richiesta non è modificabile dopo l’invio.')
                        item=selected.save(commit=False);item.volunteer=volunteer
                        if claim:item.revision+=1
                        else:item.created_by=request.user
                        today=timezone.localdate()
                        if not volunteer.started<=item.performed<=min(volunteer.ended or today,today):raise ValueError('Data dell’attività fuori dal periodo di volontariato.')
                        item.save();audit(member,'claim_created',item.pk)
                        return redirect(f'/organizations/{org.pk}/volontari/{volunteer.pk}/rimborsi/{item.pk}/')
                    elif action in ('expense','remove') and claim:
                        if claim.status!='draft':raise ValueError('Solo le richieste in preparazione possono essere modificate.')
                        if action=='expense':
                            item=selected.save(commit=False);item.claim=claim;item.evidence=attached;item.save()
                        else:get_object_or_404(VolunteerExpense,pk=request.POST.get('expense'),claim=claim).delete()
                        claim.revision+=1;claim.save(update_fields=['revision']);audit(member,action,claim.pk)
                    elif action=='submit' and claim:
                        if claim.status!='draft':raise ValueError('Richiesta già inviata.')
                        if request.POST.get('checked')!='on':raise ValueError('Conferma che le spese sono effettive, ammissibili e non già contabilizzate o rimborsate.')
                        validate_claim(claim);claim.status='submitted';claim.revision+=1;claim.save(update_fields=['status','revision']);audit(member,'submitted',claim.pk)
                    elif action=='reopen' and claim and owner:
                        if claim.status!='submitted':raise ValueError('Si possono restituire solo richieste ancora da approvare.')
                        reason=request.POST.get('note','').strip()
                        if not 1<=len(reason)<=500:raise ValueError('Indica il motivo della restituzione per correzione.')
                        claim.status='draft';claim.review_note=reason;claim.revision+=1;claim.save(update_fields=['status','review_note','revision']);audit(member,'reopened',claim.pk)
                    elif action in FINANCIAL and volunteer and catalog:
                        values=selected.cleaned_data
                        payload={k:str(v) if isinstance(v,(date,Decimal)) else v for k,v in values.items() if k!='confirmed'}
                        key=str(uuid.UUID(request.POST.get('command','')))
                        payload.update(action='volunteer_'+action,key=key,volunteer=str(volunteer.pk),actor=request.user.get_username()[:20])
                        if claim:payload['claim']=str(claim.pk)
                        if action=='approve':
                            if not claim or claim.status!='submitted':raise ValueError('Invia prima la richiesta alla verifica.')
                            expenses=validate_claim(claim)
                            if values['date']<max(e.spent for e in expenses):raise ValueError('La registrazione deve seguire le spese sostenute.')
                            payload.update(evidence_hashes=sorted({e.evidence.sha256 for e in expenses}),amount=str(claim_total(claim)),due=str(claim.due),label=volunteer.name[:70]+' · '+claim.activity[:120])
                            claim.approved_snapshot=snapshot(claim);claim.status='posting';claim.save(update_fields=['approved_snapshot','status'])
                        elif action in ('payment','offset','cancel'):
                            if not claim or claim.status!='approved':raise ValueError('La richiesta deve essere approvata.')
                        elif action=='advance':
                            if volunteer.ended or values['date']<volunteer.started:raise ValueError('Anticipo consentito durante il periodo attivo di volontariato.')
                        elif action=='reverse':
                            movement=next((m for m in catalog['moves'] if str(m['id'])==request.POST.get('movement')),None)
                            if not movement or (claim and movement['claim']!=str(claim.pk)):raise ValueError('Movimento non disponibile.')
                            payload['movement']=movement['id']
                        existing=VolunteerAccountingCommand.objects.filter(pk=key).first()
                        if existing:raise ValueError('Richiesta già utilizzata. Ricarica la pagina per verificare l’esito.')
                        command_to_run=VolunteerAccountingCommand.objects.create(id=key,volunteer=volunteer,claim=claim,payload=payload,author=request.user)
                        audit(member,'accounting_queued',key)
                    else:raise ValueError('Operazione non disponibile.')
            if command_to_run:finish_command(command_to_run,member)
            return redirect(request.path)
        except IntegrityError:error='Registrazione già presente o aggiornata da un altro utente. Ricarica la pagina.'
        except ValueError as exc:error=str(exc)
    if claim:
        claim.refresh_from_db()
        claim.state_label=STATUSES[claim.status]
    people=list(Volunteer.objects.filter(organization=org).order_by('name')) if not volunteer else []
    for person in people:
        person.covered=person.insurance.filter(starts__lte=timezone.localdate(),ends__gte=timezone.localdate()).exists()
    worklist=[]
    if not volunteer:
        worklist,book_error=open_claims(member)
        error=error or book_error
    claims=list(volunteer.claims.order_by('-created_at')) if volunteer else []
    native={r['id']:r for r in catalog['claims']} if catalog else {}
    for item in claims:
        item.state_label=STATUSES[item.status];item.total=claim_total(item);item.book=native.get(str(item.pk))
    if request.GET.get('export')=='claim' and claim and request.method=='GET':
        body=render_to_string('core/volunteer_claim_export.html',dict(org=org,claim=claim,person=volunteer,
            report=claim.approved_snapshot or snapshot(claim),book=current,moves=[m for m in catalog['moves'] if m['claim']==str(claim.pk)] if catalog else []))
        response=HttpResponse(body,content_type='text/html; charset=utf-8');response['Content-Disposition']=f'attachment; filename="rimborso-{claim.pk}.html"';return response
    return render(request,'core/volunteers.html',dict(org=org,person=volunteer,people=people,claim=claim,claims=claims,worklist=worklist,
        expenses=claim.expenses.select_related('evidence__document').order_by('spent','pk') if claim else [],
        total=claim_total(claim) if claim else 0,book=current,catalog=catalog,forms=forms,owner=owner,editable=editable,error=error,
        pending=volunteer.commands.filter(status='pending') if volunteer else [],
        policies=VolunteerPolicy.objects.filter(organization=org).order_by('-decided'),token=uuid.uuid4(),
        today=timezone.localdate()),status=400 if action and error else 200)
