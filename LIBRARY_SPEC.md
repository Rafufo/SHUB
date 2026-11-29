# Add-on Biblioteca

## Modello

Separare:
- bibliographic record;
- authority;
- holding/copy;
- circulation.

## Bibliographic record
- title;
- responsibility;
- edition;
- publication;
- identifiers;
- series;
- subjects;
- classifications;
- notes;
- source record;
- MARC raw snapshot opzionale.

## Holding
- inventory number;
- bibliographic record;
- location;
- shelfmark;
- acquisition/provenance;
- status;
- condition.

## SBN

V1:
- client Z39.50;
- ricerca per ISBN/titolo/autore;
- visualizza risultati;
- selezione;
- import;
- mapping;
- salva record sorgente/raw;
- aggiunta dati locali.

Non alterare automaticamente il record importato senza tracciare il mapping/source.

## Formati
- UNIMARC;
- MARC21;
- CSV;
- API;
predisporre SRU/SRW e OAI-PMH senza dichiararli implementati finché i task non li completano.

## Prestiti
- patron;
- copy;
- checkout_at;
- due_at;
- returned_at;
- renewals;
- status.

Privacy: storico letture con retention/configurazione appropriata; non usarlo per profilazione commerciale di default.

## OPAC
Pubblico:
- ricerca;
- filtri;
- record;
- disponibilità;
- collocazione pubblicabile;
- prenotazione solo se abilitata.
