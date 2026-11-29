# Sicurezza, privacy e isolamento

## Tenant isolation
Test obbligatori per impedire lettura/scrittura cross-organization.
Non fidarsi di `organization_id` inviato dal browser: derivarlo dalla sessione/contesto autorizzato.

## Upload
- allowlist MIME/estensioni;
- size limit;
- safe filename;
- storage non eseguibile;
- hash;
- no path traversal;
- optional malware scanning hook;
- access authorization su download.

## AI
- Ollama private network;
- OCR private network;
- no cloud fallback;
- no prompts/document text in ordinary production logs;
- timeout e request limits.

## Billing
- verify Stripe webhook signatures;
- event idempotency;
- secrets in env;
- no card data.

## Auth
- password hashing moderno supportato dal progetto;
- session security;
- CSRF;
- rate limits login;
- invite tokens hashed/expiring;
- password reset expiry.

## Permissions
Default deny per moduli add-on.
Owner non implica bypass cross-tenant.

## PII
Data minimization.
Retention configurabile per survey, library patrons, logs.

## Audit
Operazioni sensibili:
- team/role;
- subscription projection;
- organization facts;
- legal docs;
- accounting changes;
- governance;
- catalog validation;
- AI confirmation.

## Backups
DB + document storage.
Restore test documentato nella fase release.

## Secret handling
Mai commit:
- Stripe keys;
- DB passwords;
- Ollama private credentials se usati;
- API keys future.
