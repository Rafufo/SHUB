# Vendite e acquisti — percorso operativo locale

Aprire SHUB, scegliere l'organizzazione e **Vendite e acquisti**. Il laboratorio contiene dati sintetici. Per un altro ente il responsabile può attivare i propri registri inserendo denominazione, codice fiscale e partita IVA: gli archivi dei documenti e le anagrafiche iniziano vuoti. L'attivazione è disponibile soltanto in ambiente di sviluppo su loopback.

1. Scegliere un cliente/fornitore esistente o aggiungerlo dall'anagrafica.
2. Inserire la fattura: data, numero esterno per gli acquisti, termini di pagamento, descrizioni, quantità, prezzi, conti e codici IVA.
3. Confermare: un'unica transazione crea documento, scritture e partite. Il dettaglio mostra imponibili e imposta del registro IVA, conti Dare/Avere e scadenze.
4. Registrare da qui l'incasso o pagamento parziale/totale scegliendo cassa o banca. La riga scadenzario apre il documento e il relativo dettaglio contabile.
5. Per una rettifica, aprire l'originale e registrare una nota di credito. Il percorso copre note a riduzione del residuo, con IVA e conto presenti nell'originale. La generazione di rimborsi dopo il saldo è un caso ulteriore.

Esempio verificato: documento €100 + €22 IVA; incasso €40; nota credito €10 + €2,20 IVA; residuo €69,80. Un secondo comando con lo stesso identificativo restituisce il risultato già registrato. Il server rifiuta la stessa chiave con dati diversi. Una rettifica eccedente il residuo non lascia documenti, movimenti o rate parziali.

## Motore e dati

La pagina GAzie originaria e l'adattatore CLI condividono il codice di contabilizzazione estratto nei file `accounting_service.inc.php` dei moduli `vendit` e `acquis`. SHUB non mantiene un secondo libro giornale. Le scritture fiscali operano soltanto nell'istanza locale dedicata, in tabelle InnoDB, sotto transazione e con serializzazione dei comandi. Il browser non fornisce identificatori o credenziali del database. Il server verifica l'appartenenza attiva a ogni richiesta; soltanto operatore/responsabile possono scrivere. Ogni ente attivato ha schema e credenziali separati. L'account applicativo non può creare schemi.

Per riavviare i servizi già installati su questo PC, dalla radice: `powershell -ExecutionPolicy Bypass -File scripts/start_shub_local.ps1`. Il servizio web rimane su 127.0.0.1:8100 e il database dedicato su 127.0.0.1:3317. Il comando non reinizializza nulla. PHP 8.4 può essere indicato con `SHUB_PHP`. I dati locali comprendono il database Django, l'istanza MySQL e i collegamenti privati in `.dev/fiscal-lab`: non distribuire questa directory o le sue chiavi.

## Collaudo e perimetro

Suite eseguita: `python manage.py test core browser_tests fiscal_acceptance`. Quaranta test passati, incluso il browser Chromium su Windows. La suite fiscale è esplicita: usa il laboratorio isolato, dove lascia esempi dimostrativi; verifica anche l'attivazione da zero di un ente di test e la separazione dei suoi dati. Nessuna scrittura di collaudo nelle aziende storiche.

È un ciclo amministrativo locale per documenti ordinari italiani in euro con IVA imponibile, sezionale 1. Il riepilogo stampabile non costituisce un file FatturaPA. Non sono inclusi trasmissione e ricevute SdI, split payment, reverse charge, ritenute, liquidazioni/chiusure fiscali, conservazione a norma, né collaudo macOS/online. I campi identificativi vengono controllati per formato, non verificati presso l'Anagrafe Tributaria. Il registro visualizza i 300 documenti più recenti; lo scadenzario mostra le rate aperte.

## Acquisto da XML

In **Vendite e acquisti → Importa fattura di acquisto XML**, selezionare l'originale, poi **Leggi e controlla**. L'anteprima non scrive registrazioni. Verificare il fornitore, i conti di costo delle singole righe, la data di registrazione e le rate. La data del documento può precedere la data di registrazione. Alla conferma il sistema rilegge il file, controlla gli identificativi del destinatario e associa o crea il fornitore; GAzie usa i dettagli di pagamento nativi in expdoc per generare le scadenze. Confronto dei riepiloghi IVA e delle rate, salvataggio dei byte originali e contabilizzazione avvengono nella stessa transazione. Dal documento si può scaricare l'XML originale con i permessi dell'ente.

Profilo supportato: FPR12 non firmato, un solo body TD01 in euro con fornitore italiano, righe positive, prezzi e quantità rappresentabili con due decimali, IVA ordinaria imponibile e bonifici MP05 a saldo o rate con date e importi espliciti. Limite file 512 KiB. Niente OCR. Non è una validazione XSD generale, né una verifica della provenienza SdI. I casi non gestiti (fra cui sconti/maggiorazioni, ritenute, casse, bollo, fatture PA, file P7M) non vengono automaticamente contabilizzati.

Per installazioni già attivate: `manage.py upgrade_xml_books` abilita la tabella nativa delle scadenze XML solo nell'istanza locale dedicata. Per il collaudo: `manage.py test xml_acceptance` usa esclusivamente il laboratorio dimostrativo.

## XML di vendita e di rettifica

Il responsabile dell'ente conferma una volta la sede e il regime RF01 nel **Profilo per le fatture elettroniche di vendita**. Dal documento contabilizzato scegliere il codice destinatario a sette caratteri e **Genera XML FPR12**. L'XML viene validato offline con lo schema ordinario 1.2.3, salvato nella stessa testata GAzie e scaricato come allegato. Anche il lettore autorizzato può scaricare un file già generato, senza poterlo generare o modificare. Nessuna chiamata allo SdI.

Perimetro: cliente italiano privato, euro, regime ordinario, fatture TD01 con IVA imponibile e note di credito TD04 collegate. Per le fatture vengono esportate le rate originarie, non il residuo dopo gli incassi. Imponibili e imposte provengono dai registri e devono quadrare con le righe. Per le note si indica numero e data dell'originale. Un XML già salvato non viene sovrascritto al download successivo. Il progressivo alfanumerico è deterministico e locale agli archivi dell'ente: eventuali invii da più sistemi richiedono coordinamento delle numerazioni. L'esito XSD non attesta accettazione SdI, firma, correttezza tributaria o conservazione a norma.
