# Personale e collaboratori — contabilizzazione dei prospetti retributivi

14 novembre 2026. Percorso disponibile nella scrivania ETS: **Personale e collaboratori**. Scopo: trasferire i riepiloghi retributivi già elaborati in costi, debiti, scadenze e pagamenti GAzie, mantenendo le origini e senza ricopiare registrazioni in un secondo ledger.

## Percorso operativo

1. Crea il prospetto con mese di competenza e riferimento univoco del documento retributivo. Il riferimento non è riutilizzabile nello stesso mese, neppure dopo uno storno: la versione rettificata richiede un nuovo riferimento.
2. Inserisci le persone e gli importi oppure importa un CSV UTF-8 separato da punto e virgola. Il modello si scarica dalla pagina. Il sistema valida tutte le righe prima di aggiungerle; non inserisce la parte valida di un file errato. Il CSV originale resta nell’archivio privato.
3. Controlla l’anteprima per persona e area. La quadratura è **lordo + contributi ente = netto + ritenute fiscali + contributi complessivi da versare**. Per ogni riga serve un codice fiscale personale di 16 caratteri; una persona può comparire una sola volta in ciascun prospetto. Massimo 100 persone per prospetto.
4. Il responsabile conferma il riepilogo e le scadenze distinte per netti, ritenute e contributi; associa due conti di costo e tre conti di debito distinti. Dal secondo prospetto i conti dell’ultima registrazione attiva vengono riproposti. Le date di versamento restano da verificare sul caso reale.
5. La conferma crea un’unica prima nota GAzie di competenza e i debiti nominativi. Le righe sono bloccate. Il pagamento individuale può essere parziale; il saldo per categoria chiude tutti i residui della categoria nel prospetto, con un solo comando. Ogni debito produce una scrittura separata, identificata dal medesimo riferimento del pagamento complessivo.
6. La pagina iniziale raccoglie i debiti aperti di tutti i prospetti, con importi per categoria e scadenze. Il prospetto stampabile è generato dai dati: riepilogo, prima nota, residui, pagamenti e storni. Non serve caricare un documento prodotto dalla piattaforma.

Gli operatori preparano/importano le righe. Il responsabile contabilizza, registra pagamenti e storna. I lettori consultano. Tutti gli accessi sono limitati all’appartenenza attiva all’ente; i dati retributivi sono visibili ai membri con tali ruoli, senza una delega paghe separata in questa versione.

## Contabilità e recupero

All’approvazione: Dare costi retributivi e contributi ente; Avere debiti netti, fiscali e previdenziali. Al pagamento: Dare il debito, Avere cassa/banca. Nessun nuovo costo al pagamento. Il rendiconto per cassa eredita l’area della persona per ogni pagamento e storno; la registrazione di competenza non crea flussi di cassa.

Un saldo complessivo è atomico: se cambia un residuo o una delle registrazioni non è valida, l’intera operazione viene annullata. Controlli su periodi contabili chiusi, date future, sequenza cronologica del prospetto, residui, conti, quadratura e duplicazione sono eseguiti anche nel motore PHP. Il totale del prospetto deve essere inferiore a 100 milioni di euro.

Il comando viene salvato prima dell’esecuzione. Dopo un timeout, **Riprendi registrazione** riutilizza lo stesso identificativo/payload; il motore recupera l’esito già commesso senza duplicarlo. Finché l’esito è incerto le modifiche successive del prospetto sono bloccate. Un rifiuto definitivo alla contabilizzazione riporta il prospetto alla verifica.

Storno pagamento: scrittura inversa e riapertura del residuo. Storno prospetto: consentito solo dopo lo storno di tutti i pagamenti; inverte costi e debiti. Le rettifiche sono conservate, senza cancellare la prima nota. Nessuna operazione dispone denaro o trasmette modelli fiscali.

## Confini del rilascio

- Si importano **importi già determinati** in riepiloghi paghe/compensi compatibili con le cinque componenti; non si calcolano cedolini, CCNL, aliquote, detrazioni o conguagli.
- Sono esclusi TFR, altre trattenute/debiti, rimborsi anticipati per conto di istituti, crediti, F24 compensati e componenti negative: non vanno forzati nelle colonne disponibili. Le fatture dei professionisti seguono il ciclo acquisti.
- Il debito fiscale in questo prospetto è una voce contabile. Non determina automaticamente quando una ritenuta sia stata operata né produce il relativo adempimento fiscale. Il saldo complessivo registra somme effettivamente versate, non compensazioni.
- Le scadenze fiscali/previdenziali sono inserite dal responsabile sul prospetto verificato; non vengono inferite da un solo mese di competenza. CU, 770, UniEmens, F24 e relativi invii/esiti rimangono da implementare come percorsi specifici.
- Il controllo duplicati copre riferimento del periodo, persone nel prospetto e ripetizione dei comandi. Non riconosce automaticamente gli stessi costi inseriti con riferimenti diversi o attraverso altra prima nota: la conferma lo richiede esplicitamente.
- La classificazione contabile è per area ETS della persona nel singolo prospetto. Le quote analitiche su più progetti, le condizioni delle voci e i controlli sono disponibili in [Progetti e rendiconti](PROGETTI_RENDICONTI.md), anche tramite [timesheet e riparto automatico](TIMESHEET_PROGETTI.md). Restano ripartizione contabile su più aree, presenze contrattuali, tariffe standard e regole specifiche dei finanziatori.
- Il registro di impiego e la gestione dei contratti non sono inclusi. Il responsabile verifica il rapporto e le incompatibilità, comprese eventuali attività di volontariato presso lo stesso ente.

## Riferimenti verificati

- [INPS — pagamento dei contributi previdenziali](https://www.inps.it/it/it/inps-comunica/diritti-e-obblighi-in-materia-di-sicurezza-sociale-nell-unione-e/per-le-imprese/pagamento-dei-contributi-previdenziali.html): responsabilità del datore e pagamento ordinario riferito al periodo della prestazione.
- [INPS — trasmissione UniEmens](https://www.inps.it/it/it/dettaglio-scheda.it.schede-servizio-strumento.schede-servizi.50252.trasmissione-uniemens-per-datori-di-lavoro-di-aziende-private.html): comunicazione mensile dei dati retributivi/contributivi; è un adempimento distinto dalla registrazione contabile.
- [Agenzia delle Entrate — versamento ritenute, novembre 2026](https://www1.agenziaentrate.gov.it/servizi/scadenzario/main.php?chi=1&come=556&cosa=62&entroil=16-11-2026&op=4): riferimento alle somme corrisposte nel mese precedente e versamento F24. Non si ricava la scadenza di ogni ritenuta dalla sola competenza paghe.

## Installazione e prove

Migrazione `0020`, comando locale `upgrade_personnel_books`, installazione automatica sui nuovi registri. Causali native ZP1, ZP2 e ZP3. Il comando di aggiornamento verifica directory MySQL e porta 3317 prima di operare.

```powershell
.dev/shub-venv/Scripts/python.exe shub/manage.py migrate
.dev/shub-venv/Scripts/python.exe shub/manage.py upgrade_personnel_books
.dev/shub-venv/Scripts/python.exe shub/manage.py test core.test_personnel personnel_acceptance
```

Dodici test applicativi verificano ruoli, isolamento, CSRF, import atomico, quadratura, duplicati, integrità degli originali, modifiche concorrenti, recupero del comando e blocco delle righe contabilizzate. Tre prove di accettazione usano registri GAzie isolati: costo unico di 3.900 euro, saldi parziali/completi, rifiuto delle eccedenze, rollback di gruppi non validi, scritture quadrate, flussi per area e storni fino ad azzeramento. Il browser percorre importazione, conferma, pagamento, saldo ritenute ed esportazione, anche con verifica della larghezza su schermo mobile. Nessuna persona o scrittura di prova è aggiunta al registro dell’utente.

Esiti: 15 test del modulo superati; 102 test nella regressione `core ledger_acceptance browser_tests volunteer_acceptance` superati; due verifiche finali su rendering e richieste non valide superate. Migrazioni coerenti, sintassi PHP valida, server locale riavviato e accesso dalla scrivania provato con sessione temporanea.
