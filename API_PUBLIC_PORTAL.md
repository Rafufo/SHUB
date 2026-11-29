# API, interoperabilità, portale pubblico e CMS

## Obiettivo
Consentire a siti web, CMS, app e portali dell'ente di utilizzare i dati CulturaETS senza accedere direttamente al database.

## API private
Autenticazione token/app.
Scope:
- organization;
- projects;
- events;
- contacts quando consentito;
- museum;
- library;
- archive;
- public-content.

Requisiti:
- tenant scope;
- permission;
- pagination;
- filter;
- rate limit;
- stable error format;
- audit;
- no secret/PII leak.

## API pubbliche
Solo dati con `visibility=public` e campi esplicitamente pubblicabili.

Endpoint indicativi:
- organization public profile;
- projects/events public;
- museum published records/assets;
- library public catalog/availability;
- archive published descriptions.

## CMS
Compatibilità tramite:
- REST JSON;
- embeddable read-only widgets opzionali;
- webhooks per invalidazione/cache future.

Non sviluppare plugin WordPress/Drupal specifici nella V1 salvo task dedicato; offrire API stabile.

## Open data
Export:
- JSON;
- CSV;
- formati di dominio quando implementati.

Licenze e rights devono essere rispettati: un bene/asset non è pubblicabile solo perché il record catalografico lo è.

## Webhooks outbound
Eventi futuri:
- public record updated;
- event published;
- OPAC availability changed.
Firmare payload con secret per consumer.

## Versioning API
V1 prefisso/versione stabile.
Breaking change richiede nuova versione, non modifica silenziosa.
