"""Declared facts, not inferred legal status or a duplicate issuer master."""
from datetime import date
from django import forms
from django.utils import timezone
from .models import DocumentVersion


def day(label, **kw):
    return forms.DateField(label=label, widget=forms.DateInput(attrs={'type': 'date'}, format='%Y-%m-%d'), **kw)


YESNO = [('unknown', 'Da verificare'), ('yes', 'Sì'), ('no', 'No')]


class ProfileForm(forms.Form):
    starts = day('Inizio esercizio')
    ends = day('Chiusura esercizio')
    entity_form = forms.ChoiceField(label='Forma dell’ente', choices=[('association', 'Associazione'), ('foundation', 'Fondazione'), ('religious', 'Ente religioso civilmente riconosciuto'), ('other', 'Altra forma')])
    legal_personality = forms.ChoiceField(label='Personalità giuridica', choices=YESNO)
    runts_status = forms.ChoiceField(label='Stato RUNTS riferito all’esercizio', choices=[('unknown', 'Da verificare'), ('pending', 'Domanda in corso'), ('registered', 'Iscritto'), ('removed', 'Cancellato')])
    section = forms.ChoiceField(label='Sezione RUNTS', required=False, choices=[('', 'Da verificare'), ('odv', 'Organizzazioni di volontariato'), ('aps', 'Associazioni di promozione sociale'), ('philanthropic', 'Enti filantropici'), ('social', 'Imprese sociali'), ('network', 'Reti associative'), ('som', 'Società di mutuo soccorso'), ('other', 'Altri enti del Terzo settore')])
    registered_on = day('Data di iscrizione', required=False)
    registration = forms.CharField(label='Numero o estremi dell’iscrizione', max_length=250, required=False)
    business = forms.ChoiceField(label='Attività esercitata principalmente o esclusivamente in forma di impresa commerciale', choices=YESNO, help_text='È la condizione contabile dell’art. 13, comma 4, distinta dalla qualifica fiscale.')
    tax_status = forms.ChoiceField(label='Qualifica fiscale dichiarata', choices=[('unknown', 'Da verificare'), ('noncommercial', 'Ente non commerciale'), ('commercial', 'Ente commerciale')])
    tax_regime = forms.ChoiceField(label='Regime fiscale dichiarato', choices=[('unknown', 'Da verificare'), ('ordinary', 'Ordinario'), ('art80', 'Forfetario art. 80 CTS'), ('art86', 'Forfetario art. 86 CTS (ODV/APS)'), ('other', 'Altro regime')], help_text='Dalla decorrenza, art. 86 e altri regimi dichiarati bloccano le nuove emissioni nel ciclo IVA ordinario.')
    regime_since = day('Decorrenza del regime', required=False)
    previous_revenue = forms.DecimalField(label='Ricavi, rendite, proventi ed entrate dell’esercizio precedente (€)', required=False, min_value=0, max_digits=14, decimal_places=2, help_text='Base per la scelta dello schema di bilancio. Vuoto significa dato non verificato, non zero.')
    current_revenue = forms.DecimalField(label='Ricavi, rendite, proventi ed entrate dell’esercizio chiuso (€)', required=False, min_value=0, max_digits=14, decimal_places=2, help_text='Totale annuale completo, non il solo saldo di cassa. Compilare dopo la chiusura dell’esercizio.')
    emoluments = forms.ChoiceField(label='Emolumenti, compensi o corrispettivi attribuiti a organi, dirigenti o associati', choices=YESNO)
    reference = forms.CharField(label='Fonti dei dati e delle verifiche', max_length=2000, widget=forms.Textarea(attrs={'rows': 3}), help_text='Ad esempio: visura RUNTS, statuto, bilancio precedente e prospetto delle entrate. Indica anche le rettifiche rispetto ai dati contabili.')
    reason = forms.CharField(label='Motivo della versione', max_length=1000, widget=forms.Textarea(attrs={'rows': 2}))
    confirmed = forms.BooleanField(label='Confermo i dati di questo esercizio e lascio «Da verificare» o vuoti quelli non ancora accertati.')

    def __init__(self, *args, year, **kwargs):
        self.year = year
        super().__init__(*args, **kwargs)

    def clean(self):
        d = super().clean()
        starts, ends = d.get('starts'), d.get('ends')
        if starts and ends:
            if ends.year != self.year:
                self.add_error('ends', 'La chiusura deve appartenere all’anno selezionato.')
            if not 0 <= (ends - starts).days <= 365:
                self.add_error('starts', 'Indica un esercizio di durata non superiore a 366 giorni.')
            if d.get('current_revenue') is not None and ends >= timezone.localdate():
                self.add_error('current_revenue', 'Il totale annuale si conferma dopo la chiusura dell’esercizio.')
        registered = d.get('registered_on')
        if d.get('runts_status') in ('registered', 'removed'):
            for field in ('section', 'registered_on', 'registration'):
                if not d.get(field):
                    self.add_error(field, 'Richiesto per un’iscrizione dichiarata.')
        elif any(d.get(f) for f in ('registered_on', 'registration')):
            self.add_error('runts_status', 'Gli estremi di iscrizione richiedono lo stato Iscritto o Cancellato.')
        if registered and (registered > timezone.localdate() or (ends and registered > ends)):
            self.add_error('registered_on', 'L’iscrizione non può essere futura o successiva all’esercizio indicato.')
        if d.get('entity_form') == 'foundation' and d.get('legal_personality') == 'no':
            self.add_error('legal_personality', 'Verifica la personalità giuridica della fondazione.')
        if d.get('tax_regime') not in (None, 'unknown') and not d.get('regime_since'):
            self.add_error('regime_since', 'Indica la decorrenza del regime dichiarato.')
        if d.get('regime_since') and (d['regime_since'] > timezone.localdate() or (ends and d['regime_since'] > ends)):
            self.add_error('regime_since', 'La decorrenza non può essere futura o successiva all’esercizio.')
        if d.get('tax_regime') == 'art86' and d.get('section') not in ('odv', 'aps'):
            self.add_error('tax_regime', 'L’art. 86 è riservato alle ODV e APS: verifica sezione e regime.')
        return d


GROUPS = [
    ('Esercizio e natura dell’ente', ['starts', 'ends', 'entity_form', 'legal_personality']),
    ('Iscrizione RUNTS', ['runts_status', 'section', 'registered_on', 'registration']),
    ('Inquadramento contabile e fiscale', ['business', 'tax_status', 'tax_regime', 'regime_since']),
    ('Dati per le soglie annuali', ['previous_revenue', 'current_revenue', 'emoluments']),
    ('Verifica e motivazione', ['reference', 'reason', 'confirmed']),
]


class EvidenceForm(forms.Form):
    performed_on = day('Data dell’adempimento')
    reference = forms.CharField(label='Protocollo o estremi del riscontro', max_length=500)
    public_url = forms.URLField(label='Pagina pubblica del documento', max_length=500, required=False)
    document = forms.ModelChoiceField(label='Documento esterno già archiviato (facoltativo)', queryset=DocumentVersion.objects.none(), required=False)
    confirmed = forms.BooleanField(label='Confermo l’adempimento effettivamente eseguito e la corrispondenza del riscontro con questo esercizio.')

    def __init__(self, *args, org, **kwargs):
        super().__init__(*args, **kwargs)
        self.fields['document'].queryset = DocumentVersion.objects.filter(document__organization=org).select_related('document')
        self.fields['document'].label_from_instance = lambda v: f'{v.document.title} · {v.original_name}'
        self.fields['document'].widget.attrs['data-document-profile']='ets_evidence'

    def clean_performed_on(self):
        value = self.cleaned_data['performed_on']
        if value > timezone.localdate():
            raise forms.ValidationError('La data non può essere futura.')
        return value
