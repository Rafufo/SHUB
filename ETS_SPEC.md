# Add-on ETS — specifica implementativa

## Entity profile
Campi ETS come facts/projection:
- sezione RUNTS;
- numero/repertorio se disponibile;
- data iscrizione;
- attività interesse generale;
- attività diverse;
- 5x1000;
- rete/affiliazione;
- personalità giuridica;
- regime/qualifiche configurabili.

## Governance
Entità:
- body_type
- body
- mandate
- office
- appointment
- meeting
- attendance
- proxy
- resolution
- minutes_document

Tutte effective-dated.

## Soci
Riusa anagrafica persona/organization.
Membership separata:
- category;
- requested_at;
- admitted_at;
- ended_at;
- status;
- fee plan;
- voting eligibility.

## Volontari
Person ref + volunteer profile:
- occasional flag;
- start/end;
- skills;
- insurance;
- training;
- shifts;
- hours;
- reimbursements.

## Compliance

`RegulatoryRule`:
- code;
- version;
- source;
- source_url;
- valid_from/to;
- applicable conditions;
- generated obligation template.

`ComplianceObligation`:
- organization;
- rule version;
- due_at;
- responsible;
- status;
- evidence docs;
- completion_at.

Non hardcodare soglie normative sparse nei controller.

## Bilancio ETS

Separare accounting ledger da reporting schema.

Entità:
- reporting_schema;
- reporting_schema_version;
- reporting_line;
- account_mapping;
- reporting_period;
- generated_report;
- validation_issue.

Wizard:
1. determina schema applicabile da regole;
2. valida mapping conti;
3. segnala non mappati;
4. calcola;
5. controlli;
6. review;
7. freeze report;
8. export.

Supporto schemi previsto:
- A;
- B;
- C;
- D;
- E;
ma non assumere automaticamente l'applicabilità: regulatory rules.

## Fundraising
Campaign -> donations -> payments.
Metriche:
- goal;
- raised;
- cost;
- donors;
- new donors;
- retention;
- ROI dove sensato.

## Bilancio sociale
Non inventare testo.
Precompila sezioni da dati e knowledge base; ogni testo AI deve restare draft.
