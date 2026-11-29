# Progetti, eventi, misurazione e impatto

## Obiettivo

Il modulo Progetti deve rispondere:
1. cosa volevamo cambiare?
2. cosa abbiamo fatto?
3. chi abbiamo raggiunto?
4. cosa è cambiato?
5. quanto è costato?
6. quanto è affidabile la misura?

Catena:
INPUT -> ACTIVITY -> OUTPUT -> OUTCOME -> IMPACT

## Progetto

Campi/relazioni:
- titolo;
- descrizione;
- periodo;
- responsabile;
- stato;
- budget;
- finanziatore;
- partner;
- target;
- luogo/territorio;
- documenti;
- task;
- attività;
- obiettivi;
- indicatori;
- evaluation plan;
- costi/ricavi collegati.

## Objective

- project;
- title;
- description;
- level (output/outcome/impact);
- baseline description;
- target date;
- weight opzionale;
- strategic objective link.

## Indicator

- project;
- objective;
- name;
- type: INPUT/OUTPUT/OUTCOME/IMPACT;
- category;
- unit;
- baseline_value;
- baseline_date;
- target_value;
- target_date;
- direction: HIGHER_IS_BETTER/LOWER_IS_BETTER/TARGET_RANGE;
- calculation_method;
- source;
- collection_method;
- frequency;
- owner;
- weight;
- quality/confidence rule.

## Measurement

- indicator;
- activity/event nullable;
- measured_at;
- value;
- sample_size nullable;
- source;
- evidence document;
- collection method;
- confidence;
- notes.

Mai sovrascrivere una misura: nuova misura = nuova riga.

## Evento

Un evento può essere activity di un progetto.

Dati:
- previsto/effettivo partecipanti;
- capienza;
- target;
- first-time;
- returning;
- provenienza;
- costi;
- ricavi;
- staff/volontari;
- survey;
- indicator contribution.

## Survey

Momenti:
- T0 baseline/pre;
- T1 immediate post;
- T2 follow-up configurabile.

Metriche:
- satisfaction;
- knowledge gain;
- intention to return;
- actual return quando misurabile;
- familiarity;
- belonging;
- relevance;
- accessibility.

## Formule V1

- occupation_rate = attendees / capacity
- cost_per_participant = eligible_cost / attendees
- new_audience_rate = first_time / attendees
- local_participation_rate = local_attendees / attendees
- return_rate = returned_within_window / eligible_first_time
- knowledge_gain = post_score - pre_score
- target_progress higher = (current-baseline)/(target-baseline), con gestione edge cases

Non aggregare percentuali con media semplice quando i denominatori differiscono.

## Impact score

Opzionale e spiegabile.
Non mostrare se:
- indicatori mancanti;
- pesi invalidi;
- confidence insufficiente.

Mostrare formula, pesi, dati e qualità.

## Attribution

Default terminology: `contribution`, non causal attribution.
Attribution può essere selezionata solo se il metodo di valutazione lo giustifica e viene documentato.

## Qualitativo

Evidence:
- interview;
- focus group;
- testimony;
- observation;
- case study;
- most significant change.

Campi:
- source;
- consent;
- date;
- text;
- tags;
- attachment.

## Dashboard progetto

Sezioni:
- Progress;
- Economy;
- People;
- Output;
- Outcome;
- Impact;
- Evidence;
- Alerts.

## Report

Evaluation report:
- progetto;
- obiettivi;
- attività;
- risorse;
- pubblici;
- output;
- outcome;
- baseline/target/result;
- costi;
- effectiveness;
- efficiency;
- evidence qualitative;
- limitations;
- lessons learned;
- recommendations.

Niente frasi AI tipo “grande successo” senza confronto dati.
