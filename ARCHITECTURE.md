# Architettura approvata

## 1. Base

Base applicativa V1: **GAzie 9.13**.

Motivazioni già decise:
- gestionale italiano;
- multi-azienda;
- PHP + MySQL/MariaDB;
- ciclo attivo/passivo;
- fatture elettroniche attive/passive;
- contabilizzazione in prima nota;
- cespiti;
- registro IVA;
- libro giornale;
- struttura a moduli;
- GPL-2.0.

Non è richiesto a Claude di rivalutare altri ERP.

## 2. Strategia di estensione

Non creare un secondo ERP.

Strati:

```text
PUBLIC WEB / LANDING / BILLING
              |
         SAAS TENANCY
              |
      CULTURAETS MODULES
              |
  ORGANIZATION + DOCUMENT INTELLIGENCE
              |
       GAzie BUSINESS CORE
              |
      ACCOUNTING / TAX CORE
              |
         MariaDB/MySQL
```

Servizi locali separati:

```text
CulturaETS PHP
   |-- Ollama HTTP (local/private)
   |-- OCR service (local/private)
   |-- Scheduler/queue
   |-- RUNTS sync
   `-- filesystem/object storage
```

## 3. Confini

### Nucleo GAzie da riusare
- utenti e aziende dove compatibili;
- anagrafiche;
- prodotti/articoli/servizi;
- documenti vendita/acquisto;
- FE;
- prima nota;
- piano dei conti;
- IVA;
- cespiti;
- magazzino se utile;
- stampe/report esistenti.

### CulturaETS da aggiungere
- organization tenancy commerciale;
- subscription/add-on/slot;
- onboarding;
- document intelligence;
- facts/history;
- RUNTS;
- UI dashboard/sidebar;
- project impact/evaluation;
- eventi culturali;
- ETS;
- museo;
- biblioteca;
- reputation;
- AI/RAG.

## 4. Tenancy

V1 usa schema/database condiviso con `organization_id`/equivalente tenant key per i nuovi oggetti.

Per oggetti GAzie già legati all'azienda:
- mappare `culturets_organization` a una company/azienda GAzie;
- non duplicare anagrafiche fiscali;
- ogni query CulturaETS deve risolvere organization corrente;
- nessuna query cross-tenant eccetto platform admin esplicito.

Tabelle SaaS principali:
- `ct_organizations`
- `ct_organization_users`
- `ct_roles`
- `ct_permissions`
- `ct_role_permissions`
- `ct_subscriptions`
- `ct_subscription_items`
- `ct_module_entitlements`
- `ct_user_slots`
- `ct_onboarding_states`

Usare il prefisso convenzionale effettivo del repository se GAzie ne impone uno; `ct_` indica il dominio, non è obbligatorio se incompatibile con il pattern esistente.

## 5. Document Intelligence

Entità:
- organization_document
- document_version
- document_extraction
- extracted_fact
- fact_confirmation
- organization_timeline_event

Separare:
1. binary/source document;
2. extracted text;
3. machine extraction;
4. confirmed facts;
5. current profile projection.

Un nuovo documento non cancella il precedente.

## 6. Fact model

Campi concettuali:
- organization_id
- fact_key
- value_json
- normalized_value
- source_type
- source_document_version_id nullable
- source_external_reference nullable
- valid_from nullable
- valid_to nullable
- observed_at
- confidence nullable
- confirmed_at nullable
- confirmed_by nullable
- supersedes_fact_id nullable
- is_current

La projection corrente usa solo facts confermati, salvo dati RUNTS marcati come “external observed” e chiaramente distinti.

## 7. RUNTS

Nessuna API inventata.

V1:
- job giornaliero legge la pagina/elenco ufficiale RUNTS;
- scarica il file ufficiale “Enti iscritti (formato Excel)” e gli altri dataset necessari;
- salva metadata: source URL, publication date, retrieved_at, checksum;
- importa in tabella registry locale;
- indicizza codice fiscale;
- lookup CF sul registry locale;
- salva snapshot per organizzazione quando cambia qualcosa.

Se il formato ufficiale cambia:
- job fallisce esplicitamente;
- conserva ultimo dataset valido;
- crea alert admin;
- non produce dati inventati.

## 8. OCR locale

`services/ocr` è un servizio separato locale.

Pipeline:
1. MIME validation;
2. antivirus hook opzionale/configurabile;
3. se PDF: prova text extraction;
4. calcola text quality;
5. se insufficiente o immagine: OCR;
6. restituisce testo + pagine + confidence/bounding info se disponibile.

Motore V1: PaddleOCR local inference.
Non usare API hosted PaddleOCR.

## 9. Ollama

Endpoint configurabile, default infrastrutturale `http://ollama:11434` in Docker o `http://localhost:11434` in dev.

Config:
- URL;
- extraction model;
- general model;
- embedding model;
- timeout;
- context;
- temperature.

Structured outputs con JSON Schema.

Ollama non scrive direttamente nel DB.

## 10. Queue/jobs

Operazioni asincrone:
- OCR;
- document extraction;
- RUNTS sync;
- embeddings;
- reputation collection;
- report pesanti.

Se GAzie non ha una queue robusta, implementare un worker minimo coerente con il repository, evitando di introdurre un framework completo solo per la queue.

Ogni job deve essere:
- idempotente quando possibile;
- retry-safe;
- observable;
- tenant-scoped.

## 11. Storage

Struttura logica:
`organization/{id}/{domain}/{entity}/{version}/...`

Mai usare filename utente come path non sanitizzato.

Metadata DB separati dal binary.

## 12. API

Nuove integrazioni interne devono passare da service/provider:
- RuntsProvider
- OcrProvider
- OllamaClient
- BillingProvider
- optional future CompanyRegistryProvider

Non creare provider generici se esiste una sola implementazione e non serve un boundary esterno. Il boundary è obbligatorio per servizi esterni.

## 13. Audit

Audit minimo:
- tenant;
- user;
- action;
- entity type/id;
- before/after per operazioni critiche;
- timestamp;
- source.

Contabilità usa audit esistente dove disponibile e lo estende solo se necessario.

## 14. Frontend

Non riscrivere tutto il gestionale in SPA.

V1:
- nuovo theme/layout CulturaETS;
- landing pubblica;
- dashboard;
- sidebar;
- pagine CulturaETS;
- progressivo adattamento visivo delle pagine GAzie riusate.

Principio: massima coerenza UX con minimo rischio sul core fiscale.

## 15. Billing

Stripe:
- Products/Prices mappati a plan/add-on;
- Checkout;
- Customer Portal opzionale;
- webhooks con signature verification;
- idempotency;
- local subscription projection.

L'accesso ai moduli deriva dalla projection locale aggiornata da webhook, non da chiamata Stripe a ogni request.

## 16. Deployment

Docker Compose previsto:
- web/apache-php;
- db;
- ollama;
- ocr;
- worker/scheduler se separato.

AI e OCR restano nella stessa infrastruttura privata del SaaS.

## 17. Licenza

GAzie è GPL-2.0. CulturaETS derivato/distribuito deve rispettare gli obblighi GPL applicabili. Il SaaS puro non introduce da solo la clausola network-copyleft tipica AGPL, ma ogni distribuzione del software derivato richiede gestione corretta delle fonti/licenze. Non rimuovere copyright/licenze upstream.
