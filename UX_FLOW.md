# UX e flussi

## Principio
L'utente non deve vedere complessità tecnica o moduli non acquistati come pagine rotte.

## Public
Landing -> Pricing -> Register/Login -> Checkout.

## First access
Se onboarding incompleto:
- redirect dashboard -> onboarding;
- consentire logout/billing/support;
- wizard salvato step-by-step.

## Dashboard layout
Desktop:
- sidebar;
- topbar;
- content;
- widget grid;
- quick actions;
- alerts/activity.

Mobile:
- drawer;
- stacked cards;
- quick action compact.

## Empty states
Ogni modulo deve avere un empty state con CTA utile.
Esempio Progetti: “Non hai ancora progetti” + “Crea progetto”.
Niente lorem ipsum.

## Loading/error
Job AI:
- queued;
- extracting text;
- OCR;
- analyzing;
- ready for review;
- failed con retry.

Non bloccare tutta la pagina durante OCR/AI.

## Organization document review
Split view:
- documento/source a sinistra o link preview;
- fields estratti a destra;
- current value;
- extracted value;
- confidence;
- accept/reject/edit.

## Historical view
Timeline filtrabile per:
- RUNTS;
- visure;
- governance;
- statuto;
- affiliazioni;
- other.

Default mostra current facts + “vedi storico”.

## Entitlements
Se add-on non acquistato:
- non mostrare menu operativo;
- può esserci una pagina marketing “Aggiungi modulo” solo da Billing/Marketplace, non nel flusso quotidiano.

## Accessibility
- semantic labels;
- keyboard;
- focus;
- contrast;
- error messages legati ai campi;
- responsive.
