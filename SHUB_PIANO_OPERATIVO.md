# SHUB — piano operativo

**Priorità corretta dall'utente il 3 novembre: prevale `SHUB_NUCLEO_ECONOMICO_ETS.md`. Prima ciclo vendite/acquisti e tutte le operazioni economiche ETS, scadenzario, contabilità e bilancio generato. Dopo connettori SHUB e altri moduli. La sequenza archivio/pratiche descritta sotto è storica e non deve guidare i prossimi incrementi.**

Avviata verifica effettiva del motore GAzie: vedere `shub/GAZIE_INTEGRATION.md`. Diagnostica in sola lettura implementata ed eseguita sulle aziende locali 001/004. Dati fiscali assenti e tabelle MyISAM: ciclo di fatturazione ancora da collaudare, nessuna nuova funzione fiscale dichiarata pronta.

Aggiornato il 3 novembre 2026. Questo piano sostituisce le assunzioni di distribuzione, squadra e spesa del piano del 12 ottobre. Sviluppo: utente e assistente. Prima sviluppo e verifica locale, poi pubblicazione sulla VPS esistente. Nessuna pubblicazione automatica in questa fase.

## Ordine di costruzione e criteri di completamento

1. Base locale: backend Django isolato dal gestionale storico, configurazione da ambiente, database di sviluppo e test. Completato quando avvio e test sono riproducibili.
2. Identità e organizzazioni: login, ruoli, scelta ente e isolamento dei dati. Completato con test che impediscono accessi tra enti.
3. Archivio privato: caricamento, originali, hash, versioni, download autorizzato, ricerca. Completato verificando persistenza e permessi anche sui file.
4. Primo percorso ETS: fascicolo di bilancio, documenti richiesti, attività, revisione ed esportazione. Le regole normative saranno verificate e versionate prima di attivarle; nessuna attestazione automatica di conformità.
5. Agenti on demand: estrazione del testo, OCR quando necessario, proposta strutturata con riferimenti alle fonti, correzione e approvazione umana. Il lavoro sopravvive alla chiusura del browser; errori, annullamento e ripresa sono espliciti. Nessun invio esterno automatico iniziale.
6. Interfaccia React: scrivania delle attività e pratica guidata; integrazione con le API, test del percorso completo su browser Windows e Mac.
7. Pilota locale: documenti autorizzati, confronto con lavoro manuale, backup e ripristino verificati, correzione dei difetti.
8. VPS: inventario dei servizi già presenti, ambiente di collaudo separato, PostgreSQL, HTTPS, segreti, backup esterno, migrazioni e prova di ripristino. Pubblicazione dopo collaudo, senza interferire con i modelli esistenti.
9. Estensioni: adattatore contabile GAzie/OSM scelto dopo verifica; PA e Cultura come percorsi distinti sul nucleo comune. Successivamente installatori Windows e macOS, senza obbligare l'utente a installare Linux.

## Architettura concreta

Browser locale → interfaccia React → backend Django → database e archivio privato.
Worker separato → motore IA configurato → proposta da verificare.

SQLite è ammesso solo per avvio e test rapidi iniziali; prima del pilota multiutente testiamo PostgreSQL, comprese transazioni e concorrenza. Il database condiviso con isolamento applicativo per ente è una revisione esplicita del precedente piano dei database separati: riduce la gestione iniziale ma richiede filtri centralizzati e test negativi su ogni endpoint. Non è isolamento fisico.

L'applicazione si sviluppa sul PC: non richiede la VPS per avviarsi. L'IA resta disabilitata finché non è configurato un endpoint reale. Possiamo usare un modello sul PC oppure, se desiderato, i modelli della VPS tramite collegamento protetto; questo non costituisce pubblicazione dell'applicazione. Non simuliamo risultati IA in produzione.

## Costi e responsabilità

Nessun preventivo per una squadra esterna. Si registrano separatamente il nostro lavoro e le spese effettive. VPS e modelli sono già disponibili: non si aggiungono noleggi GPU per ipotesi. Capacità residua, storage, backup esterno, dominio ed eventuali servizi obbligatori saranno valutati prima della pubblicazione. On demand riduce il lavoro inutile, ma non elimina RAM, spazio e limiti di concorrenza: inizialmente un solo lavoro IA contemporaneo.

Le durate saranno stimate sui primi incrementi completati; non promettiamo una piattaforma completa in un numero arbitrario di settimane. Ogni incremento deve essere utilizzabile e verificato prima di ampliare il perimetro.

## Stato

Fondazione locale in `shub/` completata. Primo incremento identità/organizzazioni implementato: sessioni, CSRF, creazione ente con appartenenza responsabile, consultazione filtrata, modifica riservata e audit delle creazioni/modifiche. Interfaccia Django essenziale per provare il percorso, in attesa del frontend React. Tredici test superati su SQLite, incluse revoca dell'appartenenza, isolamento tra enti, permessi e login. Nessuna verifica PostgreSQL o browser macOS ancora eseguita. Gestione membri, recupero password e MFA restano da sviluppare prima del pilota.

Archivio privato implementato: caricamento fino a 20 MB, titoli e ricerca, versioni immutabili dall'API, SHA-256, autore, audit del caricamento e download autorizzato come allegato. Responsabili/operatori caricano, lettori consultano. File separati per ente/documento, senza URL statico pubblico. Compensazione del file salvato in caso di rollback del database; eventuali arresti del processo richiederanno riconciliazione degli orfani prima della produzione.

Verifica del 3 novembre: 21 test backend e un test end-to-end Chromium Windows superati. Quest'ultimo verifica login, creazione ente, due versioni e recupero dei byte originali. Server locale aggiornato su 127.0.0.1:8100. Nessun test su macOS/PostgreSQL; nessuna pubblicazione VPS. Restano quote cumulative, antivirus e backup/ripristino da verificare prima della produzione.

Prima pratica documentale implementata: checklist definita dall'utente, collegamenti a versioni precise, verifica delle singole voci, invio alla revisione e conferma del responsabile. Stato verificato bloccato fino alla riapertura; modifiche durante la revisione riportano in preparazione. Nessuna checklist normativa preconfezionata, esportazione o trasmissione RUNTS ancora disponibile. Ventisette test backend superati; test Chromium esteso al percorso di revisione.

Modulo fascicolo documentale, percorso locale completato il 3 novembre: scrivania con conteggi effettivi, navigazione separata archivio/fascicoli, schede con avanzamento, modifica titolo, rimozione voci senza cancellare gli originali, storico attività, revisione e riapertura. Esportazione ZIP solo dopo verifica interna: indice JSON, indice testuale e byte originali, con controllo dimensione/SHA-256 prima di consegnare il pacchetto. File assenti o alterati bloccano l'esportazione senza registrare un esito positivo. Nomi interni al pacchetto generati dal sistema, nomi originali conservati nell'indice.

Verifica finale: 34 test superati (33 backend e un percorso Chromium Windows completo fino al download ZIP); controllo del layout a 390 px senza overflow orizzontale e ispezione visiva dello screenshot della scrivania. Corretto un problema di navigazione durante il caricamento iniziale. Screenshot di collaudo in `.dev/shub-workspace.png`, dati esclusivamente del database di test.

Il completamento riguarda il percorso documentale locale, non il modulo normativo bilancio/RUNTS. Restano: modello normativo validato, export nei formati di deposito, invio e ricevute, agenti, gestione membri, test PostgreSQL/macOS e requisiti operativi di produzione. Le liste sono limitate a 200 elementi e la selezione delle versioni usa i documenti visualizzati: paginazione e ricerca completa da implementare prima di archivi più grandi. Nessun agente o connettore ancora implementato. Il codice storico in `vendor/gazie` resta disponibile e non viene migrato.
