"""Deterministic, deliberately bounded checks on confirmed exercise facts.

No ledger writes, inferred registration, portal submissions or universal fiscal calendar.
Source references and applicability are returned with each result.
"""
from datetime import date, timedelta
from decimal import Decimal
from django.utils import timezone
from .models import AnnualDepositEvent, AnnualFiling, ETSProfileVersion, ETSComplianceEvent, SocialReport

RULES_VERSION = '2026-11-18.1'
SOURCES = {
    'schema': ('Art. 13 CTS · circolare ministeriale 6/2024', 'https://www.lavoro.gov.it/documenti-e-norme/normativa/circolare-n-6-del-09082024'),
    'aggregated': ('Modello E · circolare ministeriale 6/2026', 'https://servizi.lavoro.gov.it/runts/it-it/News/Dettaglio/Id/13'),
    'deposit': ('Art. 48 CTS · DM 2/2026', 'https://servizi.lavoro.gov.it/runts/it-it/News/Dettaglio/Id/12/Pubblicato-in-Gazzetta-Ufficiale-il-DM-22026-recante-modifiche-al-DM-1062020'),
    'social': ('Art. 14 CTS · bilancio sociale e compensi', 'https://www.lavoro.gov.it/documenti-e-norme/normative/Documents/2017/Decreto-legislativo-03072017-n-117-Codice-del-Terzo-settore.pdf'),
}
SCOPE_NOTE = ('Verifiche su schema di bilancio, deposito annuale RUNTS e art. 14 CTS. '
              'Il risultato dipende dai dati confermati per l’esercizio e non copre tutti gli obblighi fiscali. '
              'Imprese sociali, attività principalmente commerciali, enti religiosi, primi esercizi di iscrizione '
              'e variazioni di qualifica richiedono una verifica specifica. I termini indicati sono quelli ordinari: '
              'festività, proroghe e disposizioni dell’ufficio competente vanno verificati prima dell’invio.')
STATUS = {'required': 'Da adempiere', 'review': 'Da verificare', 'not_required': 'Non richiesto per i dati indicati', 'info': 'Schema individuato'}


def current_profile(org, year):
    return ETSProfileVersion.objects.filter(organization_id=org, year=year).order_by('-revision').first()


def scope_issue(p):
    if p['runts_status'] != 'registered':
        return 'L’iscrizione valida per questo esercizio non è confermata. Verifica la posizione RUNTS.'
    if p['section'] in ('social', 'som') or p['entity_form'] in ('religious', 'other'):
        return 'Questa natura o sezione dell’ente richiede un inquadramento specifico; non si applicano automaticamente le regole ordinarie.'
    if p['business'] != 'no':
        return 'Verifica la forma di esercizio dell’attività: gli ETS che operano principalmente o esclusivamente come impresa commerciale seguono disposizioni specifiche.'
    if date.fromisoformat(p['registered_on']) > date.fromisoformat(p['starts']):
        return 'L’iscrizione è intervenuta durante l’esercizio: verifica il primo bilancio soggetto a deposito e il periodo da rappresentare.'
    return ''


def schema_for(p):
    issue = scope_issue(p)
    if issue:
        return 'review', issue
    amount = p.get('previous_revenue')
    if amount is None:
        return 'review', 'Manca il totale verificato dell’esercizio precedente; non è possibile scegliere automaticamente lo schema.'
    amount = Decimal(amount)
    if amount <= 60000:
        if date.fromisoformat(p['ends']) < date(2026, 3, 21):
            return 'review', 'L’esercizio è chiuso prima dell’entrata in vigore del Modello E: verifica la disciplina transitoria.'
        return 'E', 'Entrate precedenti non superiori a 60.000 €: è possibile scegliere il rendiconto per cassa aggregato (Modello E).'
    if p['legal_personality'] == 'unknown':
        return 'review', 'Conferma la personalità giuridica per individuare lo schema.'
    if amount <= 300000 and p['legal_personality'] == 'no':
        return 'D', 'Ente privo di personalità giuridica ed entrate precedenti non superiori a 300.000 €: è possibile scegliere il rendiconto per cassa (Modello D).'
    return 'ABC', 'Occorrono stato patrimoniale, rendiconto gestionale e relazione di missione (Modelli A, B e C).'


def model_e_available(p):
    return (schema_for(p)[0] == 'E' and p['starts'][5:] == '01-01'
            and p['ends'][5:] == '12-31' and p['starts'][:4] == p['ends'][:4])


def filing_schemas(p):
    schema, _ = schema_for(p)
    if schema == 'review' or p['starts'] != p['ends'][:4] + '-01-01' or p['ends'][5:] != '12-31':
        return ()
    if schema == 'E':
        return ('E', 'D', 'ABC') if p['legal_personality'] == 'no' else ('E', 'ABC')
    return ('D', 'ABC') if schema == 'D' else ('ABC',)


def assess(profile, today=None):
    if not profile:
        return []
    today = today or timezone.localdate()
    p = profile.payload
    base = f'/organizations/{profile.organization_id}/'
    end = date.fromisoformat(p['ends'])
    ordinary_due = end + timedelta(days=180)
    issue = scope_issue(p)
    checks = []

    def add(code, title, status, reason, source, due=None, action_url='', action_label=''):
        title_source, source_url = SOURCES[source]
        row = dict(code=code, title=title, status=status, status_label=STATUS[status], reason=reason,
                   due=due, source_title=title_source, source_url=source_url, action_url=action_url,
                   action_label=action_label, completion='', can_record=False, can_withdraw=False)
        checks.append(row)
        return row

    schema, reason = schema_for(p)
    filing_url = base + f'contabilita/rendiconto/pratica/?year={profile.year}'
    available = bool(filing_schemas(p))
    schema_row = add('schema', 'Schema del bilancio annuale', 'review' if schema == 'review' else 'info', reason,
                    'aggregated' if schema == 'E' else 'schema', action_url=filing_url if available else '',
                    action_label='Prepara il bilancio dai movimenti contabili' if available else '')
    if schema != 'review' and not available:
        schema_row['reason'] += ' La generazione di questo schema o periodo non è ancora disponibile nella piattaforma.'
    deposit = add('deposit', 'Deposito del bilancio e degli allegati RUNTS', 'review' if issue else 'required',
                 issue or 'Deposita il bilancio approvato e gli allegati applicabili, inclusi i rendiconti delle raccolte fondi. Termine ordinario: 180 giorni dalla chiusura.',
                 'deposit', due=ordinary_due if not issue else None,
                 action_url=filing_url if available else '', action_label='Apri il fascicolo del bilancio' if available else '')

    current = p.get('current_revenue')
    threshold_issue = issue or ('L’esercizio non è ancora chiuso: le soglie annuali saranno valutate sul totale definitivo.' if end >= today else '')
    threshold_issue = threshold_issue or ('Manca il totale completo delle entrate dell’esercizio chiuso.' if current is None else '')
    amount = Decimal(current) if current is not None else Decimal(0)
    social_status = 'review' if threshold_issue else 'required' if amount > 1000000 else 'not_required'
    social = add('social', 'Bilancio sociale: deposito e pubblicazione', social_status,
        threshold_issue or ('Le entrate dell’esercizio superano 1.000.000 €: occorrono bilancio sociale, deposito e pubblicazione sul sito dell’ente.' if social_status == 'required'
                            else 'La soglia strettamente superiore a 1.000.000 € dell’art. 14, comma 1, non è superata. Restano da valutare eventuali obblighi specifici.'),
        'social', due=ordinary_due if social_status == 'required' else None,
        action_url=base + f'contabilita/rendiconto/sociale/?year={profile.year}', action_label='Apri il bilancio sociale')
    comp_issue = threshold_issue or ('Verifica se sono stati attribuiti compensi ai soggetti indicati dall’art. 14, comma 2.' if amount > 100000 and p['emoluments'] == 'unknown' else '')
    comp_status = 'review' if comp_issue else 'required' if amount > 100000 and p['emoluments'] == 'yes' else 'not_required'
    add('compensation', 'Pubblicazione annuale dei compensi', comp_status,
        comp_issue or ('Entrate superiori a 100.000 € e compensi attribuiti: pubblica e mantieni aggiornate le informazioni sul sito dell’ente o della rete. La norma non fissa qui un giorno unico di scadenza.' if comp_status == 'required'
                       else 'Non risulta superata la soglia di 100.000 € oppure non risultano compensi attribuiti ai soggetti indicati dalla norma.'), 'social')

    # Existing, actually deposited platform filing is stronger than a manual completion tick.
    calendar = p['starts'] == f'{profile.year}-01-01' and p['ends'] == f'{profile.year}-12-31'
    if calendar and not issue:
        filing = AnnualFiling.objects.filter(organization_id=profile.organization_id, year=profile.year).first()
        if filing and filing.filing_date and filing.approval_date and filing.protocol and filing.receipt:
            deposit['completion'] = f'Deposito registrato nel fascicolo il {filing.filing_date:%d/%m/%Y} · {filing.protocol}'
            deposit['action_url'], deposit['action_label'] = filing_url, 'Consulta fascicolo e ricevuta'
            if social['status'] == 'required':
                event = AnnualDepositEvent.objects.filter(package__filing=filing, outcome='deposited').select_related('package').first()
                publication = SocialReport.objects.filter(organization_id=profile.organization_id, year=profile.year,
                    approval_date__isnull=False, published_on__isnull=False).exclude(public_url='').defer('report_pdf').first()
                if event and publication and any(a['type'] == 'Bilancio sociale' and a['sha256'] == publication.pdf_sha256
                                                  for a in event.package.manifest['files']):
                    social['completion'] = f'Depositato il {event.effective_on:%d/%m/%Y} e pubblicato il {publication.published_on:%d/%m/%Y}'
    events = {}
    for event in ETSComplianceEvent.objects.filter(profile=profile, rules_version=RULES_VERSION).order_by('-pk'):
        events.setdefault(event.code, event)
    for row in checks:
        if row['status'] != 'required':
            continue
        event = events.get(row['code'])
        if not row['completion'] and event and event.action == 'record':
            row['completion'] = f'Adempimento esterno attestato il {event.performed_on:%d/%m/%Y} · {event.reference}'
            row['can_withdraw'] = True
        row['can_record'] = not bool(row['completion']) and end < today
    return checks


def agenda_rows(org):
    versions = ETSProfileVersion.objects.filter(organization_id=org).order_by('year', '-revision')
    seen, rows = set(), []
    for profile in versions:
        if profile.year in seen:
            continue
        seen.add(profile.year)
        for check in assess(profile):
            if check['due'] is None or check['status'] != 'required':
                continue
            rows.append(dict(key=f'compliance:{profile.year}-{check["code"]}', kind='compliance',
                title=f'{check["title"]} · esercizio {profile.year}', due=check['due'].isoformat(),
                url=f'/organizations/{org}/profilo-ets/?year={profile.year}#{check["code"]}', amount=None,
                direction='', state='done' if check['completion'] else 'open', phase=check['completion'] or 'Termine ordinario da verificare prima dell’invio',
                reference=f'{check["source_title"]} · regole {RULES_VERSION} · profilo v{profile.revision}'))
    return rows
