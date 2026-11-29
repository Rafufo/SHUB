# SaaS, tenancy, billing e team

## Organization

L'organization è il tenant commerciale e funzionale.

Stati:
- onboarding;
- active;
- suspended;
- cancelled;
- archived.

Il mapping con l'azienda GAzie è 1:1 in V1.

## Owner

Il registrante diventa Owner.
Un'organizzazione deve avere sempre almeno un Owner attivo.
Trasferimento ownership richiede conferma esplicita.

## Slot

Base: 5 utenti attivi inclusi, Owner compreso.

Formula:
`available_slots = base_slots + purchased_slots`
`used_slots = active organization users`

Invito:
- reservation non conta finché non accettato, oppure conta come slot reserved per evitare overbooking; V1 usa `reserved + active <= available`.
- invito scade.
- al downgrade non disattivare automaticamente utenti: bloccare downgrade se used_slots supera nuovo limite.

## Entitlement

Un entitlement è:
- base module;
- add-on;
- feature;
- status;
- starts_at;
- ends_at.

Permission e entitlement sono distinti:
- entitlement: l'organizzazione ha acquistato il modulo?
- permission: l'utente può usarlo?

Accesso = entitlement AND permission.

## Stripe

Oggetti locali:
- billing_customer_id;
- subscription_id;
- price_id;
- status;
- current_period_end;
- cancel_at_period_end.

Webhook minimi:
- checkout/session completed;
- customer.subscription created/updated/deleted;
- invoice paid;
- invoice payment_failed.

Requisiti:
- signature;
- idempotency event id;
- transaction;
- replay safe;
- audit.

Non memorizzare dati carta.

## Landing/pricing

Configurazione piani da DB/config; non hardcodare testi duplicati in più template.

Pacchetti:
- BASE
- ETS
- CULTURA
- MUSEO
- BIBLIOTECA
- REPUTATION_AI
- USER_SLOT

Prezzi reali devono essere configurabili.
