# Document Intelligence, OCR locale, Ollama e RUNTS

## Obiettivo

Ridurre al minimo l'inserimento manuale dei dati dell'organizzazione e costruire automaticamente uno storico documentato.

## Upload

Ogni upload registra:
- organization;
- uploader;
- original filename;
- safe filename;
- MIME;
- size;
- SHA-256;
- created_at;
- declared document type opzionale;
- processing status.

Duplicato identico:
- non creare una nuova binary copy inutile;
- consentire nuova associazione/versione solo se semanticamente richiesta.

## Classificazione documenti

Tipi V1:
- STATUTO
- ATTO_COSTITUTIVO
- ATTRIBUZIONE_CF_PIVA
- RUNTS_PROVVEDIMENTO
- VISURA_CAMERALE
- VERBALE
- BILANCIO
- AFFILIAZIONE
- ASSICURAZIONE
- CONVENZIONE
- CONTRATTO
- ALTRO

L'utente può correggere la classificazione.

## Estrazione testo

### PDF digitale
Usare text extraction diretta.
Se testo sufficiente, evitare OCR.

### PDF scansione / immagine
Usare OCR locale.

Il criterio di sufficienza deve essere deterministico (lunghezza, printable ratio, parole/pagina), non un LLM.

## OCR

Motore V1: PaddleOCR local.
Restituire:
- page number;
- text;
- confidence quando disponibile;
- coordinates quando disponibili.

L'OCR service non conosce il DB applicativo.

## Ollama structured extraction

Il backend invia:
- document type;
- extracted text;
- JSON Schema;
- istruzione sintetica di non inferire valori assenti.

Output:
- structured fields;
- confidence per field se il modello lo supporta;
- evidence quote/reference corta;
- page reference se disponibile.

Temperature bassa.

Il backend:
- valida JSON schema;
- normalizza CF/PIVA/date/PEC;
- esegue validatori deterministici;
- marca conflitti;
- presenta review.

## Conferma

Dati legali/fiscali/governance:
- mai auto-commit come current fact;
- review dell'utente;
- conferma per campo o batch.

L'utente vede:
- valore nuovo;
- valore corrente;
- fonte;
- data documento;
- confidence;
- differenza.

## Storico

Esempio visura:
2024 -> snapshot
2025 -> snapshot
2026 -> snapshot current

Diff automatico:
- sede;
- denominazione;
- legale rappresentante;
- cariche;
- ATECO;
- PEC;
- forma giuridica;
- REA;
- capitale quando presente.

Non tutte le differenze diventano automaticamente variazioni legali; servono conferma e data decorrenza quando ricavabile.

## RUNTS

V1 non “chiama un'API RUNTS” inesistente.

Implementazione:
1. scheduler giornaliero;
2. accede alla pagina ufficiale Lista enti;
3. trova il link del dataset Excel ufficiale;
4. scarica;
5. SHA-256;
6. valida colonne richieste;
7. import atomico staging -> current;
8. indicizza CF;
9. conserva metadata del dataset.

Lookup onboarding:
- CF normalizzato;
- ricerca `current RUNTS registry`;
- ritorna matching ente/i;
- se univoco propone dati;
- se zero mostra “non trovato nel dataset corrente”;
- se ambiguo richiede review.

Snapshot organization RUNTS:
- status;
- section;
- repertoire/identifier se disponibile;
- denomination;
- source publication date;
- retrieved_at;
- raw row reference/hash.

Confronta snapshot precedente e genera timeline event se cambia.

## Visura camerale

V1:
- upload manuale;
- text/OCR;
- Ollama extraction;
- validation;
- review;
- snapshot.

Estrarre quando presenti:
- denominazione;
- CF;
- PIVA;
- REA;
- CCIAA;
- forma giuridica;
- sede;
- PEC;
- costituzione;
- iscrizione;
- attività;
- ATECO;
- stato attività;
- capitale;
- rappresentanti/amministratori;
- unità locali.

Non implementare scraping Registro Imprese.
Provider automatico futuro solo con servizio ufficiale e credenziali.

## Privacy

Nessun testo/documento deve uscire verso AI cloud.
Ollama e OCR devono essere raggiungibili soltanto dalla rete privata applicativa.
Log applicativi non devono contenere documenti completi o prompt completi con PII salvo debug esplicitamente attivato in ambiente non production.
