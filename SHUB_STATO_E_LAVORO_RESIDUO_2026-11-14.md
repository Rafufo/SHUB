# SHUB — stato e lavoro residuo, aggiornato al 19 novembre 2026

**Gestione quotidiana.** Libro soci e assemblee, turni, contratti e presenze, rimborsi corsi, donazioni in natura, inviti e promemoria sono descritti in shub/GESTIONE_QUOTIDIANA_ETS.md.

**Verticali e pilota locale.** Primo catalogo culturale con biblioteca, antiquarium, archivio, import CSV, portale, percorsi e audioguide. CRM con anagrafiche collegate ai registri, relazioni, consensi e agenda. Importazioni da Libib, Drive, WordPress, WooCommerce e CSV, con anteprima e storico. Spazio PA con fascicoli incarichi, pubblicazione assistita e riscontri. Backup e ripristino in ambiente di prova. Percorsi in shub/VERTICALI_E_PILOTA.md e shub/CRM_CONNETTORI.md.

**19 novembre 2026 — Adempimenti fiscali e invii.** Liquidazioni e prospetti generati da GAzie, percorso SdI con esiti e reinvio, aggiornamento del cinque per mille al D.D. 257/2026 con Claude. I canali esterni sono assistiti. Migrazione applicata e navigazione locale verificata su desktop e mobile. Dettagli e perimetro in shub/ADEMPIMENTI_FISCALI.md.

**18 novembre 2026 — Profilo ETS e adempimenti.** Disponibile il profilo versionato per esercizio, con dati RUNTS, natura, decorrenza del regime dichiarato e soglie annuali. Verifiche motivate su schema/deposito/bilancio sociale/compensi, agenda aggiornata dalle fonti, ricevute del fascicolo, attestazioni e rettifiche con storico. Il profilo blocca il percorso Modello E incompatibile. Perimetro e limiti in shub/PROFILO_ETS_ADEMPIMENTI.md. **179 test superati** nella regressione integrata (`.dev/ets-regression.log`) e altri 2 test mirati dopo la correzione finale del form. Migrazione applicata, backup locale e verifica browser desktop/mobile sul server riavviato.

Aggiornamento: completato il percorso **Timesheet e costo dei progetti**, descritto in shub/TIMESHEET_PROGETTI.md. Ore e attività verificate generano quote dal costo GAzie con approvazione, versioni e rettifiche; non duplicano le scritture. La reference grafica è ora definita dall'utente: pagina 2 di 02SHUB_Core_0.1.pdf. Consegna in PROMPTS/CLAUDE_SHUB_GRAFICA_SLIDE_2.md, inviata nell'app Claude alla sessione **Grafica SHUB slide 2**, avviata il 15 novembre. Claude modifica template/static, Codex mantiene backend e test. La grafica è stata consegnata da Claude e attivata sul server locale; la regressione integrata comprende anche il nuovo frontend.

Resoconto ottenuto confrontando i cinque PDF SHUB, il piano operativo, SHUB_NUCLEO_ECONOMICO_ETS.md, le specifiche di dominio e il codice della nuova applicazione Django in shub/. Non sostituisce le priorità approvate e non dichiara il prodotto pronto per la produzione.

La priorità vigente rimane: completare il nucleo amministrativo e gli adempimenti ETS; poi connettori e verticali SHUB. Sviluppo locale, successiva VPS esistente, installatori Windows e macOS. Sviluppatori: utente e assistente. Le ipotesi precedenti di squadra esterna, costi GPU aggiuntivi e client Linux non guidano questo resoconto.

## 1. Come leggere lo stato

- Aggiornamento agenda e team: **160 test superati** nella regressione integrata (246,415 secondi), log `.dev/agenda-team-regression.log`. Agenda unica delle fonti GAzie e attività operative, assegnazioni, storico ed export; collaboratori/ruoli per account esistenti, disattivazione/riattivazione e protezione ultimo responsabile. Nuova grafica SHUB attiva; controllo locale desktop/mobile eseguito senza modificare dati operativi. Dettagli in shub/AGENDA_ENTE.md e shub/TEAM_COLLABORATORI.md.

- Timesheet: regressione finale **134 test superati**, inclusi registri GAzie isolati e browser, in `.dev/timesheets-regression.log`. Percorso e limiti in shub/TIMESHEET_PROGETTI.md. Questo esito precedeva il nuovo frontend, incluso nella successiva regressione agenda/team.

- Disponibile locale: percorso esposto nella nuova applicazione e con evidenze di collaudo, entro un perimetro dichiarato.
- Parziale: alcune componenti ci sono, ma non coprono tutto il processo richiesto.
- Da integrare/sviluppare: non disponibile come percorso della nuova applicazione; può esistere codice storico recuperabile.
- Il vecchio CulturaETS PHP contiene componenti culturali, governance, compliance e IA. La loro presenza e i vecchi conteggi di task completati non certificano integrazione o funzionamento nella nuova piattaforma.
- Aggiornamento volontari/rimborsi: 87 test superati nella regressione core + ledger_acceptance + browser_tests; dopo l’aggiunta della vista richieste aperte, 19 test mirati superati (17 applicativi e 2 con GAzie reale, incluso il browser). Verificato anche l’accesso dalla scrivania sul server locale riavviato. Queste prove non coprono ogni requisito dei PDF.
- Aggiornamento successivo personale/collaboratori: 15 test mirati superati (12 applicativi e 3 su GAzie reale, incluso il browser); regressione core + ledger_acceptance + browser_tests + volunteer_acceptance, 102 test superati. Le due verifiche finali di rendering e gestione delle richieste non valide sono passate dopo gli ultimi ritocchi. Server locale riavviato e accesso al nuovo modulo verificato dalla scrivania.
- Ultimo aggiornamento, progetti e rendiconti: 120 test superati nella suite `core ledger_acceptance browser_tests volunteer_acceptance personnel_acceptance project_acceptance`, inclusi 12 test applicativi dei progetti e 3 prove di integrazione GAzie/browser. Accesso dalla scrivania verificato sul server locale riavviato. Corretto anche un test del personale che selezionava il comando per data: ora verifica l’identificativo esatto, senza ambiguità fra operazioni nello stesso istante.

## 2. Nucleo amministrativo e adempimenti ETS

| Area | Disponibile | Lavoro residuo |
|---|---|---|
| Profilo ente | Registri GAzie per ente, profilo versionato per esercizio, verifiche RUNTS e art. 14, decorrenza del regime e blocco delle nuove emissioni incompatibili con l’IVA ordinaria | Verifica diretta RUNTS, trattamento operativo dei regimi speciali, organi di controllo e revisione |
| Ciclo vendite/acquisti | Scritture GAzie, scadenze, incassi e pagamenti, note di credito ordinarie, import/export XML, tentativi SdI con ricevute, reinvio e prova di conservazione | Canali integrati SdI e conservatore, casistiche speciali e rimborsi dopo saldo |
| Tesoreria e contabilità | Prima nota, mastri, giornale, movimenti IVA, situazione contabile, riconciliazione CSV, chiusura e riapertura, registro cespiti, ammortamenti a quote costanti, ratei, risconti e rettifiche | Riconciliazione e import iniziale su dati reali, altri criteri di ammortamento ove necessari |
| Quote soci | Quote e ricevute GAzie, domande, delibere, cessazioni, riesame e libro soci con storico e collegamento alle assemblee | Tessere, rinnovi da portale e casi speciali dei diritti di voto |
| Corsi e iscrizioni | Capienza, prenotazione, intestatario distinto, fattura/incasso, cancellazione e rimborso integrale degli incassi con nota di credito e prima nota | Tariffe e riduzioni più articolate, presenze dei partecipanti, rettifiche parziali e portale pubblico |
| Donazioni | Liberalità monetarie e in natura, valutazione, attestazione, scrittura di competenza GAzie e storno | Tracciamento integrato dell’utilizzo dei beni, inventario e adempimenti del donatore dove applicabili |
| Raccolte fondi | Campagne, collegamenti a entrate/spese, beni in natura del rendiconto, relazione e allegati | Validare il percorso su campagne reali e coordinare le imputazioni con gli altri finanziamenti |
| Contributi e prestiti | Concessioni, tranche, incassi, variazioni, revoche, restituzioni e storni GAzie. Convenzioni versionate, ammissibilità per voce, SAL e saldo da costi effettivi, protocolli ed esiti. Prestiti con capitale, interessi e pagamenti | Basi di costo ulteriori, modelli ufficiali e connettori di invio per singolo finanziatore |
| Cinque per mille | Accrediti, spese, accantonamenti, versioni e scadenze. Modelli e invio assistito con ricevute secondo D.D. 257/2026. Controlli incrociati sulle imputazioni | Riparto unificato fra cassa e competenza e connettori per trasmissione |
| Trasparenza contributi | Incassi GAzie, classificazioni, benefici in natura/esterni, soglia annuale, HTML/CSV, versioni e registrazione pubblicazione | Connettore al sito pubblico e verifica esiti; completezza delle fonti fuori dal registro contributi oggi confermata dal responsabile |
| Bilancio/rendiconto | Modelli A/B/C/D/E per esercizi solari prodotti da GAzie, relazione di missione, bilancio sociale, approvazione, fascicolo RUNTS assistito e registrazione degli esiti | Esercizi non solari, casistiche contabili speciali, validazione con dati reali e prove sul portale ufficiale |
| Volontari/rimborsi | Registro operativo con storico, assicurazioni e delibere, richieste/giustificativi, approvazione GAzie, anticipi, compensazioni, pagamenti parziali, restituzioni e storni, prospetto stampabile, elenco richieste aperte e residui | Formalizzazione legale del registro elettronico, attività/turni e ore, portale volontari e notifiche. Perimetro in shub/VOLONTARI_RIMBORSI.md |
| Personale/collaboratori | Prospetti retributivi con inserimento o CSV, anteprima/quadratura, costo e debiti GAzie, netti/ritenute/contributi con scadenze e residui, pagamento parziale o saldo per categoria, storni e prospetto stampabile; rendiconto per cassa per area; quote manuali oppure automatiche da timesheet approvati nei progetti | Import di ulteriori componenti paghe (TFR, altre trattenute, crediti/conguagli), presenze contrattuali/assenze e tariffe standard dei bandi, contratti, adempimenti CU/770/UniEmens/F24 e canali esterni. Non è un motore di calcolo cedolini; perimetro in shub/PERSONALE_COLLABORATORI.md e shub/TIMESHEET_PROGETTI.md |
| Adempimenti fiscali | Liquidazioni IVA ordinarie, dati LIPE e riepilogo annuale, righe F24 IVA e personale, prospetti CU, 770 e UniEmens con versioni e riscontri | Tracciati telematici, dichiarazioni complete, pagamenti e invii integrati e casistiche speciali |
| Governance e agenda | Assemblee, libri separati degli organi statutari, mandati, presenze e verbali numerati. Delibera sul PDF riutilizzata nel bilancio annuale. Variazioni RUNTS assistite con scadenze e riscontri | Voto ponderato e proroghe statutarie, invio diretto, consegna degli inviti e notifiche su canali esterni |

**Progetti e rendiconti** usa fatture, costo del personale anche da timesheet e rimborsi volontari. Il percorso per finanziatore configura le regole dei costi effettivi, aggiorna la concessione e produce fascicoli SAL e saldo con storico degli esiti. Il controllo comune con il cinque per mille ammette quote distinte su fatture con pagamento bancario univoco. Restano basi di costo ulteriori, tariffe standard e integrazioni dei portali. Vedere shub/PROGETTI_RENDICONTI.md e shub/TIMESHEET_PROGETTI.md.

## 3. Corrispondenza con i cinque PDF

### 01 — Cultural Heritage Platform

Obiettivo: base informativa comune per Heritage, Enterprise, Relationship, Repository, AI, Analytics e Publishing.

Resta da costruire il collegamento comune fra persone/enti, luoghi, beni, eventi, progetti, documenti e contenuti. Il gestionale economico copre solo una parte di Enterprise; l'archivio privato è una prima parte del Repository. Cataloghi, CRM culturale, pubblicazione e analisi trasversali non sono ancora percorsi completi della nuova applicazione.

### 02 — Core

Disponibili identità di base, isolamento applicativo per ente, archivio/versioni, audit e workflow dei fascicoli.

Restano: ruoli granulari e deleghe, inviti/team, modello Record con relazioni e tassonomie, repository multimediale con anteprime/derivati/diritti, ricerca completa, import/export generici con mapping e anteprima, workflow riutilizzabili, API pubbliche documentate, webhook, gestione connettori e processi asincroni. Collegamento IA locale o alla VPS con permessi, fonti e controllo delle esecuzioni da integrare.

### 03 — Vertical / Sacro Graal per Semi Antichi

Il primo percorso locale collega catalogo, archivio documenti e portale pubblico. La scrivania rende disponibili soci, personale, corsi e donazioni. Restano i completamenti dei cinque sistemi:

1. Hub digitale: sito pubblico, area riservata, dashboard, museo digitale e accesso ai servizi.
2. Catalogazione: biblioteca, antiquarium/museo, archivio, fotografia e patrimonio immateriale; authority, inventari, collocazioni, prestiti, import/export e standard pertinenti.
3. CRM/community: soci, tessere, volontari, consensi, partner, eventi, prenotazioni e presenze.
4. Repository: originali e derivati, metadati, versioni, diritti e pubblicazione controllata.
5. Audioguide/accessibilità: percorsi, audio, podcast, QR, trascrizioni, sottotitoli e contenuti alternativi.

Sono inoltre da integrare didattica/pubblici, stakeholder, bandi e candidature, partnership/sponsorizzazioni e indicatori di impatto previsti dalle specifiche locali.

Per il caso reale sono disponibili Libib e contatti via CSV, indice cartella Google Drive, articoli e pagine WordPress e clienti WooCommerce. Restano collaudo sugli account reali, mappature specifiche, migrazione degli originali Drive e sincronizzazioni/import di altri dati.

### 04 — Product

Restano: attivazione/configurazione dei moduli, branding, onboarding, console clienti/ambienti, deleghe di gestione, abbonamenti/licenze, limiti e storage, assistenza, aggiornamenti e migrazioni controllate.

Connettori previsti: CMS/WordPress, ecommerce, pagamenti, fatturazione/gestionali esterni, email/WhatsApp, Meta/TikTok, storage e import/export. L'adattatore GAzie è il collegamento contabile già operativo; gli altri non sono automaticamente disponibili perché presenti nei PDF.

Distribuzione: staging e produzione sulla VPS, PostgreSQL del Core, gestione sicura delle credenziali, backup coordinato Django + MySQL GAzie + file e ripristino verificato, monitoraggio, test carico/concorrenza e accessibilità. Successivamente installatori Windows/macOS con avvio, aggiornamenti e backup gestibili dall'utente. Il server locale su Windows non equivale a un eseguibile installabile.

### 05 — Evolution

Da integrare nella nuova applicazione:

- AI Operator: documenti esterni, OCR dove serve, proposte di metadati/schede, ricerca, bozze e controlli qualitativi.
- Agenti operativi per dossier, verifiche incrociate e attività autorizzate, con coda, ripresa, cronologia, gestione errori e approvazioni.
- AI Visitor: ricerca conversazionale, FAQ, orientamento, percorsi e accessibilità sui soli contenuti pubblicabili.
- Knowledge Layer: relazioni e ricerca semantica su fonti autorizzate; separazione rigorosa fra enti e fra contenuti interni/pubblici.
- Executive Intelligence: indicatori economici/operativi, patrimonio, pubblici, progetti, anomalie e scenari con ipotesi esplicite.
- Gateway dei modelli e ciclo sperimentale/beta/stabile. Il modello auto-ospitato sul PC o sulla VPS resta il riferimento richiesto dall'utente.

Contabilizzazione, associazioni, soglie, calcoli e quadrature restano deterministici. Gli agenti intervengono sui compiti interpretativi o di esecuzione assistita.

## 4. Offerte dedicate PA e cultura

Il piano prevede offerte distinte per incarichi e pubblicazioni PA, amministrazione culturale e patrimonio.

Lo spazio autonomo Incarichi PA gestisce gli atti, i compensi, i fascicoli di pubblicazione e i riscontri per le consulenze e collaborazioni esterne. Restano l’integrazione autenticata PerlaPA, Art Bonus e gli altri pacchetti pubblici. Le prove sui canali richiedono autorizzazioni e dati reali.

SPID/CIE, pagoPA e ulteriori servizi PA compaiono nel perimetro di evoluzione del prodotto: vanno selezionati in base al servizio concreto, senza trattarli come dipendenze obbligatorie del primo gestionale ETS.

## 5. Interfaccia e rilascio

L'interfaccia attuale resta provvisoria. Servono struttura di navigazione coerente, componenti comuni, schede ente/persona/progetto con collegamenti reali e operazioni in pochi passaggi. Il riferimento fornito dall'utente è l'interfaccia sul monitor della slide 2 di 02SHUB_Core_0.1.pdf: dashboard chiara, sidebar compatta, avorio/salvia/ottone. Rifacimento consegnato da Claude, sessione **Grafica SHUB slide 2**, integrato e attivato da Codex. Sidebar condivisa e stili avorio/salvia/ottone applicati ai moduli; controllati anche dettagli e sola lettura su dati temporanei. React è previsto dal piano, non è il frontend attuale.

Prima del pilota: inviti e creazione assistita degli account, recupero password/MFA, configurazione completa dell'ente, import saldi e dati storici, gestione archivi grandi, controlli file, backup/ripristino, prove PostgreSQL e macOS, ambiente di collaudo distinto e verifica con dati autorizzati. Le prove locali non equivalgono alla prontezza per la vendita o alla conformità di una fornitura PA.

## 6. Ordine di lavoro proposto entro le priorità vigenti

1. Profilo ETS, prime regole di applicabilità, agenda operativa e gestione team disponibili. Restano altri obblighi, notifiche, ricorrenze e inviti.
2. Volontari/rimborsi e prospetti retributivi del personale: percorsi economici ora disponibili; restano i completamenti e adempimenti specifici elencati sopra.
3. Rendicontazione progetti e timesheet con convenzioni, SAL e saldo da costi effettivi. Restano costi unitari e forfetari, modelli ufficiali e invii per finanziatore.
4. Bilanci solari, assestamenti e fascicolo RUNTS assistito disponibili. Restano ulteriori pacchetti fiscali e integrazioni di trasmissione.
5. Soci e governance con verbali e libri alimentati dai dati operativi, cariche, rendiconto annuale e variazioni RUNTS assistite.
6. Consolidamento Core, integrazioni e agenti operativi, riutilizzando gli adempimenti già funzionanti.
7. Verticale culturale Semi Antichi e offerta PA separata, con portali e connettori specifici.
8. Pilota, pubblicazione cloud e distribuzione Windows/macOS; grafica definitiva secondo le reference.

Il calendario commerciale non può essere dedotto dal numero di file o test. Per una stima occorre usare questi blocchi con criteri di accettazione e misurare il lavoro residuo; non è fondata una percentuale complessiva come '80% completato'.

## Fonti consultate

- SHUB_NUCLEO_ECONOMICO_ETS.md; SHUB_PIANO_OPERATIVO.md; SHUB_PIANO_TECNOLOGICO_2026-10-12.md.
- MODULES.md; ETS_SPEC.md; PRODUCT_SPEC.md e documentazione operativa in shub/.
- PDF originali in cartella Download: 01SHUB_Cultural_Heritage_Platform_0.1.pdf, 02SHUB_Core_0.1.pdf, 03SHUB_Vertical_0.1.pdf, 04SHUB_Product_0.1.pdf, 05SHUB_Evolution_0.1.pdf. Pagine consultate anche tramite le immagini estratte in tmp/pdfs/shub/.
- Codice corrente: shub/config/urls.py, shub/core/models.py, viste e adattatori dei moduli amministrativi, shub/core/projects.py, shub/finance/.
- Evidenze di test: .dev/public-support-suite.log e collaudo browser del modulo trasparenza svolto nella sessione precedente.
- Volontari/rimborsi: .dev/volunteers-regression.log, .dev/volunteers-final.log, .dev/volunteers-claim.png e .dev/volunteers-live.png. Percorso operativo e limiti in shub/VOLONTARI_RIMBORSI.md.
- Personale/collaboratori: .dev/personnel-acceptance.log, .dev/personnel-regression.log, .dev/personnel-final-check.log, .dev/personnel-claim.png e .dev/personnel-live.png. Perimetro in shub/PERSONALE_COLLABORATORI.md.
- Progetti: .dev/projects-unit.log, .dev/projects-regression.log, .dev/project-reporting.png e .dev/projects-live.png; perimetro in shub/PROGETTI_RENDICONTI.md.
- Aggiornamento cinque per mille: [Ministero del Lavoro, D.D. 257/2026 e nuove linee guida](https://lavoro.gov.it/notizie/pagine/rendicontazione-5x1000-linee-guida-aggiornate).
