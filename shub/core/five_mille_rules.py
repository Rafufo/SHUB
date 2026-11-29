"""Regole di rendicontazione del cinque per mille (D.D. n. 257 del 15 ottobre 2026, Allegati 1 e 2).

Ambito (art. 3, comma 2 del decreto; par. 13 degli allegati):
- Allegato 1, modelli A e B: contributi dell'anno finanziario 2020 e, dal 2021, contributi inferiori a 20.000 €;
- Allegato 2, piattaforma servizi.lavoro.gov.it: dall'anno finanziario 2021, contributi pari o superiori a 20.000 €;
- anni finanziari fino al 2019: modulistica precedente (non gestiti qui).
"""
from calendar import monthrange
from datetime import timedelta
from decimal import Decimal

RULES = 'D.D. 257/2026'
THRESHOLD = Decimal('20000')
PEC = 'rendicontazione5xmille@pec.lavoro.gov.it'
PORTAL = 'https://servizi.lavoro.gov.it/'
SUPPORT = 'https://urponline.lavoro.gov.it/s/crea-case'
SOURCES = [
    ('D.D. n. 257 del 15 ottobre 2026', 'https://lavoro.gov.it/documenti-e-norme/normativa/DD-257-del-15102026'),
    ('Rendicontazione del contributo: modelli, linee guida e manuale', 'https://lavoro.gov.it/temi-e-priorita/terzo-settore-e-responsabilita-sociale-imprese/focus-on/cinque-per-mille/pagine/la-rendicontazione-del-contributo'),
]
PLATFORM_ATTACHMENT_LIMIT = 3 * 1024 * 1024  # Manuale utente v2.0, par. 3.7: allegati jpg, jpeg, pdf, ods fino a 3 MB

# Macrovoci e sottovoci (Allegati 1 e 2, par. 10; Mod. A e B). Le chiavi restano quelle già registrate.
CATEGORIES = {
    '1': 'Risorse umane',
    '2': 'Spese di funzionamento',
    '3': 'Spese per acquisto di beni e servizi',
    '4.1': 'Acquisto di beni o servizi strumentali oggetto di donazione',
    '4.2': 'Erogazioni a proprie articolazioni territoriali e a soggetti collegati o affiliati',
    '4.3': 'Erogazioni a enti terzi',
    '4.4': 'Erogazioni a persone fisiche',
    '4.5': 'Altre spese per attività di interesse generale',
}
TRACEABLE = ('4.2', '4.3')  # par. 9.1: solo strumenti di pagamento tracciabili


def anniversary(day, years):
    year = day.year + years
    return day.replace(year=year, day=min(day.day, monthrange(year, day.month)[1]))


def channel(grant):
    """Percorso applicabile: 'platform', 'pec' (modelli A/B trasmessi via PEC) oppure 'archive' (solo redazione e conservazione)."""
    if grant.fiscal_year >= 2021 and grant.amount >= THRESHOLD:
        return 'platform'
    if grant.amount >= THRESHOLD:
        return 'pec'
    return 'archive'


def deadlines(grant):
    draft = anniversary(grant.received, 1)  # par. 4: redazione entro 12 mesi dalla percezione
    out = {'draft': draft, 'reserve': anniversary(grant.received, 3)}  # par. 10.5: accantonamento entro 36 mesi
    if grant.amount >= THRESHOLD:
        out['transmit'] = draft + timedelta(days=30)  # par. 5
        out['publish'] = draft + timedelta(days=60)  # par. 7
        out['communicate'] = grant.published + timedelta(days=7) if grant.published else None
    return out


def pec_subject(grant, issuer, content):
    """Oggetto della PEC indicato al par. 6 e 7 dell'Allegato 1."""
    return f"{issuer.get('tax') or 'CODICE FISCALE'} - {issuer.get('name') or 'DENOMINAZIONE'} - {content} - anno finanziario {grant.fiscal_year}"
