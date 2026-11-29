# Strategia test obbligatoria

## Regola
I test esistenti GAzie devono continuare a passare per le aree toccate. Aggiungere test CulturaETS.

## Test layers

### Unit
- validators;
- calculations;
- indicator formulas;
- entitlement rules;
- slot limits;
- JSON schema validation;
- normalization CF/PIVA.

### Integration
- DB;
- tenant scopes;
- accounting adapters;
- RUNTS importer;
- OCR service contract;
- Ollama contract con fake HTTP server SOLO test;
- Stripe webhooks con fixture signed/test.

### Feature/UI
- signup;
- checkout projection;
- onboarding;
- document review;
- invite;
- add-on access;
- project/event flows.

### Accounting
- debit/credit balance;
- invoice accounting;
- credit note;
- partial payment;
- duplicate import;
- ledger/master;
- close-period protections.

### Security
- cross-tenant access;
- IDOR;
- upload MIME;
- invite token;
- permissions;
- webhook signature.

## Fixtures
Usare documenti sintetici/test anonimi.
Non includere vere visure o documenti personali.

## External services
Production code non usa mock.
Tests possono usare:
- fixture RUNTS xlsx;
- OCR stub;
- Ollama stub;
- Stripe fixtures.

Aggiungere almeno un smoke test opzionale per Ollama/OCR reali, skippabile in CI se i servizi non sono disponibili.

## Test commands
Claude deve determinare una sola volta i comandi effettivi dal repository e salvarli in `STATE/COMMANDS.json`.
Poi riutilizzarli senza riscoprirli.

Campi:
- unit;
- integration;
- full;
- lint;
- static;
- frontend;
- smoke_ai.

## Gate
Task DONE solo con test target verdi.
Phase DONE solo con phase gate verde.
Release DONE solo full suite verde.
