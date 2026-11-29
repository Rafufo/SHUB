# Corsi e iscrizioni · gestione locale

Aprire **Corsi e iscrizioni** dalla scrivania dell'ente con registri attivi. Il responsabile definisce titolo, data di inizio, capienza e modalità: gratuita o con fattura ordinaria imponibile. Per attività a pagamento imposta tariffa per persona al netto dell'IVA, aliquota, conto di ricavo e termini di pagamento. Queste associazioni sono riutilizzate dal motore GAzie.

L'operatore registra il nome del partecipante e un riferimento stabile (ad esempio il codice iscritto); per un'attività imponibile sceglie l'intestatario tra i clienti dell'ente. L'anagrafica del pagatore può quindi essere diversa dal partecipante. Se manca, si crea in **Vendite e acquisti**. Il riferimento del partecipante non è un account di accesso e non crea una tessera associativa.

La prenotazione riserva un posto senza registrazioni economiche. Il sistema impedisce eccedenze della capienza e iscrizioni attive duplicate per attività/riferimento. Le attività gratuite non sono fatturabili da questo percorso. Su un'iscrizione a pagamento **Prepara fattura → Conferma e contabilizza** crea la fattura di vendita, le scritture IVA e le scadenze native. Numero e residuo aprono il documento originale in Vendite e acquisti. Incassi, partite e rettifiche non sono replicati nel modulo attività.

La cancellazione prima della fatturazione libera il posto e conserva il motivo. Se la fattura è interamente aperta, l'annullamento crea una nota di credito integrale sulla stessa partita e libera il posto nella stessa transazione. Se è già interamente stornata con note collegate, non genera un secondo storno. Un incasso o una rettifica parziale incompatibile bloccano l'annullamento: non viene eseguito un rimborso automatico. L'operatore deve comunque trattare gli eventuali rimborsi effettivi con un processo separato.

Questo percorso non stabilisce quando una prestazione ETS debba essere fatturata o quale IVA applicare; la configurazione deve riflettere il profilo dell'attività. Non include biglietteria fiscale, prenotazione pubblica, pagamenti online, presenze o tariffazione di gruppo.

**Verifica locale:** `python manage.py test activity_acceptance` usa dati sintetici nei libri del laboratorio. Verifica capienza, duplicati, assenza di scritture e quote all'iscrizione, fattura unica anche con richieste diverse, nota di credito e rilascio posto, pagamento parziale e residuo, permessi e percorso Chromium per l'attività gratuita. 

Archivi già attivi: `python manage.py upgrade_activity_books`; i nuovi registri locali vengono predisposti all'attivazione.
