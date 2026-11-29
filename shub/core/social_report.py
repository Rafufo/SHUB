"""Bilancio sociale (art. 14 CTS, linee guida DM 4 luglio 2019).

Il testo qualitativo è redatto dal responsabile; la piattaforma aggiunge soltanto dati verificabili già
registrati, con fonte, data e perimetro. Nessun invio al RUNTS: il deposito risulta dal fascicolo annuale.
"""
import hashlib
import json
from datetime import date, timedelta
from decimal import Decimal
from io import BytesIO

from django import forms
from django.db import transaction
from django.db.models import Sum
from django.http import FileResponse, Http404, HttpResponseBadRequest, HttpResponseForbidden
from django.shortcuts import redirect, render
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods

from .access import membership_for, session_required
from .models import (AnnualFiling, AuditEvent, CulturalProject, ETSProfileVersion, FiveMilleGrant, FundraisingCampaign, Membership,
                     Organization, PersonnelLine, PublicBenefit, Volunteer, VolunteerExpense)
from .social_models import SocialReport

FIRST_YEAR = 2020
SOURCE = ('Linee guida per la redazione del bilancio sociale degli enti del Terzo settore · DM 4 luglio 2019, § 6',
          'https://www.gazzettaufficiale.it/eli/id/2019/08/09/19A05100/sg')

# (chiave, titolo, guida) per sezione; ogni voce richiede una risposta o la motivazione dell'omissione (§ 6).
SECTIONS = [
    ('method', '1. Metodologia adottata', 'Come è stato redatto il documento: standard, perimetro, fonti, persone coinvolte.', [
        ('standards', 'Standard di rendicontazione utilizzati', 'Indica gli eventuali standard o linee guida adottati oltre al DM 4 luglio 2019.'),
        ('changes', 'Cambiamenti di perimetro o di metodi di misurazione', 'Rispetto al periodo precedente; per il primo bilancio sociale indicalo espressamente.'),
        ('process', 'Processo di rendicontazione', 'Chi ha raccolto i dati, quali fonti, quali stakeholder sono stati coinvolti e come.'),
    ]),
    ('general', '2. Informazioni generali sull’ente', 'Identità dell’ente, missione e attività effettivamente svolte.', [
        ('identity', 'Nome, codice fiscale, partita IVA, forma giuridica e qualificazione CTS', 'Riporta i dati anagrafici; la sezione RUNTS e la forma dichiarate nel profilo sono mostrate qui sotto.'),
        ('seats', 'Sede legale e altre sedi', 'Indirizzo della sede legale e delle eventuali sedi operative.'),
        ('areas', 'Aree territoriali di operatività', 'Territori in cui l’ente ha operato nell’esercizio.'),
        ('mission', 'Valori e finalità perseguite (missione)', 'Missione e valori di riferimento.'),
        ('activities', 'Attività statutarie (art. 5 CTS) e attività effettivamente svolte', 'Evidenzia se il perimetro statutario è più ampio delle attività realizzate.'),
        ('secondary', 'Attività diverse, secondarie e strumentali', 'Attività ex art. 6 CTS svolte nell’esercizio, oppure motivazione dell’assenza.'),
        ('networks', 'Collegamenti con altri enti del Terzo settore', 'Reti, consorzi, partenariati stabili.'),
        ('context', 'Contesto di riferimento', 'Bisogni e caratteristiche del contesto in cui l’ente opera.'),
    ]),
    ('governance', '3. Struttura, governo e amministrazione', 'Base associativa, organi e coinvolgimento degli stakeholder.', [
        ('base', 'Consistenza e composizione della base sociale', 'Numero e tipologia di associati, se esistente.'),
        ('bodies', 'Organi di governo e controllo', 'Composizione, nominativi degli amministratori e delle cariche, data di prima nomina e durata.'),
        ('democracy', 'Democraticità interna e partecipazione degli associati', 'Quando rilevante rispetto alle previsioni statutarie.'),
        ('stakeholders', 'Mappatura degli stakeholder e modalità di coinvolgimento', 'Personale, soci, finanziatori, utenti, fornitori, pubblica amministrazione, collettività.'),
    ]),
    ('people', '4. Persone che operano per l’ente', 'Personale retribuito e volontari effettivamente operativi, compensi e rimborsi.', [
        ('staff', 'Tipologie, consistenza e composizione delle persone', 'Distingui personale retribuito e volontari; formazione, contratto applicato, attività dei volontari.'),
        ('pay', 'Struttura di compensi, retribuzioni e indennità di carica', 'Emolumenti a organi, dirigenti e associati; rapporto tra retribuzione annua lorda massima e minima (art. 16 CTS, limite 1:8).'),
        ('refunds', 'Rimborsi ai volontari', 'Modalità di regolamentazione; se usata l’autocertificazione, importo complessivo e numero di volontari.'),
    ]),
    ('activities', '5. Obiettivi e attività', 'Azioni realizzate, beneficiari, output ed effetti; fattori di rischio.', [
        ('actions', 'Azioni realizzate, beneficiari, output ed effetti', 'Coerenza con le finalità, livello di raggiungimento degli obiettivi e fattori che lo hanno influenzato.'),
        ('grants', 'Erogazioni (enti filantropici)', 'Elenco e importi delle erogazioni deliberate ed effettuate; per gli altri enti motiva la non applicabilità.'),
        ('risks', 'Fattori che possono compromettere i fini istituzionali', 'Rischi individuati e procedure adottate per prevenirli.'),
    ]),
    ('economy', '6. Situazione economico-finanziaria', 'Provenienza delle risorse, raccolte fondi e criticità.', [
        ('resources', 'Provenienza delle risorse economiche', 'Con indicazione separata dei contributi pubblici e privati.'),
        ('fundraising', 'Attività di raccolta fondi', 'Finalità generali e specifiche, strumenti di informazione al pubblico su risorse raccolte e destinazione.'),
        ('critical', 'Criticità della gestione e azioni di mitigazione', 'Segnalazioni degli amministratori.'),
    ]),
    ('other', '7. Altre informazioni', 'Contenziosi, ambiente, aspetti non finanziari, riunioni degli organi.', [
        ('disputes', 'Contenziosi e controversie rilevanti', 'In corso e rilevanti ai fini della rendicontazione sociale.'),
        ('environment', 'Informazioni ambientali', 'Impatti, politiche e indicatori, se rilevanti per le attività dell’ente.'),
        ('nonfinancial', 'Altre informazioni non finanziarie', 'Parità di genere, diritti umani, prevenzione della corruzione e altri aspetti sociali.'),
        ('meetings', 'Riunioni degli organi di gestione e approvazione del bilancio', 'Numero dei partecipanti, principali questioni trattate e decisioni adottate.'),
    ]),
    ('control', '8. Monitoraggio dell’organo di controllo', 'Modalità ed esiti del monitoraggio (art. 30, comma 7 CTS).', [
        ('monitoring', 'Monitoraggio e attestazione di conformità', 'Sintesi della relazione dell’organo di controllo e dei suoi esiti; se l’organo non è nominato, indicane il motivo.'),
    ]),
]
ITEMS = [(section, key) for section, _, _, items in SECTIONS for key, _, _ in items]


def euro(amount):
    return f'{Decimal(amount):,.2f}'.translate(str.maketrans('.,', ',.')) + ' €'


class ContentForm(forms.Form):
    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        for section, title, _, items in SECTIONS:
            for key, label, help_text in items:
                self.fields[key] = forms.CharField(label=label, help_text=help_text, required=False, max_length=8000,
                                                   widget=forms.Textarea(attrs={'rows': 4}))
                self.fields[key + '__na'] = forms.BooleanField(label='Non applicabile o omessa', required=False)
                self.fields[key + '__reason'] = forms.CharField(label='Motivazione', required=False, max_length=1000)

    def clean(self):
        data = super().clean()
        for _, key in ITEMS:
            if data.get(key + '__na'):
                if not (data.get(key + '__reason') or '').strip():
                    self.add_error(key + '__reason', 'Indica perché l’informazione non è esposta.')
                if (data.get(key) or '').strip():
                    self.add_error(key, 'Scegli tra testo e motivazione di non applicabilità.')
        return data

    def content(self):
        out = {}
        for _, key in ITEMS:
            na = bool(self.cleaned_data.get(key + '__na'))
            out[key] = {'text': '' if na else self.cleaned_data.get(key, '').strip(), 'na': na,
                        'reason': self.cleaned_data.get(key + '__reason', '').strip() if na else ''}
        return out

    def sections(self):
        return [{'key': s, 'title': t, 'intro': intro, 'items': [{'key': k, 'field': self[k], 'na': self[k + '__na'],
                                                                   'reason': self[k + '__reason']} for k, _, _ in items]}
                for s, t, intro, items in SECTIONS]


class ApproveForm(forms.Form):
    meeting = forms.DateField(label='Data della delibera di approvazione', widget=forms.DateInput(attrs={'type': 'date'}))
    body = forms.CharField(label='Organo che ha approvato', max_length=140)
    reference = forms.CharField(label='Estremi della delibera o del verbale', max_length=300)
    note = forms.CharField(label='Esito ed eventuali osservazioni dell’organo di controllo', max_length=2000, required=False,
                           widget=forms.Textarea(attrs={'rows': 3}))
    confirmed = forms.BooleanField(label='Confermo che l’organo competente ha approvato esattamente il PDF identificato qui sopra, dopo l’esame dell’organo di controllo ove nominato.')


class PublishForm(forms.Form):
    published_on = forms.DateField(label='Data di pubblicazione sul sito', widget=forms.DateInput(attrs={'type': 'date'}))
    public_url = forms.URLField(label='Indirizzo della pagina pubblica', max_length=500, assume_scheme='https')
    confirmed = forms.BooleanField(label='Confermo che il documento approvato è consultabile all’indirizzo indicato.')

    def clean_public_url(self):
        value = self.cleaned_data['public_url']
        if not value.startswith('https://'):
            raise forms.ValidationError('Indica un indirizzo https.')
        return value


def complete(content):
    return all((content.get(k) or {}).get('na') and (content.get(k) or {}).get('reason') or
               (content.get(k) or {}).get('text') for _, k in ITEMS)


def facts(org, year):
    """Dati già registrati in SHUB, con fonte e perimetro. Ordinati per un'impronta deterministica."""
    start, end = date(year, 1, 1), date(year, 12, 31)
    out = {'general': [], 'people': [], 'activities': [], 'economy': []}
    profile = ETSProfileVersion.objects.filter(organization=org, year=year).order_by('-revision').first()
    if profile:
        p = profile.payload
        src = f'Profilo ETS {year}, revisione {profile.revision} del {profile.created_at:%d/%m/%Y}'
        forms_ = {'association': 'Associazione', 'foundation': 'Fondazione', 'religious': 'Ente religioso civilmente riconosciuto', 'other': 'Altra forma'}
        sections = {'odv': 'ODV', 'aps': 'APS', 'philanthropic': 'Ente filantropico', 'social': 'Impresa sociale', 'network': 'Rete associativa', 'som': 'Società di mutuo soccorso', 'other': 'Altri ETS'}
        out['general'].append({'label': 'Forma e sezione RUNTS dichiarate', 'value': f"{forms_.get(p.get('entity_form'), 'Da verificare')} · {sections.get(p.get('section') or '', 'Sezione da verificare')}", 'source': src})
        if p.get('registration'):
            out['general'].append({'label': 'Iscrizione RUNTS', 'value': f"{p['registration']}" + (f" dal {date.fromisoformat(p['registered_on']):%d/%m/%Y}" if p.get('registered_on') else ''), 'source': src})
        if p.get('current_revenue') is not None:
            out['economy'].append({'label': 'Entrate complessive dell’esercizio dichiarate', 'value': euro(p['current_revenue']), 'source': src + ' · soglia art. 14, comma 1: oltre 1.000.000 €'})
    # Volontari iscritti nel registro con servizio sovrapposto all'esercizio.
    volunteers = Volunteer.objects.filter(organization=org, started__lte=end).exclude(ended__lt=start)
    count = volunteers.count()
    if count:
        occasional = volunteers.filter(occasional=True).count()
        out['people'].append({'label': 'Volontari nel registro con servizio nell’esercizio', 'value': f'{count} (di cui occasionali {occasional})',
                              'source': f'Registro volontari SHUB · servizio tra 01/01 e 31/12/{year}; non indica ore o continuità'})
    expenses = VolunteerExpense.objects.filter(claim__volunteer__organization=org, claim__status='approved', spent__range=(start, end))
    if expenses.exists():
        total = expenses.aggregate(t=Sum('amount'))['t']
        self_decl = expenses.filter(kind='self')
        self_total = self_decl.aggregate(t=Sum('amount'))['t'] or Decimal(0)
        people = self_decl.values('claim__volunteer').distinct().count()
        out['people'].append({'label': 'Rimborsi ai volontari approvati', 'value': f'{euro(total)} · di cui con autocertificazione {euro(self_total)} a {people} volontari',
                              'source': f'Richieste di rimborso approvate in SHUB · spese datate {year}'})
    lines = PersonnelLine.objects.filter(batch__organization=org, batch__status='posted', batch__period__range=(start, end))
    if lines.exists():
        kinds = {'employee': 'dipendenti', 'collaborator': 'collaboratori'}
        parts = []
        for kind, label in kinds.items():
            subset = lines.filter(kind=kind)
            people = subset.values('tax_code').distinct().count()
            if people:
                parts.append(f'{people} {label} · lordo {euro(subset.aggregate(t=Sum("gross"))["t"])}')
        out['people'].append({'label': 'Personale retribuito nei prospetti contabilizzati', 'value': '; '.join(parts),
                              'source': f'Prospetti del personale contabilizzati con competenza {year}'})
        annual = sorted(r['t'] for r in lines.filter(kind='employee').values('tax_code').annotate(t=Sum('gross')))
        if len(annual) >= 2 and annual[0] > 0:
            ratio = (annual[-1] / annual[0]).quantize(Decimal('0.01'))
            out['people'].append({'label': 'Rapporto retribuzione annua lorda massima / minima dei dipendenti', 'value': f'{ratio} : 1'.replace('.', ','),
                                  'source': 'Somma delle retribuzioni lorde registrate per persona nell’esercizio; periodi parziali e part-time non sono riproporzionati: verifica prima di attestare il limite 1:8'})
    projects = CulturalProject.objects.filter(organization=org, starts__lte=end, ends__gte=start).order_by('starts', 'pk')
    for project in projects:
        observations = project.observations.filter(observed__range=(start, end)).order_by('-observed', '-pk')
        last = observations.first()
        measured = (f'ultima rilevazione {last.value.normalize():f} {project.unit} il {last.observed:%d/%m/%Y} ({observations.count()} rilevazioni)'
                    if last else 'nessuna rilevazione nell’esercizio')
        out['activities'].append({'label': project.title, 'value': f'{project.indicator}: obiettivo {project.target.normalize():f} {project.unit}; {measured}' + (' · progetto concluso' if project.completed else ''),
                                  'source': f'Progetti SHUB · periodo {project.starts:%d/%m/%Y}–{project.ends:%d/%m/%Y}; destinatari: {project.audience}'})
    benefits = PublicBenefit.objects.filter(organization=org, received__range=(start, end)).exclude(scope='void')
    public = benefits.filter(scope='public')
    if public.exists():
        out['economy'].append({'label': 'Contributi pubblici specifici incassati', 'value': f'{public.count()} · {euro(public.aggregate(t=Sum("amount"))["t"])}',
                               'source': f'Registro trasparenza contributi SHUB · incassi {year}'})
    grants = FiveMilleGrant.objects.filter(organization=org, received__range=(start, end))
    if grants.exists():
        out['economy'].append({'label': 'Cinque per mille incassato', 'value': euro(grants.aggregate(t=Sum('amount'))['t']),
                               'source': f'Cinque per mille SHUB · accrediti {year}'})
    for campaign in FundraisingCampaign.objects.filter(organization=org, starts__lte=end, ends__gte=start).order_by('starts', 'pk'):
        out['economy'].append({'label': 'Raccolta fondi: ' + campaign.title, 'value': campaign.objective,
                               'source': f'Raccolte fondi SHUB · {campaign.starts:%d/%m/%Y}–{campaign.ends:%d/%m/%Y}; importi nel rendiconto della raccolta'})
    filing = AnnualFiling.objects.filter(organization=org, year=year).values('approval_date', 'filing_date', 'protocol', 'schema').first()
    if filing and filing['approval_date']:
        value = f"approvato il {filing['approval_date']:%d/%m/%Y}" + (f"; deposito {filing['protocol']} del {filing['filing_date']:%d/%m/%Y}" if filing['filing_date'] else '')
        out['economy'].append({'label': f'Bilancio d’esercizio (schema {filing["schema"]})', 'value': value, 'source': 'Fascicolo annuale SHUB'})
    return out


def digest(value):
    return hashlib.sha256(json.dumps(value, sort_keys=True, ensure_ascii=False, default=str).encode()).hexdigest()


def render_pdf(org, year, content, data, approval=None):
    from .annual_filing import pdf  # PDF/A già usato per i bilanci annuali
    sections = [{'title': title, 'facts': data.get(key, []),
                 'items': [{'label': label, **content[k]} for k, label, _ in items]} for key, title, _, items in SECTIONS]
    return pdf('social_report_pdf.html', {'org': org, 'year': year, 'sections': sections, 'approval': approval,
                                          'source_title': SOURCE[0], 'generated': timezone.localtime()})


def audit(member, action, year):
    AuditEvent.objects.create(organization=member.organization, actor=member.user, action='social_report.' + action, target=str(year))


def transition(member, year, action, form, revision, pdf_id):
    org = member.organization
    with transaction.atomic():
        Organization.objects.select_for_update().get(pk=org.pk)
        if not Membership.objects.filter(pk=member.pk, role='owner', active=True, user__is_active=True).exists():
            raise ValueError('L’operazione richiede un responsabile attivo.')
        report = SocialReport.objects.select_for_update().filter(organization=org, year=year).first()
        if str(report.revision if report else 0) != revision:
            raise ValueError('Il bilancio sociale è cambiato nel frattempo. Ricarica la pagina prima di continuare.')
        if report and report.approval_date and action != 'publish':
            raise ValueError('Il bilancio sociale approvato è conservato e non può essere modificato.')
        values = form.cleaned_data
        if action in ('save', 'generate'):
            content = form.content()
            if action == 'generate' and not complete(content):
                raise ValueError('Per generare il PDF ogni voce richiede un testo o la motivazione della sua omissione.')
            report = report or SocialReport(organization=org, year=year, author=member.user)
            report.payload = {**report.payload, 'content': content}
            report.report_pdf, report.pdf_sha256, report.sources_digest, report.generated_at = None, '', '', None
            if action == 'generate':
                data = facts(org, year)
                report.payload['facts'] = data
                report.report_pdf = render_pdf(org, year, content, data)
                report.pdf_sha256 = hashlib.sha256(report.report_pdf).hexdigest()
                report.sources_digest, report.generated_at = digest(data), timezone.now()
        elif not report or not report.report_pdf:
            raise ValueError('Genera prima il PDF del bilancio sociale.')
        elif action == 'approve':
            if year >= timezone.localdate().year:
                raise ValueError('Il bilancio sociale si approva dopo la chiusura dell’esercizio.')
            if not date(year, 12, 31) < values['meeting'] <= timezone.localdate():
                raise ValueError('La delibera deve essere successiva alla chiusura dell’esercizio e non futura.')
            if pdf_id != report.pdf_sha256 or hashlib.sha256(bytes(report.report_pdf)).hexdigest() != report.pdf_sha256:
                raise ValueError('Il PDF indicato non corrisponde all’ultima versione generata. Scaricalo di nuovo prima di approvarlo.')
            if digest(facts(org, year)) != report.sources_digest:
                raise ValueError('I dati registrati in piattaforma sono cambiati dopo la generazione. Rigenera e verifica il PDF.')
            approval = {'meeting': values['meeting'].isoformat(), 'body': values['body'], 'reference': values['reference'],
                        'note': values['note'], 'draft_sha256': report.pdf_sha256}
            report.payload = {**report.payload, 'approval': approval}
            report.report_pdf = render_pdf(org, year, report.payload['content'], report.payload['facts'],
                                           {**approval, 'meeting': values['meeting']})
            report.pdf_sha256 = hashlib.sha256(report.report_pdf).hexdigest()
            report.approval_date = values['meeting']
        else:
            if not report.approval_date:
                raise ValueError('Registra la pubblicazione dopo l’approvazione.')
            if report.published_on:
                raise ValueError('La pubblicazione è già registrata.')
            if not report.approval_date <= values['published_on'] <= timezone.localdate():
                raise ValueError('La data di pubblicazione deve essere compresa tra l’approvazione e oggi.')
            report.published_on, report.public_url = values['published_on'], values['public_url']
        report.revision += 1
        report.save()
        audit(member, action, year)


FORMS = {'save': ContentForm, 'generate': ContentForm, 'approve': ApproveForm, 'publish': PublishForm}


@never_cache
@session_required
@require_http_methods(['GET', 'POST'])
def social_report(request, organization_id):
    member = membership_for(request, organization_id)
    org = member.organization
    today = timezone.localdate()
    text = request.GET.get('year', str(today.year - 1))
    if not (text.isascii() and text.isdigit() and len(text) == 4 and FIRST_YEAR <= int(text) <= today.year):
        return HttpResponseBadRequest('Anno non valido.')
    year = int(text)
    report = SocialReport.objects.filter(organization=org, year=year).first()
    if request.method == 'GET' and request.GET.get('file') == 'pdf':
        if not report or not report.report_pdf:
            raise Http404
        name = f'bilancio-sociale-{year}.pdf' if report.approval_date else f'bozza-bilancio-sociale-{year}.pdf'
        return FileResponse(BytesIO(bytes(report.report_pdf)), as_attachment=True, filename=name, content_type='application/pdf')
    owner = member.role == 'owner'
    stored = (report.payload.get('content') if report else None) or {}
    initial = {}
    for _, key in ITEMS:
        item = stored.get(key) or {}
        initial.update({key: item.get('text', ''), key + '__na': item.get('na', False), key + '__reason': item.get('reason', '')})
    forms_ = {'content': ContentForm(initial=initial), 'approve': ApproveForm(), 'publish': PublishForm()}
    error, status = '', 200
    if request.method == 'POST':
        if not owner:
            return HttpResponseForbidden('Solo il responsabile redige e approva il bilancio sociale.')
        action = request.POST.get('action', '')
        if action not in FORMS:
            return HttpResponseBadRequest('Operazione non disponibile.')
        form = FORMS[action](request.POST)
        forms_['content' if action in ('save', 'generate') else action] = form
        if not form.is_valid():
            error, status = 'Controlla i campi evidenziati.', 400
        else:
            try:
                transition(member, year, action, form, request.POST.get('revision', ''), request.POST.get('pdf', ''))
                return redirect(f'{request.path}?year={year}&esito={action}')
            except ValueError as exc:
                error, status = str(exc), 409
        report = SocialReport.objects.filter(organization=org, year=year).first()
    live = facts(org, year)
    frozen = (report.payload.get('facts') if report and report.report_pdf else None)
    done = {'save': 'Bozza salvata.', 'generate': 'PDF generato: scaricalo e sottoponilo all’organo competente.',
            'approve': 'Approvazione registrata. Il PDF approvato è conservato.', 'publish': 'Pubblicazione registrata.'}
    data = frozen if report and report.approval_date else live
    sections = forms_['content'].sections()
    for section in sections:
        section['facts'] = data.get(section['key'], [])
    filled = sum(1 for _, k in ITEMS if (stored.get(k) or {}).get('text') or (stored.get(k) or {}).get('reason'))
    return render(request, 'core/social_report.html', {
        'org': org, 'year': year, 'years': range(today.year, FIRST_YEAR - 1, -1), 'report': report, 'owner': owner,
        'sections': sections, 'content_form': forms_['content'], 'approve_form': forms_['approve'], 'publish_form': forms_['publish'],
        'error': error, 'done': done.get(request.GET.get('esito', '')) if request.method == 'GET' else '',
        'closed': year < today.year, 'revision': report.revision if report else 0, 'filled': filled, 'total': len(ITEMS),
        'stale': bool(report and report.report_pdf and not report.approval_date and digest(live) != report.sources_digest),
        'approval': report.payload.get('approval') if report else None, 'source': SOURCE,
        'linked_filing': AnnualFiling.objects.filter(organization=org, year=year, approval_date__isnull=False).exists(),
        'deadline': date(year, 12, 31) + timedelta(days=180), 'locked': bool(report and report.approval_date),
    }, status=status)
