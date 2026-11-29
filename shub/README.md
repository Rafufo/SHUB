# SHUB — sviluppo locale

Incrementi locali: accesso, organizzazioni, archivio privato con versioni e fascicoli con checklist, revisione ed esportazione. Piano vigente: `../SHUB_PIANO_OPERATIVO.md`. Agenti e deposito non sono ancora disponibili.

La scrivania mostra conteggi e attività dai fascicoli reali. Archivio e fascicoli hanno sezioni distinte. Dopo la verifica interna puoi scaricare un ZIP con originali, indice JSON e indice testuale: ogni originale viene ricontrollato contro dimensione e SHA-256 registrati. In caso di file assente/alterato l'esportazione viene bloccata. Il pacchetto non è un formato di deposito RUNTS. Le estensioni comuni dei documenti sono conservate, altre sono distribuite come `.bin`; l'indice mantiene sempre il nome originale. Lo storico registra creazione, modifiche, revisione, riapertura ed esportazione.

Verifica corrente: `python manage.py test core browser_tests`, 34 test passati. Il browser test usa dati isolati e produce `.dev/shub-workspace.png`. Nessun test reale su macOS o PostgreSQL ancora eseguito.

Le pratiche hanno una checklist definita dall'utente: ogni voce richiede una versione documentale e una verifica esplicita. Quando tutte le voci sono complete, l'operatore può inviare alla revisione; solo il responsabile conferma la verifica interna. La pratica verificata è bloccata fino alla riapertura da parte del responsabile. Modificare una checklist in revisione la riporta in preparazione. Non sono ancora applicati modelli normativi: la completezza della checklist non attesta conformità né invio RUNTS.

Nello spazio dell'ente, responsabili e operatori caricano file fino a 20 MB e aggiungono versioni senza sovrascrivere gli originali. Ogni versione registra autore, data, dimensione e SHA-256. I file sono in `private/documents` e i download richiedono l'appartenenza attiva all'ente. Il backup deve includere database e archivio.

### Lettura dei PDF e compilazione assistita

I PDF caricati in Archivio vengono letti in coda. Da una versione apri **Lettura PDF** per vedere i campi estratti, la pagina, la citazione e il testo. Nei moduli con un documento esterno seleziona **Leggi PDF** per ottenere i dati pertinenti. Fatture di acquisto, estratti conto e riepiloghi paghe mostrano le righe riconosciute prima del salvataggio o dell'importazione. Per l'estratto conto servono un riferimento stabile, la data, l'importo con segno e la causale per ciascuna riga.

Il processo `python manage.py culture_worker --watch` legge prima il testo digitale. Per le scansioni usa Poppler (`pdftoppm`) e Tesseract con il pacchetto italiano (`ita`), oppure OCR di Windows se Tesseract è assente. Su macOS installa Poppler e Tesseract con i dizionari richiesti. Il worker usa il modello locale impostato da `SHUB_AGENT_URL` e `SHUB_AGENT_MODEL`. La lettura segnala pagine o righe escluse quando raggiunge i limiti di elaborazione.

### Posta in uscita

SHUB spedisce gli inviti dalla casella dell’ente o dalla posta condivisa. Per attivare la posta condivisa, configura nel servizio `SHUB_PLATFORM_MAIL_HOST`, `SHUB_PLATFORM_MAIL_PORT` (465 o 587), `SHUB_PLATFORM_MAIL_USER`, `SHUB_PLATFORM_MAIL_PASSWORD` e `SHUB_PLATFORM_MAIL_FROM`. Il mittente va autorizzato dal fornitore. I link d’invito usano l’indirizzo da cui si accede a SHUB oppure l’origine HTTPS impostata in `SHUB_PUBLIC_ORIGIN`. Da localhost puoi inviare un’email di prova. Nello sviluppo locale, conserva la chiave privata `private/smtp.key` separatamente dal database per ripristinare le password cifrate. In produzione la cifratura usa la chiave segreta dell’istanza.

### Collegamento Meta

Registra un’app Meta per l’installazione SHUB e imposta `SHUB_META_APP_ID`, `SHUB_META_APP_SECRET` e `SHUB_META_REDIRECT_URI` nel servizio. Il percorso di ritorno è `/connettori/meta/ritorno/` e l’URL completo va autorizzato nell’app Meta. Per Facebook Login for Business imposta anche `SHUB_META_LOGIN_CONFIG_ID` con la configurazione e i permessi per le pagine e Instagram professionale. Dal browser accedi a SHUB sullo stesso indirizzo usato per il ritorno di Meta.

In **Social → Collega profili Meta** il responsabile autorizza l’accesso e seleziona le pagine Facebook e gli account Instagram professionali associati. Le autorizzazioni rimangono cifrate e vincolate all’ente. Nell’ambiente locale si ripristinano con la stessa chiave privata `private/smtp.key`.

Su Windows, `scripts/save_shub_meta_local.ps1` salva i dati dell’app e chiede il segreto in un campo protetto. L’avvio locale carica la configurazione cifrata per lo stesso utente Windows. Le credenziali già impostate nel servizio hanno la precedenza.

Test browser isolato, senza account o file nel database locale: installare `requirements-dev.txt`, eseguire `python -m playwright install chromium`, quindi `python manage.py test browser_tests` dalla cartella `shub`.

Python 3.12. Dalla radice del progetto, su Windows:

```powershell
.dev/shub-venv/Scripts/python.exe shub/manage.py migrate
.dev/shub-venv/Scripts/python.exe shub/manage.py test core
.dev/shub-venv/Scripts/python.exe shub/manage.py runserver 127.0.0.1:8100
```

Verifica: http://127.0.0.1:8100/health/

Interfaccia: http://127.0.0.1:8100/ . Prima del primo accesso creare il proprio account, scegliendo la password nel terminale:

```powershell
.dev/shub-venv/Scripts/python.exe shub/manage.py createsuperuser
```

Non esistono credenziali predefinite. Anche un superutente vede soltanto gli enti di cui ha un'appartenenza attiva. Chi crea un ente ne diventa responsabile. Operatori e lettori possono consultare l'ente ma non rinominarlo. La gestione dei membri dall'interfaccia sarà un incremento successivo. La pagina attuale è un'interfaccia essenziale Django per verificare il percorso; non è ancora il frontend React definitivo.

Le API usano sessioni Django e CSRF, anche per il login. Dopo cinque accessi errati su un nome utente si applica un blocco temporaneo di 15 minuti; prima della pubblicazione serviranno anche limiti al proxy, pulizia periodica dei tentativi e verifica della concorrenza su PostgreSQL. Non sono ancora disponibili recupero password o MFA.

Per ricreare l'ambiente su Windows o macOS: creare un virtualenv Python e installare `requirements.txt`, poi eseguire `manage.py` con il Python di quell'ambiente. L'esecuzione su macOS non è stata verificata.

La configurazione legge variabili d'ambiente, non carica automaticamente file `.env`. `SHUB_ENV=production` richiede `SHUB_SECRET_KEY` e PostgreSQL (`SHUB_DB_NAME`, `SHUB_DB_USER`, `SHUB_DB_PASSWORD`, opzionali `SHUB_DB_HOST`, `SHUB_DB_PORT`). Impostare `SHUB_ALLOWED_HOSTS` prima del deployment. Il server di sviluppo non va esposto in rete. La configurazione del proxy e del server di produzione sarà aggiunta dopo il collaudo locale.

### Registri contabili dedicati

Imposta `SHUB_ACCOUNTING_CONFIG_DIR` a una cartella assoluta leggibile dal servizio. Per ogni ente salva `<uuid-ente>.json` con `organization` uguale all’UUID con trattini, `database` uguale a `shub_<uuid-senza-trattini>`, `host`, `port`, `user` e `password`. `host` e `port` valgono `127.0.0.1` e `3306` per impostazione predefinita. Predisponi lo schema con le tabelle contabili e la scheda azienda 001. Usa un utente limitato al solo schema e proteggi i file delle credenziali con i permessi del servizio. Il collegamento è disponibile anche con `SHUB_ENV=production`. L’avvio del laboratorio Windows usa ancora i collegamenti dimostrativi quando la variabile è assente.

### Posta per organizzazione

In **Gestione dell’ente → Configurazioni dell’ente** il responsabile imposta mittente, risposte, mittente degli inviti e recapiti di fatturazione. Il profilo di emissione è lo stesso usato per generare l’XML di vendita. Nel servizio imposta le variabili con il prefisso mostrato nell’interfaccia `SHUB_MAIL_<UUID_SENZA_TRATTINI_IN_MAIUSCOLO>_` e i suffissi `HOST`, `PORT`, `USER` e `PASSWORD`. Le porte supportate sono 465 con TLS implicito e 587 con STARTTLS. `SENDERS` elenca, separati da virgole, i mittenti autorizzati quando sono diversi da `USER`. Usa un URL dell’installazione raggiungibile dal destinatario quando invii gli inviti.

L'endpoint health indica soltanto che il processo risponde; non attesta disponibilità di database o IA. Nessun modello viene contattato da questa base.

### Trasparenza dei contributi pubblici

Dalla scrivania ETS è disponibile il prospetto annuale collegato agli incassi GAzie, con classificazioni, benefici in natura, versioni HTML/CSV e registrazione della pubblicazione. Flusso, ambito e verifiche in [TRASPARENZA_CONTRIBUTI.md](TRASPARENZA_CONTRIBUTI.md).

### Volontari e rimborsi

Registro operativo con storico, assicurazioni, delibere, richieste con giustificativi, approvazione e scritture GAzie, anticipi, compensazioni, pagamenti parziali, restituzioni e storni. La vista iniziale mostra le richieste da gestire e i residui da liquidare. Percorso, limiti e verifica in [VOLONTARI_RIMBORSI.md](VOLONTARI_RIMBORSI.md).

### Personale e collaboratori

Prospetti retributivi con inserimento guidato o CSV, anteprima e quadratura, contabilizzazione GAzie, debiti netti/fiscali/previdenziali, pagamenti parziali o saldo per categoria, storni e prospetto stampabile. Perimetro e verifiche in [PERSONALE_COLLABORATORI.md](PERSONALE_COLLABORATORI.md). I riepiloghi retributivi sono già elaborati: questo modulo non calcola cedolini e non genera o trasmette CU, 770, UniEmens o F24.

### Progetti e rendiconti

Budget per voce, condizioni della convenzione, contributi, quote di fatture e costi del personale, controlli sulle attribuzioni fra progetti/contributi/cinque per mille, indicatori e rendiconto stampabile con versioni e riapertura motivata. Le imputazioni non generano altre scritture. Perimetro e limiti in [PROGETTI_RENDICONTI.md](PROGETTI_RENDICONTI.md).

### Timesheet e costo dei progetti

Schede mensili per persona, attività e intervalli anche ripetuti, approvazione e quote automatiche del costo già contabilizzato in GAzie. Controlli su ore, budget, coperture e doppie imputazioni; riapertura con ritiro delle quote e conservazione dei prospetti approvati. Percorso e limiti in [TIMESHEET_PROGETTI.md](TIMESHEET_PROGETTI.md).

### Agenda dell'ente e collaboratori

[Agenda unica](AGENDA_ENTE.md) con scadenze e residui letti da GAzie, attività operative, assegnazioni, storico, filtri ed export CSV/calendario. [Collaboratori e ruoli](TEAM_COLLABORATORI.md) per aggiungere account esistenti al team, cambiare ruolo, disattivare o riattivare appartenenze senza lasciare l'ente privo di responsabili. Entrambi disponibili dalla scrivania e dalla sidebar; nessuna email o notifica viene inviata.

### Profilo ETS e adempimenti

Profilo per esercizio con versioni, dati RUNTS e regime dichiarato, controlli deterministici su schema di bilancio/deposito/art. 14, collegamento al fascicolo e agenda, riscontri esterni e ritiro motivato. Dati non verificati rimangono da verificare. Percorso e limiti in [PROFILO_ETS_ADEMPIMENTI.md](PROFILO_ETS_ADEMPIMENTI.md).
