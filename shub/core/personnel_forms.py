import csv
import io
import re
from datetime import date
from decimal import Decimal
from django import forms
from django.utils import timezone
from .models import PersonnelLine
from .volunteer_forms import DATE,AREAS

COMPONENTS={'gross':'Retribuzione / compenso lordo','employer':'Contributi a carico dell’ente',
    'net':'Netto al lavoratore','tax':'Ritenute fiscali','social':'Contributi da versare (ente + lavoratore)'}
KINDS={'net':'Netti ai lavoratori','tax':'Ritenute fiscali','social':'Contributi previdenziali'}
COLUMNS=['name','tax_code','kind','area',*COMPONENTS]


class BatchForm(forms.Form):
    period=forms.RegexField(r'^\d{4}-(0[1-9]|1[0-2])$',label='Mese di competenza',widget=forms.TextInput(attrs={'type':'month'}))
    reference=forms.CharField(max_length=100,label='Riferimento univoco del prospetto retributivo')
    def clean_period(self):
        try:value=date.fromisoformat(self.cleaned_data['period']+'-01')
        except ValueError:raise forms.ValidationError('Mese non valido.') from None
        if value>timezone.localdate():raise forms.ValidationError('Il mese non può essere futuro.')
        return value


class LineForm(forms.ModelForm):
    kind=forms.ChoiceField(choices=[('employee','Dipendente'),('collaborator','Collaboratore con prospetto retributivo')],label='Rapporto')
    area=forms.ChoiceField(choices=AREAS,label='Area del rendiconto')
    class Meta:
        model=PersonnelLine
        fields=COLUMNS
        labels={'name':'Nome e cognome','tax_code':'Codice fiscale',**COMPONENTS}
    def clean_tax_code(self):
        value=self.cleaned_data['tax_code'].strip().upper()
        if not re.fullmatch('[A-Z0-9]{16}',value):raise forms.ValidationError('Servono 16 caratteri alfanumerici.')
        return value
    def clean(self):
        values=super().clean()
        for k in COMPONENTS:
            if values.get(k) is not None and values[k]<0:self.add_error(k,'Importo negativo non supportato in questo percorso.')
        if all(k in values for k in COMPONENTS):
            if values['gross']+values['employer']!=values['net']+values['tax']+values['social']:
                raise forms.ValidationError('La somma lordo + contributi ente deve coincidere con netto + ritenute + contributi da versare. Verifica il prospetto di origine.')
            if values['gross']<=0:self.add_error('gross','Il lordo deve essere positivo.')
        return values


def parse_csv(upload):
    if not 0<upload.size<=1024*1024:raise ValueError('CSV vuoto o superiore a 1 MB.')
    try:
        reader=csv.DictReader(io.StringIO(upload.read().decode('utf-8-sig')),delimiter=';')
        if reader.fieldnames!=COLUMNS:raise ValueError('Intestazione diversa dal modello CSV. Usa separatore punto e virgola e decimali con punto.')
        rows=[];seen=set()
        for number,row in enumerate(reader,2):
            if number>101:raise ValueError('Massimo 100 persone per prospetto.')
            if None in row or any(value is None for value in row.values()):raise ValueError(f'Riga {number}: numero di colonne non valido.')
            form=LineForm(row)
            if not form.is_valid():raise ValueError(f'Riga {number}: '+ '; '.join(f'{k}: {", ".join(v)}' for k,v in form.errors.items()))
            values=form.cleaned_data
            if values['tax_code'] in seen:raise ValueError(f'Riga {number}: codice fiscale ripetuto.')
            seen.add(values['tax_code']);rows.append(values)
        if not rows:raise ValueError('Il CSV non contiene persone.')
        return rows
    except (UnicodeDecodeError,csv.Error) as exc:raise ValueError('CSV non valido: usare UTF-8 e il modello scaricabile.') from exc
    finally:upload.seek(0)


class PostingForm(forms.Form):
    date=forms.DateField(label='Data di registrazione',widget=DATE)
    confirmed=forms.BooleanField(label='Ho verificato il prospetto retributivo, le scadenze, i rapporti di lavoro e che questi costi non siano già contabilizzati. Gli importi fiscali e contributivi sono quelli già determinati nel prospetto.')
    def __init__(self,*args,catalog,**kwargs):
        super().__init__(*args,**kwargs)
        for key,label in COMPONENTS.items():
            choices=catalog['costs' if key in ('gross','employer') else 'debts']
            self.fields[key+'_account']=forms.ChoiceField(label='Conto · '+label,choices=[('','Seleziona')]+[(str(r['codice']),f"{r['codice']} · {r['descri']}") for r in choices])
        for key,label in KINDS.items():self.fields[key+'_due']=forms.DateField(label='Scadenza verificata · '+label,widget=DATE)
    def clean_date(self):
        d=self.cleaned_data['date']
        if d>timezone.localdate():raise forms.ValidationError('Non registrare operazioni future.')
        return d
    def clean(self):
        values=super().clean();accounts=[values.get(k+'_account') for k in KINDS]
        if all(accounts) and len(set(accounts))!=3:raise forms.ValidationError('Usa tre conti debito distinti per netti, ritenute e contributi.')
        return values


class PaymentForm(forms.Form):
    date=forms.DateField(label='Data effettiva del pagamento',widget=DATE)
    amount=forms.DecimalField(label='Importo pagato',max_digits=11,decimal_places=2,min_value=Decimal('.01'))
    reference=forms.CharField(label='Riferimento del pagamento / quietanza',max_length=160)
    confirmed=forms.BooleanField(label='Confermo che il pagamento è stato eseguito. Questa registrazione non dispone bonifici o invii F24.')
    def __init__(self,*args,catalog,dues,bulk=False,**kwargs):
        super().__init__(*args,**kwargs)
        self.fields['treasury']=forms.ChoiceField(label='Cassa o banca',choices=[('','Seleziona')]+[(str(r['codice']),r['descri']) for r in catalog['treasury']])
        if bulk:
            del self.fields['amount']
            self.fields['kind']=forms.ChoiceField(label='Salda tutti i residui del prospetto per',choices=KINDS.items())
        else:self.fields['due']=forms.ChoiceField(label='Debito da pagare',choices=[('','Seleziona')]+[(str(d['id']),f"{d['name']} · {KINDS[d['kind']]} · residuo {d['remaining']}") for d in dues if Decimal(d['remaining'])>0])
    clean_date=PostingForm.clean_date


class ReversalForm(forms.Form):
    date=forms.DateField(label='Data dello storno',widget=DATE)
    reason=forms.CharField(label='Motivo della rettifica',max_length=160)
    confirmed=forms.BooleanField(label='Confermo la rettifica contabile. Non viene movimentato denaro.')
    clean_date=PostingForm.clean_date
