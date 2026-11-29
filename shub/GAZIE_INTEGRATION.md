# Integrazione economica: stato verificato

3 novembre 2026. La nuova interfaccia non implementa ancora fatturazione o contabilizzazione. Questo lavoro verifica il motore da riusare, senza scritture fiscali e senza ledger parallelo.

## Percorso individuato nel codice

- Vendite: `vendor/gazie/modules/vendit/admin_docven.php` e `accounting_documents.php`.
- Acquisti: `vendor/gazie/modules/acquis/accounting_documents.php` e importazioni native delle fatture.
- Il passaggio vendite crea testata `tesmov`, righe IVA `rigmoi`, righe Dare/Avere `rigmoc`, rate `paymov` e scrive `tesdoc.id_con`.
- Le rate collegano righe contabili del documento/pagamento; non sono una seconda copia dei ricavi. Le note di credito hanno trattamento specifico delle partite. Sono presenti percorsi per incasso automatico, ritenute e split payment: non possono essere sostituiti con una somma delle righe.
- `CtInvoice` è una vista di lettura, non un servizio di emissione: il suo totale semplificato non va riutilizzato come totale fiscale autorevole.
- `CtAccounting` espone collegamenti alle schermate: non è un'API di contabilizzazione.

## Database locale

Riavviato il database preesistente `.dev/mysqldata` su loopback, senza inizializzazione o importazioni. Aziende con tabelle documento: 001 e 004. Entrambe prive di documenti, registrazioni e partite al momento dell'ispezione. Un altro mapping legacy punta all'azienda 002 senza le corrispondenti tabelle `tesdoc`: il mapping non prova il provisioning completo.

Le cinque tabelle fiscali controllate sono MyISAM. Prima di esporre operazioni di contabilizzazione concorrenti occorre un percorso verificato di integrità/ripresa. Non è stata eseguita alcuna conversione dello schema.

## Controllo eseguibile

`core/gazie.py` legge esclusivamente tabelle della company esplicitamente indicata. Non espone dati via HTTP e non associa automaticamente account Django alle aziende storiche.

```powershell
$env:SHUB_GAZIE_USER='nome_utente_db'
# Configurare la password nell'ambiente, non nel codice.
.dev/shub-venv/Scripts/python.exe shub/manage.py inspect_gazie --company 1
```

Configurazione: `SHUB_GAZIE_HOST`, `SHUB_GAZIE_PORT`, `SHUB_GAZIE_DATABASE`, `SHUB_GAZIE_USER`, `SHUB_GAZIE_PASSWORD`. Per il collegamento applicativo usare un account limitato ai privilegi necessari; root è stato usato solo per l'ispezione locale dell'ambiente di sviluppo esistente.

Il controllo rileva tabelle mancanti, righe contabili non quadrate o assenti, link documento/contabilità interrotti, riferimenti ripetuti da analizzare e link scadenze/righe contabili interrotti. Non calcola falsi totali di fattura e non interpreta automaticamente riferimenti ripetuti come duplicazioni.

Rapporti locali: `.dev/gazie-company-001-audit.json` e `.dev/gazie-company-004-audit.json`. Tre test unitari della diagnostica passati, più esecuzione effettiva su entrambe le aziende MySQL. Questi controlli non sono test end-to-end dell'emissione.

## Prossimo criterio di consegna

Ambiente fiscale di collaudo isolato: fattura attiva e passiva con righe/IVA/condizioni di pagamento, contabilizzazione nativa, rate, pagamento parziale e nota di credito. Verificare ripetizione dei comandi e interruzioni senza doppie registrazioni. Solo poi esporre le operazioni nella UI SHUB. Quote, iscrizioni, liberalità e contributi devono usare lo stesso nucleo, con causali e trattamenti distinti.
