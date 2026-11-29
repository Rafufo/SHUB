from decimal import Decimal

from django import forms
from django.db import transaction
from django.http import HttpResponseForbidden
from django.shortcuts import get_object_or_404, redirect, render
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods

from .access import membership_for, session_required
from .audience_models import FundingApplication, Opportunity
from .closing_adjustments import check_owner
from .fiscal import clean
from .heritage import editor
from .member_operations import DATE, actor_audit
from .models import Case, CaseItem, DocumentVersion, Organization, OrganizationSettings
from .project_forms import Plan
from .projects import history


class ApplicationForm(forms.ModelForm):
    requested = forms.DecimalField(label='Contributo richiesto (€)',max_digits=12,decimal_places=2,min_value=Decimal('.01'))

    class Meta:
        model = FundingApplication
        fields = ('objective','requested')
        labels = {'objective':'Obiettivo e attività proposte'}

    def __init__(self,*args,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields['objective'].required=True


class SubmissionForm(forms.Form):
    submitted_on = forms.DateField(label='Data di trasmissione',widget=DATE)
    submission = forms.CharField(label='Protocollo o riferimento della ricevuta',max_length=180)

    def clean_submitted_on(self):
        day = self.cleaned_data['submitted_on']
        if day>timezone.localdate():
            raise forms.ValidationError('Indica la data in cui hai trasmesso la domanda.')
        return day


class OutcomeForm(forms.Form):
    outcome = forms.ChoiceField(label='Esito',choices=[('awarded','Finanziata'),('rejected','Non finanziata')])
    decision = forms.ModelChoiceField(label='Versione dell’atto di esito',queryset=DocumentVersion.objects.none())
    award_amount = forms.DecimalField(label='Contributo ammesso (€)',max_digits=12,decimal_places=2,
                                      min_value=Decimal('.01'),required=False)

    def __init__(self,*args,org,**kwargs):
        super().__init__(*args,**kwargs)
        field = self.fields['decision']
        field.widget.attrs['data-document-profile']='funding_outcome'
        field.queryset=DocumentVersion.objects.filter(document__organization=org).select_related('document').order_by('-created_at')
        field.label_from_instance=lambda entry: f'{entry.document.title} · {entry.original_name}'

    def clean(self):
        values=super().clean()
        if values.get('outcome')=='awarded' and not values.get('award_amount'):
            self.add_error('award_amount','Indica l’importo ammesso nell’atto.')
        if values.get('outcome')=='rejected':
            values['award_amount']=None
        return values


@never_cache
@session_required
@require_http_methods(['GET','POST'])
def application_page(request, organization_id, opportunity_id):
    member=membership_for(request,organization_id)
    org=member.organization
    offer=get_object_or_404(Opportunity,organization=org,kind='funding',pk=opportunity_id)
    owner=member.role=='owner'
    editable=member.role in ('owner','editor')
    application=FundingApplication.objects.filter(opportunity=offer).select_related('case','project','decision').first()
    action=request.POST.get('action','')
    project_data={'title':offer.title[:140],'objective':application.objective,'budget':application.award_amount} if application else {}
    forms_by_action={
        'draft':ApplicationForm(request.POST if action=='draft' else None,instance=application),
        'submit':SubmissionForm(request.POST if action=='submit' else None,initial={'submitted_on':timezone.localdate()}),
        'outcome':OutcomeForm(request.POST if action=='outcome' else None,org=org),
        'project':Plan(request.POST if action=='project' else None,initial=project_data),
    }
    del forms_by_action['project'].fields['reason']
    error=''
    if request.method=='POST':
        if not editable or action in ('submit','outcome','project') and not owner:
            return HttpResponseForbidden()
        try:
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk)
                if not editor(member):
                    return HttpResponseForbidden()
                if action in ('submit','outcome','project'):
                    check_owner(member)
                application=FundingApplication.objects.filter(opportunity=offer).first()
                if action=='open':
                    if not application:
                        if offer.stage=='archived':
                            raise ValueError('Riapri il bando prima di preparare la candidatura.')
                        folder=Case.objects.create(organization=org,title=f'Candidatura · {offer.title}'[:200])
                        CaseItem.objects.bulk_create([CaseItem(case=folder,label=label) for label in (
                            'Testo ufficiale del bando','Domanda e progetto','Budget e piano finanziario')])
                        application=FundingApplication.objects.create(opportunity=offer,case=folder)
                        Opportunity.objects.filter(pk=offer.pk).update(stage='follow')
                        actor_audit(member,'funding.open',offer.pk)
                    return redirect(request.path)
                if not application or action not in forms_by_action:
                    raise ValueError('Apri prima la candidatura.')
                form=forms_by_action[action]
                values=clean(form)
                if action=='draft' and not application.submitted_on:
                    application.objective=values['objective']
                    application.requested=values['requested']
                    application.save(update_fields=['objective','requested'])
                elif action=='submit' and not application.submitted_on:
                    folder=Case.objects.select_for_update().get(pk=application.case_id,organization=org)
                    if not application.requested or not application.objective or folder.status!='approved':
                        raise ValueError('Completa il progetto proposto e fai verificare il fascicolo prima di registrare l’invio.')
                    application.submitted_on=values['submitted_on']
                    application.submission=values['submission']
                    application.submitted_documents=[{'label':item.label,'document':str(item.version.document_id),
                        'version':str(item.version_id),'sha256':item.version.sha256}
                        for item in folder.items.select_related('version').order_by('pk')]
                    application.save(update_fields=['submitted_on','submission','submitted_documents'])
                elif action=='outcome' and application.submitted_on and not application.outcome:
                    for field in ('outcome','decision','award_amount'):
                        setattr(application,field,values[field])
                    application.save(update_fields=['outcome','decision','award_amount'])
                elif action=='project' and application.outcome=='awarded' and not application.project_id:
                    if values['budget']<application.award_amount:
                        raise ValueError('Il budget complessivo deve coprire almeno il contributo ammesso.')
                    project=form.save(commit=False)
                    project.organization=org
                    project.save()
                    history(member,project,'create','Progetto da candidatura finanziata')
                    application.project=project
                    application.save(update_fields=['project'])
                else:
                    raise ValueError('Operazione non disponibile nello stato corrente.')
                actor_audit(member,'funding.'+action,offer.pk)
            return redirect(request.path)
        except (ValueError,forms.ValidationError) as exc:
            error=str(exc)
    return render(request,'core/funding_application.html',{'org':org,'offer':offer,'application':application,
        'editable':editable,'owner':owner,'forms':forms_by_action,'error':error,
        'contacts':OrganizationSettings.objects.filter(organization=org).first()},status=400 if error else 200)
