# Donazioni monetarie · utilizzo locale

Aprire **Donazioni** nella scrivania di un ente con registri attivati. Il responsabile configura le destinazioni: per ogni destinazione sceglie natura libera/vincolata e conto di contropartita. Se seleziona un mastro, viene creato o riutilizzato un sottoconto per le liberalità in quel mastro. La destinazione resta distinta dal conto: due progetti possono avere la stessa contropartita ed essere consultati separatamente.

L'operatore indica data, importo, conto di cassa/banca, destinazione e donatore oppure sceglie esplicitamente l'incasso anonimo. Può conservare un riferimento alla disposizione del donatore. Se il codice fiscale corrisponde a un'unica anagrafica GAzie viene riutilizzata e il nome registrato in anagrafica compare nella ricevuta; il donatore non viene iscritto come socio o cliente.

La conferma scrive Dare tesoreria / Avere contropartita, controlla la quadratura e conserva numero della registrazione, dati del donatore e numero ricevuta nella stessa transazione. La chiave di idempotenza impedisce la ripetizione dello stesso comando. Il lettore consulta le ricevute del proprio ente senza poter registrare incassi. La ricevuta non attesta agevolazioni fiscali.

Il responsabile può stornare integralmente un incasso specificando data e motivo: il sistema genera la scrittura inversa. Il registro annuale include le operazioni incassate o stornate nell'anno; lo storno non altera il netto degli **anni precedenti**. Il netto indica movimenti da donazione, non il saldo spendibile di un progetto, perché non sottrae le sue spese. Il modulo non esegue rimborsi bancari.

Installazione su registri preesistenti: `python manage.py upgrade_gift_books`; i nuovi enti sono predisposti all'attivazione. Verifica mirata: `python manage.py test gift_acceptance` (scrive solo nei registri dimostrativi dedicati). Scenari: scrittura e storno invertiti, ripetizione dello stesso comando, storno nell'anno successivo, permessi, nessuna fattura/quota/riga IVA creata, percorso Chromium fino alla ricevuta.
