# SHUB — Piano tecnologico ed economico

Versione 1.0 — 12 ottobre 2026. Documento di pianificazione, non preventivo vincolante e non attestazione di conformità. Nessuna migrazione o modifica applicativa è stata eseguita per produrre questo piano.

## 1. Decisione proposta

Costruire SHUB come piattaforma modulare autonoma per adempimenti, documenti, agenti e patrimonio. I prodotti ETS, PA e Cultura condividono il codice ma hanno configurazioni e processi distinti. I gestionali contabili sono sistemi collegati: non determinano l'architettura dell'intera piattaforma.

Primo prodotto: preparazione dei bilanci e delle pratiche RUNTS per studi e reti che seguono più enti. Il primo rilascio produce fascicoli verificabili e supporta il deposito; l'automazione del portale è una capacità separata, subordinata a verifica tecnica, deleghe e condizioni del servizio. Non si promettono API RUNTS, PerlaPA o Art Bonus non accertate.

Seconda offerta: PA, incarichi e pubblicazioni. Terza: amministrazione culturale, inizialmente Art Bonus per beneficiari ammissibili. In parallelo al consolidamento si sviluppa il verticale Semi Antichi: biblioteca, antiquarium, archivio, organizzazione e portale.

### Corrispondenza con i cinque PDF

| Documento | Realizzazione |
|---|---|
| 01 Platform | Famiglia SHUB e modello comune delle relazioni |
| 02 Core | Identità, fascicoli, repository, processi, API e agenti |
| 03 Vertical | Prodotto culturale Semi Antichi con modelli specialistici |
| 04 Product | Distribuzione, configurazioni, abbonamenti, assistenza e aggiornamenti |
| 05 Evolution | Agenti operativi dal primo rilascio; ricerca e previsioni dopo validazione |

## 2. Assunzioni e confini economici

- Primo pilota: 3–5 organizzazioni/studi, 10–20 operatori, 2.000–5.000 documenti/mese, massimo 500 GB iniziali di originali e derivati.
- Primo servizio commerciale: 50 organizzazioni, 100–200 utenti nominativi, 10–30 contemporanei, circa 10.000 documenti/mese, 2 TB online e backup separati. Una pagina testuale e una scansione complessa non hanno lo stesso costo di elaborazione.
- Primo desktop supportato: Windows 11 x64 con virtualizzazione abilitabile; primo server locale: Linux x86-64. macOS e installazione Windows totalmente nativa sono fasi successive.
- IA di base auto-ospitata, senza invio a servizi LLM esterni. Per il cliente che intende “locale” come fisicamente presso di sé, anche il servizio web cloud richiede un nodo IA presso il cliente.
- Importi in euro, IVA esclusa. Tariffe di sviluppo e fasce hardware sono ipotesi di budget, non listini verificati. Unità di lavoro: giornata-persona da 8 ore.
- Non inclusi automaticamente: bonifici di archivi estesi, digitalizzazione fisica, commercialista dell'ente, consulenza del lavoro, conservazione a norma, PEC, firme, intermediazione fiscale, qualificazione SaaS per PA, gare, vendite e marketing.
- Nessun credito economico attribuito al codice esistente prima dell'audit. Il riuso dimostrato ridurrà le stime successive.

## 3. Architettura del sistema

Un monolite modulare: un backend con confini di dominio chiari, più processi separati per elaborazioni pesanti e integrazioni. Non una rete di microservizi da amministrare fin dall'inizio.

```mermaid
flowchart TB
    U[Operatori e studi] --> UI[Interfaccia SHUB]
    D[Launcher locale] --> UI
    UI --> API[Backend e API Django]
    API --> CORE[Organizzazioni / Fascicoli / Documenti / Regole / Pratiche]
    CORE --> DB[(PostgreSQL e pgvector)]
    CORE --> FILES[Archivio file privato]
    CORE --> JOBS[Coda lavori e outbox]
    JOBS --> W[Worker OCR e agenti]
    W --> AI[Motore IA auto-ospitato]
    W --> TOOLS[Azioni con permessi e controlli]
    TOOLS --> CONN[Connettori API / file / browser]
    CONN --> EXT[Gestionali e servizi esterni]
    CONN --> RECEIPTS[Esiti e ricevute]
    RECEIPTS --> CORE
    CORE --> PUB[Proiezione dei soli dati pubblicabili]
    PUB --> SITE[Portale culturale]
```

La visualizzazione è logica: nel servizio reale firewall, credenziali e reti separano i componenti. Il portale pubblico non usa credenziali che leggono l'intero archivio amministrativo.

### Domini applicativi

1. Organizzazioni, utenti, appartenenze, ruoli, deleghe e profili giuridici.
2. Persone e relazioni: socio, donatore, volontario, incaricato; ogni rapporto ha stato e decorrenza propri.
3. Documenti: originale, versioni, estrazioni, approvazioni, diritti, classificazione e conservazione.
4. Fascicoli e pratiche: attività, scadenze, richieste, decisioni, trasmissioni ed esiti.
5. Regole degli adempimenti: applicabilità, esercizi, fonti e schemi dei dati.
6. Collegamento amministrativo: riferimenti a conti, movimenti, documenti e pagamenti del gestionale.
7. Patrimonio: modelli bibliografici, archivistici, museali, luoghi e patrimonio immateriale.
8. Pubblicazione e servizi: contenuti, cataloghi, aree riservate, percorsi.
9. Agenti: incarichi, strumenti consentiti, checkpoint, risultati e valutazioni.

Un documento allegato non coincide con un bene culturale; una copia bibliografica non coincide con un'opera; il fascicolo amministrativo non coincide con un fondo archivistico. Si condividono identificativi e relazioni, non un unico form generico.

## 4. Stack scelto

| Livello | Scelta | Motivazione e confine |
|---|---|---|
| Backend | Python 3.12, Django 5.2 LTS, Django REST Framework | Ecosistema documentale/IA; regole e transazioni in un solo backend |
| Frontend operativo | React, TypeScript, Vite; componenti accessibili e design system proprio | Fascicoli, revisione affiancata documento/dati, tabelle operative; evitare form generati come intera UX |
| Database | PostgreSQL 17, patch supportata corrente | Transazioni, vincoli, JSONB per estensioni controllate |
| Ricerca | Full-text PostgreSQL e pgvector | Ricerca testuale e semantica senza introdurre subito un secondo database |
| Lavori asincroni | Celery con RabbitMQ | OCR, indicizzazione, generazione documenti; stato autorevole nel database |
| Processi di pratica | Macchina a stati nel dominio Django | Scadenze e passaggi devono funzionare anche senza LLM |
| Agenti | LangGraph come libreria, checkpoint PostgreSQL | Ripresa e revisione umana; nessuna dipendenza necessaria da servizi cloud del fornitore |
| Inferenza iniziale | Ollama, solo locale | Installazione controllata e modelli sostituibili |
| OCR | PaddleOCR; estrazione nativa del testo quando presente | Separare OCR, lettura tabelle e interpretazione |
| Documenti prodotti | Template DOCX e HTML/PDF; validazione dei formati per uso specifico | La semplice conversione PDF non garantisce accessibilità o idoneità al deposito |
| File | Filesystem privato locale; storage S3 compatibile nel cloud | Stesso contratto applicativo; originali immutabili nell'applicazione |
| Browser automation | Playwright, worker isolato | Connettori con passaggi deterministici; IA solo per compiti circoscritti |
| Portale editoriale | Wagtail, introdotto con il verticale pubblico | Nessun secondo CMS obbligatorio per il primo prodotto di adempimenti |
| Identità | Sessioni sicure e MFA nel Core; collegamento OIDC quando richiesto | SPID/CIE per servizi pubblici sono integrazioni da progettare e autorizzare |
| Distribuzione | Immagini OCI, Podman su Linux; Podman machine su Windows | Ambiente riproducibile e indipendenza da Docker Desktop |
| Launcher | Tauri 2 per Windows | Avvio, diagnostica, backup e aggiornamenti; non contiene da solo tutti i servizi |
| Osservabilità | OpenTelemetry e metriche/log auto-ospitati | Dati sensibili esclusi dai log ordinari; tracciamento tecnico per pratica |
| Test e rilascio | pytest, Playwright, controlli dipendenze e SBOM; CI con runner isolati | Build firmate, versioni riproducibili, dati sintetici in CI |

Django 5.2 è una LTS: va mantenuto il piano di aggiornamento e non congelata una patch iniziale. PostgreSQL adotta finestre di supporto quinquennali. React, Vite, Wagtail e le altre dipendenze vanno fissati in una matrice di compatibilità al kickoff, senza inventare qui una combinazione di versioni non collaudata.

Non introdurre inizialmente Kubernetes, un database a grafo, un motore BPM enterprise o un servizio vettoriale separato. Aggiungerli solo in presenza di misure che dimostrino una necessità. Il knowledge graph dei PDF può iniziare da relazioni tipizzate in PostgreSQL.

## 5. GAzie e OpenSTAManager

SHUB rimane utilizzabile senza sostituire il gestionale del cliente. Primo ingresso dati: CSV documentato, documenti e importazioni controllate. Un solo connettore gestionale completo nel primo budget.

OpenSTAManager è il candidato preferito da valutare per il pacchetto amministrativo; GAzie resta sorgente del prototipo e candidato alternativo. La scelta definitiva dipende da copertura contabile, permessi e API. Non mantenere due libri contabili paralleli.

Il gestionale è autorevole per scritture e documenti fiscali; SHUB per pratiche, regole e fascicoli. Le proposte di riclassificazione non modificano implicitamente la contabilità. Tabelle di corrispondenza collegano gli identificativi. Scritture esterne solo attraverso adattatori controllati e verificabili; nessun accesso SQL generico concesso all'agente.

Un'installazione OSM comporta PHP e MySQL separati dal Core. È un componente opzionale, con backup coordinati e contratto di integrazione versionato. Un involucro grafico comune non basta a creare un prodotto unitario: le operazioni frequenti devono essere integrate nella UX SHUB.

## 6. Isolamento e modello dei dati

Per i primi 5–50 enti: database logico e credenziali separati per organizzazione sul cluster PostgreSQL, archivio file separato e contesto esplicito per ogni lavoro. Il registro centrale degli ambienti contiene configurazione, abilitazioni e instradamento; non il contenuto dei fascicoli.

Un accesso dello studio può aprire più enti attraverso deleghe distinte. La console aggregata mostra solo gli stati autorizzati, non esegue ricerche indiscriminate nei documenti di tutti gli assistiti. Ogni richiesta verifica delega, ente, ruolo e oggetto.

Per gli ambienti più esigenti: istanza applicativa e database dedicati. La separazione per database non equivale a isolamento fisico completo. Compromissione dei processi privilegiati resta un rischio da gestire.

Entità minime: Organization, Membership, Delegation, Party, Relationship, Case, Task, Document, DocumentVersion, ExtractedField, RuleSet, RuleVersion, Approval, Submission, Receipt, AuditEvent, ExternalReference, AgentRun.

Ogni campo estratto conserva documento, pagina/posizione quando disponibile, metodo, versione del modello, valore proposto, eventuale correzione e validatore. Gli indici di ricerca sono derivati ricostruibili e rispettano i permessi anche durante il recupero semantico.

## 7. Motore degli adempimenti

Ogni pacchetto contiene: destinatari, condizioni, decorrenza, periodo di riferimento, fonti, dati richiesti, calcoli, template, controlli, azioni consentite e significato degli esiti.

Le regole sono codice e configurazione versionati, validati da esperti. Le soglie e i calcoli non dipendono dalle risposte del modello. I pacchetti sono firmati; una pratica conserva la versione usata. Una modifica normativa apre una valutazione delle pratiche interessate e non riscrive silenziosamente pratiche già concluse.

Stati minimi: aperta → raccolta → controlli → revisione → approvata → pronta per invio → inviata → ricevuta acquisita → conclusa. Percorsi separati per sospensione, scarto, integrazione e revoca. Una ricevuta di consegna non viene confusa con accoglimento nel merito.

## 8. Agenti e affidabilità delle azioni

Gli agenti hanno ruoli di acquisizione, preparazione, verifica, esecuzione e monitoraggio. Possono condividere lo stesso modello: non servono cinque GPU per cinque ruoli.

Flusso: file in quarantena → verifica del tipo e malware → estrazione testo/OCR → proposta strutturata → validazione dello schema → controlli numerici/documentali → revisione ove richiesta → azione autorizzata → verifica dell'esito.

Tool applicativi circoscritti, ad esempio prepare_submission(case_id), request_missing_document(task_id), publish_approved_version(document_id). Niente terminale arbitrario, query SQL libere o invio a destinazioni decise dal testo di un allegato.

Azioni esterne registrate tramite outbox transazionale e chiavi di idempotenza dove supportate. Dopo timeout non si ripete ciecamente un invio: si riconcilia l'esito prima di un nuovo tentativo. Non si promette semantica “exactly once” su portali che non la forniscono.

Mandati limitati per destinatari, azioni, durata e pratiche. Approvazione legata all'hash/versione dell'oggetto: se il contenuto cambia, si rivaluta l'autorizzazione. Limiti di passi e tempo, numero massimo di tentativi, arresto di emergenza e coda delle eccezioni.

Documenti e pagine web sono dati non fidati: non possono cambiare permessi, destinatari o policy. Le norme recuperate dall'agente non diventano automaticamente regole produttive.

### Modelli iniziali da confrontare

- Qwen3-8B quantizzato: candidato di riferimento per classificazione e proposte; la scheda pubblica indica Apache-2.0. Non è assunto come il modello migliore disponibile.
- Un candidato 14B compatibile con uso commerciale, da selezionare durante benchmark, per documenti complessi.
- BGE-M3 come candidato per embedding multilingue, con verifica della licenza e del pacchetto effettivamente distribuito.
- PaddleOCR per lettura delle scansioni; tabelle difficili e manoscritti entrano in revisione o in un profilo specialistico.

Non addestrare un modello da zero. Prima migliorare estrazione, retrieval, schemi e dataset di valutazione. Fine-tuning solo se un errore ricorrente è misurato e i dati sono legittimamente utilizzabili.

## 9. Integrazioni e automazione dei portali

Ordine: API ufficiali supportate → import/export documentati → compilazione assistita → automazione browser consentita. Connettori separati dal Core e testabili indipendentemente.

Per RUNTS, PerlaPA e Art Bonus non è stata svolta una prova autenticata: disponibilità e copertura dei canali restano da verificare. Il prodotto deve poter consegnare un pacchetto pronto anche se il deposito finale rimane assistito. SPID/CIE, OTP, firme e deleghe non sono aggirati né incorporati nei prompt.

Browser in sessioni isolate per cliente/pratica; segreti protetti; screenshot e log limitati, cifrati e con retention. Riconoscimento degli errori, blocco su cambiamenti inattesi e ripresa manuale. Manutenzione del connettore prevista nel canone.

Stima indicativa già compresa solo per un connettore circoscritto nel primo prodotto; estensioni aggiuntive: semplice import 3–8 giornate, API con scritture 10–25, portale browser 20–40 più manutenzione. Sono ordini di grandezza; un portale può risultare non automatizzabile alle condizioni richieste.

## 10. Cloud, locale e funzionamento senza rete

### Cloud privati/ETS

Linux in regione UE, reverse proxy TLS, backend e worker, PostgreSQL su rete privata, storage privato, backup su destinazione indipendente. Nodo IA nella stessa infrastruttura controllata. Questo è auto-hosting, non esecuzione sul computer del cliente.

### Cloud PA

Installazione e contratti nel perimetro richiesto per la specifica fornitura. La qualificazione dell'infrastruttura non si trasferisce automaticamente al SaaS SHUB. Servono verifica della classificazione dei dati, requisiti della fornitura, subfornitori e percorso di qualificazione/partnership applicabile. I prezzi del cloud generico sotto non sono preventivi per un servizio PA qualificato.

### Locale Windows

Installer/launcher Tauri, ambiente Linux gestito mediante Podman machine su WSL2, immagini versionate. Serve supporto alla virtualizzazione, spazio disco, eventuali privilegi per il setup e possibile riavvio. Se la policy del cliente lo impedisce, usare una VM/server Linux autorizzato. Podman su Windows richiede una VM; non è un programma monolitico senza dipendenze.

L'IA può girare come servizio nativo sull'host per la GPU, con collegamento autenticato e limitato dalla rete locale; oppure nella VM se la combinazione hardware/driver è certificata nei test. L'interfaccia locale richiede comunque autenticazione; porte non esposte indiscriminatamente.

### Locale server

Appliance Linux con accesso browser in LAN, UPS, backup esterno e aggiornamenti firmati. È la forma preferita per studi e sedi con più operatori. I PC client non richiedono ciascuno una GPU.

### Offline

Consultazione, OCR, IA e preparazione funzionano senza Internet dopo l'installazione dei modelli. Invii e pubblicazioni esterni restano in coda. Una sola installazione autorevole per i dati di un ente; niente sincronizzazione bidirezionale offline/cloud nel primo rilascio. Trasferimento con snapshot, manifest, verifica e passaggio controllato di autorità. Il portale pubblico riceve una proiezione separata dei contenuti approvati.

## 11. Sicurezza, gestione operativa e qualità

- MFA, ruoli per funzione e permessi sui fascicoli; accessi del supporto temporanei, approvati e registrati.
- Cifratura in transito e a riposo, segreti separati dai documenti; chiavi di recupero e backup con procedura verificata.
- Nessun documento cliente nei test pubblici, nei servizi di telemetria esterni o nelle segnalazioni di errore senza trattamento appropriato.
- Filtri e sanitizzazione di file, link e conversioni. Worker OCR/browser con rete e risorse limitate.
- Audit append-only applicativo con copie periodiche separate; non equivale da solo a conservazione a norma.
- Backup coordinato di database e file con manifest di integrità; PostgreSQL con recupero puntuale nel cloud, backup versionati offline dove necessario.
- Obiettivi pilota: perdita massima di dati 24 ore, ripristino entro un giorno lavorativo. Obiettivi servizio commerciale: RPO 1 ora e RTO 8 ore per l'ambiente di riferimento, solo dopo prove documentate. Il locale dipende da backup esterno e hardware disponibile.
- Un singolo nodo GPU è un punto di indisponibilità: il gestionale continua, i lavori IA aspettano. Seconda GPU o riserva per continuità dell'IA è costo aggiuntivo.
- Non dichiarare alta disponibilità o SLA 24/7 con il budget del pilota. Un SLA richiede capacità, personale e prove dedicate.

### Accettazione del primo prodotto

Dataset di almeno 100–200 casi/documenti rappresentativi, con valori attesi e casi negativi; esperto di dominio come validatore. Campione anonimizzato o acquisito con titolo appropriato, separato dai dati per ottimizzare i prompt.

Obiettivi di rilascio: nessun accesso tra enti nei test previsti; nessun invio duplicato nei test di timeout; controlli numerici obbligatori esatti sui casi attesi; tutti i campi critici confermati o ricondotti a una fonte verificata; ripresa dopo riavvio e ripristino su macchina pulita. Accuratezza dell'estrazione misurata per campo e tipologia, non una percentuale unica di “IA corretta”.

Target di prodotto da validare: almeno 40% di riduzione del tempo operativo sul processo scelto rispetto alla base misurata. Le soglie non sono risultati già ottenuti.

Accessibilità: test automatici, tastiera, screen reader e revisione dei documenti; nessun punteggio automatico usato come certificazione.

## 12. Licenze e riuso

Preferire componenti con licenze compatibili con distribuzione commerciale, mantenendo attribuzioni, inventario software e verifica delle versioni effettive. Licenze dei modelli, pesi quantizzati, librerie e dataset sono controlli distinti.

OpenSTAManager è GPL-3.0; GAzie è indicato GPL-2.0 nel repository. Modifiche e distribuzione richiedono gestione degli obblighi pertinenti. Separare via API non risolve automaticamente qualunque questione di opera derivata: l'assetto finale va esaminato prima della distribuzione.

Docker Desktop richiede una sottoscrizione per enti governativi; per questo non lo imponiamo al cliente. Usiamo runtime Linux/Podman, con verifica delle licenze di tutti i pacchetti distribuiti. La firma dell'installer ha costi e processi propri.

Il modello di licenza del codice SHUB è una decisione commerciale separata: il budget assume titolarità del codice nuovo, possibilità di erogare SaaS e distribuire locale nel rispetto delle dipendenze. Nessuna scelta GPL/AGPL/proprietaria è stata applicata ai file del progetto.

## 13. Recupero del progetto esistente

1. Snapshot e inventario di database, documenti, configurazioni e licenze.
2. Mappatura delle funzionalità realmente operative e dei dati affidabili.
3. Esportazione in staging con identificativi originali e manifest degli allegati.
4. Normalizzazione e deduplicazione con revisione, senza perdere le relazioni originarie.
5. Importazione in SHUB e collegamento al motore contabile autorevole.
6. Riconciliazione di conteggi, saldi, riferimenti e hash dei documenti.
7. Breve finestra di fermo scritture, importazione finale e possibilità di ritorno controllato.

Non portare automaticamente tutte le classi PHP nel nuovo Core. Recuperare regole, dati e componenti validati; mantenere il motore contabile nel proprio ambiente. Nessuna riscrittura della contabilità ordinaria nel primo prodotto.

## 14. Roadmap e lavoro necessario

### Primo prodotto vendibile — budget di riferimento

| Pacchetto | Giornate-persona | Consegna |
|---|---:|---|
| Definizione eseguibile, UX, regole e dati campione | 15–25 | Processo circoscritto e criteri di accettazione |
| Core, permessi, repository, pratiche e audit | 55–80 | Flusso completo con dati dimostrativi |
| Prodotto RUNTS/bilanci, import e un connettore circoscritto | 55–80 | Preparazione e deposito assistito, ricevute |
| OCR/IA, integrazione degli agenti e valutazioni | 25–40 | Proposte tracciate e controlli misurati |
| Distribuzione cloud/locale, test, recupero e documentazione | 30–45 | Pilota installabile e assistibile |
| Totale | **180–270** | Primo prodotto circoscritto |

Fasi sovrapposte; 5–7 mesi con circa tre tecnici dedicati, UX/QA e competenza normativa parziali. I tempi dipendono dall'accesso a utenti, dati, deleghe e servizi esterni. Se l'installer desktop viene rimandato e il locale è solo appliance Linux, una parte del pacchetto distribuzione può essere anticipata con meno lavoro: risparmio da ricalcolare sul perimetro reale.

Team: responsabile tecnico/backend, frontend/full-stack, documenti/IA/integrazioni; QA/UX e DevOps a tempo parziale; esperto ETS/commercialista per validazione. Product owner con decisioni disponibili ogni settimana. Il lavoro tecnico della tabella include quote di QA, UX e DevOps; le consulenze specialistiche sono separate sotto.

### Evoluzione alla famiglia dei PDF

| Estensione oltre il primo prodotto | Giornate-persona aggiuntive |
|---|---:|
| PA: incarichi/pubblicazioni e console professionale | 55–85 |
| Cultura: primo adempimento Art Bonus | 25–40 |
| Verticale culturale: patrimonio e organizzazione | 120–200 |
| Portale pubblico, cataloghi e assistente visitatori | 40–65 |
| Consolidamento multi-cliente, migrazioni, prestazioni e supporto | 60–100 |
| Totale aggiuntivo | **300–490** |

Orizzonte complessivo: 12–20 mesi dall'avvio con 3–4 tecnici mediamente coinvolti e specialisti parziali, dopo definizione del perimetro. Questa fascia realizza un primo prodotto completo per ciascun ambito e il verticale culturale concordato, non ogni integrazione citata nelle slide né ogni standard bibliografico/archivistico esistente.

Demo iniziale di 4–6 settimane: documenti → dati proposti → fascicolo → controlli → bozza. Budget indicativo 20–35 mila euro, parte del primo investimento e non da sommare se riusabile. Non è una release commerciale e non include autonomia verificata sui portali.

## 15. Costi di sviluppo

Ipotesi di tariffa media esterna: **450–650 euro/giornata-persona**, inclusiva del lavoro tecnico definito. Non è una rilevazione dei prezzi di mercato né uno stipendio. Il costo di un team interno va calcolato con retribuzioni, contributi, struttura e disponibilità effettiva.

| Primo prodotto | Minimo | Massimo |
|---|---:|---:|
| 180–270 giornate × 450–650 euro | 81.000 | 175.500 |
| Validazione normativa/contabile e licenze | 8.000 | 16.000 |
| Verifica indipendente sicurezza/accessibilità | 5.000 | 10.000 |
| Infrastruttura e strumenti durante lo sviluppo | 2.000 | 5.000 |
| Subtotale | 96.000 | 206.500 |
| Riserva 20% | 19.200 | 41.300 |
| **Totale pianificato** | **115.200** | **247.800** |

Estensioni: 300–490 giornate = 135.000–318.500 euro; specialisti/verifiche aggiuntivi 15.000–35.000; riserva 20% sul relativo subtotale = totale aggiuntivo **180.000–424.200 euro**. Famiglia iniziale complessiva: **295.200–672.000 euro**, arrotondata a **300–675 mila euro**.

Questi totali non includono il canone operativo dopo il rilascio, hardware acquistato dai clienti, una qualificazione SaaS PA completa o una squadra commerciale. L'assistenza di strumenti IA allo sviluppo è già compatibile con il metodo di lavoro; non giustifica una percentuale di risparmio inventata prima di misurare il team.

## 16. Infrastruttura mensile

Listino verificato come riferimento: Scaleway L4-1-24G, 24 GB VRAM, prezzo esposto di circa **0,79 euro/ora**. Calcoli di piano: 160 ore = **126,40 euro**; 730 ore = **576,70 euro** di solo nodo secondo tale tariffa. Verificare arrotondamenti, imposte, dischi, disponibilità e condizioni al momento dell'ordine. La disponibilità del servizio PA non è dedotta da questo listino.

I prezzi di seguito sono **budget di configurazione**, non offerte complete dei provider.

| Voce | Pilota 3–5 enti €/mese | Primo servizio 50 enti €/mese |
|---|---:|---:|
| Applicazione e worker CPU | 30–70 | 80–180 |
| Database | 40–100 | 100–250 |
| Documenti e backup separati | 20–60 | 40–150 |
| IA GPU | 126–577 | 577–1.154 |
| Monitoraggio e log | 20–60 | 40–100 |
| Rete/posta tecnica | 10–30 | 20–60 |
| Staging | 20–60 | 40–100 |
| **Totale** | **266–957** | **897–1.994** |

Budget arrotondato: **270–960 euro/mese** per il pilota; **900–2.000 euro/mese** per 50 enti a carico moderato. Non include personale operativo, PEC, firme, conservazione, fatturazione elettronica, traffico audiovisivo elevato o HA completa. L'IA con GPU disponibile solo 160 ore implica finestre di elaborazione e non disponibilità continua.

Per 200 enti: stanziamento preliminare **2.500–6.000 euro/mese**, da dimensionare su pagine, token, parallelismo, storage e SLA, non sul solo numero di enti.

Per PA: richiedere offerta specifica a fornitore/partner idoneo; accantonamento non quotato **1.000–4.000 euro/mese per un piccolo ambiente dedicato**, con costo potenzialmente superiore per GPU, continuità e requisiti. Qualificazione, contratti e verifiche sono una voce progettuale separata, non inclusa in quel canone.

### Capacità IA e dimensionamento

Misurare: pagine OCR/ora, documenti per classe, token in ingresso/uscita, lavori concorrenti, latenza di attesa, errori e memoria di picco. Esempio puramente aritmetico: 12.000 lavori × 30 secondi di occupazione GPU = 100 ore, circa 79 euro alla tariffa citata, esclusi caricamenti, inattività, OCR e altri costi. Trenta secondi è un'ipotesi, non un benchmark del prodotto. Un nodo riservato continuamente si paga anche quando non lavora.

Punto di partenza da collaudare: app 4 vCPU/8 GB, worker OCR 4–8 vCPU/8–16 GB, database 4 vCPU/8–16 GB, IA 24 GB VRAM. Aumentare in base a misure e scadenze concentrate.

## 17. Hardware locale

Fasce di budget, non preventivi di acquisto; dimensionamento definitivo dopo benchmark del modello scelto.

| Profilo | Configurazione indicativa | Investimento |
|---|---|---:|
| Valutazione individuale | PC esistente, 16–32 GB RAM, SSD; modello piccolo/quantizzato e coda | 0–500 euro di eventuali espansioni |
| Postazione consigliata | 32–64 GB RAM, SSD 1 TB, GPU 12–16 GB VRAM | 1.800–3.000 euro |
| Studio/piccolo ente | 64–128 GB RAM, SSD 2 TB, GPU 24 GB VRAM | 3.000–5.500 euro |
| Sede multioperatore | Server 128 GB RAM, storage ridondato, GPU adeguata ai carichi | 6.000–12.000 euro |

Backup esterno/UPS: 300–1.200 euro aggiuntivi secondo profilo. La GPU non garantisce un certo numero di utenti: conta quante elaborazioni avvengono insieme e con quale contesto. Testare anche la memoria per OCR, embedding e sistema operativo.

Esempio energia: 0,2 kW medi × 8 ore × 22 giorni × 0,30 euro/kWh = 10,56 euro/mese; sempre acceso allo stesso assorbimento: 43,20 euro/mese. Sono ipotesi, non consumi misurati. Vanno aggiunti gestione, backup e sostituzione hardware.

## 18. Manutenzione e sostenibilità commerciale

| Voce dopo il rilascio, piccola linea di prodotto | Budget mensile |
|---|---:|
| Correzioni, aggiornamenti e connettori | 5.000–14.000 euro |
| Aggiornamento regole e validazione specialistica | 1.000–3.000 euro |
| Supporto, esercizio e onboarding ordinario | 1.000–3.000 euro |
| **Personale/servizi continuativi** | **7.000–20.000 euro** |
| Infrastruttura 50 enti | **900–2.000 euro** |

Sono riserve organizzative, non obbligo di assumere subito tutte le figure. Evitare doppio conteggio quando le stesse persone sono già nel budget di sviluppo: distinguere ore di evoluzione e ore di esercizio. La famiglia completa può superare queste fasce.

Totale operativo indicativo a regime iniziale: **7.900–22.000 euro/mese**, ossia **94.800–264.000 euro/anno**, senza recupero dell'investimento iniziale, vendite, amministrazione e imposte. I costi variabili di servizi esterni si aggiungono.

Ipotesi di prezzi da validare con clienti, non listino di mercato:
- studio ETS: 300–800 euro/mese con numero di enti/pratiche incluso e sovrapprezzo oltre soglia;
- PA incarichi/pubblicazioni: 3.000–10.000 euro/anno più avviamento;
- Art Bonus: 1.500–5.000 euro/anno più migrazione/configurazione;
- locale: installazione/hardware separati e canone di aggiornamento/assistenza; non “gratuito per sempre” perché gira su un PC.

Esempio economico: 10.000 euro/mese di costi fissi + 1.000 infrastruttura, ricavo medio 300 per cliente e 30 di costo variabile → 11.000 / 270 = **41 clienti** circa per coprire l'operatività. Non recupera lo sviluppo. Recuperare 150.000 euro in 36 mesi aggiunge 4.167 euro/mese: (11.000 + 4.167) / 270 = **57 clienti** circa. Vendite, insoluti, sconti e imposte richiedono margine ulteriore. Contare lo studio come cliente pagante e gli enti assistiti come unità d'uso, senza confonderli.

## 19. Decisioni e tappe verificabili

1. Settimane 1–2: perimetro normativo del primo prodotto, fonti, utenti e dati campione; audit del riuso e dei canali esterni.
2. Settimane 3–6: demo con estrazione locale, fascicolo e revisione; misurare tempo umano e qualità, aggiornare budget.
3. Mesi 2–4: Core e processo verticale; integrazione contabile circoscritta e prime prove di installazione.
4. Mesi 4–5: pratiche complete in ambiente controllato, gestione esiti e ripristino; prove con utenti pilota.
5. Mesi 5–7: consolidamento, verifica indipendente, manuali, assistenza e primo rilascio commerciale circoscritto.
6. Dopo il primo rilascio: seconda linea usando lo stesso Core; modifiche condivise senza fork per cliente.

Bloccanti reali da risolvere prima di promettere una funzione: possibilità di operare sul portale con delega, copertura contabile, modello di licenza, precisione sui campi critici, isolamento, aggiornamenti e recupero su macchina pulita. Se un canale esterno non è automatizzabile, dichiarare il deposito assistito nel prodotto e nel contratto.

## 20. Fonti tecniche e di costo

Consultate il 12 ottobre 2026. I prezzi possono dipendere da regione, imposte e configurazione; il budget non sostituisce un'offerta del fornitore.

- [Django 5.2 LTS](https://docs.djangoproject.com/en/5.2/releases/5.2/)
- [Politica di supporto PostgreSQL](https://www.postgresql.org/support/versioning/)
- [pgvector](https://github.com/pgvector/pgvector)
- [Persistenza LangGraph](https://docs.langchain.com/oss/python/langgraph/persistence)
- [Repository LangGraph](https://github.com/langchain-ai/langgraph)
- [Ollama e disabilitazione delle funzioni cloud](https://docs.ollama.com/faq)
- [PaddleOCR](https://github.com/PaddlePaddle/PaddleOCR)
- [Qwen3-8B, scheda e licenza](https://huggingface.co/Qwen/Qwen3-8B)
- [BGE-M3](https://huggingface.co/BAAI/bge-m3)
- [Playwright](https://playwright.dev/docs/intro)
- [Podman machine](https://docs.podman.io/en/latest/markdown/podman-machine.1.html)
- [Installer Windows Tauri](https://v2.tauri.app/distribute/windows-installer/)
- [Licenza Docker Desktop](https://docs.docker.com/subscription-billing/desktop-license/)
- [OpenSTAManager](https://github.com/devcode-it/openstamanager)
- [API OpenSTAManager](https://api.docs.openstamanager.com/)
- [GAzie](https://github.com/marcor/gazie)
- [Wagtail](https://wagtail.org/features/)
- [Hetzner Cloud](https://www.hetzner.com/cloud/)
- [Aggiornamenti listino Hetzner](https://docs.hetzner.com/general/infrastructure-and-availability/price-adjustment/)
- [Object storage Hetzner: quote e costi accessori](https://docs.hetzner.com/storage/object-storage/overview/)
- [Scaleway: listino GPU](https://www.scaleway.com/en/pricing/gpu/)
- [Cloud Italia: catalogo dei servizi qualificati](https://cloud.italia.it/qualificazione-servizi-cloud/catalogo-servizi-cloud/)

Materiale progettuale di riferimento: i cinque PDF SHUB forniti dall'utente. Le tecnologie e le priorità qui indicate sono raccomandazioni motivate; i documenti di indirizzo non sono stati trattati come ordini di implementazione.
