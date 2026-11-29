import re
from collections import Counter
from subprocess import TimeoutExpired

from django import forms
from django.core.paginator import Paginator
from django.db import IntegrityError, transaction
from django.db.models import Q
from django.http import Http404, HttpResponseForbidden
from django.shortcuts import get_object_or_404, redirect, render
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods

from .access import membership_for, session_required
from .closing_adjustments import check_owner
from .finance import binding, execute
from .fiscal import clean
from .heritage import editor
from .member_operations import DATE, actor_audit, documents, register
from .models import Contact, ContactInteraction, ContactPermission, CulturalProject, Organization, Volunteer
from .sdi import bytes_from_archive

CLASSIFICATIONS = [('','Seleziona'), *[(label,label) for label in (
    'Associazione','Fondazione','Comune','Regione','Ministero o Soprintendenza','Scuola','Università','Museo',
    'Biblioteca','Diocesi','Sponsor','Giornalista','Artista','Ricercatore','Guida','Professionista','Pubblico','Altro',
)]]


class ContactForm(forms.ModelForm):
    tax_code=forms.RegexField(r'^(?:[0-9]{11}|[A-Za-z0-9]{16})$',required=False,label='Codice fiscale')
    category=forms.ChoiceField(choices=CLASSIFICATIONS,required=False,label='Categoria')
    participant_reference=forms.RegexField(r'^[A-Za-z0-9._-]{1,40}$',required=False,label='Codice già usato per le iscrizioni')

    class Meta:
        model=Contact
        fields=('kind','name','category','email','phone','tax_code','participant_reference','notes')
        labels={'kind':'Tipo','name':'Nome o denominazione','phone':'Telefono','notes':'Note interne'}
        widgets={'notes':forms.Textarea(attrs={'rows':3})}

    def clean_email(self):
        return self.cleaned_data['email'].casefold()

    def clean_tax_code(self):
        value=self.cleaned_data['tax_code'].upper()
        if self.instance.pk and (self.instance.member_number or self.instance.volunteer_id) and value!=self.instance.tax_code:
            raise forms.ValidationError('Il codice fiscale è collegato a un registro dell’ente.')
        return value

    def clean_participant_reference(self):
        value=self.cleaned_data['participant_reference'].upper()
        if value.startswith('CRM-') and value!=self.instance.booking_reference:
            raise forms.ValidationError('Il prefisso CRM- è riservato ai codici generati da SHUB.')
        return value


class WithDocument:
    def set_documents(self,org):
        self.fields['document'].queryset=documents(org)
        self.fields['document'].label_from_instance=lambda row:f'{row.document.title} · {row.original_name}'


class InteractionForm(WithDocument,forms.ModelForm):
    class Meta:
        model=ContactInteraction
        fields=('kind','title','day','related','project','document','note','due')
        labels={'kind':'Tipo','title':'Oggetto','day':'Data','related':'Contatto collegato','project':'Progetto',
                'document':'Allegato in archivio','note':'Dettagli','due':'Prossima azione entro'}
        widgets={'day':DATE,'due':DATE,'note':forms.Textarea(attrs={'rows':3})}

    def __init__(self,*args,contact,**kwargs):
        super().__init__(*args,**kwargs)
        org=contact.organization_id
        self.set_documents(org)
        self.fields['document'].widget.attrs['data-document-profile']='interaction'
        self.fields['related'].queryset=Contact.objects.filter(organization_id=org).exclude(pk=contact.pk).order_by('name')
        self.fields['related'].label_from_instance=lambda row:row.name
        self.fields['project'].queryset=CulturalProject.objects.filter(organization_id=org).order_by('title')
        self.fields['project'].label_from_instance=lambda row:row.title
        self.initial.setdefault('day',timezone.localdate())

    def clean(self):
        values=super().clean()
        day,due=values.get('day'),values.get('due')
        if day and (day>timezone.localdate() or due and due<day):
            raise forms.ValidationError('Verifica la data del contatto e la scadenza della prossima azione.')
        return values


class PermissionForm(WithDocument,forms.ModelForm):
    granted=forms.TypedChoiceField(choices=[('yes','Espresso'),('no','Revocato o negato')],
        coerce=lambda value:value=='yes',label='Consenso')

    class Meta:
        model=ContactPermission
        fields=('purpose','granted','effective','reference','document')
        labels={'purpose':'Finalità','effective':'Data del riscontro','reference':'Come è stato raccolto','document':'Prova in archivio'}
        widgets={'effective':DATE}

    def __init__(self,*args,contact,**kwargs):
        super().__init__(*args,**kwargs)
        self.set_documents(contact.organization_id)
        self.fields['document'].widget.attrs['data-document-profile']='consent'
        self.initial.setdefault('effective',timezone.localdate())

    def clean_effective(self):
        day=self.cleaned_data['effective']
        if day>timezone.localdate():
            raise forms.ValidationError('Indica una data effettiva.')
        return day


class DoneForm(forms.Form):
    outcome=forms.CharField(max_length=500,label='Esito dell’attività')


def native_contacts(member, action):
    if action=='members':
        people=register(member)['members']
        return [(row['name'],row['tax'],'member_number',int(row['id'])) for row in people]
    people=Volunteer.objects.filter(organization_id=member.organization_id).values_list('name','tax_code','pk')
    return [(name,tax,'volunteer_id',pk) for name,tax,pk in people]


def adopt_native(member, sources):
    contacts=Contact.objects.filter(organization_id=member.organization_id)
    tax_codes=Counter(str(tax or '').strip().upper() for _,tax,_,_ in sources)
    already={field:dict(contacts.exclude(**{field:None}).values_list(field,'pk'))
             for field in ('member_number','volunteer_id')}
    known={row.tax_code:row for row in contacts.exclude(tax_code='')}
    result=Counter()
    for name,tax,field,source_id in sources:
        tax=str(tax or '').strip().upper()
        if source_id in already[field]:
            result['same']+=1
            continue
        if tax_codes[tax]!=1 or not re.fullmatch(r'[0-9]{11}|[A-Z0-9]{16}',tax):
            result['skipped']+=1
            continue
        contact=known.get(tax)
        if contact and getattr(contact,field):
            result['skipped']+=1
            continue
        if contact:
            setattr(contact,field,source_id)
            contact.revision+=1
            contact.save(update_fields=[field,'revision'])
            result['linked']+=1
        else:
            contacts.create(organization_id=member.organization_id,name=name or tax,tax_code=tax,
                kind='entity' if len(tax)==11 else 'person',**{field:source_id})
            result['new']+=1
    return result


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def crm(request, organization_id, contact_id=None):
    member=membership_for(request,organization_id)
    org=member.organization
    scope=Contact.objects.filter(organization=org)
    contact=get_object_or_404(scope,pk=contact_id) if contact_id else None
    editable=member.role in ('owner','editor')
    action=request.POST.get('action','')
    error=''
    feedback_key=f'crm-import:{org.pk}'
    counts=None
    edit=ContactForm(request.POST if action=='save' else None,instance=contact)
    interaction=InteractionForm(request.POST if action=='interaction' else None,contact=contact,auto_id='contact_log_%s') if contact else None
    permission=PermissionForm(request.POST if action=='permission' else None,contact=contact,auto_id='contact_consent_%s') if contact else None
    if request.method=='POST':
        if not editable or action in ('members','volunteers','permission') and member.role!='owner':
            return HttpResponseForbidden()
        try:
            sources=native_contacts(member,action) if action in ('members','volunteers') else []
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk)
                if not editor(member):
                    return HttpResponseForbidden()
                if action in ('members','volunteers','permission'):
                    check_owner(member)
                if action=='save':
                    if contact:
                        contact.refresh_from_db()
                        if request.POST.get('revision')!=str(contact.revision):
                            raise ValueError('Il contatto è stato aggiornato. Ricarica la scheda.')
                    clean(edit)
                    contact=edit.save(commit=False)
                    contact.organization=org
                    contact.revision+=1
                    contact.save()
                    target=contact.pk
                elif not contact and action in ('members','volunteers'):
                    counts=adopt_native(member,sources)
                    target=org.pk
                elif contact and action in ('interaction','permission'):
                    form=interaction if action=='interaction' else permission
                    values=clean(form)
                    if values['document']:
                        bytes_from_archive(values['document'],values['document'].size)
                    if action=='permission':
                        latest=contact.permissions.filter(purpose=values['purpose']).order_by('-effective','-pk').first()
                        if latest and values['effective']<latest.effective:
                            raise ValueError('La data precede l’ultimo riscontro per questa finalità.')
                    entry=form.save(commit=False)
                    entry.contact=contact
                    entry.author=member.user
                    entry.save()
                    target=entry.pk
                elif contact and action=='done':
                    identifier=forms.IntegerField(min_value=1,max_value=2**63-1).clean(request.POST.get('task'))
                    task=get_object_or_404(contact.interactions,pk=identifier,due__isnull=False,completed__isnull=True)
                    task.outcome=clean(DoneForm(request.POST))['outcome']
                    task.completed=timezone.localdate()
                    task.save(update_fields=['outcome','completed'])
                    target=task.pk
                else:
                    raise ValueError('Operazione non disponibile.')
                actor_audit(member,'crm.'+action,target)
            if counts is not None:
                request.session[feedback_key]=(f"{counts['new']} nuovi contatti, {counts['linked']} collegati, "
                    f"{counts['same']} già presenti, {counts['skipped']} da verificare.")
            return redirect('crm-contact',org.pk,contact.pk) if contact else redirect('crm',org.pk)
        except IntegrityError:
            error='Email, codice fiscale o riferimento di iscrizione già associati a un altro contatto.'
        except (ValueError,forms.ValidationError,OSError,TimeoutExpired,Http404) as exc:
            error=str(exc) or 'Fonte o attività non disponibile.'
    search=request.GET.get('q','').strip()[:150]
    category=request.GET.get('category','')[:40]
    list_scope=scope
    if search:
        list_scope=list_scope.filter(Q(name__icontains=search)|Q(email__icontains=search)|Q(tax_code__iexact=search))
    if category:
        list_scope=list_scope.filter(category=category)
    bookings=None
    if contact:
        try:
            bookings=execute(binding(org.pk),{'action':'crm_bookings','reference':contact.booking_reference,
                'actor':member.user.get_username()[:20]})
        except (Http404,ValueError,OSError,TimeoutExpired):
            pass
    current_permissions={}
    if contact:
        for entry in contact.permissions.order_by('-effective','-pk'):
            current_permissions.setdefault(entry.purpose,entry)
    return render(request,'core/crm.html',{'org':org,'contact':contact,'owner':member.role=='owner','editable':editable,
        'edit':edit,'interaction':interaction,'permission':permission,'error':error,'action':action,'q':search,
        'feedback':request.session.pop(feedback_key,'') if request.method=='GET' and not contact else '',
        'category':category,'classifications':CLASSIFICATIONS,'bookings':bookings,
        'current_permissions':current_permissions.values(),'page':Paginator(list_scope.order_by('name','pk'),40).get_page(request.GET.get('page')),
        'interactions':contact.interactions.select_related('related','project','document','author').order_by('-day','-pk')[:100] if contact else [],
        'incoming':contact.incoming.select_related('contact','project').order_by('-day','-pk')[:50] if contact else [],
        'permission_history':contact.permissions.select_related('document','author').order_by('-effective','-pk')[:100] if contact else []},
        status=400 if error else 200)
