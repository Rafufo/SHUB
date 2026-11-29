import hashlib
import secrets
from datetime import timedelta
from ipaddress import ip_address
from urllib.parse import urlsplit

from django import forms
from django.conf import settings
from django.contrib.auth import get_user_model, login, password_validation
from django.core.validators import URLValidator
from django.db import IntegrityError, transaction
from django.http import Http404, HttpResponseForbidden, JsonResponse
from django.shortcuts import get_object_or_404, redirect, render
from django.urls import reverse
from django.utils import timezone
from django.utils.crypto import constant_time_compare
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_GET, require_http_methods

from .access import membership_for, session_required
from .closing_adjustments import check_owner
from .fiscal import clean
from .member_operations import DATE, actor_audit, shift_month
from .organization_settings import outgoing_mail_mode, send_organization_mail
from .models import (Assembly, AuditEvent, EmploymentAgreement, GovernanceChange, GovernanceMandate,
                     Membership, Organization, OrganizationMailConnection, OrganizationSettings, RecurrenceCompletion, RecurringTask,
                     TeamInvitation, VolunteerShift)


INVITATION_ACTIONS = ('invite', 'invite_email')
INVITATION_SUBJECT = 'Invito a collaborare su SHUB'


def token_digest(value):
    return hashlib.sha256(value.encode('utf-8')).hexdigest()


class InviteForm(forms.Form):
    email=forms.EmailField(label='Email del destinatario',max_length=150)
    role=forms.ChoiceField(label='Ruolo',choices=[('editor','Operatore'),('viewer','Lettore')])


def invitation_origin(request):
    origin = settings.SHUB_PUBLIC_ORIGIN
    try:
        URLValidator(schemes=['https'])(origin)
        parts = urlsplit(origin)
        if (parts.hostname and parts.username is None and parts.password is None
                and not parts.path and not parts.query and not parts.fragment and not local_host(parts.hostname)):
            return origin
    except (forms.ValidationError,ValueError):
        pass
    return request.build_absolute_uri('/').rstrip('/')


def local_host(host):
    if host and (host.rstrip('.')=='localhost' or host.rstrip('.').endswith('.localhost')):
        return True
    try:
        address = ip_address(host)
    except ValueError:
        return False
    address = getattr(address,'ipv4_mapped',None) or address
    return address.is_loopback or address.is_unspecified


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def invitations(request,organization_id):
    member=membership_for(request,organization_id);org=member.organization
    if member.role!='owner':
        return HttpResponseForbidden()
    rows=TeamInvitation.objects.filter(organization=org).order_by('-expires')
    data=request.POST; action=data.get('action',''); form=InviteForm(data if action in INVITATION_ACTIONS else None)
    link, error, recipient, message = '', '', '', ''
    origin = invitation_origin(request)
    local_only = local_host(urlsplit(origin).hostname)
    connection = OrganizationMailConnection.objects.filter(organization=org).first()
    mail_ready = outgoing_mail_mode(org,connection)!='link'
    email_available = not local_only and mail_ready
    test_address = (OrganizationSettings.objects.filter(organization=org).values_list('sender_email',flat=True).first()
                    if local_only and mail_ready else '')
    sent=False
    if action:
        try:
            if action=='invite_email' and not email_available:
                if local_only:
                    raise ValueError('Apri SHUB dal suo indirizzo raggiungibile dai destinatari per inviare inviti.')
                raise ValueError('Collega la casella in Posta in uscita per inviare inviti.')
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk);check_owner(member)
                now=timezone.now()
                if action in INVITATION_ACTIONS:
                    values=clean(form);email=values['email'].lower()
                    if Membership.objects.filter(organization=org,user__email__iexact=email).exists():
                        raise ValueError('L’account fa già parte del team. Gestisci il ruolo da Collaboratori e ruoli.')
                    existing=rows.filter(email=email,expires__gt=now,accepted__isnull=True,revoked__isnull=True)
                    if action=='invite_email' and existing.exists():
                        raise ValueError('Esiste già un invito in attesa per questo destinatario. Revocalo per crearne uno nuovo.')
                    existing.update(revoked=now)
                    token=secrets.token_urlsafe(32)
                    row=rows.create(organization=org,email=email,role=values['role'],token_hash=token_digest(token),author=member.user,
                        expires=now+timedelta(days=7))
                    path=reverse('operations-accept',kwargs={'invitation_id':row.pk})
                    link=f'{origin}{path}#{token}'
                    recipient = row.email
                    message = f'{org.name} ti invita a collaborare su SHUB. Il link è valido sette giorni.\n\n{link}'
                elif action=='revoke':
                    row=get_object_or_404(rows,pk=forms.UUIDField().clean(data.get('target')),accepted__isnull=True,revoked__isnull=True)
                    row.revoked=now;row.save(update_fields=['revoked'])
                else:
                    raise ValueError('Operazione non disponibile.')
                actor_audit(member,'invitation.'+('invite' if action in INVITATION_ACTIONS else action),row.pk)
            if action=='invite_email':
                send_organization_mail(org,'invite',recipient,INVITATION_SUBJECT,message)
                actor_audit(member,'invitation.email_sent',row.pk)
                sent=True
            if not link:
                return redirect(request.path)
        except (ValueError,forms.ValidationError) as exc:
            error=str(exc)
    now=timezone.now()
    registry=[(row,'Accettato' if row.accepted else 'Revocato' if row.revoked else 'Scaduto' if row.expires<=now else 'In attesa') for row in rows[:100]]
    return render(request,'core/invitations.html',{'org':org,'form':form,'registry':registry,'link':link,'error':error,
        'sent':sent,'local_only':local_only,'email_available':email_available,'test_address':test_address},
        status=400 if error else 200)


class ActivateForm(forms.Form):
    token=forms.RegexField(r'^[A-Za-z0-9_-]{43}$',widget=forms.HiddenInput)
    password=forms.CharField(label='Password del nuovo account',strip=False,max_length=128,widget=forms.PasswordInput,required=False)
    confirm=forms.CharField(label='Ripeti password',strip=False,max_length=128,widget=forms.PasswordInput,required=False)


@never_cache
@require_http_methods(['GET','POST'])
def accept_invitation(request,invitation_id):
    error=''; form=ActivateForm(request.POST or None)
    if request.method=='POST':
        try:
            values=clean(form)
            with transaction.atomic():
                invite=get_object_or_404(TeamInvitation.objects.select_for_update(),pk=invitation_id)
                if (invite.revoked or invite.accepted or invite.expires<=timezone.now()
                        or not constant_time_compare(token_digest(values['token']),invite.token_hash)):
                    raise ValueError('Invito scaduto o non disponibile.')
                accounts=get_user_model().objects.filter(email__iexact=invite.email)
                if request.user.is_authenticated:
                    user=request.user
                    if user.email.casefold()!=invite.email or not user.is_active or user.is_staff or user.is_superuser:
                        raise ValueError('Accedi con l’account destinatario prima di accettare.')
                else:
                    if accounts.exists():
                        raise ValueError('Accedi prima con l’account destinatario, poi riapri il link.')
                    if not values['password'] or values['password']!=values['confirm']:
                        raise ValueError('Le due password devono coincidere.')
                    user=get_user_model()(username=invite.email,email=invite.email)
                    password_validation.validate_password(values['password'],user)
                    user.set_password(values['password']);user.save()
                if Membership.objects.filter(organization=invite.organization,user=user).exists():
                    raise ValueError('L’account è già associato. Contatta il responsabile.')
                Membership.objects.create(organization=invite.organization,user=user,role=invite.role)
                invite.accepted=timezone.now();invite.save(update_fields=['accepted'])
                AuditEvent.objects.create(organization=invite.organization,actor=user,action='invitation.accepted',target=str(invite.pk))
            login(request,user,backend='django.contrib.auth.backends.ModelBackend')
            return redirect('/')
        except (ValueError,forms.ValidationError,IntegrityError,Http404) as exc:
            error='Invito non disponibile.' if isinstance(exc,(Http404,IntegrityError)) else str(exc)
    response=render(request,'core/accept_invitation.html',{'form':form,'error':error},status=400 if error else 200)
    response['Referrer-Policy']='no-referrer'
    return response


class RecurrenceForm(forms.ModelForm):
    class Meta:
        model=RecurringTask
        fields=['title','starts','interval','reminder_days','owner']
        labels={'title':'Attività ricorrente','starts':'Prima scadenza','interval':'Ripetizione',
                'reminder_days':'Preavviso in giorni','owner':'Responsabile operativo'}
        widgets={'starts':DATE}

    def __init__(self,*args,org,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields['owner'].queryset=Membership.objects.filter(organization=org,active=True,user__is_active=True,role__in=('owner','editor')).select_related('user')
        self.fields['owner'].label_from_instance=lambda m:m.user.get_username()
        self.fields['reminder_days'].max_value=90
        self.fields['reminder_days'].min_value=0


def next_occurrence(rule):
    complete={item.due for item in rule.completions.all()}
    index=0
    while True:
        day=shift_month(rule.starts,index*rule.interval)
        if day not in complete:
            return day
        index+=1


def active_rules(org):
    return RecurringTask.objects.filter(organization_id=org).select_related('owner__user').prefetch_related('completions')


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def recurring(request,organization_id):
    member=membership_for(request,organization_id);org=member.organization;owner=member.role=='owner'
    action=request.POST.get('action','');error='';form=RecurrenceForm(request.POST if action=='create' else None,org=org)
    if request.method=='POST' and (member.role=='viewer' or (action!='complete' and not owner)):
        return HttpResponseForbidden()
    if action:
        try:
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk)
                if action!='complete':
                    check_owner(member)
                if action=='create':
                    values=clean(form)
                    if not 2000<=values['starts'].year<=2099:
                        raise ValueError('Anno della prima scadenza non valido.')
                    row=form.save(commit=False);row.organization=org;row.save()
                else:
                    row=get_object_or_404(active_rules(org.pk),pk=forms.IntegerField(min_value=1).clean(request.POST.get('target')))
                    if action=='complete' and row.active:
                        if not owner and row.owner_id!=member.pk:
                            return HttpResponseForbidden()
                        due=forms.DateField().clean(request.POST.get('due'))
                        if due!=next_occurrence(row) or due-timezone.localdate()>timedelta(days=row.reminder_days):
                            raise ValueError('La prossima occorrenza è cambiata o è ancora fuori dal periodo di preavviso.')
                        result=forms.CharField(max_length=300).clean(request.POST.get('outcome'))
                        RecurrenceCompletion.objects.create(rule=row,due=due,outcome=result,author=member.user)
                    elif action=='pause' and row.active:
                        row.active=False;row.save(update_fields=['active'])
                    elif action=='resume' and not row.active:
                        row.active=True;row.save(update_fields=['active'])
                    else:
                        raise ValueError('Operazione non disponibile.')
                actor_audit(member,'recurrence.'+action,row.pk)
            return redirect(request.path)
        except (ValueError,forms.ValidationError,IntegrityError) as exc:
            error='Occorrenza già registrata.' if isinstance(exc,IntegrityError) else str(exc)
    today=timezone.localdate()
    rows=[]
    for row in active_rules(org.pk).order_by('title','pk'):
        due=next_occurrence(row)
        rows.append((row,due,row.active and due<=today+timedelta(days=row.reminder_days),owner or row.owner_id==member.pk))
    return render(request,'core/recurring.html',{'org':org,'owner':owner,'form':form,'rows':rows,'error':error},status=400 if error else 200)


def operational_rows(org):
    today=timezone.localdate()
    base=f'/organizations/{org}/'
    entries=[]
    for item in Assembly.objects.filter(organization_id=org,serial__isnull=True).select_related('body'):
        title=f'{item.body.name} · {item.title}' if item.body else item.title
        entries.append((f'assembly-{item.pk}',title,timezone.localtime(item.starts).date(),f'assemblee/{item.pk}/','Convocazione e verbale',7,None))
    for item in GovernanceMandate.objects.filter(body__organization_id=org,expires__isnull=False,ended__isnull=True):
        entries.append((f'mandate-{item.pk}',f'Scadenza mandato · {item.role} · {item.name}',item.expires,
            f'organi/{item.body_id}/','Verifica della carica',30,None))
    for item in GovernanceChange.objects.filter(mandate__body__organization_id=org,due__isnull=False).select_related(
        'mandate'
    ).prefetch_related('receipts'):
        last=max(item.receipts.all(),key=lambda receipt:receipt.pk,default=None)
        if last and last.status in ('sent','accepted'):
            continue
        phase='Integrazione della variazione' if last else 'Variazione da trasmettere'
        entries.append((f'governance-{item.pk}',f'RUNTS · {item.get_kind_display()} · {item.mandate.role}',
            item.due,f'organi/{item.mandate.body_id}/variazioni/{item.pk}/',phase,10,None))
    for item in VolunteerShift.objects.filter(volunteer__organization_id=org,outcome='planned').select_related('volunteer'):
        entries.append((f'shift-{item.pk}',f'{item.activity} · {item.volunteer.name}',timezone.localtime(item.starts).date(),f'turni/?turno={item.pk}','Esito del turno',2,None))
    for item in EmploymentAgreement.objects.filter(organization_id=org,ends__gte=today):
        entries.append((f'contract-{item.pk}',f'Scadenza contratto · {item.name}',item.ends,f'presenze/{item.pk}/','Fine del rapporto',30,None))
    for rule in active_rules(org).filter(active=True):
        due=next_occurrence(rule)
        entries.append((f'recurrence-{rule.pk}-{due}',rule.title,due,'promemoria/','Occorrenza ricorrente',rule.reminder_days,rule.owner))
    return [dict(key=f'operations:{key}',kind='operations',title=title,due=str(due),url=base+path,
                  phase=phase,reference='',state='open',amount=None,direction='',notify=due<=today+timedelta(days=lead),
                  source_assignee=assigned)
            for key,title,due,path,phase,lead,assigned in entries]


@never_cache
@session_required
@require_GET
def notices(request,organization_id):
    member=membership_for(request,organization_id)
    from .models import AgendaFollowup
    rows=operational_rows(organization_id)
    overrides=dict(AgendaFollowup.objects.filter(organization_id=organization_id,assignee__isnull=False).values_list('key','assignee_id'))
    visible=[]
    for row in sorted(rows,key=lambda r:(r['due'],r['key'])):
        source=row['source_assignee']
        assignee=overrides.get(row['key'],source.pk if source else None)
        if row['notify'] and (assignee==member.pk or assignee is None and member.role=='owner'):
            visible.append({k:row[k] for k in ('title','due','url')})
    return JsonResponse({'items':visible[:12],'count':len(visible)})
