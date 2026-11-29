from django import forms
from .models import Membership

DATE=forms.DateInput(attrs={'type':'date'})


class TaskForm(forms.Form):
    title=forms.CharField(label='Attività',max_length=180)
    due=forms.DateField(label='Scadenza',widget=DATE)
    reference=forms.CharField(label='Riferimento e istruzioni',max_length=500,widget=forms.Textarea(attrs={'rows':3}),help_text='Atto, convenzione o procedura che definisce questa attività.')
    def clean_due(self):
        value=self.cleaned_data['due']
        if not 2000<=value.year<=2099:raise forms.ValidationError('Usa una data fra il 2000 e il 2099.')
        return value


class FollowupForm(forms.Form):
    assignee=forms.ModelChoiceField(label='Responsabile operativo',queryset=Membership.objects.none(),required=False,empty_label='Da assegnare')
    note=forms.CharField(label='Nota operativa',max_length=1000,required=False,widget=forms.Textarea(attrs={'rows':3}))
    def __init__(self,*args,org,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields['assignee'].queryset=Membership.objects.filter(organization_id=org,active=True,user__is_active=True,role__in=['owner','editor']).select_related('user').order_by('user__username')
        self.fields['assignee'].label_from_instance=lambda m:m.user.get_username()


class FilterForm(forms.Form):
    q=forms.CharField(label='Cerca',max_length=180,required=False)
    kind=forms.ChoiceField(label='Origine',required=False)
    state=forms.ChoiceField(label='Mostra',required=False,choices=[('open','Aperte'),('overdue','Scadute'),('soon','Entro 30 giorni'),('closed','Chiuse / non più aperte'),('all','Tutte')])
    direction=forms.ChoiceField(label='Flusso',required=False,choices=[('','Tutti'),('in','Da incassare'),('out','Da pagare'),('task','Attività senza importo')])
    assigned=forms.ChoiceField(label='Assegnazione',required=False,choices=[('','Tutte'),('me','Assegnate a me'),('none','Da assegnare o riassegnare')])
    since=forms.DateField(label='Dal',required=False,widget=DATE)
    until=forms.DateField(label='Al',required=False,widget=DATE)
    def clean(self):
        data=super().clean()
        if data.get('since') and data.get('until') and data['since']>data['until']:raise forms.ValidationError('L’intervallo delle date non è valido.')
        return data
