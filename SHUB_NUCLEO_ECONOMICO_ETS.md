# Priorità vincolante: gestionale economico ETS

**18 novembre 2026 — Profilo ETS e adempimenti.** Disponibile il profilo versionato per esercizio, con dati RUNTS, natura, decorrenza del regime dichiarato e soglie annuali. Verifiche motivate su schema/deposito/bilancio sociale/compensi; agenda aggiornata dalle fonti, ricevute del fascicolo, attestazioni esterne e rettifiche con storico. Il profilo blocca il percorso Modello E incompatibile. Perimetro e limiti in shub/PROFILO_ETS_ADEMPIMENTI.md. **179 test superati** nella regressione integrata (`.dev/ets-regression.log`); altri 2 test mirati dopo la correzione finale del form. Migrazione applicata, backup locale e verifica browser desktop/mobile sul server riavviato eseguiti. Dal 18 novembre, su richiesta esplicita dell’utente, **non usare più Claude**; questo modulo è stato realizzato interamente da Codex.

**15 novembre 2026 — agenda unica, collaboratori e nuova grafica.** Scadenze e residui di fatture, quote di tutte le annualità, contributi, prestiti, personale e rimborsi letti da GAzie; attività operative, assegnazioni, storico, filtri ed export. Le scadenze economiche si chiudono alla fonte e ricompaiono dopo gli storni, senza scritture duplicate. Claude ha sviluppato il modulo collaboratori/ruoli e rifatto la grafica secondo la slide 2 del Core; integrati da Codex con agenda e navigazione. Protezione ultimo responsabile, accessi revocati e riassegnazioni verificate. **160 test superati** nella regressione integrata. Perimetri in shub/AGENDA_ENTE.md e shub/TEAM_COLLABORATORI.md; evidenze `.dev/agenda-team-regression.log`, `.dev/agenda-live.png`, `.dev/team-live.png`. Restano inviti e generazione normativa degli adempimenti dal profilo ETS.

**15 novembre 2026 — timesheet e riparto del personale.** Schede persona/mese, registrazione delle attività anche ripetute, verifica e approvazione generano le quote del costo GAzie nei progetti senza duplicare le scritture. Controlli su ore, budget e finanziamenti; rettifiche con ritiro delle quote e conservazione delle versioni. Perimetro in [Timesheet e progetti](shub/TIMESHEET_PROGETTI.md). Grafica richiesta sulla pagina 2 di 02SHUB_Core_0.1.pdf: consegna PROMPTS/CLAUDE_SHUB_GRAFICA_SLIDE_2.md inviata e avviata nell'app Claude, sessione **Grafica SHUB slide 2**. Solo template/static a Claude; backend e collaudo a Codex.

**14 novembre 2026 — progetti e rendiconti.** Riattivato e completato il percorso applicativo con voci di budget, condizioni, concessioni collegate, quote di fatture/personale, recupero delle imputazioni già esistenti, controlli incrociati, risultati e rendiconto versionato. Le fonti sono lette da GAzie; le quote non creano altri costi. La verifica finale rileva note di credito, storni e superamenti; riapertura e rettifiche restano tracciate. Limiti, compreso il blocco prudenziale fra basi diverse del cinque per mille, in [Progetti e rendiconti](shub/PROGETTI_RENDICONTI.md).

**14 novembre 2026 — costi e debiti del personale.** Prospetti retributivi già elaborati inseriti o importati da CSV, controllati e contabilizzati in GAzie; netti, ritenute e contributi hanno residui e scadenze distinte, con pagamenti parziali, saldo per categoria e storni. I pagamenti non duplicano il costo e alimentano il rendiconto per cassa nell’area scelta. Restano da sviluppare i calcoli/adempimenti fiscali specifici e le imputazioni a progetto; vedere [Personale e collaboratori](shub/PERSONALE_COLLABORATORI.md).

**14 novembre 2026 — volontari e rimborsi.** Disponibile il percorso registro operativo → assicurazione/regolamento → richiesta con giustificativi → verifica → approvazione e debito GAzie → pagamento o utilizzo anticipo. Anticipi, restituzioni e storni sono tracciati senza duplicare il costo; la vista iniziale raccoglie richieste aperte e residui. La formalizzazione legale del registro elettronico e le attività/ore restano distinte da questo rilascio. Vedere [Volontari e rimborsi](shub/VOLONTARI_RIMBORSI.md).

**Priorità dell’ente, 13 novembre 2026.** Consegnare per adempimento completo. Il primo percorso è il rendiconto annuale generato dai fatti contabili, con classificazioni riutilizzabili, quadratura, verifica dell’ente e preparazione del fascicolo. Dopo vengono gli altri obblighi fiscali e rendicontativi ETS. I verticali culturali e le estensioni commerciali attendono una nuova priorità esplicita dell’utente.


**11 novembre 2026 — consultazione contabile.** Dalla scheda ente, Contabilità apre i movimenti per conto nel periodo. Da ciascun conto si risale al mastro e alle contropartite della prima nota GAzie. I totali includono le scritture e gli storni registrati nelle date selezionate. Il prospetto espone le variazioni del periodo; il bilancio ETS richiede la successiva classificazione delle voci.

**11 novembre 2026 — prestiti rimborsabili.** Registrazione dell'erogazione in GAzie, piano contrattuale, pagamenti anche parziali, capitale e interessi residui per contratto, storni con prima nota inversa. Vedere [Prestiti](shub/PRESTITI.md).

**10 novembre 2026 — contributi a fondo perduto:** concessione e piano delle tranche, incasso anche parziale in GAzie, storno e residui, prospetto per progetto con collegamenti alle fatture passive. L'imputazione della spesa non crea una seconda registrazione. Il percorso è per cassa e non gestisce debiti da prestiti, revoche della concessione o rendiconti specifici dei bandi. Vedere `shub/CONTRIBUTI.md`.

**10 novembre 2026 — iscrizioni a corsi e attività:** disponibile il percorso locale capienza → prenotazione → eventuale fattura ordinaria → scadenze/incassi nel motore GAzie. Nessuna quota socio generata. Attività gratuite, cliente pagatore distinto dal partecipante e annullamento con eventuale nota di credito per fattura ancora interamente aperta. Dettagli e limiti in `shub/CORSI_ISCRIZIONI.md`.

**10 novembre 2026 — donazioni monetarie:** attivo il percorso donazione → destinazione libera/vincolata → cassa o banca → prima nota GAzie → ricevuta stampabile. Contropartita configurata dal responsabile per destinazione; storno tracciato nell'esercizio in cui avviene. Importi netti per destinazione, senza creare fatture, partite IVA o quote soci. Le liberalità in natura e il rendiconto delle spese di raccolta fondi non sono compresi in questo percorso.

**10 novembre 2026 — quote associative, percorso locale per cassa.** Il socio già ammesso è collegato all'anagrafica GAzie. Il responsabile definisce importo, categoria, annualità, scadenza, riferimento della delibera e conto di provento. L'assegnazione non crea fatture o scritture; l'incasso crea prima nota e ricevuta nella stessa transazione. Gli storni generano scritture inverse. I percorsi per servizi a pagamento, donazioni e contributi restano distinti. Vedere `shub/QUOTE_ASSOCIATIVE.md`.

Ciclo attivo locale: generazione da GAzie e download XML FPR12 per vendite TD01 e note di credito TD04 verso privati italiani, con profilo emittente RF01, verifica XSD offline e conservazione dei byte generati nella testata. Nessuna trasmissione SdI.

Aggiornamento ciclo passivo: disponibile l'importazione locale di fatture ordinarie XML TD01/FPR12 con bonifici, anteprima e contabilizzazione tramite GAzie. Righe, IVA e rate si ricavano dal documento; l'operatore verifica le associazioni dei costi. L'originale è conservato e scaricabile dalla registrazione. Perimetro e collaudo in `shub/VENDITE_ACQUISTI.md`.

**9 novembre 2026 — risultato locale:** percorso fattura ordinaria vendita/acquisto → IVA/partita doppia → scadenzario → incasso/pagamento parziale o saldo → nota di credito collegata, provato nel browser usando le tabelle e la contabilizzazione GAzie. Disponibili archivio anagrafiche comune ai due cicli nell'ente, conto di costo/ricavo per riga, cassa/banca e risalita dalla scadenza al documento. Le aziende storiche su 3306 non sono state convertite. L'installazione locale su 3317 contiene un laboratorio e registri vuoti attivabili separatamente per ciascun ente. Dettagli, limiti e collaudo: `shub/VENDITE_ACQUISTI.md`. Non contabilizzare come completati gli altri processi ETS, la trasmissione SdI o la validazione fiscale di tutti i regimi.

3 novembre 2026. Correzione esplicita dell'utente: questo documento prevale sull'ordine di sviluppo archivio/pratiche/IA del piano operativo precedente. Sviluppo e verifica locali, poi VPS. Windows e macOS per l'utilizzo. Non si prosegue con connettori o altri verticali prima del nucleo economico.

## Principio

L'operazione amministrativa origina i documenti appropriati, le eventuali scadenze e le registrazioni contabili secondo regole esplicite. Incassi e pagamenti estinguono le partite senza duplicare ricavi/costi. Il bilancio si genera dalla contabilità con associazioni configurabili. Nessun agente necessario per associazioni, calcoli, contabilizzazione o quadrature. Archivio e OCR servono a originali esterni e storico.

## Profilo dell'ente

Identità, forma e sezione ETS, esercizio, CF/P.IVA, regimi applicabili con decorrenza, attività e progetti, conti bancari/cassa, numerazioni e piano dei conti. Trattamento ai fini delle imposte sui redditi, IVA e rappresentazione contabile sono dimensioni distinte. Non dedurre esenzione IVA o non commercialità dalla sola appartenenza al Terzo settore o dal nome della causale. Le regole fiscali vengono validate e versionate prima dell'attivazione.

## Processi da coprire

| Origine | Processo operativo | Destinazione contabile e controlli |
|---|---|---|
| Vendite/prestazioni | Clienti, beni/servizi, preventivo/ordine quando utile, fattura, nota di credito, condizioni di pagamento, e-fattura ed esiti | Ricavi, crediti, imposte applicabili; scadenze, incassi parziali, storni |
| Acquisti | Fornitori, fatture passive/XML, note di credito, approvazione e imputazione attività/progetto | Costi o cespiti, debiti, IVA secondo profilo; scadenze e pagamenti |
| Quote soci | Anagrafica socio, ammissione, quota deliberata, annualità, avviso/ricevuta, rinnovi e insoluti | Associazione a conti e periodo secondo regole; quota distinta dal prezzo di un servizio |
| Iscrizioni/corsi/eventi | Attività, partecipante, tariffa, riduzione, prenotazione, cancellazione/rimborso, documento appropriato | Credito/incasso e ricavo con trattamento della specifica operazione; non presumere quota associativa |
| Donazioni | Donatore, erogazione monetaria/in natura, destinazione libera/vincolata, ricevuta quando pertinente | Tracciamento del mezzo di pagamento, vincoli, valorizzazione supportata e documenti; non confondere donazione e sponsorizzazione |
| Raccolta fondi | Campagna/evento, entrate e spese correlate, eventuali beni di modico valore, rendiconto | Centro/campagna e riconciliazione del rendiconto con movimenti originali |
| Contributi e finanziamenti | Domanda/concessione o contratto, condizioni, tranche, acconti, rendicontazione e restituzioni | Distinguere contributi da prestiti; concessione non equivale automaticamente a ricavo; capitale del prestito distinto da interessi |
| Convenzioni e progetti | Ente finanziatore, accordo, budget, costi ammissibili, incassi attesi e rendicontazione | Natura dell'accordo e vincoli determinano il trattamento; evitare doppia imputazione della stessa spesa |
| Cinque per mille | Annualità, assegnazione, incasso, utilizzi e documentazione | Collegamento spese/contributo e rendiconto dal gestionale |
| Personale e collaboratori | Compensi, debiti, ritenute/contributi, import da consulente, pagamenti | Scritture e scadenze appropriate; non promettere un motore paghe non implementato |
| Volontari e rimborsi | Richiesta, giustificativi, approvazione e liquidazione | Distinguere rimborso, anticipo e compenso; applicare regole specifiche validate |
| Banche e cassa | Estratti conto, incassi/pagamenti, commissioni, trasferimenti e riconciliazioni | Nessuna duplicazione dei movimenti; trasferimento interno non è ricavo/costo |
| Chiusure | Cespiti, ammortamenti, ratei/risconti e altre rettifiche ove applicabili | Bilancino, mastri, quadrature e bilancio/rendiconto ETS appropriato |

## Ordine di consegna

1. Audit eseguibile GAzie/CulturaETS: documento → scadenze → scritture → pagamento. Verificare transazioni, tenant, duplicazioni e funzioni riusabili. Nessun secondo ledger Django.
2. Profilo ente e anagrafiche condivise; ciclo attivo/passivo completo nella nuova esperienza, con collegamento al motore autorevole.
3. Quote, iscrizioni, liberalità e raccolta fondi sullo stesso sistema di partite/incassi e contabilità.
4. Contributi, convenzioni, progetti, prestiti e cinque per mille; rimborsi e importazioni dei costi del personale.
5. Tesoreria/riconciliazione, chiusure e bilancio generato; ciascuna voce navigabile fino al documento o fatto originario.
6. Solo dopo: connettori SHUB, verticali cultura/PA, portali e agenti dove necessari. I cinque PDF restano il perimetro complessivo, non vengono sostituiti dal nucleo gestionale.

## Criteri di accettazione

Scenari con fattura vendita/acquisto, nota di credito, pagamento parziale, quota, iscrizione, donazione vincolata, contributo a tranche, prestito, rimborso e trasferimento bancario. Per ogni scenario: documento/fatto originario, scadenze pertinenti, registrazioni bilanciate, stato incassi/pagamenti, corretta imputazione a progetti e voce di bilancio. Ripetere l'import o il comando non deve duplicare scritture. Un movimento di banca abbinato a un documento già contabilizzato non deve creare un secondo ricavo/costo. Correzioni tramite storia/storno, mai editing silenzioso di periodi chiusi. Nessun esito di trasmissione fiscale simulato.

## Evidenze iniziali e limiti

`ACCOUNTING_FISCAL.md` già prescrive GAzie autorevole e vieta ledger paralleli. Sono presenti CtInvoice, CtAccounting, CtMembership, CtFunding e CtFundraising: la presenza dei file non certifica percorsi funzionanti. Occorre leggere e testare le implementazioni prima di dichiararne il riuso.

Il prototipo Django ha costruito archivio/fascicoli, non il nucleo gestionale richiesto. Non è una prova di avanzamento della fatturazione o contabilità e non giustifica proseguire in quella direzione.

Riferimenti per la successiva validazione delle regole fiscali: Codice del Terzo settore artt. 79, 85, 86, 87 e disposizioni IVA applicabili; quadro ufficiale Camera https://temi.camera.it/leg19/temi/la-fiscalit-degli-enti-non-commerciali ; Codice https://www.lavoro.gov.it/temi-e-priorita/terzo-settore-e-responsabilita-sociale-imprese/focus-on/riforma-terzo-settore/pagine/codice-del-terzo-settore . Questo documento definisce requisiti software, non attesta il trattamento tributario di singole operazioni.
