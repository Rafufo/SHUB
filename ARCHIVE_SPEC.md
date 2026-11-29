# Modulo Archivio — fondazione

## Obiettivo
Gestire archivi culturali con struttura gerarchica senza confonderli con il semplice documentale interno dell'organizzazione.

## Modello
- archival_repository / soggetto conservatore;
- fonds;
- series;
- subseries;
- archival_unit;
- document_unit opzionale;
- producer/creator;
- authority relationships;
- digital representations;
- access/restriction;
- bibliography/notes.

La gerarchia deve usare parent-child validato e impedire cicli.

## Standard
Predisporre mapping/versioning per standard archivistici pertinenti (es. ISAD(G), ISAAR(CPF), EAD) soltanto sulla base di definizioni ufficiali/curate.
Non dichiarare interoperabilità completa finché i task specifici non sono completati.

## Digital assets
Riusa DAM quando disponibile:
- scansioni;
- PDF;
- immagini;
- audio/video.
Non duplicare binary storage.

## Ricerca
- full text metadata;
- filtri gerarchici;
- producer;
- date;
- segnatura;
- livello descrizione.

## Pubblicazione
Ogni record ha visibility:
- private;
- staff;
- public.
Restrizioni e dati personali prevalgono sul flag public.

## API/export
Predisporre endpoint tenant/public e export EAD futuro tramite il layer API comune.
