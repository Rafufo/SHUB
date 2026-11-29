from datetime import date
from urllib.parse import urlencode

from django import template

register = template.Library()

GROUPS = (
    ('Gestione dell’ente', 'users', (
        ('configurazioni/', 'Configurazioni dell’ente'),
        ('agenda/', 'Agenda dell’ente'),
        ('profilo-ets/', 'Profilo ETS e obblighi'),
        ('soci/', 'Libro soci'),
        ('quote/', 'Quote associative'),
        ('assemblee/', 'Assemblee e delibere'),
        ('organi/', 'Organi e cariche'),
        ('collaboratori/', 'Collaboratori e ruoli'),
        ('promemoria/', 'Promemoria'),
        ('inviti/', 'Inviti'),
    )),
    ('Vendite e tesoreria', 'invoice', (
        ('fatture/', 'Vendite e acquisti'),
        ('fatture/#quotesPanel', 'Preventivi'),
        ('fatture/#scadenzario', 'Scadenzario'),
        ('tesoreria/giornale/', 'Banche e cassa'),
        ('tesoreria/', 'Giroconti'),
        ('tesoreria/riconciliazione/', 'Riconciliazione bancaria'),
        ('tesoreria/riconciliazione/periodo/', 'Controllo del periodo'),
        ('prestiti/', 'Prestiti e rate'),
    )),
    ('Contabilità', 'book', (
        ('contabilita/', 'Prima nota, mastro e bilancino'),
        ('contabilita/prospetti/balance/', 'Situazione economica e patrimoniale'),
        ('contabilita/prospetti/journal/', 'Libro giornale'),
        ('contabilita/prospetti/vat/', 'Movimenti IVA'),
        ('contabilita/chiusura/', 'Chiusura dell’esercizio'),
        ('contabilita/chiusura/assestamenti/', 'Assestamenti e cespiti'),
    )),
    ('Bilanci e adempimenti', 'chart', (
        ('contabilita/rendiconto/pratica/', 'Bilancio annuale ETS'),
        ('contabilita/rendiconto/sociale/', 'Bilancio sociale'),
        ('contabilita/rendiconto/', 'Rendiconto per cassa'),
        ('contabilita/rendiconto/origini/', 'Associazioni del rendiconto'),
        ('contabilita/rendiconto/deposito/', 'Fascicolo RUNTS'),
        ('adempimenti/iva/', 'IVA e liquidazioni'),
        ('adempimenti/personale/', 'F24, CU, 770 e UniEmens'),
        ('adempimenti/sdi/', 'SdI e conservazione'),
        ('trasparenza/', 'Trasparenza contributi'),
    )),
    ('Persone e progetti', 'layers', (
        ('progetti/', 'Progetti e rendiconti'),
        ('volontari/', 'Volontari e rimborsi'),
        ('turni/', 'Turni'),
        ('personale/', 'Personale'),
        ('presenze/', 'Contratti e presenze'),
        ('timesheet/', 'Timesheet'),
        ('attivita/', 'Corsi e iscrizioni'),
    )),
    ('Raccolta fondi', 'gift', (
        ('donazioni/', 'Donazioni'),
        ('donazioni-in-natura/', 'Donazioni in natura'),
        ('raccolte/', 'Raccolte fondi'),
        ('cinque-per-mille/', 'Cinque per mille'),
        ('contributi/', 'Contributi per progetto'),
    )),
    ('CRM e comunicazione', 'campaign', (
        ('crm/', 'Contatti CRM'),
        ('crm/ricerca/', 'Bandi e lead'),
        ('crm/social/', 'Social'),
    )),
    ('Patrimonio e documenti', 'archive', (
        ('patrimonio/', 'Patrimonio e catalogo'),
        ('?vista=archive', 'Archivio documenti'),
        ('?vista=practices', 'Fascicoli'),
        ('agenti/', 'Analisi con IA'),
        ('connettori/', 'Connettori e importazioni'),
        ('connettori/sincronizzazioni/', 'Sincronizzazioni'),
        ('ordini-web/', 'Ordini WooCommerce'),
    )),
    ('Pubblica amministrazione', 'briefcase', (
        ('/pa/{org}/incarichi/', 'Incarichi e trasparenza PA'),
    )),
)

OWNER_ONLY = {'connettori/', 'connettori/sincronizzazioni/', 'inviti/', 'configurazioni/'}


def link_suffix(path, context):
    year = context.get('year')
    if isinstance(year, int) and (path.startswith(('contabilita/rendiconto/', 'adempimenti/'))
                                  or path in ('profilo-ets/', 'trasparenza/', 'raccolte/')):
        return '?' + urlencode({'year': year})
    if path.startswith('contabilita/chiusura/'):
        end = context.get('end')
        if isinstance(end, date) or isinstance(end, str) and end and end[:4].isdigit():
            return '?' + urlencode({'date': end})
        if isinstance(year, int):
            return '?' + urlencode({'date': f'{year}-12-31'})
    if path.startswith('contabilita/prospetti/') and isinstance(context.get('period'), str):
        return '?' + context['period']
    if path.startswith('tesoreria/riconciliazione/'):
        account = context.get('code') or context.get('account')
        if isinstance(account, (int, str)) and str(account).isdigit():
            return '?' + urlencode({'account': account})
    return ''


@register.simple_tag(takes_context=True)
def workspace_groups(context):
    request = context['request']
    org = context.get('org')
    dashboard = context.get('dashboard', False)
    organization = str(org.pk) if org else '{org}'
    member = getattr(request, 'organization_membership', None)
    owner = dashboard or (member and org and member.organization_id == org.pk and member.role == 'owner')
    groups = []
    active = None
    for label, icon, links in GROUPS:
        group = {'label': label, 'icon': icon, 'links': [], 'open': False}
        groups.append(group)
        for path, title in links:
            restricted = path in OWNER_ONLY
            if restricted and not owner:
                continue
            view = ''
            if path.startswith('?vista='):
                view = path.partition('=')[2]
                href = '/?ente=' + organization + '&vista=' + view
            elif path.startswith('/'):
                href = path.replace('{org}', organization)
            else:
                href = f'/organizations/{organization}/{path}' + link_suffix(path, context)
            page = href.split('?', 1)[0].split('#', 1)[0]
            link = {'title': title, 'href': href, 'view': view, 'restricted': restricted, 'fragment': '#' in path}
            group['links'].append(link)
            if org and not view and not link['fragment'] and request.path.startswith(page):
                if active is None or len(page) > active[0]:
                    active = (len(page), group, link, path)
    if active:
        _, group, link, path = active
        group['open'] = link['current'] = True
    else:
        path = ''
    return {'groups': groups, 'path': path}
