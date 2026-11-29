# CulturaETS — Release Status

**Stato attuale: consolidamento — completezza del gestionale non ancora verificata.**

## Revisione del 18 settembre 2026

Il nucleo reale è `vendor/gazie/modules/culturets/` (123 classi, 24 viste al momento
dell'ispezione). Le aggiunte all'interfaccia successive alla chiusura della coda storica
non erano tutte coperte dai gate originari.

Interventi applicati:
- token CSRF legati alla sessione e all'organizzazione su tutte le azioni POST di `app.php`;
- verifica dei permessi e delle abilitazioni delle azioni prima dei salvataggi;
- verifica dell'appartenenza attiva all'organizzazione per utenti ordinari;
- protezione del cambio contesto amministratore;
- blocco dei percorsi finanziari quando organizzazione, sessione e tabelle aziendali GAzie non coincidono;
- verifica del mastro nelle letture/modifiche di clienti e fornitori.
- provisioning controllato delle aziende GAzie da schema 9.13, con dati fiscali dell'ente,
  piano dei conti e riferimenti IVA inizializzati senza copiare clienti, articoli o movimenti;
- associazione organizzazione/azienda pubblicata solo dopo verifica delle tabelle e rollback
  compensativo in caso di errore;
- cambio contesto dell'amministratore con ripristino dell'azienda precedente e blocco se l'azienda
  contabile è incompleta.

Restano da completare/verificare prima di una release:
- test end-to-end browser del provisioning su un database già popolato;
- autorizzazioni granulari di lettura e visibilità del menu nella nuova `app.php`,
  allineamento dei form ai permessi di scrittura e copertura HTTP end-to-end;
- flussi ETS completi nell'interfaccia (soci/quote, volontari, governance, raccolta fondi,
  rendicontazione), oltre alla presenza delle classi di servizio;
- verifica delle integrazioni esterne/locali reali (billing, RUNTS, OCR, Ollama).

Verifica corrente: 120 suite eseguite, 119 verdi al primo passaggio. Il test
backup/restore falliva perché puntava alla porta 3308 fissa; ora legge la configurazione
GAzie ed è passato alla riesecuzione, incluso ripristino DB e confronto SHA-256 del documento.
Lint di tutti i PHP del modulo CulturaETS superato. Nuova suite: 36 controlli su richieste,
contesto aziendale, anagrafiche e copertura token nei form. Estesa anche la suite guard
con cinque verifiche sulle autorizzazioni delle azioni native.
Alcuni test verdi emettono avvisi di pulizia (`rm` non disponibile nella shell Windows):
la portabilità di queste procedure resta da sistemare. Non è stata eseguita una verifica
browser autenticata dei flussi completi in questa revisione.
Log: `.dev/verification-2026-09-18.log`.

Verifica browser del 24 settembre: login demo, console amministrativa, provisioning di una
organizzazione storica con codice orfano, ingresso nel workspace, dashboard e prima nota GAzie
verificati. Il primo accesso alla prima nota ha evidenziato permessi GAzie mancanti; la copia
controllata delle autorizzazioni dell'attore è stata aggiunta e il secondo accesso ha renderizzato
correttamente il modulo contabile. Il test provisioning è ora 18/18.

I risultati sotto riportati sono lo **storico del 10 settembre**, non una certificazione
delle modifiche successive o della prontezza per la produzione.

## Task queue
- Total tasks: 126
- Completed: 126 (all)
- Failed: 0

## Test suite
- Framework-free suites: 119 / 119 PASS, 0 FAIL
- Includes all phase acceptance gates: Gate 3 (Base UI/ERP), Gate 4 (Projects/Events),
  Gate 5 (ETS), Gate 6 (Cultura), Gate 7 (Museo), Gate 8 (Biblioteca), Gate 8A (Archivi),
  Gate 9A (API/Portale pubblico), Gate 9 (Reputation/AI).

## Hardening (Phase 10)
- Cross-tenant IDOR regression across 16 critical resources: no cross-org read/write.
- Upload/document security: MIME/extension allowlist, size limit, filename-traversal
  neutralized, non-web-root + non-executable storage, authorized download only.
- Billing: webhook replay-safe (idempotent), failed-payment -> past_due, cancellation,
  slot downgrade rules.
- Migrations: clean GAzie-baseline -> current applies all 69 migrations, idempotent,
  data retained on re-run.
- Backup/restore: scripted (scripts/backup.sh, scripts/restore.sh) + smoke round-trip
  (DB record via mysqldump, document via SHA-256-verified copy).
- Performance: lookup columns indexed, RUNTS CF index-backed, large lists paginated
  (per_page capped), dashboard counters use aggregate COUNT (no N+1).

## Product integrity
- Fiscal/accounting core preserved: CulturaETS never posts to a second ledger; commercial
  documents and accounting reuse GAzie (vendit/acquis/contab) — no duplicate posting.
- Anagrafiche/products/contacts reused from GAzie — no duplicated master data.
- OCR/AI fully local (Ollama), no cloud fallback; RUNTS official source only; no invented
  data (missing values stay null); AI outputs are drafts/non-official with source references.
- No fake/placeholder/mock code in production (mocks only in tests).
- All CulturaETS extensions isolated under vendor/gazie/modules/culturets/.

## Environment
- GAzie 9.13 base (pinned), PHP 8.4 portable, MySQL 8.4 (dev DB 127.0.0.1:3308).
- Migrations: 0001..0069 tracked in ct_schema_migrations.
