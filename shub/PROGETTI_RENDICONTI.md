# Progetti, budget e rendiconti

14 novembre 2026. **Progetti e rendiconti** è disponibile nella scrivania ETS. Riutilizza il modello dei progetti e le fonti contabili già presenti: concessioni/tranche, fatture passive, prospetti retributivi e attività. L’imputazione di una quota è una classificazione analitica: non registra altri costi o movimenti in GAzie.

Dal 18 novembre sono attribuibili anche i rimborsi volontari approvati e contabilizzati. Nella voce di budget scegli la nota spese come origine, indica la quota e il criterio di riparto e conferma la verifica della convenzione. La riga del progetto rinvia alla nota spese e ai giustificativi. Il rendiconto conserva gli estremi delle prime note, dei pagamenti e delle compensazioni con anticipi.

Per questa integrazione sono passati 34 test di progetti, volontari, timesheet e cinque per mille, comprese prove browser e su registri GAzie isolati. Log in `.dev/project-volunteer-regression.log`. Verificato l’accesso dalla scrivania sul server locale riavviato.

## Percorso disponibile

1. Crea il progetto indicando periodo, obiettivo, responsabile, destinatari, budget complessivo e indicatore di risultato.
2. Suddividi il budget in voci. Per ciascuna indica condizioni di ammissibilità e riferimento alla convenzione, importo e necessità o meno del saldo della fonte. Le voci non possono superare il budget complessivo e devono coprirlo esattamente prima della verifica finale. Una riduzione non può nascondere quote già attribuite.
3. Collega le concessioni già registrate. Un contributo è associabile a un solo progetto dell’ente; un progetto può avere più contributi. Concesso e incassato rimangono valori letti da GAzie.
4. Classifica nella voce appropriata le imputazioni già esistenti nel registro contributi. La classificazione non ne duplica l’importo: conserva l’identificativo dell’imputazione originaria. Se questa viene ritirata, il progetto segnala il collegamento da correggere.
5. Attribuisci quote delle fatture o del costo del personale, scegliendo voce, finanziatore oppure risorse proprie, importo e criterio di riparto. Il responsabile conferma le condizioni e i giustificativi. I link riconducono al documento o al prospetto retributivo originale e la prima nota è riportata nel rendiconto.
6. Collega corsi/attività e registra rilevazioni dell’indicatore, con data, valore, fonte e metodo. I valori non sono sommati automaticamente: ogni rilevazione conserva il proprio significato.
7. Consulta budget, utilizzi, residui e controlli aperti. La bozza HTML stampabile si genera dai dati correnti. Dopo la verifica del responsabile viene conservata una versione immutabile attraverso le funzioni applicative, con autore, data, contenuto e impronta SHA-256; il progetto è bloccato fino alla riapertura motivata.

Le variazioni di progetto e budget, i collegamenti e le riaperture mantengono uno storico. Le quote ritirate conservano importo, criterio originale, motivo e data; audit e storico identificano l’autore dell’operazione. Le versioni storiche restano scaricabili anche se le fonti successive cambiano: sono esplicitamente fotografie alla data della generazione, non attestazioni della situazione corrente. Il download verifica l’impronta dell’HTML.

## Basi contabili e controlli

| Fonte | Importo ripartibile | Controllo del saldo |
|---|---|---|
| Fattura passiva | Imponibile contabilizzato meno note di credito collegate | Residuo della partita GAzie non positivo; se la partita manca, saldo non attestato |
| Personale/collaboratori | Lordo più contributi ente della persona nel prospetto GAzie attivo | Tutti i debiti netti, fiscali e previdenziali della persona nel prospetto risultano estinti |
| Volontari | Importo della richiesta approvata e attiva in GAzie, ripartibile tra voci e progetti | Residuo azzerato da pagamenti e compensazioni con anticipi registrati e attivi |

La quota non può superare il residuo della voce, della fonte o della concessione. Le quote di **tutti i progetti dell’ente** e le imputazioni del registro contributi partecipano al controllo della fonte. Le classificazioni delle quote originarie non vengono sommate una seconda volta. La copertura è verificata anche quando si aggiunge una spesa dalla precedente schermata dei contributi; i valori di prenotazione inviati dal client sono sostituiti con quelli calcolati sul server.

Per le fatture la data deve ricadere nel periodo del progetto; per le quote manuali del personale il mese di competenza deve intersecarlo. Questa intersezione non certifica il criterio di riparto: per periodi parziali il responsabile deve giustificare la quota effettiva. Dal 15 novembre è disponibile anche il [riparto da timesheet](TIMESHEET_PROGETTI.md): ogni attività deve ricadere nel periodo del progetto e le ore approvate generano le quote sulla base mensile dichiarata. Quote manuali e da ore sono alternative sulla stessa fonte. Non è un motore di tariffe standard o presenze contrattuali.

Per i volontari contano le date delle singole spese nello storico approvato, che devono tutte rientrare nel periodo. Se una nota raccoglie spese di periodi diversi, separale in richieste prima dell’approvazione. La data di contabilizzazione può essere successiva alle spese. Il saldo della richiesta si aggiorna quando si registra o si storna un pagamento o un utilizzo dell’anticipo. L’anticipo da solo resta nel registro degli anticipi. Se la voce richiede il saldo e uno storno riapre il debito, la verifica del rendiconto segnala il problema.

Ogni consultazione rilegge le fonti. Note di credito, storni del prospetto del personale, pagamenti stornati, ritiro delle quote nei contributi, superamenti dei limiti e variazioni dell’origine vengono segnalati e impediscono una nuova verifica. Dopo una modifica dell’origine si ritira la vecchia quota e si attribuisce quella nuovamente verificata. La versione storica non viene riscritta.

Le operazioni di attribuzione in SHUB sono serializzate per ente fra progetti, contributi e cinque per mille. Le modifiche contabili esterne al percorso possono comunque cambiare i dati in seguito: per questo il controllo si ripete e non ci si affida al solo controllo iniziale.

## Coordinamento con il cinque per mille

Quando GAzie collega una fattura passiva a un solo pagamento bancario integrale e senza note di credito, i due percorsi possono attribuire quote distinte dello stesso imponibile. La verifica somma le quote progetti, le imputazioni originarie dei contributi e gli importi del cinque per mille. Gli importi del cinque per mille assorbono per intero lo spazio disponibile sulla base netta. Per pagamenti parziali o aggregati, compensazioni, personale e rimborsi, la verifica continua a impegnare l’intera origine quando la base comune non è dimostrabile.

I pagamenti del personale e dei volontari che risultano stornati vengono esclusi dalle fonti correnti del cinque per mille. Gli importi già imputati restano visibili come da correggere.

Per una nota spese il controllo incrociato considera i pagamenti diretti e, tramite le compensazioni ancora attive, le uscite bancarie o di cassa che hanno erogato gli anticipi. L’anticipo può essere condiviso fra più richieste e il controllo è prudenziale sull’intera uscita collegata. La procedura verifica la convenzione del progetto tramite la conferma dell’utente.

## Convenzioni e fascicoli per finanziatore

Dal progetto o dal registro contributi apri **Convenzione e fascicoli**. L’ente registra l’atto, il periodo, la scadenza del saldo, la percentuale di copertura e, per ogni voce, il massimale, i tipi di costo e i requisiti di saldo e prova esterna. Le modifiche producono versioni della convenzione legate all’atto modificativo conservato in archivio.

Le variazioni di importo aggiornano i residui incassabili delle tranche in GAzie. In caso di riduzione o revoca si distingue l’incassato lordo, quanto già restituito e il debito residuo verso il finanziatore. Il responsabile attesta un pagamento eseguito e il sistema registra la relativa scrittura GAzie con quietanza e collegamento all’atto. Anche lo storno conserva la scrittura e il riscontro esterno.

SAL e saldo si generano dalle quote del progetto, con riferimento alla prima nota e agli eventuali XML originali disponibili in GAzie. Il fascicolo ZIP contiene l’indice con impronta SHA-256, la tabella delle spese, l’atto e le prove collegate. Il saldo richiama i SAL accolti e indica la quota ancora da rendicontare. La scadenza e l’esito sono visibili in agenda.

Si registra il protocollo dell’invio e, al ricevimento del riscontro, l’esito documentato. Le quote già inviate o accolte sono escluse dai nuovi fascicoli. Uno scarto o un ritiro autorizzato libera quelle quote e permette una nuova versione.

## Perimetro e lavoro residuo

- Le basi disponibili sono l’imponibile delle fatture, il costo retributivo effettivo e i rimborsi volontari approvati. Il saldo richiesto dalla convenzione si verifica sull’intera fonte. IVA ammissibile, costi forfetari e indiretti, ammortamenti, beni in natura e costi unitari richiedono regole dedicate.
- Lo ZIP è un fascicolo di supporto. Modelli ufficiali, firma e trasmissione dipendono dai portali e dai singoli bandi.
- Il responsabile verifica coperture e costi esterni e registra le condizioni della convenzione effettiva.

Riferimenti per la distinzione fra cofinanziamento e duplicazione del medesimo costo: [MIMIT, FAQ IPCEI Microelettronica 2](https://www.mimit.gov.it/it/assistenza/domande-frequenti/ipcei-microelettronica-2-domande-frequenti-faq), nel proprio ambito specifico. Per il cinque per mille: [pagina ministeriale della rendicontazione](https://www.lavoro.gov.it/temi-e-priorita/terzo-settore-e-responsabilita-sociale-imprese/focus-on/cinque-per-mille/pagine/la-rendicontazione-del-contributo). La configurazione del progetto va verificata sulla convenzione effettivamente applicabile.

## Installazione e verifica

La migrazione `0021` introduce voci, quote, versioni e storico del progetto. La migrazione `0029` introduce convenzioni, prove, fascicoli ed esiti. Il comando di installazione GAzie aggiorna le aziende del laboratorio con le variazioni e le restituzioni.

```powershell
.dev/shub-venv/Scripts/python.exe shub/manage.py migrate
.dev/shub-venv/Scripts/python.exe shub/manage.py setup_organization_operations
.dev/shub-venv/Scripts/python.exe shub/manage.py test funding_acceptance project_acceptance core.test_projects core.test_five_mille core.test_agenda core.test_timesheets
```

Le prove verificano quote su più progetti, budget e massimali, recupero delle imputazioni originarie, blocchi incrociati cinque per mille/contributi, ruoli e isolamento, richieste obsolete, rendiconti versionati e integrità dell’HTML. Le prove native creano registri GAzie isolati: la classificazione non aggiunge prime note; una nota di credito riduce la fonte e segnala il rendiconto da correggere; lo storno di un pagamento del personale invalida il requisito di saldo. Il browser verifica attribuzione del costo, indicatore, chiusura e download del rendiconto, anche a larghezza mobile. Nessuna registrazione di prova viene aggiunta all’ente dell’utente.

La regressione per finanziatore ha superato 49 test. Il collaudo su aziende GAzie isolate verifica fattura pagata, massimali, riparto con il cinque per mille, ZIP, protocollo, integrazione, saldo, revoca, restituzione e storno. Il browser verifica l’accesso ai fascicoli dal progetto.
