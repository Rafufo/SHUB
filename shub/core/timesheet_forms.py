from datetime import date
from django import forms
from django.utils import timezone
from .models import ProjectBudget
from .volunteer_forms import DATE


def duration(minutes):
    sign='−' if minutes<0 else '';minutes=abs(minutes)
    return f'{sign}{minutes//60}:{minutes%60:02d}'


class SheetForm(forms.Form):
    source=forms.ChoiceField(label='Persona e prospetto retributivo contabilizzato')
    hours=forms.RegexField(r'^\d{1,3}:[0-5]\d$',label='Ore del periodo per il riparto (ore:minuti)',help_text='Esempio 160:00. Indica la base mensile verificata, non le sole ore del progetto.')
    criterion=forms.CharField(label='Criterio e riferimento che giustificano la base oraria mensile',max_length=600,widget=forms.Textarea(attrs={'rows':3}))
    reason=forms.CharField(label='Motivo della rettifica',max_length=300,required=False)
    def __init__(self,*args,catalog,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields['source'].choices=[('','Seleziona')]+[(s['key'],s['label']+' · '+s['starts']+' · '+s['amount']+' €') for s in catalog['sources'] if s['kind']=='staff']
    def clean_hours(self):
        h,m=map(int,self.cleaned_data['hours'].split(':'));minutes=h*60+m
        if minutes<=0:raise forms.ValidationError('La base oraria deve essere positiva.')
        return minutes


class EntryForm(forms.Form):
    day=forms.DateField(label='Giorno',widget=DATE)
    started=forms.TimeField(label='Dalle',widget=forms.TimeInput(format='%H:%M',attrs={'type':'time','step':'60'}))
    ended=forms.TimeField(label='Alle',widget=forms.TimeInput(format='%H:%M',attrs={'type':'time','step':'60'}))
    budget=forms.ModelChoiceField(label='Progetto e voce di budget',queryset=ProjectBudget.objects.none(),required=False,empty_label='Altre attività dell’ente, fuori progetto')
    award=forms.ChoiceField(label='Copertura della quota')
    description=forms.CharField(label='Attività effettivamente svolta',max_length=400)
    until=forms.DateField(label='Ripeti fino al (facoltativo)',required=False,widget=DATE)
    weekdays=forms.MultipleChoiceField(label='Giorni della ripetizione',required=False,choices=[(str(i),label) for i,label in enumerate(['Lun','Mar','Mer','Gio','Ven','Sab','Dom'])],widget=forms.CheckboxSelectMultiple)
    def __init__(self,*args,organization,catalog,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields['budget'].queryset=ProjectBudget.objects.filter(project__organization=organization,project__completed=False).select_related('project').order_by('project__title','title')
        self.fields['budget'].label_from_instance=lambda b:b.project.title+' · '+b.title
        self.fields['award'].choices=[('0','Risorse proprie / nessuna richiesta al finanziatore')]+[(str(g['id']),g['title']+' · '+g['act_ref']) for g in catalog['grant']]
    def clean(self):
        values=super().clean();start=values.get('started');end=values.get('ended')
        if start and end:
            if start.second or end.second or start.microsecond or end.microsecond:raise forms.ValidationError('Usa ore e minuti interi.')
            if end<=start:raise forms.ValidationError('La fine deve seguire l’inizio nello stesso giorno; separa le attività a cavallo della mezzanotte.')
        first=values.get('day');last=values.get('until') or first
        if first and last:
            if last<first or (last-first).days>30:raise forms.ValidationError('L’intervallo deve essere di massimo 31 giorni in ordine cronologico.')
            if last>timezone.localdate():raise forms.ValidationError('Registra solo attività già svolte.')
            if last>first and not values.get('weekdays'):raise forms.ValidationError('Scegli i giorni da ripetere.')
        return values
