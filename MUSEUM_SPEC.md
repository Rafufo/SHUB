# Add-on Museo

## Principio

Non una tabella `reperti` con campi fissi.
Usare cataloguing engine versionato.

## Cataloguing schema
- schema family;
- version;
- section;
- field;
- subfield;
- datatype;
- required;
- repeatable;
- controlled vocabulary;
- validation rule;
- order.

Importare definizioni solo da fonti ufficiali ICCD/documenti autorizzati. Non inventare campi.

## Record
- catalog_record;
- schema_version;
- status draft/review/validated;
- field_values;
- relationships;
- identifiers;
- inventory;
- catalog code;
- provenance;
- current location.

I campi dinamici possono essere normalizzati in tabelle field/value; JSON può essere usato come cache/snapshot, non unica fonte se serve ricerca strutturata.

## Collection management
- acquisition;
- location;
- movement;
- loan;
- exhibition;
- condition report;
- conservation/restoration;
- valuation;
- insurance;
- bibliography;
- related assets.

## DAM
Asset original immutabile + derivatives.
Metadata:
- creator;
- capture date;
- rights holder;
- license;
- source;
- related cultural object;
- publishable flag.

## Rights
- basis;
- owner;
- license;
- valid dates;
- restrictions;
- supporting document.

## Workflow
Catalog:
DRAFT -> REVIEW -> VALIDATED.

Movement:
REQUEST -> APPROVAL -> CONDITION_OUT -> OUT -> RETURN -> CONDITION_IN -> CLOSED.

Audit obbligatorio.
