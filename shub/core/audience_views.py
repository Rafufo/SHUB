import re
from datetime import date

from django import forms
from django.db import IntegrityError, transaction
from django.http import HttpResponseForbidden
from django.shortcuts import get_object_or_404, redirect, render
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods

from .access import membership_for, session_required
from .annual_projection import fingerprint
from .audience_models import AudienceJob, Opportunity, SocialAccount, SocialPost
from .audience_research import FUNDING_FILTER_VERSION
from .audience_social import graph_id, published_posts, token_config
from .closing_adjustments import check_owner
from .connector_sources import safe_url
from .fiscal import clean
from .heritage import editor
from .member_operations import DATE, actor_audit
from .meta_connection import meta_app
from .models import Contact, Organization


class ResearchForm(forms.Form):
    kind=forms.ChoiceField(choices=[('funding','Bandi e finanziamenti'),('leads','Enti, sponsor e partner')],label='Cerca')
    topic=forms.CharField(max_length=150,label='Tema o tipo di soggetto',
        widget=forms.TextInput(attrs={'placeholder':'Es. digitalizzazione musei, fondazioni culturali'}))
    territory=forms.CharField(max_length=100,required=False,label='Territorio o mercato (facoltativo)')
    confirmed=forms.BooleanField(label='Autorizzo la ricerca di queste parole chiave sulle fonti configurate.')


class OpportunityForm(forms.ModelForm):
    confirmed=forms.BooleanField(required=False,label='Ho verificato la scadenza sulla fonte indicata.')
    contact_name=forms.CharField(required=False,max_length=200,label='Denominazione da usare nel CRM')

    class Meta:
        model=Opportunity
        fields=('stage','due','deadline','contact')
        labels={'stage':'Fase','due':'Prossima azione entro','deadline':'Scadenza pubblicata','contact':'Contatto CRM esistente'}
        widgets={'deadline':DATE,'due':DATE}

    def __init__(self,*args,org,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields['contact'].queryset=Contact.objects.filter(organization=org,kind='entity').order_by('name')
        self.fields['contact'].label_from_instance=lambda row:row.name
        if self.instance.kind=='funding':
            del self.fields['contact_name']
        else:
            del self.fields['deadline']
            del self.fields['confirmed']


class AccountForm(forms.ModelForm):
    remote_id=forms.RegexField(r'^[0-9]{1,35}$',label='ID pagina o account professionale')
    confirmed=forms.BooleanField(label='Confermo che l’ente gestisce questo profilo.')

    class Meta:
        model=SocialAccount
        fields=('network','remote_id','title')
        labels={'network':'Canale','title':'Nome del profilo'}


class SocialForm(forms.ModelForm):
    class Meta:
        model=SocialPost
        fields=('account','message','link','image','alternative')
        labels={'account':'Profilo','message':'Testo','link':'Link pubblico per Facebook',
                'image':'URL pubblico del JPEG per Instagram','alternative':'Testo alternativo Instagram'}
        widgets={'message':forms.Textarea(attrs={'rows':5})}

    def __init__(self,*args,org,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields['account'].queryset=SocialAccount.objects.filter(organization=org,enabled=True).order_by('title')
        self.fields['account'].label_from_instance=lambda row:f'{row.title} · {row.get_network_display()}'
        if self.instance.pk:
            self.fields['account'].disabled=True

    def clean(self):
        data=super().clean()
        if self.errors:
            return data
        account=data['account']
        for field in ('link','image'):
            if data[field] and not safe_url(data[field]):
                self.add_error(field,'Indica un URL HTTPS pubblico.')
        if account.network=='instagram':
            if not (data['image'] and data['alternative']):
                raise forms.ValidationError('Per Instagram servono il JPEG pubblico e il testo alternativo.')
            if data['link']:
                raise forms.ValidationError('Inserisci i riferimenti Instagram nel testo della didascalia.')
        elif data['image'] or data['alternative']:
            raise forms.ValidationError('Per la Pagina Facebook usa il testo e il link.')
        return data


class MetricsForm(forms.Form):
    account=forms.ModelChoiceField(queryset=None,label='Profilo da analizzare')
    goal=forms.CharField(max_length=220,label='Obiettivo',initial='Aumentare le interazioni sui prossimi post')
    limit=forms.IntegerField(min_value=1,max_value=12,initial=8,label='Post recenti da confrontare')
    analyze=forms.BooleanField(required=False,initial=True,label='Usa l’IA per sentiment e suggerimenti')
    confirmed=forms.BooleanField(label='Autorizzo la raccolta dei dati disponibili per questo profilo.')

    def __init__(self,*args,org,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields['account'].queryset=SocialAccount.objects.filter(organization=org,enabled=True).order_by('title')
        self.fields['account'].label_from_instance=lambda row:row.title


class ConfirmPost(forms.Form):
    confirmed=forms.BooleanField(label='Confermo la pubblicazione di questo testo sul profilo selezionato.')


def active_write(member):
    if not editor(member):
        raise ValueError('Il tuo ruolo non consente questa operazione.')


def save_hit(member,job,key):
    if not job or job.status!='done':
        raise ValueError('Completa prima la ricerca.')
    item=next((row for row in job.result['rows'] if row['key']==key),None)
    if not item:
        raise ValueError('Fonte non disponibile nella ricerca.')
    deadline=date.fromisoformat(item['deadline']) if item['deadline'] else None
    defaults={'title':item['title'],'source':item['url'],'origin':item['origin'],'description':item['excerpt'],
        'deadline':deadline,'verified_at':job.updated if item['verified'] else None}
    opportunity,_=Opportunity.objects.get_or_create(organization_id=member.organization_id,kind=job.kind,
        source_key=key,defaults=defaults)
    return opportunity


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def research(request,organization_id,job_id=None,opportunity_id=None):
    member=membership_for(request,organization_id)
    org=member.organization
    editable=member.role in ('owner','editor')
    jobs=AudienceJob.objects.filter(organization=org,kind__in=('funding','leads'))
    items=Opportunity.objects.filter(organization=org)
    job=get_object_or_404(jobs,pk=job_id) if job_id else None
    item=get_object_or_404(items,pk=opportunity_id) if opportunity_id else None
    action=request.POST.get('action')
    form=ResearchForm(request.POST if action=='search' else None)
    item_form=OpportunityForm(request.POST if action in ('update','adopt') else None,
        instance=item,org=org) if item else None
    error=''
    stale_funding = bool(job and job.kind == 'funding' and job.status == 'done'
                         and job.result.get('funding_filter') != FUNDING_FILTER_VERSION)
    if request.method=='POST':
        if not editable:
            return HttpResponseForbidden()
        try:
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk)
                active_write(member)
                if action=='search' and not (job or item):
                    values=clean(form)
                    job=jobs.create(organization=org,author=member.user,kind=values['kind'],
                        parameters={key:values[key] for key in ('topic','territory')})
                    actor_audit(member,'audience.research_queued',job.pk)
                    return redirect('audience-research-job',org.pk,job.pk)
                if action=='retry' and job and jobs.filter(pk=job.pk,status='failed').update(
                        status='queued',author=member.user,updated=timezone.now(),error=''):
                    return redirect(request.path)
                if action=='rerun' and job and job.kind == 'funding' and job.status == 'done':
                    updated = jobs.filter(pk=job.pk, status='done', updated=job.updated).update(
                        status='queued', author=member.user, updated=timezone.now(), result={}, error='')
                    if updated:
                        actor_audit(member,'audience.research_queued',job.pk)
                    return redirect(request.path)
                if action=='save' and job:
                    if stale_funding:
                        raise ValueError('Ripeti la ricerca per aggiornare i risultati.')
                    item=save_hit(member,job,request.POST.get('key'))
                elif item and action in ('update','adopt'):
                    item.refresh_from_db()
                    item_form=OpportunityForm(request.POST,instance=item,org=org)
                    old_deadline=item.deadline
                    values=clean(item_form)
                    item=item_form.save(commit=False)
                    if item.kind=='funding' and (values['confirmed'] or item.deadline!=old_deadline):
                        if not values['confirmed'] or not item.deadline:
                            raise ValueError('Conferma la data dopo averla verificata sulla fonte.')
                        item.verified_at=timezone.now()
                    if action=='adopt':
                        if item.kind!='leads':
                            raise ValueError('Solo i lead possono diventare anagrafiche CRM.')
                        if not item.contact_id:
                            name=values['contact_name'] or item.title[:200]
                            matches=list(Contact.objects.filter(organization=org,kind='entity',name__iexact=name)[:2])
                            if len(matches)>1:
                                raise ValueError('Sono presenti più contatti omonimi. Scegli quello corretto.')
                            item.contact=matches[0] if matches else Contact.objects.create(organization=org,kind='entity',name=name)
                        item.stage='follow'
                    item.save()
                else:
                    raise ValueError('Operazione non disponibile.')
                actor_audit(member,'audience.opportunity_'+action,item.pk)
            return redirect('audience-opportunity',org.pk,item.pk)
        except (ValueError,forms.ValidationError,IntegrityError) as exc:
            error=str(exc)
    return render(request,'core/audience_research.html',{'org':org,'editable':editable,'form':form,'job':job,'item':item,
        'item_form':item_form,'jobs':jobs.order_by('-created')[:25],'items':items.order_by('stage','deadline','title')[:80],
        'today':timezone.localdate(),'error':error,'stale_funding':stale_funding},status=400 if error else 200)


def reconcile_post(account,post,remote):
    if not re.fullmatch(r'[0-9]{1,39}(?:_[0-9]{1,39})?',remote):
        raise ValueError('Indica l’identificativo del post trovato nel profilo.')
    field='caption' if account.network=='instagram' else 'message'
    result=next((row for row in published_posts(account,token_config(account),25)
        if graph_id(row)==remote and row.get(field,'').strip()==post.message.strip()),None)
    if result is None:
        raise ValueError('Il post non è presente tra le pubblicazioni recenti con il testo della bozza.')
    return remote


def social_error(message):
    if message.startswith('Configura un token Meta'):
        return 'Collega il profilo dalla sezione Social e riprova.'
    return message


def social_connected(account):
    try:
        token_config(account)
    except ValueError:
        return False
    return True


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def social(request,organization_id,post_id=None,job_id=None):
    member=membership_for(request,organization_id)
    org=member.organization
    owner=member.role=='owner'
    editable=owner or member.role=='editor'
    accounts=SocialAccount.objects.filter(organization=org)
    posts=SocialPost.objects.filter(account__organization=org).select_related('account')
    jobs=AudienceJob.objects.filter(organization=org,kind='metrics').select_related('account')
    post=get_object_or_404(posts,pk=post_id) if post_id else None
    job=get_object_or_404(jobs,pk=job_id) if job_id else None
    action=request.POST.get('action')
    account_form=AccountForm(request.POST if action=='account' else None,auto_id='profile_%s')
    post_form=SocialForm(request.POST if action=='draft' else None,org=org,instance=post,auto_id='post_%s')
    metric_form=MetricsForm(request.POST if action=='metrics' else None,org=org,auto_id='metrics_%s')
    confirm_form=ConfirmPost(auto_id='confirm_%s')
    error=''
    if request.method=='POST':
        if not editable or action in ('account','publish','reconcile','toggle') and not owner:
            return HttpResponseForbidden()
        try:
            remote=''
            if action=='reconcile' and post and post.state=='unknown':
                check_owner(member)
                remote=reconcile_post(post.account,post,request.POST.get('remote','').strip())
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk)
                active_write(member)
                if action in ('account','publish','reconcile','toggle'):
                    check_owner(member)
                if action=='account' and not (post or job):
                    clean(account_form)
                    account=account_form.save(commit=False)
                    account.organization=org; account.save()
                    actor_audit(member,'audience.social_account',account.pk)
                    return redirect(request.path)
                if action=='toggle' and not (post or job):
                    identifier=forms.UUIDField().clean(request.POST.get('account'))
                    account=get_object_or_404(accounts,pk=identifier)
                    account.enabled=not account.enabled
                    account.save(update_fields=['enabled'])
                    actor_audit(member,'audience.social_toggle',account.pk)
                    return redirect(request.path)
                if action=='metrics' and not (post or job):
                    values=clean(metric_form)
                    token_config(values['account'])
                    job=jobs.create(organization=org,author=member.user,account=values['account'],
                        kind='metrics',parameters={key:values[key] for key in ('goal','limit','analyze')})
                    actor_audit(member,'audience.social_metrics',job.pk)
                    return redirect('audience-social-job',org.pk,job.pk)
                if action=='retry' and job and job.account.enabled and job.status=='failed':
                    token_config(job.account)
                    if jobs.filter(pk=job.pk,status='failed').update(status='queued',author=member.user,
                                                                  updated=timezone.now(),error=''):
                        return redirect(request.path)
                if post:
                    post.refresh_from_db()
                    if request.POST.get('revision')!=fingerprint(post.updated):
                        raise ValueError('La bozza è cambiata. Ricarica per continuare.')
                if action=='draft' and not job:
                    if post and post.state not in ('draft','failed'):
                        raise ValueError('Il post non è modificabile in questo stato.')
                    post_form=SocialForm(request.POST,org=org,instance=post,auto_id='post_%s')
                    clean(post_form)
                    post=post_form.save(commit=False)
                    post.author=member.user
                    post.state='draft'
                    post.container=''
                    post.report=''
                    post.save()
                elif action=='publish' and post and post.state in ('draft','failed'):
                    confirm_form=ConfirmPost(request.POST,auto_id='confirm_%s')
                    clean(confirm_form)
                    if not post.account.enabled:
                        raise ValueError('Riattiva il profilo social.')
                    token_config(post.account)
                    post.state='queued'
                    post.author=member.user
                    post.due=timezone.now()
                    post.save(update_fields=['state','author','due','updated'])
                elif action=='reconcile' and post and post.state=='unknown' and remote:
                    post.state='published'
                    post.remote_id=remote
                    post.report=''
                    post.save(update_fields=['state','remote_id','report','updated'])
                else:
                    raise ValueError('Operazione non disponibile nello stato corrente.')
                actor_audit(member,'audience.social_'+action,post.pk)
            return redirect('audience-social-post',org.pk,post.pk)
        except (ValueError,forms.ValidationError,IntegrityError) as exc:
            error=str(exc)
    profiles = list(accounts.order_by('title')) if not (job or post) else []
    for account in profiles:
        account.connection_ready = social_connected(account)
    connected = [account.pk for account in profiles if account.connection_ready and account.enabled]
    metric_form.fields['account'].queryset = metric_form.fields['account'].queryset.filter(pk__in=connected)
    meta_status = {
        'connected':'Profili Meta collegati.',
        'unavailable':'Il collegamento Meta va attivato per questa installazione.',
        'denied':'Collegamento annullato o autorizzazione incompleta.',
        'failed':'Meta non ha completato il collegamento. Riprova e controlla le autorizzazioni.',
        'empty':'Meta non ha restituito pagine gestibili. Verifica i profili selezionati durante l’accesso.',
        'expired':'La selezione è scaduta. Riapri il collegamento con Meta.',
    }.get(request.GET.get('meta',''))
    return render(request,'core/audience_social.html',{'org':org,'post_form':post_form,
        'metric_form':metric_form,'confirm_form':confirm_form,'accounts':profiles,'has_connected':bool(connected),
        'posts':posts.order_by('-updated')[:30],'jobs':jobs.order_by('-created')[:25], 'post':post,'job':job,
        'owner':owner,'editable':editable,'error':error,'revision':fingerprint(post.updated) if post else '',
        'meta_ready':owner and bool(meta_app(request)),'meta_status':meta_status,
        'job_error':social_error(job.error) if job else '', 'post_report':social_error(post.report) if post else '',
        'can_retry':bool(job and job.account.enabled and social_connected(job.account))},
        status=400 if error else 200)
