from decimal import Decimal
from django import forms
from django.utils import timezone
from .models import CulturalProject,ProjectBudget,ProjectObservation
from .volunteer_forms import DATE


class Plan(forms.ModelForm):
    reason=forms.CharField(label='Motivo della variazione',max_length=300,required=False)
    class Meta:
        model=CulturalProject
        fields=['title','objective','lead','audience','starts','ends','budget','indicator','unit','target']
        labels=dict(title='Progetto',objective='Obiettivo e attività',lead='Responsabile',audience='Destinatari',starts='Inizio',ends='Fine',budget='Budget complessivo (€)',indicator='Indicatore di risultato',unit='Unità di misura',target='Obiettivo numerico')
        widgets={'starts':DATE,'ends':DATE}
    def clean(self):
        data=super().clean()
        if data.get('starts') and data.get('ends') and data['ends']<data['starts']:self.add_error('ends','La fine precede l’inizio.')
        for k in ('budget','target'):
            if data.get(k) is not None and data[k]<0:self.add_error(k,'Valore negativo non ammesso.')
        return data


class Budget(forms.ModelForm):
    reason=forms.CharField(label='Motivo della variazione',max_length=300,required=False)
    class Meta:
        model=ProjectBudget
        fields=['title','amount','conditions','require_paid']
        labels=dict(title='Voce di budget',amount='Importo previsto (€)',conditions='Condizioni di ammissibilità e riferimento alla convenzione',require_paid='Richiedi il saldo dell’intera fattura o del prospetto della persona prima di imputare la quota')
    def clean_amount(self):
        value=self.cleaned_data['amount']
        if value<=0:raise forms.ValidationError('Indica un budget positivo.')
        return value


class Allocate(forms.Form):
    budget=forms.ChoiceField(label='Voce di budget')
    source=forms.ChoiceField(label='Costo già contabilizzato')
    award=forms.ChoiceField(label='Copertura della quota')
    amount=forms.DecimalField(label='Quota da imputare (€)',min_value=Decimal('.01'),max_digits=12,decimal_places=2)
    basis=forms.CharField(label='Criterio di riparto, attività svolta e giustificativi verificati',max_length=600,widget=forms.Textarea(attrs={'rows':3}))
    eligible=forms.BooleanField(label='Ho verificato le condizioni della convenzione, l’attività, l’ammissibilità e l’assenza di ulteriori coperture esterne per questa quota.')
    def __init__(self,*args,project,catalog,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields['budget'].choices=[('','Seleziona')]+[(str(b.pk),b.title) for b in project.budget_lines.all()]
        from .project_finance import five_reservations, source_usage
        used=source_usage(project.organization_id)
        reserved,blocked=five_reservations(project.organization_id,catalog)
        choices=[('','Seleziona')]
        for source in catalog['sources']:
            key=source['kind'],str(source['key'])
            remaining=Decimal(source['amount'])-Decimal(source['legacy'])-used.get(key,Decimal(0))-reserved.get(key,Decimal(0))
            label='quota cinque per mille da verificare' if key in blocked else f'disponibile {max(Decimal(0),remaining)} €'
            choices.append(('|'.join(key),f"{source['label']} · {label}"))
        self.fields['source'].choices=choices
        linked=set(project.sources.filter(kind='grant').values_list('external_id',flat=True))
        self.fields['award'].choices=[('0','Risorse proprie / quota non richiesta al finanziatore')]+[(str(g['id']),g['title']+' · '+g['act_ref']) for g in catalog['grant'] if int(g['id']) in linked]


class Observation(forms.ModelForm):
    class Meta:
        model=ProjectObservation
        fields=['observed','value','evidence']
        labels=dict(observed='Data rilevazione',value='Valore misurato (non cumulato automaticamente)',evidence='Fonte e metodo di rilevazione')
        widgets={'observed':DATE}
    def clean_observed(self):
        day=self.cleaned_data['observed']
        if day>timezone.localdate():raise forms.ValidationError('La rilevazione non può essere futura.')
        return day
    def clean_value(self):
        value=self.cleaned_data['value']
        if value<0:raise forms.ValidationError('Valore negativo non ammesso.')
        return value
