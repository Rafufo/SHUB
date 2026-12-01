import csv
from datetime import timedelta

from django import forms
from django.db import IntegrityError, transaction
from django.db.models import Q
from django.http import Http404, HttpResponse, HttpResponseForbidden
from django.shortcuts import get_object_or_404, redirect, render
from django.urls import reverse
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods

from .access import membership_for, session_required
from .agenda import csv_cell
from .annual_projection import fingerprint
from .closing_adjustments import check_owner
from .fiscal import clean
from .member_operations import DATE, actor_audit, documents
from .models import AssemblyResolution, GovernanceBody, GovernanceChange, GovernanceMandate, GovernanceReceipt, Organization
from .sdi import bytes_from_archive


PERSONAL_FIELDS=('birth_date','birthplace','domicile','citizenship')


def active_mandates(query, day):
    return query.filter(starts__lte=day).filter(Q(expires__isnull=True)|Q(expires__gte=day)).filter(
        Q(ended__isnull=True)|Q(ended__gt=day)
    )


def checked_minutes(resolution):
    meeting=resolution.assembly
    data=meeting.snapshot
    if not meeting.serial or fingerprint(data)!=meeting.digest:
        return None
    return next((row for row in data.get('motions',[]) if row['id']==resolution.pk and row['passed']),None)


class BodyForm(forms.ModelForm):
    class Meta:
        model=GovernanceBody
        fields=('name','kind','statute')
        labels={'name':'Nome dell’organo','kind':'Funzione','statute':'Riferimento statutario'}


class EvidenceForm(forms.Form):
    resolution=forms.ModelChoiceField(queryset=None,required=False,label='Delibera approvata nel libro sociale')
    act=forms.ModelChoiceField(queryset=None,required=False,label='Atto esterno in archivio')
    reason=forms.CharField(max_length=300,label='Estremi e oggetto dell’atto')
    runts=forms.BooleanField(required=False,label='La variazione va comunicata al RUNTS')
    notified=forms.DateField(required=False,widget=DATE,label='Data della notizia della nomina (amministratori)')
    confirmed=forms.BooleanField(label='Confermo l’atto, la decorrenza e la verifica della comunicazione al RUNTS.')

    def __init__(self,*args,org,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields['act'].queryset=documents(org)
        self.fields['act'].widget.attrs['data-document-profile']='mandate_end' if 'effective' in self.fields else 'mandate'
        self.fields['act'].label_from_instance=lambda item: f'{item.document.title} · {item.original_name}'
        resolutions=AssemblyResolution.objects.filter(assembly__organization=org,assembly__serial__isnull=False).select_related(
            'assembly','assembly__body'
        ).order_by('-assembly__starts','pk')
        self.fields['resolution'].queryset=resolutions
        self.fields['resolution'].widget=forms.Select(choices=[
            ('','Seleziona'),*((m.pk,f'{m.assembly.title} n. {m.assembly.serial} · {snapshot["title"]}')
            for m in resolutions if (snapshot:=checked_minutes(m)))
        ])

    def clean(self):
        values=super().clean()
        if self.errors:
            return values
        motion,act=values['resolution'],values['act']
        if bool(motion)==bool(act):
            raise forms.ValidationError('Seleziona una delibera del libro sociale oppure l’atto esterno.')
        if motion and checked_minutes(motion) is None:
            raise forms.ValidationError('Serve una delibera approvata che risulti in un verbale integro.')
        if act:
            bytes_from_archive(act,act.size)
        return values


class MandateForm(EvidenceForm):
    name=forms.CharField(max_length=160,label='Nome e cognome')
    tax_code=forms.RegexField(r'^[a-zA-Z0-9]{16}$|^[0-9]{11}$',label='Codice fiscale')
    role=forms.CharField(max_length=120,label='Carica')
    votes=forms.BooleanField(initial=True,required=False,label='Ha diritto di voto nell’organo')
    representation=forms.ChoiceField(choices=GovernanceMandate._meta.get_field('representation').choices,label='Rappresentanza')
    powers=forms.CharField(max_length=500,required=False,label='Poteri e limitazioni')
    starts=forms.DateField(widget=DATE,label='Decorrenza')
    expires=forms.DateField(widget=DATE,required=False,label='Ultimo giorno del mandato, se stabilito')
    birth_date=forms.DateField(widget=DATE,required=False,label='Data di nascita')
    birthplace=forms.CharField(max_length=150,required=False,label='Luogo di nascita')
    domicile=forms.CharField(max_length=240,required=False,label='Domicilio')
    citizenship=forms.CharField(max_length=90,required=False,label='Cittadinanza')
    field_order=('name','tax_code','role','votes','representation','powers','starts','expires',*PERSONAL_FIELDS)

    def clean_tax_code(self):
        return self.cleaned_data['tax_code'].upper()

    def clean(self):
        values=super().clean()
        if self.errors:
            return values
        if values['expires'] and values['expires']<values['starts']:
            self.add_error('expires','La scadenza precede la decorrenza.')
        if values['birth_date'] and values['birth_date']>=values['starts']:
            self.add_error('birth_date','La data di nascita deve precedere la carica.')
        if values['runts'] and any(not values[field] for field in PERSONAL_FIELDS):
            raise forms.ValidationError('Completa nascita, domicilio e cittadinanza per il prospetto RUNTS.')
        return values


class EndForm(EvidenceForm):
    effective=forms.DateField(widget=DATE,label='Primo giorno senza la carica')

    def __init__(self,*args,**kwargs):
        super().__init__(*args,**kwargs)
        del self.fields['notified']
        self.order_fields(('effective','reason','resolution','act','runts','confirmed'))


class ReceiptForm(forms.Form):
    status=forms.ChoiceField(choices=GovernanceReceipt._meta.get_field('status').choices,label='Stato dal portale')
    date=forms.DateField(widget=DATE,label='Data del riscontro')
    protocol=forms.CharField(max_length=120,label='Protocollo o identificativo')
    note=forms.CharField(max_length=500,required=False,label='Richiesta di integrazione o motivo del rigetto')
    document=forms.ModelChoiceField(queryset=None,label='Riscontro del portale in archivio')

    def __init__(self,*args,org,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields['document'].queryset=documents(org)
        self.fields['document'].widget.attrs['data-document-profile']='fiscal_receipt'
        self.fields['document'].label_from_instance=lambda item: f'{item.document.title} · {item.original_name}'


def create_change(member, mandate, kind, effective, values):
    today=timezone.localdate()
    motion=values['resolution']
    if effective>today or motion and effective<timezone.localtime(motion.assembly.starts).date():
        raise ValueError('La decorrenza deve essere effettiva e coerente con la delibera.')
    notified=values.get('notified')
    if notified and (mandate.body.kind!='board' or notified>today or motion and notified<timezone.localtime(motion.assembly.starts).date()):
        raise ValueError('Verifica la data di notizia della nomina.')
    if values['runts'] and kind=='appoint' and mandate.body.kind=='board' and notified is None:
        raise ValueError('Indica quando l’amministratore ha ricevuto notizia della nomina.')
    due=(notified or effective)+timedelta(days=30) if values['runts'] else None
    return GovernanceChange.objects.create(mandate=mandate,kind=kind,effective=effective,notified=notified,
        resolution=motion,act=values['act'],reason=values['reason'],due=due,author=member.user)


def record_receipt(member, change, values):
    last=change.receipts.order_by('-pk').first()
    transitions={None:('sent',),'sent':('accepted','rejected'),'rejected':('sent',)}
    if not change.due or values['status'] not in transitions.get(last.status if last else None,()):
        raise ValueError('Stato della variazione cambiato o passaggio non disponibile.')
    earliest=last.date if last else change.notified or change.effective
    if not earliest<=values['date']<=timezone.localdate():
        raise ValueError('Verifica la cronologia del riscontro.')
    if values['status']=='rejected' and not values['note']:
        raise ValueError('Indica l’integrazione richiesta o la motivazione del rigetto.')
    document=values['document']
    if change.receipts.filter(status=values['status'],document=document).exists():
        raise ValueError('Riscontro già registrato.')
    bytes_from_archive(document,document.size)
    return GovernanceReceipt.objects.create(change=change,author=member.user,**values)


def variation_csv(change):
    mandate=change.mandate
    response=HttpResponse('\ufeff',content_type='text/csv; charset=utf-8')
    response['Content-Disposition']=f'attachment; filename="variazione-carica-{change.pk}.csv"'
    writer=csv.writer(response,delimiter=';')
    writer.writerow(['Ente','Variazione','Decorrenza','Organo','Carica','Nome e cognome','Codice fiscale',
        'Data di nascita','Luogo di nascita','Domicilio','Cittadinanza','Rappresentanza','Poteri e limitazioni',
        'Notizia della nomina','Termine','Estremi dell’atto'])
    writer.writerow(map(csv_cell,[mandate.body.organization.name,change.get_kind_display(),change.effective,
        mandate.body.name,mandate.role,mandate.name,mandate.tax_code,mandate.birth_date,mandate.birthplace,
        mandate.domicile,mandate.citizenship,mandate.get_representation_display(),mandate.powers,change.notified,change.due,change.reason]))
    return response


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def governance(request, organization_id, body_id=None, change_id=None):
    member=membership_for(request,organization_id)
    org=member.organization
    owner=member.role=='owner'
    if request.method=='POST' and not owner:
        return HttpResponseForbidden()
    bodies=GovernanceBody.objects.filter(organization=org).order_by('name')
    body=get_object_or_404(bodies,pk=body_id) if body_id is not None else None
    mandate_rows=GovernanceMandate.objects.filter(body=body).order_by('-starts','name') if body else GovernanceMandate.objects.none()
    changes=GovernanceChange.objects.filter(mandate__body=body).select_related('mandate','resolution__assembly','act')
    change=get_object_or_404(changes,pk=change_id,due__isnull=False) if change_id is not None else None
    if change and request.method=='GET' and request.GET.get('export')=='csv':
        if not owner:
            return HttpResponseForbidden()
        return variation_csv(change)
    action=request.POST.get('action')
    form=None
    error=''
    today=timezone.localdate()
    def action_form(data=None):
        if change:
            return ReceiptForm(data,org=org)
        if action=='end':
            return EndForm(data,org=org)
        if body:
            return MandateForm(data,org=org)
        return BodyForm(data)

    if request.method=='POST':
        form=action_form(request.POST)
        try:
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk)
                check_owner(member)
                valid={'receipt'} if change else {'appoint','end'} if body else {'body'}
                if action not in valid:
                    raise ValueError('Operazione non disponibile.')
                values=clean(form)
                if action=='body':
                    item=GovernanceBody.objects.create(organization=org,**values)
                    target=item.pk
                    destination=reverse('governance-body',args=(org.pk,item.pk))
                elif action=='receipt':
                    target=record_receipt(member,change,values).pk
                    destination=request.path
                elif action=='appoint':
                    prior=mandate_rows.filter(tax_code=values['tax_code']).filter(
                        Q(expires__isnull=True)|Q(expires__gte=values['starts'])
                    ).filter(Q(ended__isnull=True)|Q(ended__gt=values['starts']))
                    if values['expires']:
                        prior=prior.filter(starts__lte=values['expires'])
                    if prior.exists():
                        raise ValueError('Esiste già un mandato sovrapposto per questa persona nell’organo.')
                    fields=('name','tax_code','role','representation','powers','votes','starts','expires',*PERSONAL_FIELDS)
                    item=GovernanceMandate.objects.create(body=body,author=member.user,**{key:values[key] for key in fields})
                    event=create_change(member,item,'appoint',item.starts,values)
                    target=event.pk
                    destination=reverse('governance-change',args=(org.pk,body.pk,event.pk)) if event.due else request.path
                else:
                    identifier=forms.IntegerField(min_value=1,max_value=2**63-1).clean(request.POST.get('mandate'))
                    item=get_object_or_404(mandate_rows,pk=identifier)
                    if item.ended or values['effective']<=item.starts:
                        raise ValueError('Cessazione già registrata o data incoerente con la nomina.')
                    event=create_change(member,item,'end',values['effective'],values)
                    item.ended=event.effective
                    item.save(update_fields=['ended'])
                    target=event.pk
                    destination=reverse('governance-change',args=(org.pk,body.pk,event.pk)) if event.due else request.path
                actor_audit(member,'governance.'+action,target)
            return redirect(destination)
        except IntegrityError:
            error='L’organo o la variazione risulta già registrata.'
        except (ValueError,forms.ValidationError) as exc:
            error=str(exc)
    if form is None and owner:
        form=action_form()
    end=EndForm(org=org,auto_id='end_%s') if owner and body and not change and action!='end' else None
    if action=='end' and body and not change:
        form.auto_id='end_%s'
        form,end=MandateForm(org=org),form
    receipts=change.receipts.select_related('document').order_by('pk') if change else []
    transitions=changes.order_by('-effective','-pk').prefetch_related('receipts') if body and not change else []
    for event in transitions:
        event.last=max(event.receipts.all(),key=lambda receipt:receipt.pk,default=None)
    active_ids=set(active_mandates(mandate_rows,today).values_list('pk',flat=True))
    return render(request,'core/governance.html',{'org':org,'owner':owner,'bodies':bodies,'body':body,'change':change,
        'transitions':transitions,'mandates':mandate_rows,'active_ids':active_ids,'receipts':receipts,
        'form':form,'end':end,'error':error,'action':action},status=400 if error else 200)
