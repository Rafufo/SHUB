# Profilo ETS e adempimenti — 18 novembre 2026

Aggiornamento del 19 novembre 2026: il profilo ora apre anche i percorsi D e A/B/C per esercizi solari. Il bilancio sociale e il fascicolo RUNTS sono integrati. Vedi [Bilanci, chiusura e RUNTS](BILANCI_CHIUSURA_RUNTS.md) per il perimetro corrente.

Percorso: **Profilo ETS e obblighi** dalla scrivania o dalla navigazione dei moduli. Configurazione e rettifiche riservate al responsabile; operatori e lettori consultano dati, motivazioni e storico.

## Percorso operativo

1. Scegli l'anno di chiusura dell'esercizio (dal 2026 al successivo all'anno corrente). Conferma periodo, forma, personalità giuridica, iscrizione/sezione RUNTS e modalità di esercizio dell'attività. I dati fiscali dichiarati hanno una decorrenza; non cambiano automaticamente il trattamento delle fatture.
2. Conferma i dati annuali disponibili e indica le fonti. Il totale dell'esercizio precedente serve alla scelta dello schema. Il totale dell'esercizio corrente si conferma solo dopo la chiusura e serve alle verifiche dell'art. 14. Un importo vuoto resta sconosciuto. Non si confonde il saldo bancario o un registro parziale con il totale annuale completo.
3. Il sistema restituisce quattro verifiche motivate, con collegamenti alle fonti: schema di bilancio, deposito annuale RUNTS, bilancio sociale e pubblicazione dei compensi. Le verifiche non sono un attestato generale di conformità dell'ente.
4. Per il Modello E su esercizio solare si apre il fascicolo già esistente, che genera il bilancio dai fatti contabili. Un profilo incompatibile o un importo precedente divergente impediscono preparazione/approvazione del Modello E. Le pratiche senza profilo conservano i controlli e le conferme già esistenti.
5. Le ricevute di deposito già registrate nel fascicolo aggiornano lo stato automaticamente. Per attività effettivamente eseguite all'esterno si possono registrare data, estremi, pagina pubblica e, facoltativamente, un documento già nell'archivio dell'ente. L'attestazione non invia documenti e non verifica il sito esterno. Per il bilancio sociale il riscontro attesta sia deposito sia pubblicazione.
6. Gli adempimenti con termine ordinario confluiscono nell'agenda, dove possono essere assegnati. Si aggiornano dalla fonte, senza spuntare manualmente «completato» nell'agenda. Per i compensi non si inventa un giorno di scadenza: l'attività resta visibile nel profilo.

## Rettifiche e isolamento

- Ogni salvataggio crea una versione per l'esercizio, con autore, data e motivo. Non sostituisce i dati delle versioni precedenti. Periodi di esercizi distinti non possono sovrapporsi; durata supportata fino a 366 giorni.
- I riscontri esterni appartengono alla versione e alle regole utilizzate. Una nuova versione richiede una nuova conferma; i vecchi riscontri restano consultabili. Il ritiro motivato di un'attestazione riapre l'adempimento e lascia una traccia. Le ricevute del fascicolo restano fatti documentati nel modulo di origine.
- Il token di concorrenza comprende profilo, riscontri, stato del fascicolo e versione delle regole. Dopo un errore di concorrenza il form conserva il token precedente: occorre ricaricare, non si sovrascrive inavvertitamente il lavoro altrui.
- Ruolo attivo ricontrollato sotto blocco dell'organizzazione, protezione CSRF, documenti limitati all'ente corrente. Nessuna modifica ai dati demo, alle anagrafiche fiscali GAzie o al giornale per configurare un profilo.
- Se una rettifica rende incerta l'applicabilità di una scadenza già assegnata, l'agenda conserva l'assegnazione e segnala la fonte non verificabile, senza dichiarare adempiuto l'obbligo.

## Regole e fonti

Versione implementata: `2026-11-18.1`.

| Verifica | Criterio implementato | Fonte primaria |
|---|---|---|
| Schema | Base dell'esercizio precedente; soglie inclusive 60.000 e 300.000 €, personalità giuridica e condizioni dell'ente. E disponibile per esercizi chiusi dal 21 marzo 2026; generatore attuale limitato all'esercizio solare. Per D/A-B-C si segnala lo schema richiesto ma non si dichiara disponibile il generatore. | [Circolare 6/2024](https://www.lavoro.gov.it/documenti-e-norme/normativa/circolare-n-6-del-09082024), [chiarimenti Modello E 2026](https://servizi.lavoro.gov.it/runts/it-it/News/Dettaglio/Id/13) |
| Deposito | Termine ordinario: chiusura dell'esercizio + 180 giorni. Collegamento al fascicolo e riscontro automatico della ricevuta registrata. | [DM 2/2026 e deposito RUNTS](https://servizi.lavoro.gov.it/runts/it-it/News/Dettaglio/Id/12/Pubblicato-in-Gazzetta-Ufficiale-il-DM-22026-recante-modifiche-al-DM-1062020) |
| Bilancio sociale | Nel perimetro ordinario supportato, totale dell'esercizio chiuso strettamente superiore a 1.000.000 €. | [CTS, art. 14](https://www.lavoro.gov.it/documenti-e-norme/normative/Documents/2017/Decreto-legislativo-03072017-n-117-Codice-del-Terzo-settore.pdf) |
| Compensi | Totale annuale strettamente superiore a 100.000 € e attribuzione di emolumenti ai soggetti indicati dalla norma. Nessuna data annuale fissa inventata. | [CTS, art. 14, comma 2](https://www.lavoro.gov.it/documenti-e-norme/normative/Documents/2017/Decreto-legislativo-03072017-n-117-Codice-del-Terzo-settore.pdf) |

Imprese sociali, società di mutuo soccorso, enti religiosi/altre forme, attività principalmente commerciali, iscrizione intervenuta durante l'esercizio o cancellazione restano **da verificare**. Le date sono termini ordinari non corretti per festività, proroghe o provvedimenti del singolo ufficio: la pagina lo esplicita. Qualifica fiscale e regime sono registrati, non certificati o calcolati dal software.

Non inclusi in questo modulo: redazione del bilancio sociale e dei Modelli A/B/C/D, invio ai portali, verifica automatica RUNTS, calcolo della qualifica commerciale, soglie degli organi di controllo/revisione, IVA/F24/CU/770, notifiche. Cinque per mille, trasparenza contributi e rendiconti dei progetti restano nei rispettivi moduli.

## Verifiche

- 18 test applicativi del profilo: soglie al centesimo, dati mancanti, anni aperti, periodi non solari, ruoli, CSRF, isolamento tra enti, concorrenza, storico, attestazioni/ritiro, ricevute interne, agenda e blocco del Modello E incompatibile.
- Percorso Playwright reale: compilazione, salvataggio, attestazione, ritiro, lettore senza form di modifica; layout a 1440 e 390 pixel, nessun overflow. Dati nel database temporaneo dei test.
- Log mirati: `.dev/ets-targeted.log` (41 test includendo agenda e team) e `.dev/ets-browser.log` (1 percorso browser).
- Regressione integrata: **179 test superati in 549,043 secondi**, `.dev/ets-regression.log`. Dopo la correzione della selezione conservata sui riscontri non validi: altri **2 test mirati superati**, incluso il browser, `.dev/ets-final.log`. Verifica finale sul server riavviato con `.dev/ets-profile-smoke.py`: navigazione desktop/mobile e agenda senza modifiche ai dati operativi.

Migrazione Django: `0024_ets_profile_and_compliance`. Nessuna migrazione o scrittura contabile GAzie.
