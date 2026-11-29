# Agenda unica dell'ente

15 novembre 2026. Percorso `/organizations/<ente>/agenda/`, accessibile dalla scrivania e dalla sidebar. È una vista operativa dei dati esistenti: non introduce un secondo scadenzario contabile o un nuovo ledger.

## Fonti e stati

| Fonte | Data e residuo | Azione nel modulo di origine |
|---|---|---|
| Fatture vendite/acquisti | Rate aperte GAzie, con chiusure imputate secondo il criterio già usato dallo scadenzario | Incasso/pagamento e rettifiche |
| Quote soci | Tutte le annualità, importo deliberato meno incassi non stornati | Incasso della quota; il link apre l'annualità corretta |
| Contributi | Scadenze delle tranche e residui dopo gli incassi | Incasso o storno |
| Prestiti | Rate di contratti non stornati, capitale e interessi ancora da pagare | Pagamento rata e storno |
| Personale | Debiti netti, ritenute e contributi di prospetti attivi, al netto dei pagamenti | Pagamento e rettifica del prospetto |
| Rimborsi volontari | Richieste approvate con residuo; richieste da approvare/riconciliare mostrate come attività senza importo | Verifica, pagamento o compensazione |
| Progetti | Fine del periodo del progetto finché il progetto non è verificato | Completamento del progetto |
| Attività aggiunte | Data esplicita e riferimento alla procedura/convenzione | Aggiornamento, completamento con riscontro, annullamento o riapertura |

La lettura economica usa un'unica transazione in sola lettura sul registro GAzie dell'ente. Un saldo fa sparire la posizione aperta; uno storno può farla ricomparire con la stessa assegnazione. Le posizioni già seguite in agenda rimangono consultabili nei filtri delle voci chiuse come **Non più aperta alla fonte**: non vengono chiamate genericamente «pagate», perché l'origine può essere stata stornata. Le posizioni mai seguite non creano copie storiche automatiche.

Se GAzie non risponde, le voci economiche seguite diventano **Fonte non verificabile**: non sono considerate saldate e i totali sono dichiarati parziali. Gli export sono bloccati fino al ripristino della lettura. Le attività locali restano consultabili e lavorabili.

## Operazioni e controlli

- Assegnazione a un responsabile/operatore attivo dell'ente e note operative. Se l'appartenenza o l'account viene disattivato, o diventa lettore, la voce è segnalata da riassegnare. La gestione delle appartenenze è in [Collaboratori e ruoli](TEAM_COLLABORATORI.md).
- Filtri per testo, origine, stato, flusso, date e assegnazione personale; scadute ed entro 30 giorni. Paginazione di 50 righe; contatori e totali riguardano l'intero risultato filtrato, non solo la pagina.
- Attività locali: titolo, data e riferimento obbligatori; modifica motivata, completamento con riscontro, annullamento e riapertura. Non generano pagamenti o invii a portali.
- Viewer in sola lettura; owner/editor possono pianificare, assegnare, modificare e completare attività. Annullamento e riapertura riservati all'owner. Le scadenze generate dai moduli non si possono posticipare o segnare come pagate in agenda.
- Lock per ente, rilettura dei permessi, revisione dell'assegnazione e impronta della fonte sotto lock. Un residuo o una scadenza cambiati richiedono il ricaricamento prima del salvataggio. Nessun importo ricevuto dal browser viene usato per aggiornare la contabilità.
- Storico delle operazioni con snapshot, autore, assegnatario, nota e motivazione/riscontro. Audit anche nel registro generale. GET e consultazioni non creano record di scadenza.

## Export e limiti

CSV dei risultati filtrati, compresi quelli oltre la prima pagina, con protezione dai valori interpretabili come formule. Calendario `.ics` delle sole voci aperte nei filtri: eventi giornalieri privati, identificativi stabili e testo UTF-8 con escaping/folding secondo [RFC 5545](https://www.rfc-editor.org/rfc/rfc5545). Nessun feed pubblico o invio esterno.

L'export calendario è statico: un calendario già importato non riceve automaticamente saldi o storni. Non sono implementati notifiche email/push, ricorrenze, invii fiscali, regole normative generalizzate o determinazione automatica di tutti gli obblighi applicabili. La fine del progetto è una data operativa, non una scadenza normativa di rendicontazione calcolata. Anticipi privi di una scadenza di restituzione non ricevono una data inventata.

Migrazione `0023` per attività, assegnazioni e storico. Il solo adattatore PHP aggiunto legge le fonti; nessuna nuova tabella finanziaria.

## Verifica

Test `core.test_agenda` e `agenda_acceptance`: permessi, CSRF, isolamento, revisioni e fonte cambiata, indisponibilità GAzie, ripartenza dopo storno, gestione attività, assegnatari revocati, filtri/paginazione, CSV e calendario. Registri GAzie temporanei per fatture, quote, contributi, prestiti, personale e rimborsi; nessun dato finanziario di prova nell'ente dell'utente. Browser: accesso dalla scrivania, annualità delle quote, assegnazione, completamento, export e sola lettura, desktop/mobile.

Evidenze: `.dev/agenda-unit.log`, `.dev/agenda-targeted.log`, `.dev/agenda-detail.png`. La regressione integrata è registrata in `.dev/agenda-team-regression.log`.

Esito integrato: **160 test superati** in 246,415 secondi (`core ledger_acceptance browser_tests volunteer_acceptance personnel_acceptance project_acceptance timesheet_acceptance agenda_acceptance team_acceptance`). Include i 12 test applicativi agenda, 2 prove native/browser agenda e 12 test team. Controlli Django, migrazioni e sintassi PHP/JavaScript regolari. Server riavviato; accesso scrivania → agenda e collaboratori verificato in sola lettura sull'ente locale, anche a 390px (`.dev/agenda-team-smoke.py`, `.dev/agenda-live.png`, `.dev/team-live.png`).

Ultima rifinitura: nomi delle azioni e degli stati nello storico resi in italiano. Rieseguiti i 12 test applicativi agenda, tutti superati (`.dev/agenda-final.log`); server aggiornato e navigazione locale ricontrollata.
