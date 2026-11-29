# Incarico dell'utente: rifare la grafica SHUB

L'utente ha chiesto esplicitamente a Codex di continuare il backend e affidare a Claude tutta la grafica secondo la slide 2 di `02SHUB_Core_0.1.pdf`. Questa consegna prevale sul loop generico della coda task in CLAUDE.md: esegui questo incarico frontend, senza lavorare ad altri task.

## Riferimento da vedere

- PDF sopra, pagina 2 (indice 1).
- Immagine già estratta: `tmp/pdfs/shub/02SHUB_Core_0.1_2.jpg`.
- Il riferimento operativo è l'interfaccia sul monitor nella slide: sidebar compatta con icone, navigazione chiara, topbar, Panoramica, metriche, attività recenti, distribuzione dei contenuti e stato servizi. Non riprodurre il collage decorativo della slide dentro ogni schermata del gestionale.
- Palette avorio chiaro e grigio salvia, accento ottone, tipografia leggibile, titoli editoriali sobri, bordi sottili, gerarchie e spaziature curate. Niente dashboard scura, gradienti vistosi, schermate piene di form indistinti.

## Ownership e lavoro simultaneo

Codex modifica Python, PHP, migrazioni, test e documentazione. Tu modifica soltanto `shub/core/templates/` e `shub/core/static/`, oltre al tuo rapporto finale `.dev/claude-graphics-result.md` e screenshot `.dev/claude-graphics-*.png`. Prima di modificare crea una copia dei file frontend interessati sotto `.dev/claude-graphics-backup/` preservando i percorsi. Non sovrascrivere o ripristinare modifiche altrui. Non modificare database, dati reali, configurazioni, credenziali, servizi, dipendenze o codice contabile.

## Risultato richiesto

Implementa un sistema grafico condiviso coerente su accesso, scrivania, selezione ente e tutti i moduli esistenti: fatture, contabilità, soci, donazioni, attività, contributi, bilanci, documenti, adempimenti, volontari/rimborsi, personale, progetti/rendiconti e timesheet. Inventaria le schermate effettive, evita stili separati incoerenti. Migliora navigazione, tabelle, filtri, azioni e stati vuoti. Usa dati reali già forniti dalle API/template; non inventare numeri, grafici, funzionalità, stati attivi o link senza destinazione funzionante. Rendi gli inserimenti chiaramente distinti dai riepiloghi operativi. Mantieni accessibili funzioni e permessi esistenti.

Preserva rigorosamente URL, nomi dei campi, CSRF, hidden revision, action/value, ID usati da JavaScript e test (inclusi loginForm, username, password, entities, projectsLink, timesheetsLink e tutti gli ID dei form). Non eliminare messaggi di errore, vincoli HTML o conferme richieste. Non cambiare logica finanziaria. Template dei documenti esportabili: leggibilità di stampa e dati completi, preservando digest/versionamento gestiti dal backend. Le versioni già salvate restano immutate.

App locale: http://127.0.0.1:8100/ . Non stampare o leggere segreti nelle configurazioni `.dev/fiscal-lab`. I test e l'accesso browser temporaneo vengono gestiti da Codex. Puoi controllare sintassi e frontend con gli strumenti già installati; per screenshot autenticati coordina una consegna a Codex. No browser che modifichi dati reali. Niente invii esterni o pubblicazione.

Aggiornamento backend: il modulo Timesheet è completo e collaudato, incluse le schermate già presenti. In workspace.js `caseAction` rende temporaneamente inert/aria-busy il pannello del fascicolo durante il salvataggio: preserva questa protezione contro operazioni sovrapposte.

Completa il lavoro frontend prima di fermarti. Nel rapporto finale indica file modificati, verifiche effettuate, eventuali problemi veri e schermate ancora da verificare. Scrivi un breve avanzamento nel rapporto durante il lavoro per permettere a Codex di coordinarsi.
