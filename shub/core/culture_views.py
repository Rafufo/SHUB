import re
import uuid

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
from .connector_sources import canonical_site
from .crm_models import ConnectorLink
from .culture_agents import SOURCE_COUNT, agent_config
from .culture_models import CultureAgentJob, CulturePublication, CultureSync, WooOrder
from .culture_publish import finish, reserve, selected_edition
from .culture_sources import drive_token
from .culture_sync import archive_drive
from .fiscal import clean
from .heritage import editor
from .heritage_models import HeritageRecord
from .member_operations import actor_audit
from .models import Case, DocumentVersion, Organization


class SourceForm(forms.ModelForm):
    interval=forms.IntegerField(min_value=0,max_value=168,initial=0,label='Ripeti ogni N ore (0 per solo su richiesta)')
    confirmed=forms.BooleanField(label='Autorizzo la lettura e l’aggiornamento dei dati da questa sorgente.')

    class Meta:
        model=CultureSync
        fields=['provider','namespace','collection','originals','interval']
        labels={'provider':'Sorgente','namespace':'ID cartella Google Drive o indirizzo HTTPS del sito',
                'collection':'Contenuti WordPress','originals':'Acquisisci anche i file e le versioni Drive'}
        widgets={'collection':forms.Select(choices=[('', 'Seleziona se usi WordPress'),('posts','Articoli'),('pages','Pagine')])}

    def clean(self):
        data=super().clean()
        if self.errors:
            return data
        if data['provider']=='drive':
            if not re.fullmatch(r'[a-zA-Z0-9_-]{3,200}',data['namespace']):
                raise forms.ValidationError('Indica l’ID della cartella Google Drive.')
        else:
            try:
                data['namespace']=canonical_site(data['namespace'])
            except (ValueError,UnicodeError) as exc:
                raise forms.ValidationError('Indica l’indirizzo principale HTTPS del sito.') from exc
            data['originals']=False
        if data['provider']=='wordpress':
            data['collection']=data['collection'] or 'posts'
            if data['collection'] not in ('posts','pages'):
                raise forms.ValidationError('Scegli articoli o pagine WordPress.')
        else:
            data['collection']='customers' if data['provider']=='woo' else ''
        return data


class DriveArchiveForm(forms.Form):
    token=forms.CharField(max_length=4096,required=False,widget=forms.PasswordInput(attrs={'autocomplete':'off'}),
        label='Token OAuth Google Drive con accesso in lettura ai file')
    confirmed=forms.BooleanField(label='Acquisisci la versione privata del file nell’archivio.')

    def clean_token(self):
        token=self.cleaned_data['token']
        if token and not re.fullmatch(r'[a-zA-Z0-9._~+/-]+=*',token):
            raise forms.ValidationError('Token Google non valido.')
        return token


class PublishForm(forms.Form):
    profile=forms.ModelChoiceField(queryset=None,label='Sito WordPress')
    confirmed=forms.BooleanField(label='Confermo l’operazione sul sito selezionato.')

    def __init__(self,*args,scope,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields['profile'].queryset=scope
        self.fields['profile'].label_from_instance=lambda profile: profile.namespace


class AgentForm(forms.Form):
    kind=forms.ChoiceField(choices=CultureAgentJob._meta.get_field('kind').choices,label='Operazione')
    case=forms.ModelChoiceField(queryset=None,required=False,label='Fascicolo')
    versions=forms.ModelMultipleChoiceField(queryset=None,required=False,label='Versioni dei documenti')
    confirmed=forms.BooleanField(label='Autorizzo l’analisi delle fonti selezionate con il motore IA configurato.')

    def __init__(self,*args,org,document=None,version=None,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields['case'].queryset=Case.objects.filter(organization_id=org).order_by('title')
        self.fields['case'].label_from_instance=lambda case: case.title
        docs=DocumentVersion.objects.filter(document__organization_id=org).select_related('document').order_by('-created_at')
        if document and not self.is_bound:
            current=docs.filter(document_id=document)
            if version:
                current=current.filter(pk=version)
            self.initial['versions']=list(current.values_list('pk',flat=True)[:1])
        self.fields['versions'].queryset=docs
        self.fields['versions'].label_from_instance=lambda row: f'{row.document.title} · {row.original_name} · {row.created_at:%d/%m/%Y %H:%M}'

    def clean(self):
        data=super().clean()
        if self.errors:
            return data
        if data['kind']=='case':
            if not data['case'] or data['versions'].exists():
                raise forms.ValidationError('Per la verifica scegli un fascicolo. Verranno usate le sue versioni collegate.')
        elif data['case'] or not 1<=data['versions'].count()<=SOURCE_COUNT:
            raise forms.ValidationError(f'Scegli da 1 a {SOURCE_COUNT} versioni di documenti.')
        return data


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def profiles(request,organization_id):
    member=membership_for(request,organization_id)
    if member.role!='owner':
        return HttpResponseForbidden()
    org=member.organization
    scope=CultureSync.objects.filter(organization=org)
    action=request.POST.get('action')
    form=SourceForm(request.POST if action=='configure' else None)
    error=''
    if request.method=='POST':
        try:
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk)
                check_owner(member)
                if action=='configure':
                    clean(form)
                    profile=form.save(commit=False)
                    profile.organization=org
                    profile.author=member.user
                    profile.due=timezone.now() if profile.interval else None
                    profile.save()
                elif action in ('queue','pause','restart','schedule'):
                    pk=forms.UUIDField().clean(request.POST.get('profile'))
                    profile=get_object_or_404(scope,pk=pk)
                    if action=='pause':
                        profile.interval=0
                        profile.due=None
                    else:
                        if action=='schedule':
                            profile.interval=forms.IntegerField(min_value=1,max_value=168).clean(request.POST.get('interval'))
                        profile.due=timezone.now()
                        profile.author=member.user
                        if action=='restart':
                            if profile.claim:
                                raise ValueError('Attendi la fine della pagina in corso.')
                            profile.cursor=''
                    profile.save(update_fields=['interval','due','author','cursor'])
                else:
                    raise ValueError('Operazione non disponibile.')
                actor_audit(member,'culture.sync_'+action,profile.pk)
            return redirect('culture-sync',org.pk)
        except IntegrityError:
            error='Questa sorgente ha già un profilo.'
        except (ValueError,forms.ValidationError) as exc:
            error=str(exc)
    runs=[]
    profile_rows=list(scope.order_by('provider','namespace'))
    if profile_rows:
        from .culture_models import CultureSyncRun
        runs=CultureSyncRun.objects.filter(profile__organization=org).select_related('profile').order_by('-pk')[:40]
    return render(request,'core/culture_sync.html',{'org':org,'form':form,'profiles':profile_rows,'runs':runs,
        'error':error,'now':timezone.now()},
        status=400 if error else 200)


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def archive(request,organization_id,link_id):
    member=membership_for(request,organization_id)
    if member.role!='owner':
        return HttpResponseForbidden()
    org=member.organization
    link=get_object_or_404(ConnectorLink.objects.select_related('record','drive_version'),pk=link_id,
        organization=org,provider='drive',record__site__organization=org)
    profile=CultureSync.objects.filter(organization=org,provider='drive',namespace=link.namespace).first()
    form=DriveArchiveForm(request.POST if request.method=='POST' else None)
    error=''
    if request.method=='POST':
        try:
            check_owner(member)
            values=clean(form)
            token=values['token'] or (drive_token(profile) if profile else '')
            if not token:
                raise ValueError('Fornisci un token oppure configura il profilo Drive della cartella.')
            archive_drive(member,link,token)
            return redirect('culture-drive',org.pk,link.pk)
        except (ValueError,OSError) as exc:
            error=str(exc)
        except (KeyError,TypeError,AttributeError):
            error='Formato del file Drive non riconosciuto.'
    return render(request,'core/culture_drive.html',{'org':org,'link':link,'form':form,'profile':profile,'error':error},
        status=400 if error else 200)


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def publish(request,organization_id,record_id):
    member=membership_for(request,organization_id)
    if member.role!='owner':
        return HttpResponseForbidden()
    org=member.organization
    record=get_object_or_404(HeritageRecord.objects.select_related('site','publication'),pk=record_id,site__organization=org)
    scope=CultureSync.objects.filter(organization=org,provider='wordpress',collection='posts').order_by('namespace')
    form=PublishForm(request.POST if request.method=='POST' else None,scope=scope)
    error=''
    if request.method=='POST':
        try:
            values=clean(form)
            action=request.POST.get('action')
            if action not in ('publish','withdraw'):
                raise ValueError('Operazione non disponibile.')
            operation=reserve(member,record,values['profile'],action,request.POST.get('edition',''))
            if operation:
                finish(*operation)
            return redirect('culture-wordpress',org.pk,record.pk)
        except (ValueError,IntegrityError) as exc:
            error=str(exc)
    try:
        edition=selected_edition(record)
    except ValueError:
        edition=None
    return render(request,'core/culture_wordpress.html',{'org':org,'record':record,'edition':edition,'form':form,
        'targets':record.wordpress_publications.select_related('profile','edition').filter(profile__organization=org),
        'error':error},status=400 if error else 200)


@never_cache
@session_required
@require_http_methods(['GET'])
def orders(request,organization_id,order_id=None):
    member=membership_for(request,organization_id)
    scope=WooOrder.objects.filter(organization_id=organization_id).select_related('contact')
    order=get_object_or_404(scope,pk=order_id) if order_id else None
    q=request.GET.get('q','').strip()[:100]
    if q:
        scope=scope.filter(Q(number__icontains=q)|Q(contact__name__icontains=q)|Q(snapshot__name__icontains=q))
    contact=request.GET.get('contact')
    if contact:
        try:
            scope=scope.filter(contact_id=uuid.UUID(contact))
        except ValueError as exc:
            raise Http404 from exc
    return render(request,'core/culture_orders.html',{'org':member.organization,'order':order,'q':q,
        'contact':contact,'page':Paginator(scope.order_by('-modified','-pk'),40).get_page(request.GET.get('page'))})


def locate(raw):
    try:
        return uuid.UUID(raw) if raw else None
    except ValueError as exc:
        raise Http404 from exc


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def agents(request,organization_id,job_id=None):
    member=membership_for(request,organization_id)
    org=member.organization
    editable=member.role in ('owner','editor')
    scope=CultureAgentJob.objects.filter(organization=org)
    job=get_object_or_404(scope,pk=job_id) if job_id else None
    case_id=locate(request.GET.get('fascicolo'))
    document_id=locate(request.GET.get('documento'))
    version_id=locate(request.GET.get('versione'))
    if case_id:
        get_object_or_404(Case,organization=org,pk=case_id)
    if document_id:
        versions=DocumentVersion.objects.filter(document__organization=org,document_id=document_id)
        if not (versions.filter(pk=version_id) if version_id else versions).exists():
            raise Http404
    initial={'case':case_id,'kind':'case'} if case_id else {'kind':'summary'}
    form=AgentForm(request.POST if request.method=='POST' and not job else None,org=org.pk,
        initial=initial,document=document_id,version=version_id)
    error=''
    try:
        configured=bool(agent_config())
    except ValueError as exc:
        configured=False
        error=str(exc)
    if request.method=='POST':
        if not editable:
            return HttpResponseForbidden()
        try:
            if not configured:
                raise ValueError('Configura il motore IA nel servizio SHUB.')
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk)
                if not editor(member):
                    return HttpResponseForbidden()
                if job:
                    if request.POST.get('action')!='retry' or not scope.filter(pk=job.pk,status='failed').update(
                            status='queued',author=member.user,error='',updated_at=timezone.now()):
                        raise ValueError('La richiesta non può essere accodata di nuovo.')
                    actor_audit(member,'culture.agent_retried',job.pk)
                else:
                    data=clean(form)
                    rows=[]
                    case=data['case']
                    if case:
                        case=Case.objects.select_for_update().get(organization=org,pk=case.pk)
                        rows=list(case.items.order_by('pk').values('label','version_id','checked')[:121])
                        if len(rows)>120:
                            raise ValueError('Il fascicolo supera 120 voci. Analizza separatamente le relative versioni.')
                        ids={item['version_id'] for item in rows if item['version_id']}
                        versions=DocumentVersion.objects.filter(pk__in=ids,document__organization=org).order_by('pk')
                        rows=[{**row,'version_id':str(row['version_id']) if row['version_id'] else None} for row in rows]
                    else:
                        versions=data['versions'].order_by('pk')
                    sources=[{'id':str(doc.pk),'sha256':doc.sha256,'name':doc.original_name} for doc in versions[:SOURCE_COUNT+1]]
                    if not 1<=len(sources)<=SOURCE_COUNT:
                        raise ValueError(f'Collega al fascicolo da 1 a {SOURCE_COUNT} versioni.')
                    job=scope.create(organization=org,author=member.user,kind=data['kind'],case=case,sources=sources,checklist=rows)
                    actor_audit(member,'culture.agent_queued',job.pk)
            return redirect('culture-agent-job',org.pk,job.pk)
        except (ValueError,forms.ValidationError) as exc:
            error=str(exc)
    if case_id:
        scope=scope.filter(case_id=case_id)
    return render(request,'core/culture_agents.html',{'org':org,'form':form,'job':job,'jobs':scope.order_by('-created_at')[:40],
        'configured':configured,'editable':editable,'error':error},status=400 if error and request.method=='POST' else 200)
