# Adempimenti fiscali ETS

Apri **Adempimenti fiscali** dalla scrivania. GAzie resta la fonte di fatture, IVA, prima nota e regolamenti. SHUB registra le integrazioni fiscali confermate, le versioni dei prospetti e le ricevute esterne.

| Percorso | Come si usa | Perimetro |
|---|---|---|
| IVA e LIPE | Conferma profilo ETS, periodicità e detraibilità. Il registro GAzie produce le liquidazioni per data IVA, il riepilogo annuale e le righe F24. Le scadenze dei fascicoli LIPE e IVA appaiono in agenda. | IVA ordinaria interna, mensile o trimestrale per opzione. Detrazioni individuali, note di credito, riporti e debiti differiti. I regimi speciali e le righe fuori perimetro richiedono verifica. |
| F24, CU, 770 e UniEmens | Apri il prospetto registrato e conferma imponibili, codici e riferimenti dal riepilogo paghe. I debiti e i versamenti vengono da GAzie. | F24 ordinario del personale con tributo 1001 e posizione INPS confermata. CU, 770 e UniEmens forniscono dati di lavoro. I fascicoli contengono CSV, JSON e riferimenti, da completare e controllare nei servizi abilitati. |
| SdI e conservazione | Parti dalla fattura contabilizzata, genera l’XML e invialo con A-Cube o con la PEC configurata dall’ente. Dopo uno scarto il nuovo XML mantiene numero e data della fattura e riceve un progressivo distinto. Il rapporto di conservazione si riferisce all’impronta del file originale trasmesso. | FPR12 ordinaria a privati italiani, con validazione XSD locale. A-Cube in sandbox o produzione, PEC SMTP e percorso assistito. La conservazione avviene presso il servizio dell’ente. |
| Cinque per mille | Collega accrediti e spese GAzie. SHUB individua il percorso, prepara i documenti e conserva le versioni. L’ente registra ricevuta e pubblicazione quando richieste. | Percorsi di conservazione, PEC e piattaforma secondo anno finanziario e importo. Rendiconti principale e dell’accantonamento con storico. |

La decorrenza di un profilo art. 86 o altro regime dichiarato impedisce nuove emissioni nel ciclo ordinario. L’art. 80 incide sul reddito e la configurazione IVA resta esplicita. Percorsi telematici completi per LIPE, F24, CU, 770 e UniEmens e trattamenti speciali richiedono ulteriori integrazioni.

## Canali SdI per ente

Il responsabile sceglie in **Adempimenti fiscali → SdI e conservazione → Configura canale**. A-Cube richiede un account attivo e un abbonamento per il servizio di produzione. La PEC usa una casella già attiva senza un abbonamento SdI aggiuntivo.

- **A-Cube.** `Invia con A-Cube` trasmette l’XML e registra l’identificativo del provider. `Aggiorna esito A-Cube` recupera le ricevute SdI e, con esito positivo in produzione, il file effettivamente trasmesso. Le operazioni in sandbox vanno eseguite con dati di prova e hanno uno storico separato.
- **PEC.** `Invia via PEC` allega il file XML e traccia l’identificativo del messaggio. L’accettazione SMTP indica presa in carico dal server. La ricevuta XML emessa da SdI va associata dal percorso già presente. Configura l’indirizzo PEC SdI in base al riscontro ricevuto dalla casella.
- **Invio assistito.** Scarica l’XML e registra il riscontro del canale usato.

Una risposta incerta blocca ulteriori invii. Il responsabile può associare un esito SdI compatibile o registrare la prova del mancato invio per sbloccare un nuovo tentativo. L’organizzazione conserva la possibilità di cambiare il canale per le fatture successive.

### Credenziali del servizio

Definisci le variabili nell’ambiente di avvio di SHUB e riavvia il processo. Sostituisci `ENTE` con l’UUID dell’organizzazione in maiuscolo e senza trattini.

| Canale | Variabili con prefisso `SHUB_SDI_ENTE_` |
|---|---|
| A-Cube sandbox | `ACUBE_SANDBOX_EMAIL`, `ACUBE_SANDBOX_PASSWORD` |
| A-Cube produzione | `ACUBE_PRODUCTION_EMAIL`, `ACUBE_PRODUCTION_PASSWORD` |
| PEC | `PEC_ADDRESS`, `PEC_PASSWORD`, `PEC_HOST`. `PEC_PORT` è 465 per TLS implicito (valore predefinito) o 587 per STARTTLS. `PEC_USER` può indicare un nome utente distinto dall’indirizzo. |

Riferimenti: [Agenzia delle Entrate, modalità di invio](https://www1.agenziaentrate.gov.it/web_app_entrate/fatturazione_elettronica.html/guide-gallery.html), [A-Cube, invio XML](https://docs.acubeapi.com/documentation/italy/gov-it/invoices/sending-invoice), [A-Cube, notifiche](https://docs.acubeapi.com/documentation/italy/gov-it/invoices/receiving-notification).

## Fonti

- [Scadenzario LIPE dell’Agenzia delle Entrate](https://www1.agenziaentrate.gov.it/servizi/scadenzario/main.php?chi=1595&come=522&cosa=11501&entroil=01-06-2026&op=4), [codici tributo IVA](https://www1.agenziaentrate.gov.it/servizi/codici/ricerca/MenuQ4.php?Q1=CONTRIBUENTE+PER+IMPOSTE+PROPRIE&Q2=PER+AUTOLIQUIDAZIONE&Q3=IVA), [differimento dei piccoli debiti IVA](https://www.gazzettaufficiale.it/eli/gu/2024/08/05/182/sg/pdf)
- [Fatturazione elettronica](https://www1.agenziaentrate.gov.it/web_app_entrate/fatturazione_elettronica.html/guide-gallery.html), [servizio UniEmens INPS](https://www.inps.it/it/it/dettaglio-scheda.it.schede-servizio-strumento.schede-servizi.50252.trasmissione-uniemens-per-datori-di-lavoro-di-aziende-private.html), [D.D. 257/2026 sul cinque per mille](https://www.lavoro.gov.it/documenti-e-norme/normativa/pagine/DD-257-del-15102026)

## Collaudo locale

`python shub/manage.py test core tax_acceptance` usa aziende GAzie temporanee per IVA, prospetti del personale, scarto e reinvio SdI. Il collaudo browser verifica l’accesso dalla scrivania. Le prove del cinque per mille fanno parte di `core.test_five_mille`.

Verificati 178 test di regressione e 8 test sui flussi collegati di attività, XML di acquisto e progetti. La migrazione `0026_fiscal_workflows` è applicata in locale. L’accesso è stato verificato da desktop e mobile.
