"""Line identifiers for the schedules in the DM 5 March 2020 annex."""

AREAS = {'A': 'Attività di interesse generale', 'B': 'Attività diverse', 'C': 'Raccolta fondi',
         'D': 'Attività finanziarie e patrimoniali', 'E': 'Supporto generale'}

COMMON_COSTS = ('Materie prime, sussidiarie, di consumo e di merci', 'Servizi', 'Godimento beni di terzi', 'Personale')
GENERAL_INCOME = ('Quote associative e apporti dei fondatori', 'Attività mutuali con associati',
                  'Prestazioni e cessioni ad associati e fondatori', 'Erogazioni liberali', 'Cinque per mille',
                  'Contributi da soggetti privati', 'Prestazioni e cessioni a terzi',
                  'Contributi da enti pubblici', 'Contratti con enti pubblici', 'Altri ricavi, rendite e proventi')
OTHER_INCOME = (GENERAL_INCOME[2], GENERAL_INCOME[5], *GENERAL_INCOME[6:9], GENERAL_INCOME[9])
FUNDRAISING = ('Raccolte fondi abituali', 'Raccolte fondi occasionali', 'Altro')
FINANCIAL_COSTS = ('Rapporti bancari', 'Prestiti', 'Patrimonio edilizio', 'Altri beni patrimoniali')
FINANCIAL_INCOME = ('Rapporti bancari', 'Altri investimenti finanziari', 'Patrimonio edilizio', 'Altri beni patrimoniali', 'Altri proventi')
SUPPORT_INCOME = ('Distacco del personale', 'Altri proventi di supporto generale')
ACCRUAL_COSTS = (*COMMON_COSTS, 'Ammortamenti', 'Accantonamenti per rischi e oneri', 'Oneri diversi di gestione')

D_GROUPS = {
    'A': ((*COMMON_COSTS, 'Uscite diverse di gestione'), GENERAL_INCOME[:-1] + ('Altre entrate',)),
    'B': ((*COMMON_COSTS, 'Uscite diverse di gestione'), OTHER_INCOME[:-1] + ('Altre entrate',)),
    'C': (FUNDRAISING, FUNDRAISING),
    'D': ((FINANCIAL_COSTS[0], 'Investimenti finanziari', *FINANCIAL_COSTS[2:], 'Altre uscite'), FINANCIAL_INCOME[:-1] + ('Altre entrate',)),
    'E': ((*COMMON_COSTS, 'Altre uscite'), SUPPORT_INCOME),
    'F': (('Investimenti in immobilizzazioni per attività di interesse generale', 'Investimenti in immobilizzazioni per attività diverse',
           'Investimenti finanziari e patrimoniali', 'Rimborso della quota capitale di finanziamenti e prestiti'),
          ('Disinvestimenti di immobilizzazioni per attività di interesse generale', 'Disinvestimenti di immobilizzazioni per attività diverse',
           'Disinvestimenti finanziari e patrimoniali', 'Finanziamenti e prestiti ricevuti')),
}
B_GROUPS = {
    'A': ((*ACCRUAL_COSTS, 'Rimanenze iniziali'), (*GENERAL_INCOME, 'Rimanenze finali')),
    'B': ((*ACCRUAL_COSTS, 'Rimanenze iniziali'), (*OTHER_INCOME, 'Rimanenze finali')),
    'C': (FUNDRAISING, FUNDRAISING),
    'D': ((*FINANCIAL_COSTS, 'Accantonamenti per rischi e oneri', 'Altri oneri'), FINANCIAL_INCOME),
    'E': (ACCRUAL_COSTS, SUPPORT_INCOME),
}

# Prefixes distinguish debit-side assets from credit-side liabilities and equity.
ASSETS = (
    ('A', 'Quote associative o apporti ancora dovuti', ('Quote associative o apporti ancora dovuti',)),
    ('BI', 'Immobilizzazioni immateriali', ('Costi di impianto e ampliamento', 'Costi di sviluppo',
        'Brevetti e diritti di utilizzazione delle opere dell’ingegno', 'Concessioni, licenze, marchi e diritti simili',
        'Avviamento', 'Immobilizzazioni in corso e acconti', 'Altre immobilizzazioni immateriali')),
    ('BII', 'Immobilizzazioni materiali', ('Terreni e fabbricati', 'Impianti e macchinari', 'Attrezzature', 'Altri beni', 'Immobilizzazioni in corso e acconti')),
    ('BIII', 'Immobilizzazioni finanziarie', ('Partecipazioni in imprese controllate', 'Partecipazioni in imprese collegate',
        'Partecipazioni in altre imprese', 'Crediti verso imprese controllate', 'Crediti verso imprese collegate',
        'Crediti verso altri ETS', 'Crediti verso altri soggetti', 'Altri titoli')),
    ('CI', 'Rimanenze', ('Materie prime, sussidiarie e di consumo', 'Prodotti in corso e semilavorati', 'Lavori in corso su ordinazione',
        'Prodotti finiti e merci', 'Acconti')),
    ('CII', 'Crediti', ('Verso utenti e clienti', 'Verso associati e fondatori', 'Verso enti pubblici', 'Verso privati per contributi',
        'Verso enti della stessa rete associativa', 'Verso altri ETS', 'Verso imprese controllate', 'Verso imprese collegate',
        'Crediti tributari', 'Da cinque per mille', 'Imposte anticipate', 'Verso altri soggetti')),
    ('CIII', 'Attività finanziarie non immobilizzate', ('Partecipazioni in imprese controllate', 'Partecipazioni in imprese collegate', 'Altri titoli')),
    ('CIV', 'Disponibilità liquide', ('Depositi bancari e postali', 'Assegni', 'Denaro e valori in cassa')),
    ('D', 'Ratei e risconti attivi', ('Ratei e risconti attivi',)),
)
LIABILITIES = (
    ('AI', 'Fondo di dotazione', ('Fondo di dotazione dell’ente',)),
    ('AII', 'Patrimonio vincolato', ('Riserve statutarie', 'Riserve vincolate dagli organi istituzionali', 'Riserve da vincoli di terzi')),
    ('AIII', 'Patrimonio libero', ('Riserve di utili o avanzi di gestione', 'Altre riserve')),
    ('AIV', 'Risultato', ('Avanzo o disavanzo dell’esercizio',)),
    ('B', 'Fondi per rischi e oneri', ('Quiescenza e obblighi simili', 'Imposte anche differite', 'Altri fondi')),
    ('C', 'TFR', ('Trattamento di fine rapporto di lavoro subordinato',)),
    ('D', 'Debiti', ('Verso banche', 'Verso altri finanziatori', 'Finanziamenti da associati e fondatori',
        'Verso enti della stessa rete associativa', 'Per liberalità condizionate', 'Acconti', 'Verso fornitori',
        'Verso imprese controllate e collegate', 'Debiti tributari', 'Verso istituti di previdenza e sicurezza sociale',
        'Verso dipendenti e collaboratori', 'Altri debiti')),
    ('E', 'Ratei e risconti passivi', ('Ratei e risconti passivi',)),
)

MISSION = (
    ('Identità, statuto e attività', 'Missione, attività di interesse generale, sezione RUNTS, regime fiscale, sedi e attività svolte.'),
    ('Associati e fondatori', 'Dati, servizi ai soci e partecipazione alla vita dell’ente.'),
    ('Criteri di valutazione', 'Criteri adottati, rettifiche di valore, valuta, voci accorpate o eliminate.'),
    ('Immobilizzazioni', 'Costo, contributi, movimenti, rivalutazioni, svalutazioni, ammortamenti e alienazioni per voce.'),
    ('Costi di impianto e sviluppo', 'Composizione, motivazione di iscrizione e criteri di ammortamento.'),
    ('Crediti e debiti', 'Durata residua oltre cinque anni per voce e debiti con garanzie reali, con natura delle garanzie.'),
    ('Ratei, risconti e fondi', 'Composizione dei ratei e risconti, attivi e passivi, e degli altri fondi.'),
    ('Patrimonio netto', 'Origine, movimenti, utilizzo, natura e durata dei vincoli, utilizzi nei precedenti esercizi.'),
    ('Impegni', 'Impegni di spesa e reinvestimento di contributi o fondi con destinazione specifica.'),
    ('Liberalità condizionate', 'Debiti per erogazioni liberali condizionate e relative condizioni.'),
    ('Componenti della gestione', 'Principali voci di ricavi e costi, inclusi elementi eccezionali.'),
    ('Erogazioni liberali ricevute', 'Natura delle erogazioni liberali ricevute.'),
    ('Personale e volontari', 'Dipendenti medi per categoria e volontari non occasionali iscritti.'),
    ('Compensi agli organi', 'Compensi per organo esecutivo, controllo e revisione legale.'),
    ('Patrimoni destinati', 'Elementi patrimoniali, finanziari ed economici per ciascun affare.'),
    ('Parti correlate', 'Importi, rapporti ed effetti delle operazioni fuori dalle normali condizioni di mercato.'),
    ('Risultato dell’esercizio', 'Proposta di destinazione dell’avanzo con vincoli o di copertura del disavanzo.'),
    ('Situazione e andamento', 'Andamento, indicatori, rischi, incertezze, rapporti con altri enti e reti.'),
    ('Prospettive', 'Evoluzione attesa e mantenimento degli equilibri economici e finanziari.'),
    ('Finalità statutarie', 'Modalità di svolgimento delle attività di interesse generale e risultati.'),
    ('Attività diverse', 'Contributo alla missione, secondarietà e strumentalità.'),
    ('Valori figurativi', 'Beni e servizi gratuiti, volontari, differenza rispetto al valore normale e criteri di stima, se esposti.'),
    ('Differenze retributive', 'Rapporto sulle retribuzioni annue lorde o rinvio alla relativa informativa nel bilancio sociale.'),
    ('Raccolta fondi', 'Attività e rendiconti delle singole raccolte occasionali, con relativa relazione.'),
)


def flow_labels(groups):
    labels = {}
    for area, (costs, income) in groups.items():
        for side, names in (('U', costs), ('I', income)):
            for position, label in enumerate(names, 1):
                labels[f'{area}.{side}.{position}'] = label
    return labels


D_LINES = {**flow_labels(D_GROUPS), 'T': 'Imposte della gestione', 'TF': 'Imposte su investimenti e finanziamenti'}
B_LINES = {**flow_labels(B_GROUPS), 'T': 'Imposte'}
A_LINES = {f'{side}.{code}.{n}': label for side, groups in (('AT', ASSETS), ('PA', LIABILITIES))
           for code, _, names in groups for n, label in enumerate(names, 1)}
RESULT = 'PA.AIV.1'
MATURITY_LINES = {code for code in A_LINES if code.startswith(('AT.CII.', 'PA.D.'))}
MATURITY_LINES.update(f'AT.BIII.{n}' for n in range(4, 8))


def patrimonial_number(side, group, index):
    if side == 'AT' and group == 'BIII':
        if index <= 3:
            return f'B.III.1.{"abc"[index - 1]}'
        if index <= 7:
            return f'B.III.2.{"abcd"[index - 4]}'
        return 'B.III.3'
    if group in ('BI', 'BII', 'CI', 'CII', 'CIII', 'CIV', 'AII', 'AIII'):
        return f'{group[0]}.{group[1:]}.{index}'
    if side == 'PA' and group in ('AI', 'AIV'):
        return f'A.{group[1:]}'
    if (side == 'AT' and group in ('A', 'D')) or (side == 'PA' and group in ('C', 'E')):
        return group
    return f'{group}.{index}'
