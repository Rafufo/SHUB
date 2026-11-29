from datetime import date
from decimal import Decimal

from django import forms
from django.utils import timezone

from .models import DocumentVersion


def amount(label, **kwargs):
    return forms.DecimalField(label=label, min_value=0, max_digits=14, decimal_places=2, **kwargs)


class VatSettingsForm(forms.Form):
    vat_frequency = forms.ChoiceField(label='Liquidazione IVA', choices=[('month', 'Mensile'), ('quarter', 'Trimestrale per opzione'), ('none', 'Non applicabile, secondo verifica dell’ente')])
    deduction_mode = forms.ChoiceField(label='Detraibilità acquisti', choices=[('individual', 'Conferma la percentuale per ciascuna riga'), ('full', 'Detrazione piena per tutte le righe IVA ordinarie')])
    opening_credit = amount('Credito IVA annuale ancora disponibile (€)')
    vat_notes = forms.CharField(label='Fonte della periodicità, del credito e della detrazione', max_length=1000, widget=forms.Textarea(attrs={'rows': 2}))
    confirmed = forms.BooleanField(label='Confermo il perimetro IVA e la completezza dei registri contabili per il calcolo ordinario.')


class PeriodInputForm(forms.Form):
    period = forms.IntegerField(min_value=1, max_value=12)
    annual_credit = amount('Credito annuale da usare in questo periodo (€)')
    advance = amount('Acconto IVA imputabile all’ultimo periodo (€)')
    explanation = forms.CharField(label='Estremi e verifica del calcolo', max_length=500)


class DeductionForm(forms.Form):
    line = forms.IntegerField(min_value=1, max_value=2**63-1)
    ratio = forms.DecimalField(min_value=0, max_value=100, max_digits=5, decimal_places=2, label='Detrazione (%)')
    explanation = forms.CharField(label='Criterio di detrazione', max_length=500)


class PayrollFactsForm(forms.Form):
    withholding_month = forms.RegexField(r'^[0-9]{4}-(0[1-9]|1[0-2])$', label='Mese ritenuta (AAAA-MM)', required=False)
    withholding_code = forms.ChoiceField(label='Tributo erariale', required=False, choices=[('', 'Da verificare'), ('1001','1001 · Ritenute su retribuzioni e assimilati')])
    income_year = forms.IntegerField(label='Anno fiscale della certificazione CU', min_value=2025, max_value=9998, required=False)
    taxable_income = amount('Imponibile fiscale dal prospetto paghe (€)', required=False)
    insurance_base = amount('Imponibile previdenziale dal prospetto paghe (€)', required=False)
    worker_contribution = amount('Contributi a carico del lavoratore (€)', required=False)
    position = forms.RegexField(r'^[A-Z0-9]{4,20}$', label='Posizione previdenziale', required=False)
    contract = forms.CharField(label='Codici rapporto e qualifica dal prospetto paghe', max_length=100, required=False)
    office = forms.RegexField(r'^[0-9]{4}$', label='Codice sede INPS per F24', required=False)
    contribution_code = forms.RegexField(r'^[A-Z0-9]{1,4}$', label='Causale contributo INPS per F24', required=False)
    source = forms.CharField(label='Riferimento al prospetto paghe verificato', max_length=250)
    confirmed = forms.BooleanField(label='Confermo la corrispondenza con le paghe. Se indico sede e causale, l’intero debito selezionato è attribuibile a quella posizione INPS.')

    def __init__(self, *args, item, **kwargs):
        self.item = item
        super().__init__(*args, **kwargs)

    def clean(self):
        data = super().clean()
        ref = data.get('withholding_month')
        if ref and (not self.item['payment_month'] or ref != self.item['payment_month']):
            self.add_error('withholding_month', 'Nel percorso ordinario il mese deve coincidere con il pagamento netto completato nello stesso mese.')
        if ref and ref > timezone.localdate().strftime('%Y-%m'):
            self.add_error('withholding_month', 'Il mese del pagamento non può essere futuro.')
        code = data.get('withholding_code')
        if bool(ref) != bool(code):
            self.add_error('withholding_code', 'Indica mese e codice insieme.')
        year = data.get('income_year')
        month = self.item['payment_month']
        if year and (not month or year not in (int(month[:4]), int(month[:4]) - (month.endswith('-01')))):
            self.add_error('income_year', 'Valore incoerente con il pagamento netto. Per le somme di gennaio verifica la cassa allargata sulle date effettive.')
        if year and month and year < int(month[:4]):
            days = [date.fromisoformat(p['posted']).day for p in self.item['paid'].get('net', [])]
            if not days or max(days) > 12:
                self.add_error('income_year', 'Il pagamento risulta completato dopo il 12 gennaio.')
        contribution = data.get('worker_contribution')
        if contribution is not None and contribution > Decimal(self.item['person']['social']):
            self.add_error('worker_contribution', 'Il contributo del lavoratore supera il debito contributivo del prospetto.')
        if any(data.get(field) for field in ('office', 'contribution_code')) and not all(data.get(field) for field in ('office', 'contribution_code','position')):
            self.add_error('office', 'Indica sede, causale e posizione insieme.')
        return data


class FiscalOutcomeForm(forms.Form):
    outcome = forms.ChoiceField(label='Esito', choices=[('accepted', 'Accettato o versato'), ('rejected', 'Scartato o da integrare')])
    date = forms.DateField(label='Data dell’esito', widget=forms.DateInput(attrs={'type': 'date'}, format='%Y-%m-%d'))
    protocol = forms.CharField(label='Protocollo o riferimento', max_length=120)
    evidence = forms.ModelChoiceField(label='Ricevuta già archiviata', queryset=DocumentVersion.objects.none())
    note = forms.CharField(label='Nota', max_length=500, required=False)
    confirmed = forms.BooleanField(label='Confermo che il riscontro si riferisce a questa versione.')

    def __init__(self, *args, org, **kwargs):
        super().__init__(*args, **kwargs)
        self.fields['evidence'].queryset = DocumentVersion.objects.filter(document__organization=org).select_related('document')
        self.fields['evidence'].label_from_instance = lambda v: f'{v.document.title} · {v.original_name}'
        self.fields['evidence'].widget.attrs['data-document-profile']='fiscal_receipt'
