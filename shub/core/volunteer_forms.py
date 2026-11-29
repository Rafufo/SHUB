from datetime import date
from decimal import Decimal
from django import forms
from django.utils import timezone
from .models import Volunteer, VolunteerInsurance, VolunteerPolicy, VolunteerClaim, VolunteerExpense, DocumentVersion
from .cash_report import CATEGORIES

DATE = forms.DateInput(format='%Y-%m-%d',attrs={'type':'date'})
AREAS = [(k,v) for k,v in CATEGORIES.items() if len(k)==1 and k in 'ABCDE']

class VolunteerForm(forms.ModelForm):
    reason = forms.CharField(label='Motivo della registrazione o rettifica',max_length=300)
    compatible = forms.BooleanField(label='Ho verificato la gratuità dell’attività e l’assenza di rapporti retribuiti incompatibili con l’ente.')
    class Meta:
        model=Volunteer
        fields=['name','tax_code','birth_date','birth_place','residence','started','ended','occasional']
        labels=dict(name='Nome e cognome',tax_code='Codice fiscale',birth_date='Data di nascita',birth_place='Luogo di nascita',
                    residence='Residenza o domicilio completo',started='Inizio attività',ended='Fine attività',occasional='Volontario occasionale')
        widgets={k:DATE for k in ('birth_date','started','ended')}
    def clean_tax_code(self):
        import re
        value=self.cleaned_data['tax_code'].strip().upper()
        if not re.fullmatch('[A-Z0-9]{16}',value):raise forms.ValidationError('Indica il codice fiscale personale di 16 caratteri.')
        return value
    def clean(self):
        data=super().clean();today=timezone.localdate()
        for k in ('birth_date','started','ended'):
            if data.get(k) and data[k]>today:self.add_error(k,'La data non può essere futura.')
        if data.get('started') and data.get('birth_date') and data['started']<data['birth_date']:
            self.add_error('started','La data precede la nascita.')
        if data.get('ended') and data.get('started') and data['ended']<data['started']:
            self.add_error('ended','La data precede l’inizio.')
        return data

class EvidenceForm(forms.ModelForm):
    file=forms.FileField(label='Oppure carica un nuovo giustificativo',required=False)
    evidence_field='document'
    def __init__(self,*args,organization,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields[self.evidence_field].queryset=DocumentVersion.objects.filter(document__organization=organization).select_related('document')
        self.fields[self.evidence_field].required=False
        self.fields[self.evidence_field].label='Documento già in archivio (versione precisa)'
        self.fields[self.evidence_field].label_from_instance=lambda x:f'{x.document.title} · {x.original_name} · {x.created_at:%d/%m/%Y %H:%M}'
        profile = {'InsuranceForm':'insurance','PolicyForm':'policy','ExpenseForm':'expense'}.get(type(self).__name__)
        if profile:
            self.fields['file'].widget.attrs.update({'data-document-profile':profile,'data-document-evidence':self.evidence_field})
            self.fields[self.evidence_field].widget.attrs['data-document-profile']=profile
    def clean(self):
        values=super().clean()
        if bool(values.get(self.evidence_field))==bool(values.get('file')):
            self.add_error(self.evidence_field,'Seleziona un documento oppure carica un file, una sola delle due opzioni.')
        file=values.get('file')
        if file and not 0<file.size<=20*1024*1024:self.add_error('file','File vuoto o superiore a 20 MB.')
        return values

class InsuranceForm(EvidenceForm):
    covers=forms.BooleanField(label='Ho verificato la copertura effettiva del volontario per infortuni, malattie connesse all’attività e responsabilità civile verso terzi, comprese le decorrenze.')
    class Meta:
        model=VolunteerInsurance
        fields=['insurer','reference','starts','ends','document']
        labels=dict(insurer='Compagnia assicurativa',reference='Polizza / attestazione di inclusione',starts='Copertura effettiva dal',ends='Copertura fino al')
        widgets={'starts':DATE,'ends':DATE}
    def clean(self):
        values=super().clean()
        if values.get('starts') and values.get('ends') and values['ends']<values['starts']:self.add_error('ends','La fine precede l’inizio.')
        return values

class PolicyForm(EvidenceForm):
    class Meta:
        model=VolunteerPolicy
        fields=['reference','decided','conditions','self_declaration','document']
        labels=dict(reference='Delibera / regolamento rimborsi',decided='Data di approvazione',conditions='Attività, tipologie di spesa, limiti e condizioni autorizzati',self_declaration='La delibera ammette l’autocertificazione nei casi indicati')
        widgets={'decided':DATE,'conditions':forms.Textarea(attrs={'rows':3})}
    def clean_decided(self):
        value=self.cleaned_data['decided']
        if value>timezone.localdate():raise forms.ValidationError('La delibera deve essere già approvata.')
        return value

class ClaimForm(forms.ModelForm):
    class Meta:
        model=VolunteerClaim
        fields=['policy','activity','performed','due']
        labels=dict(policy='Regolamento applicabile',activity='Attività svolta e luogo',performed='Data dell’attività',due='Data prevista per il rimborso')
        widgets={'performed':DATE,'due':DATE}
    def __init__(self,*args,organization,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields['policy'].queryset=VolunteerPolicy.objects.filter(organization=organization).order_by('-decided')
        self.fields['policy'].label_from_instance=lambda p:f'{p.reference} · {p.decided:%d/%m/%Y}'

class ExpenseForm(EvidenceForm):
    evidence_field='evidence'
    kind=forms.ChoiceField(label='Tipo di giustificativo',choices=[('documented','Spesa documentata'),('self','Autocertificazione firmata')])
    class Meta:
        model=VolunteerExpense
        fields=['spent','description','amount','kind','evidence']
        labels=dict(spent='Data della spesa',description='Spesa effettivamente sostenuta',amount='Importo richiesto (€)')
        widgets={'spent':DATE}
    def clean_amount(self):
        v=self.cleaned_data['amount']
        if v<=0:raise forms.ValidationError('L’importo deve essere positivo.')
        return v
    def clean_spent(self):
        v=self.cleaned_data['spent']
        if v>timezone.localdate():raise forms.ValidationError('La spesa deve essere già sostenuta.')
        return v

class AccountingForm(forms.Form):
    date=forms.DateField(label='Data di registrazione',widget=DATE)
    amount=forms.DecimalField(label='Importo (€)',min_value=Decimal('0.01'),max_digits=10,decimal_places=2)
    treasury=forms.ChoiceField(label='Cassa o banca')
    asset=forms.ChoiceField(label='Conto crediti per anticipi a volontari')
    cost=forms.ChoiceField(label='Conto di costo del rimborso')
    debt=forms.ChoiceField(label='Conto debiti verso volontari')
    area=forms.ChoiceField(label='Area del rendiconto ETS',choices=AREAS)
    advance=forms.ChoiceField(label='Anticipo da utilizzare / restituire')
    reference=forms.CharField(label='Riferimento del pagamento o della compensazione',max_length=160)
    reason=forms.CharField(label='Motivo dello storno',max_length=160)
    confirmed=forms.BooleanField(label='Confermo la verifica e l’operazione indicata. Pagamenti e restituzioni registrano movimenti già effettuati; non dispongono bonifici.')
    def __init__(self,*args,kind,catalog,**kwargs):
        super().__init__(*args,**kwargs)
        needed={'approve':['date','cost','debt','area'], 'payment':['date','amount','treasury','reference'],
                'advance':['date','amount','treasury','asset','area','reference'],
                'return':['date','amount','treasury','advance','reference'],
                'offset':['date','amount','advance','reference'], 'reverse':['date','reason'],'cancel':['date','reason']}[kind]+['confirmed']
        for field in list(self.fields):
            if field not in needed:del self.fields[field]
        for field,source in [('cost','costs'),('debt','debts'),('asset','assets'),('treasury','treasury')]:
            if field in self.fields:self.fields[field].choices=[('','Seleziona il conto')]+[(str(r['codice']),f"{r['codice']} · {r['descri']}") for r in catalog[source]]
        if 'advance' in self.fields:
            self.fields['advance'].choices=[('','Seleziona l’anticipo')]+[(str(r['id']),f"{r['posted']} · {r['reference_text']} · residuo {r['remaining']} € · area {r['area']}") for r in catalog['advances'] if Decimal(r['remaining'])>0]
    def clean_date(self):
        v=self.cleaned_data['date']
        if v>timezone.localdate():raise forms.ValidationError('La data non può essere futura.')
        return v
