import csv
import re
from collections import Counter

from django import forms
from django.db import IntegrityError, transaction
from django.db.models import Q
from django.db.models.functions import Lower
from django.http import Http404, HttpResponseForbidden
from django.shortcuts import get_object_or_404, redirect, render
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods

from .access import membership_for, session_required
from .annual_projection import fingerprint
from .closing_adjustments import check_owner
from .connector_sources import canonical_site, check_rows, drive_rows, from_csv, site_rows
from .crm_models import ConnectorBatch, ConnectorLink, ConnectorProvider, Contact
from .fiscal import clean
from .heritage_models import HeritageRecord, HeritageSite
from .member_operations import actor_audit
from .models import Organization

CONTACT_PROVIDERS=('woo','contacts')
LABELS={'new':'Da creare','link':'Collega al contatto esistente','update':'Aggiorna la bozza',
        'refresh':'Aggiorna il riferimento esterno','same':'Già acquisito','conflict':'Da verificare'}


class CsvForm(forms.Form):
    namespace=forms.SlugField(max_length=90,label='Codice della sorgente o collezione',
        help_text='Riutilizza lo stesso codice per i lotti della stessa sorgente.')
    upload=forms.FileField(label='Esportazione CSV',widget=forms.FileInput(attrs={'accept':'.csv,text/csv'}))

    def clean_namespace(self):
        return self.cleaned_data['namespace'].lower()


class PageForm(forms.Form):
    size=forms.IntegerField(min_value=1,max_value=100,initial=100,label='Elementi per pagina')
    secret=forms.CharField(max_length=4096,widget=forms.PasswordInput(attrs={'autocomplete':'off'}),label='Credenziale di lettura')

    def clean_secret(self):
        value=self.cleaned_data['secret']
        if value and re.search(r'[\x00-\x1f\x7f]',value):
            raise forms.ValidationError('Credenziale non valida.')
        return value


class DriveForm(PageForm):
    folder=forms.RegexField(r'^[A-Za-z0-9_-]{3,200}$',label='ID cartella Drive')
    cursor=forms.CharField(max_length=1400,required=False,label='Token della pagina successiva')
    field_order=('folder','size','cursor','secret')

    def clean_secret(self):
        value=super().clean_secret()
        if not re.fullmatch(r'[A-Za-z0-9._~+/-]+=*',value):
            raise forms.ValidationError('Token OAuth non valido.')
        return value


class SiteForm(PageForm):
    site=forms.URLField(max_length=260,assume_scheme='https',label='Indirizzo HTTPS del sito')
    page=forms.IntegerField(min_value=1,max_value=100000,initial=1,label='Pagina da leggere')
    user=forms.CharField(max_length=200,label='Utente o chiave del servizio')
    field_order=('site','collection','page','size','user','secret')

    def clean_site(self):
        try:
            return canonical_site(self.cleaned_data['site'])
        except (ValueError,UnicodeError) as exc:
            raise forms.ValidationError('Indica l’indirizzo HTTPS principale del sito.') from exc

    def clean_user(self):
        user=self.cleaned_data['user']
        if ':' in user or re.search(r'[\x00-\x1f\x7f]',user):
            raise forms.ValidationError('Nome utente o chiave non validi.')
        return user


class WordPressForm(SiteForm):
    collection=forms.ChoiceField(choices=[('posts','Articoli'),('pages','Pagine')],label='Contenuti pubblicati')

    def __init__(self,*args,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields['user'].required=self.fields['secret'].required=False
        self.fields['user'].label='Account WordPress (facoltativo)'
        self.fields['secret'].label='Application Password (facoltativa)'

    def clean(self):
        data=super().clean()
        if bool(data.get('user'))!=bool(data.get('secret')):
            raise forms.ValidationError('Usa insieme utente e Application Password.')
        return data


FORMS={'libib':CsvForm,'contacts':CsvForm,'drive':DriveForm,'wordpress':WordPressForm,'woo':SiteForm}


def read_source(provider,data):
    if provider in ('libib','contacts'):
        return data['namespace'],check_rows(from_csv(provider,data['upload'])),'',{}
    if provider=='drive':
        rows,cursor=drive_rows(data['folder'],data['secret'],data['cursor'],data['size'])
        return data['folder'],check_rows(rows),cursor,{'size':data['size']}
    collection=data.get('collection','customers')
    rows,cursor=site_rows(provider,data['site'],collection,data['page'],data['size'],data['user'],data['secret'])
    return data['site'],check_rows(rows),cursor,{'size':data['size'],'collection':collection}


def record_values(record,data):
    return {field:getattr(record,field) for field in data}


def inventory_code(batch,row):
    return f"{batch.provider.upper()}-{fingerprint([batch.namespace,row['id']])[:26]}"


def plan(batch):
    refs=ConnectorLink.objects.filter(organization_id=batch.organization_id,provider=batch.provider,
        namespace=batch.namespace,external_id__in=[row['id'] for row in batch.rows]).select_related('contact','record')
    refs={ref.external_id:ref for ref in refs}
    crm_batch=batch.provider in CONTACT_PROVIDERS
    emails={}
    taxes={}
    collisions=Counter()
    site=None
    occupied=set()
    if crm_batch:
        addresses={row['data']['email'] for row in batch.rows if row['data']['email']}
        codes={row['data']['tax_code'] for row in batch.rows if row['data']['tax_code']}
        contacts=Contact.objects.filter(organization_id=batch.organization_id).annotate(
            normalized_email=Lower('email')
        ).filter(Q(normalized_email__in=addresses)|Q(tax_code__in=codes))
        emails={item.email.casefold():item for item in contacts if item.email}
        taxes={item.tax_code:item for item in contacts if item.tax_code}
        collisions=Counter((key,row['data'][key]) for row in batch.rows for key in ('email','tax_code') if row['data'][key])
    else:
        site=HeritageSite.objects.filter(organization_id=batch.organization_id).first()
        if site is None:
            raise ValueError('Configura prima il catalogo Patrimonio dalla scrivania.')
        occupied=set(site.records.annotate(normalized_inventory=Lower('inventory')).filter(
            normalized_inventory__in=[inventory_code(batch,row).lower() for row in batch.rows]
        ).values_list('normalized_inventory',flat=True))
    proposals=[]
    for row in batch.rows:
        ref=refs.get(row['id'])
        data=row['data']
        digest=fingerprint(data)
        target=None
        effect='new'
        reason=''
        revision=''
        if crm_batch:
            email=data['email'];tax=data['tax_code']
            matches={c.pk:c for c in (emails.get(email),taxes.get(tax),ref.contact if ref else None) if c}
            if len(matches)>1 or collisions['email',email]>1 or collisions['tax_code',tax]>1:
                effect,reason='conflict','Più identità condividono email o codice fiscale.'
            elif matches:
                target=next(iter(matches.values()))
                revision=target.revision
                disagreement=(tax and target.tax_code and target.tax_code!=tax) or (
                    not ref and email and target.email and target.email.casefold()!=email
                )
                if disagreement:
                    effect,reason='conflict','I dati identificativi non coincidono con l’anagrafica.'
                elif ref:
                    effect='same' if ref.digest==digest and ref.external_url==row['url'] else 'refresh'
                else:
                    effect='link'
        elif ref:
            target=ref.record
            revision=fingerprint(record_values(target,data))
            if ref.digest==digest:
                effect='same' if ref.external_url==row['url'] else 'refresh'
            elif revision!=ref.digest:
                effect,reason='conflict','La scheda è stata modificata in SHUB. Verifica le due versioni.'
            else:
                effect='update'
        elif inventory_code(batch,row).lower() in occupied:
            effect,reason='conflict','Il codice inventario è già in uso.'
        proposals.append({'row':row,'effect':effect,'label':LABELS[effect],'reason':reason,
            'target':target,'revision':revision,'ref':ref,'digest':digest})
    return site,proposals


def snapshot(site,proposals):
    return fingerprint([site.pk if site else None,[
        (item['row'],item['effect'],item['target'].pk if item['target'] else None,item['revision'],
         item['ref'].digest if item['ref'] else None) for item in proposals
    ]])


def apply_import(batch,member):
    site,proposals=plan(batch)
    if batch.baseline!=snapshot(site,proposals):
        raise ValueError('Dati modificati dopo l’anteprima. Prepara un nuovo lotto.')
    counts=Counter(item['effect'] for item in proposals)
    crm_batch=batch.provider in CONTACT_PROVIDERS
    for item in proposals:
        effect=item['effect']
        if effect in ('same','conflict'):
            continue
        row=item['row'];ref=item['ref'];target=item['target']
        if effect=='new':
            if crm_batch:
                target=Contact.objects.create(organization_id=batch.organization_id,**row['data'])
            else:
                target=HeritageRecord.objects.create(site=site,inventory=inventory_code(batch,row),**row['data'])
        elif effect=='update':
            for field,value in row['data'].items():
                setattr(target,field,value)
            target.revision+=1
            target.review=None
            target.save(update_fields=[*row['data'],'revision','review'])
        if ref:
            ref.digest=item['digest']
            ref.external_url=row['url']
            ref.save(update_fields=['digest','external_url'])
        else:
            field='contact' if crm_batch else 'record'
            ConnectorLink.objects.create(organization_id=batch.organization_id,provider=batch.provider,namespace=batch.namespace,
                external_id=row['id'],external_url=row['url'],digest=item['digest'],**{field:target})
    batch.summary=dict(counts)
    batch.status='applied'
    batch.applied_at=timezone.now()
    batch.applied_by=member.user
    batch.rows=[]
    batch.save(update_fields=['summary','status','applied_at','applied_by','rows'])


def continuation(batch):
    settings=batch.parameters
    if batch.provider=='drive':
        return {'folder':batch.namespace,'cursor':batch.continuation,'size':settings['size']}
    if batch.provider in ('wordpress','woo'):
        return {'site':batch.namespace,'page':batch.continuation,'collection':settings['collection'],'size':settings['size']}
    return {}


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def connectors(request,organization_id,batch_id=None):
    member=membership_for(request,organization_id)
    if member.role!='owner':
        return HttpResponseForbidden()
    org=member.organization
    batches=org.connector_batches.order_by('-created')
    batch=get_object_or_404(batches,pk=batch_id) if batch_id else None
    provider=request.POST.get('provider','')
    action=request.POST.get('action','')
    error=''
    forms_by_provider={}
    if not batch:
        for key,form in FORMS.items():
            bound=action=='read' and key==provider
            forms_by_provider[key]=form(request.POST if bound else None,request.FILES if bound else None,prefix=key)
    if request.method=='POST':
        try:
            check_owner(member)
            if not batch and action=='read' and provider in forms_by_provider:
                values=clean(forms_by_provider[provider])
                if provider not in CONTACT_PROVIDERS and not HeritageSite.objects.filter(organization=org).exists():
                    raise ValueError('Configura prima il catalogo Patrimonio dalla scrivania.')
                namespace,rows,cursor,params=read_source(provider,values)
                if not rows and not cursor:
                    raise ValueError('La pagina o il file non contiene elementi da acquisire.')
                with transaction.atomic():
                    Organization.objects.select_for_update().get(pk=org.pk)
                    check_owner(member)
                    item=ConnectorBatch(organization=org,author=member.user,provider=provider,namespace=namespace,
                        rows=rows,continuation=cursor,parameters=params)
                    site,proposals=plan(item)
                    item.baseline=snapshot(site,proposals)
                    item.save()
                    actor_audit(member,'connectors.preview',item.pk)
                return redirect('connector-batch',org.pk,item.pk)
            if batch and action in ('apply','discard'):
                with transaction.atomic():
                    Organization.objects.select_for_update().get(pk=org.pk)
                    check_owner(member)
                    batch.refresh_from_db()
                    if batch.status!='preview':
                        return redirect(request.path)
                    if action=='apply':
                        apply_import(batch,member)
                    else:
                        batch.rows=[]
                        batch.status='discarded'
                        batch.save(update_fields=['status','rows'])
                    actor_audit(member,'connectors.'+action,batch.pk)
                return redirect(request.path)
            raise ValueError('Operazione non disponibile.')
        except IntegrityError:
            error='I dati sono cambiati durante l’importazione. Prepara un nuovo lotto.'
        except (ValueError,UnicodeError,csv.Error,KeyError,TypeError,AttributeError) as exc:
            error=str(exc) if isinstance(exc,ValueError) else 'Formato della sorgente non valido.'
    if not batch:
        previous=request.GET.get('continua','')
        if previous and request.method=='GET':
            try:
                identifier=forms.UUIDField().clean(previous)
            except forms.ValidationError as exc:
                raise Http404 from exc
            last=get_object_or_404(batches,pk=identifier,continuation__gt='')
            provider=last.provider
            forms_by_provider[provider]=FORMS[provider](initial=continuation(last),prefix=provider)
    proposals=[]
    if batch and batch.status=='preview':
        try:
            site,proposals=plan(batch)
            if batch.baseline!=snapshot(site,proposals):
                error=error or 'Dati modificati dopo l’anteprima. Scarta il lotto e preparane uno nuovo.'
        except ValueError as exc:
            error=error or str(exc)
    options=[(key,label,forms_by_provider[key]) for key,label in ConnectorProvider.choices if key in forms_by_provider]
    summary=[(LABELS[key],value) for key,value in (batch.summary.items() if batch else [])]
    return render(request,'core/connectors.html',{'org':org,'batch':batch,'batches':batches[:25],'options':options,
        'provider':provider,'error':error,'summary':summary,'proposals':proposals,
        'counts':Counter(item['effect'] for item in proposals)},status=400 if error and request.method=='POST' else 200)
