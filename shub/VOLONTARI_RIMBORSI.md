# Volontari e rimborsi — percorso locale

14 novembre 2026. Dalla scrivania dell’ente, **Volontari e rimborsi** apre il registro operativo e le richieste da approvare o liquidare. I residui provengono dal registro GAzie dell’ente; Django conserva persone, documenti, stati e comandi, non un secondo libro contabile.

## Uso

1. Il responsabile registra il volontario: numero progressivo, codice fiscale, nascita, residenza, periodo di attività e occasionalità. Le rettifiche richiedono una motivazione e aggiungono una voce allo storico. È disponibile l’esportazione CSV.
2. Registra la copertura assicurativa effettiva, con originale e verifica di infortuni, malattie connesse all’attività e responsabilità civile; conserva la delibera con le condizioni dei rimborsi. I rinnovi e le nuove delibere sono nuovi record.
3. L’operatore apre una richiesta con attività, data, regolamento e scadenza prevista; inserisce spese effettive e giustificativi originali, scegliendoli dall’archivio oppure caricandoli direttamente. Il prospetto della richiesta è generato dal sistema ed esportabile in HTML stampabile.
4. All’invio vengono controllati documenti, periodo di volontariato, copertura alla data dell’attività, data della delibera, duplicati e limiti dell’autocertificazione. Il responsabile può restituire la richiesta per correzione indicando il motivo.
5. L’approvazione registra costo e debito in GAzie e conserva una fotografia dei dati verificati. Da quel momento le spese non sono modificabili. Si registrano pagamenti parziali o saldo, utilizzi degli anticipi e restituzioni delle eccedenze.
6. La pagina iniziale elenca richieste in verifica e rimborsi aperti per scadenza. Un errore di connessione al motore mostra residui da verificare, mai uno zero inventato. Le richieste saldate escono dall’elenco e restano nella scheda della persona.

Il responsabile approva e registra operazioni finanziarie; l’operatore prepara/invia le richieste; il lettore consulta. L’appartenenza all’ente è verificata anche per originali ed esportazioni.

## Scritture e controlli

| Evento | Dare | Avere |
|---|---|---|
| Approvazione | Costo del rimborso | Debito verso volontario |
| Pagamento | Debito verso volontario | Cassa/banca |
| Anticipo erogato | Credito per anticipi | Cassa/banca |
| Utilizzo anticipo su richiesta approvata | Debito verso volontario | Credito per anticipi |
| Restituzione anticipo non utilizzato | Cassa/banca | Credito per anticipi |

Conti e area del rendiconto sono scelti dal responsabile. Compensazioni e pagamenti non generano nuovamente il costo. Gli importi non possono superare il residuo del rimborso o dell’anticipo. Un anticipo può essere utilizzato su richieste della stessa area. Le operazioni rispettano la sequenza cronologica del volontario e i controlli comuni sui periodi chiusi.

Le rettifiche finanziarie generano scritture inverse. Prima di annullare una richiesta si stornano pagamenti/utilizzi; prima di stornare un anticipo si stornano i suoi utilizzi/restituzioni. Gli storni sono correzioni di registrazione, non restituzioni effettive di denaro.

Il rendiconto per cassa legge le uscite effettive: approvazione e compensazione non aggiungono uscite. I pagamenti ereditano l’area del rimborso. Anticipi e restituzioni richiedono verifica della classificazione in funzione dell’impiego effettivo attraverso i controlli già disponibili nel rendiconto.

Il comando finanziario viene salvato prima dell’esecuzione. In caso di timeout/esito incerto, **Riprendi registrazione** riusa lo stesso identificativo e payload: GAzie restituisce l’esito già registrato senza duplicare la prima nota. Le operazioni successive della persona restano bloccate fino al recupero. Un rifiuto definitivo all’approvazione restituisce la richiesta alla verifica.

## Perimetro e limiti

- Rimborso di spese effettive di volontari ETS; niente compensi o forfait e niente disciplina speciale del volontariato sportivo. La dichiarazione di gratuità/incompatibilità è verificata dall’operatore.
- Autocertificazione: massimo 10 euro al giorno e 150 euro al mese, cumulati sulle richieste inviate/in registrazione/approvate della persona, previa delibera sulle tipologie e attività ammesse. La verifica sostanziale dell’ammissibilità resta del responsabile. Richiesta la dichiarazione originale firmata; nessuna firma digitale viene simulata.
- Il registro è **operativo**: storico ed export non equivalgono a vidimazione o a un registro elettronico legalmente formalizzato. Il completamento di tali garanzie, attività/turni e consuntivi ore rimane da sviluppare.
- Sono controllate le impronte degli originali, inclusi duplicati fra richieste attive e l’identico XML già contabilizzato come acquisto. Scansioni diverse dello stesso documento non sono riconosciute semanticamente: l’operatore conferma che la spesa non sia già rimborsata o contabilizzata. Nessuna detrazione IVA in questo percorso.
- Pagamenti, anticipi e restituzioni registrano operazioni già eseguite: nessun bonifico viene disposto. Non sono presenti portale autonomo del volontario, notifiche, firma o trasmissione esterna.
- Il prospetto stampabile della richiesta nasce dai dati della piattaforma. I caricamenti riguardano solo originali esterni: ricevute, polizze, delibere e dichiarazioni.

Fonti verificate: [Ministero del Lavoro — attività di volontariato](https://www.lavoro.gov.it/sportello-unico-digitale/volontariato/svolgimento-delle-attivita-di-volontariato), [Comune di Firenze — registro dei volontari](https://www.comune.firenze.it/servizi/autorizzazioni/vidimazione-del-registro-dei-volontari). Riferimenti: artt. 17–18 del Codice del Terzo settore e decreto 6 ottobre 2021 sulle assicurazioni dei volontari.

## Installazione e verifica

Migrazioni applicative `0018_volunteers` e `0019_volunteer_register_history`. Il comando `upgrade_volunteer_books` aggiorna i registri locali dopo controllo di directory dati e porta MySQL 3317; i nuovi enti ricevono automaticamente le tabelle di supporto e le causali ZV1–ZV6. Le scritture rimangono nelle tabelle native GAzie.

```powershell
.dev/shub-venv/Scripts/python.exe shub/manage.py migrate
.dev/shub-venv/Scripts/python.exe shub/manage.py upgrade_volunteer_books
.dev/shub-venv/Scripts/python.exe shub/manage.py test core.test_volunteers volunteer_acceptance
```

Le prove di accettazione creano registri MySQL isolati, li eliminano dopo aver verificato directory e porta e non aggiungono dati dimostrativi all’ente dell’utente. Sono verificati approvazione, anticipo, compensazione, pagamento, restituzione, limiti residui, duplicati, recupero idempotente, storni, costo unico, quadratura e flussi per cassa. Il percorso browser attraversa caricamento originale → invio → approvazione → pagamento parziale → prospetto, con controllo anche su schermo mobile.

Esiti del 14 novembre: regressione `core ledger_acceptance browser_tests`, 87 test superati; verifica finale `core.test_volunteers volunteer_acceptance`, 19 test superati, inclusa la nuova vista richieste aperte. Migrazioni coerenti e sintassi PHP valida. Server locale riavviato e percorso scrivania → modulo verificato nel browser con sessione temporanea, senza modificare dati operativi.
