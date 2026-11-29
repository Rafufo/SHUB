# Acceptance gates

## Gate 0 — Base
- GAzie 9.13 installabile nell'ambiente dev.
- Baseline registrata.
- Nessuna regressione iniziale introdotta.
- Modulo/namespace CulturaETS caricabile.

## Gate 1 — SaaS
- registrazione;
- organization;
- owner;
- Stripe checkout/webhook;
- add-on;
- slot;
- inviti;
- tenant isolation;
- onboarding gating.

## Gate 2 — Local Document Intelligence
- PDF text layer senza OCR;
- scansione con OCR locale;
- Ollama structured JSON;
- validation;
- review;
- fact history;
- visura snapshot;
- RUNTS sync + CF lookup;
- nessun network AI cloud.

## Gate 3 — Base UI/ERP
- dashboard;
- sidebar;
- anagrafiche;
- prodotti/servizi;
- documenti;
- accounting entry points;
- mastro/giornale/bilancio accessibili;
- permission/tenant.

## Gate 4 — Projects/Events
- progetto;
- budget;
- activity/event;
- objective;
- indicator;
- measurement;
- survey;
- report;
- formule testate.

## Gate 5 — ETS
- governance;
- soci;
- volontari;
- compliance engine;
- accounting mapping/reporting;
- fundraising;
- storico.

## Gate 6 — Cultura
- stakeholder;
- luoghi;
- funding;
- education/publics;
- sponsorship;
- impact aggregation.

## Gate 7 — Museo
- catalog engine;
- workflow;
- location/movement;
- conservation;
- DAM/rights.

## Gate 8A — Archivio
- gerarchia fondi/serie/unità;
- no cicli;
- ricerca;
- assets DAM;
- visibility;
- API/publication foundation.

## Gate 8 — Biblioteca
- record/copy;
- circulation;
- SBN import;
- OPAC.

## Gate 9A — API/Public portal
- API tenant auth/scope;
- public visibility filter;
- museum/library/archive public endpoints;
- project/event public endpoints;
- no PII leakage;
- CMS consumable JSON.

## Gate 9 — Reputation/AI
- connectors framework;
- local sentiment/topics;
- scores explainable;
- campaign approval;
- DSS;
- RAG local.

## Final release
- full test suite green;
- no critical/high security issue known in changed code;
- DB migration from clean and upgrade path tested;
- backup/restore smoke;
- subscription/tenant tests green;
- no placeholder/fake provider enabled;
- docs deployment minimal updated;
- all TASK_QUEUE items done.
