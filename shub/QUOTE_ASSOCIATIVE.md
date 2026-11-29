# Quote associative — percorso per cassa

Dopo l'attivazione dei registri locali, entrare in **Soci e quote annuali** dalla scrivania dell'ente o da Vendite e acquisti.

1. Registrare un socio già ammesso con codice fiscale, categoria e data di ammissione. Se l'anagrafica esiste, il modulo la riutilizza; non crea un cliente né una fattura per il solo fatto che la persona è socia.
2. Il responsabile inserisce la tariffa dell'annualità per categoria, il riferimento alla delibera, la scadenza e l'associazione al piano dei conti. Se sceglie un mastro invece di un sottoconto, il sistema crea o riusa il sottoconto **Quote associative** in quel mastro.
3. **Assegna ai soci** crea le posizioni mancanti per la categoria selezionata, escludendo ammissioni di annualità successive. Ripetere l'assegnazione non crea doppioni. L'importo assegnato è un dovuto gestionale: in questo percorso per cassa non viene rilevato come provento all'assegnazione.
4. Registrare incassi totali o parziali, selezionando data e conto di cassa o banca. Ogni incasso registra in GAzie un unico movimento quadrato: Dare tesoreria, Avere provento. Dalla posizione annuale si vedono importo, residuo e ricevute numerate stampabili. La ricevuta rinvia alla prima nota.
5. Il responsabile può stornare integralmente un singolo incasso: la prima nota originaria rimane, una scrittura inversa riapre il residuo e la ricevuta risulta stornata. Questo non esegue un pagamento bancario.

Le scritture operative, la ricevuta e la chiave di idempotenza usano la stessa transazione nello schema dell'ente. Annualità, categoria e socio non sono credenziali di accesso. Il lettore consulta senza modificare; l'operatore registra iscritti già ammessi e incassi; tariffa, assegnazione e storno sono riservati al responsabile.

Non è un motore di qualificazione fiscale automatica, un procedimento di ammissione/recesso o un calcolo del diritto di voto. Una quota per corso o prestazione specifica non va trattata automaticamente come quota associativa. L'archivio storico CulturaETS non è stato migrato. Le tariffe assegnate non vengono riscritte retroattivamente.

**Verifica locale:** `python manage.py test fee_acceptance` usa il solo laboratorio dimostrativo. Prove: annualità assegnata senza duplicazioni, incassi 25 e 35 su quota 60, rifiuto di sovraincasso, storno dei primi 25 e riapertura del residuo, permessi e ricevuta. Chromium percorre l'interfaccia fino alla ricevuta stampabile. Gli esempi sono sintetici; i registri degli altri enti non ricevono movimenti di prova.

Archivi esistenti: `python manage.py upgrade_fee_books`. Il comando opera solo sull'istanza locale dedicata alla porta 3317 e sugli schemi associati; i nuovi registri includono già le tabelle necessarie.
