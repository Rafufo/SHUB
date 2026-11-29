# Contributi a fondo perduto · gestione locale per cassa

Dalla scrivania di un ente con registri attivati scegliere **Contributi per progetto**. Il responsabile inserisce finanziatore, riferimento e data dell'atto, progetto, importo concesso, condizioni testuali e contropartita contabile da utilizzare agli incassi. Inserisce una o più tranche con data prevista e importo. Il piano viene salvato solo se le tranche quadrano al centesimo. La concessione è un dato gestionale: non genera fatture, scritture o denaro incassato.

L'operatore registra un incasso effettivo su una tranche, anche in più versamenti, con data, riferimento e conto di cassa/banca. Prima nota Dare tesoreria / Avere conto configurato, movimento gestionale e chiave di idempotenza sono nella stessa transazione. Il responsabile può stornare integralmente un singolo incasso con data e motivo: il residuo viene ripristinato, la prima nota originaria rimane leggibile insieme alla scrittura inversa. Lo storno è una rettifica, non una disposizione bancaria né una revoca dell'atto.

Il prospetto, filtrabile per progetto e stampabile, distingue totale concesso, incassato netto, residuo da ricevere e imponibile attribuito. Le scadenze sono quelle previste dall'atto: l'operatore deve verificare le condizioni per ricevere ogni tranche. I progetti sono raggruppati per denominazione; usare lo stesso nome per gli atti del medesimo progetto. I totali sono cumulativi allo stato attuale, non un bilancio annuale.

Il responsabile può attribuire una parte dell'imponibile di una fattura passiva contabilizzata indicando il criterio di imputazione. Le quote attribuite fra tutti i progetti non possono superare l'imponibile disponibile, al netto delle note di credito GAzie collegate. Non possono inoltre eccedere l'importo dell'atto. Una nota di credito successiva può rendere eccessiva un'imputazione esistente: il prospetto la segnala, senza riscrivere lo storico. È possibile ritirarla con motivo e registrare l'importo corretto. Nessun costo viene registrato una seconda volta. L'imputazione non verifica l'ammissibilità della spesa, il suo pagamento o l'ammissibilità dell'IVA ai sensi del bando.

Non sono gestiti qui prestiti con rimborso di capitale/interessi, contributi con rilevazione per competenza, variazioni/revoche di un atto già inserito, invii al finanziatore, costi del personale o schemi specifici di rendicontazione.

Installazioni locali esistenti: `python manage.py upgrade_grant_books`. Le nuove organizzazioni vengono predisposte all'attivazione. Il collaudo `python manage.py test grant_acceptance` usa dati sintetici nel laboratorio dedicato.
# Collegamento con Progetti e rendiconti — 14 novembre 2026

Le concessioni possono essere collegate al modulo [Progetti e rendiconti](PROGETTI_RENDICONTI.md), dove le quote già imputate alle fatture si classificano in voci di budget senza duplicarle. Le nuove quote di fatture e personale rispettano disponibilità della fonte e massimale della concessione. La schermata contributi considera anche le quote prenotate nei progetti; il cinque per mille applica un controllo prudenziale sull’intera origine, descritto nella documentazione del modulo. Nessuna attribuzione crea una nuova prima nota.

