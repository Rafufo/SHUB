# CRM culturale e connettori

Apri **CRM culturale** dalla scrivania. L’importazione dai registri collega per codice fiscale soci e volontari alla stessa anagrafica. Sulla scheda puoi registrare relazioni con altri contatti, incontri, corrispondenza, progetti e allegati. Le prossime azioni compaiono nell’agenda. I riscontri di consenso hanno uno storico per finalità.

Da una scheda persona, **Iscrivi a un corso** apre il modulo GAzie con nome e riferimento già compilati. Le iscrizioni associate a quel riferimento vengono lette dalla scheda. Per collegare iscrizioni preesistenti, usa il codice partecipante già registrato.

## Bandi e lead

In **CRM → Bandi e lead**, cerca per tema e territorio. Il portale europeo fornisce i bandi con stato aperto e scadenze ancora valide. Per i lead, senza chiave di ricerca web il sistema consulta Wikipedia come fonte secondaria. `SHUB_BRAVE_SEARCH_KEY` abilita la ricerca web anche per bandi nazionali e territoriali. I risultati web mostrano la fonte e richiedono la verifica della scadenza prima di inserirla in agenda.

Il modello ordina le fonti raccolte per pertinenza. Puoi salvare un’opportunità, assegnarle una fase e una prossima azione, oppure collegare il lead a un’anagrafica CRM. Le scadenze verificate e le prossime azioni compaiono in agenda. [Funding & Tenders](https://ec.europa.eu/info/funding-tenders/opportunities/portal/screen/support/apis) · [Brave Search API](https://api-dashboard.search.brave.com/app/documentation/web-search/get-started) · [MediaWiki Search](https://www.mediawiki.org/wiki/API:Search).

## Social

In **CRM → Social** il responsabile collega una Pagina Facebook o un profilo professionale Instagram usando l’ID Meta. La scheda mostra il nome della variabile `SHUB_SOCIAL_<ID>_TOKEN` da impostare nel servizio, con l’identificativo interno senza trattini e in maiuscolo. Riavvia l’app e il worker dopo aver aggiornato l’ambiente. `SHUB_META_GRAPH_VERSION` consente di impostare la versione Graph.

- **Facebook.** Registra un token della Pagina autorizzato a pubblicare e leggere post e commenti. La bozza accetta testo e link. [Meta Page Feed](https://developers.facebook.com/docs/graph-api/reference/page/feed/).
- **Instagram.** Usa Instagram Login per un profilo professionale e abilita accesso di base, pubblicazione e lettura dei commenti. La bozza usa un JPEG accessibile via HTTPS con didascalia e testo alternativo. [Meta Instagram Content Publishing](https://developers.facebook.com/documentation/instagram-platform/content-publishing).

Ogni invio richiede conferma del responsabile. Il worker registra l’identificativo remoto. Se l’esito resta incerto, il responsabile collega il post ritrovato nella cronologia del profilo. I report leggono fino a 12 post e confrontano le metriche osservate sugli stessi post tra due rilevazioni. L’IA classifica fino a 20 commenti per report e propone esperimenti con metrica, valore di partenza e durata. Lo storico conserva i risultati aggregati del campione.

## Importazioni

Il responsabile sceglie una sorgente in **Connettori e importazioni**, controlla l’anteprima e conferma. Il lotto distingue righe nuove, corrispondenze, aggiornamenti e conflitti. Ogni collegamento conserva sorgente e identificativo esterno. Per ripetere un import CSV della stessa sorgente usa lo stesso codice.

| Sorgente | Dati acquisiti |
|---|---|
| Libib | CSV della collezione. Titolo, autori, identificatori, descrizione e metadati disponibili diventano bozze nel catalogo. |
| Google Drive | Metadati e link dei file contenuti direttamente in una cartella. Richiede ID cartella e un token OAuth con accesso in lettura ai metadati. |
| WordPress | Articoli e pagine pubblicati, come bozze testuali con link alla fonte. Supporta un’Application Password quando il sito richiede l’accesso. |
| WooCommerce | Clienti tramite REST con chiave di lettura. Confronta l’email con il CRM. |
| CSV contatti | Intestazioni `id,nome,email,telefono,codice_fiscale,tipo`. Usa un identificativo stabile o l’email. |

I collegamenti a contatti già presenti conservano i dati locali. Il catalogo aggiorna solo i campi dell’import che coincidono ancora con l’ultima versione acquisita. Le bozze passano dal flusso di revisione e pubblicazione del catalogo. L’importazione dei clienti lascia al responsabile la registrazione dei consensi.

## Sorgenti sincronizzate, ordini e pubblicazione

In **Connettori → Sincronizzazioni** il responsabile configura una sorgente Drive, WooCommerce o WordPress. Può avviare la lettura su richiesta o scegliere l’intervallo. Il processo di lavoro riprende dalla pagina successiva e registra esecuzioni, errori e conflitti. Gli import manuali con anteprima restano disponibili.

- **Drive.** Dalla scheda di catalogo apri **Originale Drive** o abilita l’acquisizione automatica nel profilo della cartella. Il binario entra nell’archivio riservato con impronta e storico. Documenti, fogli e presentazioni Google vengono esportati in DOCX, XLSX e PPTX. Il profilo considera i file direttamente nella cartella.
- **Ordini WooCommerce.** Crea un profilo Ordini per il negozio. Il registro legge stato, righe, totali in valuta originale e rimborsi. Identificativo cliente esterno o email consentono di collegare il CRM. Le scritture contabili passano dal percorso GAzie.
- **WordPress.** Configura un profilo Articoli con un’Application Password abilitata a pubblicare. Dalla scheda Patrimonio puoi pubblicare l’edizione approvata, aggiornarla o ritirarla. Il contenuto trasferito è titolo e descrizione pubblici con eventuale link al portale dato da `SHUB_CULTURA_PUBLIC_ORIGIN`. Il processo di lavoro rimette in bozza l’articolo in caso di ritiro della scheda, chiusura del portale o scadenza dei diritti dell’edizione inviata.

Definisci le credenziali del profilo nel servizio SHUB, usando il prefisso indicato nella sua scheda `SHUB_SYNC_<ID>_`. WooCommerce e WordPress usano `USER` e `SECRET`. Drive usa `CLIENT_ID`, `CLIENT_SECRET` e `REFRESH_TOKEN` OAuth con scope di lettura adatto alla copia. Per acquisire una singola versione puoi inserire invece un token valido per la durata della richiesta.

## Analisi documenti e fascicoli

Apri **Analisi con IA** dalla scrivania o dalla versione del documento o fascicolo. Scegli sintesi, proposta di scheda o confronto degli allegati con la checklist. Il processo lavora sulle versioni selezionate, verifica le citazioni e collega ogni riscontro al file e, per i PDF, alla pagina. I risultati sono proposte consultabili nel loro storico. I PDF senza testo richiedono una versione con OCR.

Il servizio usa `SHUB_AGENT_URL` per l’endpoint compatibile con Chat Completions, `SHUB_AGENT_MODEL` per il modello e `SHUB_AGENT_TOKEN` se occorre. L’avvio locale Windows usa Ollama con `qwen2.5:3b` quando il modello è già installato e manca un endpoint configurato. Il processo di lavoro locale parte dallo script di avvio. Su VPS avvia `python shub/manage.py culture_worker --watch` come servizio.

Bandi, lead e Social usano lo stesso motore. Ollama può eseguire modelli compatibili distribuiti su Hugging Face. Il servizio cloud Inference Providers ha un listino separato e le promozioni dei singoli provider sono temporanee. [Hugging Face Inference Providers](https://huggingface.co/docs/inference-providers/main/en/pricing).

Riferimenti: [Libib, esportazione collezioni](https://support.libib.com/libib/website/settings.html), [Google Drive, files.list](https://developers.google.com/workspace/drive/api/reference/rest/v3/files/list), [WordPress, REST API](https://developer.wordpress.org/rest-api/reference/pages/), [WooCommerce, REST API](https://woocommerce.github.io/woocommerce-rest-api-docs/#list-all-customers).

Le migrazioni `0032_crm_connectors`, `0034_cultura_sync_agenti` e `0035_crm_audience` aggiungono le tabelle per connettori, agenti, opportunità e Social. I collaudi dei servizi usano risposte di test e dati sintetici.
