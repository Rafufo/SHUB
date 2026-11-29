# Nucleo contabile/fiscale

## Principio

GAzie è la fonte implementativa iniziale per il motore contabile/fiscale. Prima di cambiare una funzione esistente, Claude deve leggere l'implementazione corrente e i flussi collegati.

Non creare un nuovo ledger parallelo.

## Funzioni base da esporre in CulturaETS

- clienti/fornitori;
- prodotti e servizi;
- preventivi;
- ordini;
- DDT;
- fatture;
- note di credito;
- proforma se non nativa: implementare come documento non fiscale senza scrittura contabile;
- fatture passive;
- fatturazione elettronica;
- prima nota;
- piano dei conti;
- scadenzario;
- banche/cassa;
- IVA;
- registri IVA;
- cespiti;
- libro giornale;
- libro mastro;
- bilancio/situazioni.

## Regole invarianti

### Partita doppia
Per ogni movimento contabilizzato:
`sum(Dare) == sum(Avere)` entro la precisione monetaria prevista.

### Idempotenza
Import/registrazioni automatiche devono avere una chiave di idempotenza per evitare doppia contabilizzazione.

### Documento -> contabilità
Ogni scrittura generata automaticamente deve mantenere riferimento al documento origine.

### Chiusura
Dopo chiusura esercizio/registro, non consentire editing silenzioso. Usare storno/nuova scrittura secondo regole implementate.

### Numerazioni
Sequenze fiscali non devono essere riassegnate o cambiate in modo non tracciato.

### Tenant
Ogni query e scrittura appartiene alla company/organization corretta.

## Libro mastro

Se GAzie non offre una vista/stampa mastro adeguata:
- derivarla dal ledger/piano dei conti esistente;
- filtro conto, intervallo, esercizio;
- saldo iniziale;
- movimenti cronologici;
- Dare/Avere;
- saldo progressivo;
- riferimento registrazione/documento;
- export PDF/CSV.

Non duplicare movimenti in una nuova tabella solo per stampare il mastro.

## Bilancio

Gestionale Base:
- situazione economica;
- patrimoniale;
- bilancino;
- confronto periodo se supportato.

Add-on ETS:
- mapping dal piano dei conti alle voci ETS;
- schema/versione normativa separata;
- wizard di validazione;
- Modelli applicabili definiti nel modulo ETS.

## Fiscalità e validità legale

Non dichiarare una stampa “libro obbligatorio fiscalmente valido” solo perché il report esiste.
Ogni task che etichetta un output come fiscale definitivo deve avere acceptance criteria su:
- dati;
- progressivi;
- chiusure;
- conservazione/stampa;
- normativa ufficiale prevista dal task.

La V1 può distinguere chiaramente:
- stampa contabile;
- stampa definitiva/bloccata;
- export per consulente.

## Test contabili obbligatori

- quadratura;
- IVA;
- note credito;
- pagamento parziale;
- storno;
- fattura acquisto;
- duplicazione import FE;
- tenant isolation;
- chiusura;
- report mastro/giornale.

Non modificare i test per adattarli a risultati contabili sbagliati.
