# CulturaETS — Product Specification definitiva

## 1. Posizionamento

CulturaETS è un gestionale SaaS italiano per Enti del Terzo Settore, associazioni, cooperative, fondazioni, musei, biblioteche, istituti e organizzazioni culturali.

Non è un ERP generalista da mostrare integralmente all'utente. Il prodotto deve risultare semplice, guidato e modulare.

## 2. Flusso pubblico e commerciale

### Landing pubblica

La landing deve contenere:
- value proposition;
- funzioni principali;
- moduli;
- pacchetti/add-on;
- prezzi;
- FAQ;
- CTA Registrati;
- CTA Accedi.

### Abbonamento

Ogni organizzazione acquista:
- `Gestionale Base`, obbligatorio;
- zero o più add-on;
- eventuali slot utente extra;
- eventuali extra futuri (es. storage).

Provider iniziale: Stripe.

L'applicazione deve modellare il billing in modo provider-agnostic internamente, ma implementare Stripe come provider V1.

### Registrazione

L'utente:
1. crea account;
2. crea organizzazione;
3. sceglie piano/add-on;
4. paga;
5. viene creato come Organization Owner;
6. accede al wizard onboarding;
7. al completamento entra nella dashboard.

Gestire correttamente anche:
- pagamento fallito;
- webhook duplicato;
- subscription pending;
- cancellation;
- grace period configurabile;
- downgrade add-on;
- slot oltre limite.

## 3. Organizzazione e utenti

L'organizzazione è il tenant logico.

Piano base:
- 5 slot utente TOTALI inclusi, Owner compreso;
- inviti via email;
- utenti attivi contano negli slot;
- utenti disattivati non contano;
- acquisto slot extra incrementale.

Ruoli preset:
- Owner;
- Admin;
- Presidente;
- Segreteria;
- Tesoriere;
- Commercialista;
- Project Manager;
- Responsabile eventi;
- Catalogatore;
- Bibliotecario;
- Comunicazione;
- Read only.

I ruoli sono preset, non enum rigidi. Le permission sono granulari.

## 4. Primo accesso / onboarding

Il wizard deve essere persistente e riprendibile.

### Step A — Ente
- denominazione;
- CF;
- P.IVA se presente;
- tipologia;
- natura giuridica;
- sede;
- PEC;
- email;
- telefono;
- sito.

### Step B — Rappresentante
- dati essenziali;
- ruolo;
- data decorrenza.

### Step C — Profilo
Possibili caratteristiche:
- Associazione;
- APS;
- ODV;
- ETS;
- Fondazione;
- Cooperativa;
- Cooperativa sociale;
- Impresa sociale;
- Museo;
- Biblioteca;
- Archivio;
- Ecomuseo;
- Ente culturale;
- altro.

Le caratteristiche possono coesistere.

### Step D — Documenti
Upload multiplo:
- atto costitutivo;
- statuto;
- attribuzione CF/P.IVA;
- provvedimenti RUNTS;
- visura camerale;
- affiliazioni;
- assicurazioni;
- altro.

I documenti attivano la pipeline Document Intelligence.

### Step E — Stato RUNTS
Appena il CF è noto:
- lookup nel registro RUNTS locale sincronizzato da fonte ufficiale;
- mostra esito;
- propone i dati;
- richiede conferma per aggiornare il profilo.

### Step F — Contabilità
- esercizio;
- conti bancari;
- cassa;
- eventuali saldi iniziali;
- configurazione fiscale disponibile dal nucleo GAzie.

### Step G — Team
Invito fino alla capienza disponibile.

### Step H — Completamento
Mostra riepilogo e porta alla dashboard.

## 5. Dashboard

Header:
- organizzazione;
- periodo/esercizio;
- notifiche;
- profilo utente.

Widget dinamici per moduli attivi, sempre con dati reali.

Minimo:
- disponibilità;
- entrate anno;
- uscite anno;
- scadenze;
- documenti da incassare/pagare;
- progetti attivi;
- eventi;
- partecipanti;
- anagrafiche;
- stato onboarding/compliance;
- task/alert.

Scorciatoie:
- nuova fattura;
- nuova prima nota;
- nuovo contatto;
- nuovo progetto;
- nuovo evento;
- nuovo documento.

## 6. Sidebar

### Dashboard

### Organizzazione
- Profilo
- Documenti
- Storico
- Team
- Abbonamento
- Impostazioni

### Anagrafiche
- Persone
- Organizzazioni
- Clienti
- Fornitori
- Soci se abilitato
- Volontari se abilitato
- Stakeholder se abilitato

### Prodotti e servizi
- Prodotti
- Servizi
- Categorie/Listini dove disponibili

### Documenti commerciali
- Preventivi
- Proforma
- Ordini
- DDT
- Fatture
- Note di credito
- Acquisti

### Contabilità
- Prima nota
- Piano dei conti
- Scadenzario
- Banche/Cassa
- Cespiti
- Registri IVA
- Libro giornale
- Libro mastro
- Bilancio
- Situazione economica
- Situazione patrimoniale

### Progetti
- Progetti
- Attività
- Budget
- Indicatori
- Valutazione
- Rendicontazione

### Eventi
- Eventi
- Prenotazioni
- Partecipanti
- Survey
- Valutazione

### Moduli add-on
Voci visibili solo con entitlement + permission.

## 7. Gestionale Base

Comprende:
- organizzazione/team;
- anagrafiche;
- prodotti e servizi;
- ciclo documentale commerciale;
- contabilità;
- prima nota;
- pdc;
- fatture elettroniche secondo capacità base;
- registri;
- libri;
- bilancio;
- banche/cassa;
- cespiti;
- progetti;
- eventi;
- documentale;
- Document Intelligence locale;
- dashboard;
- 5 utenti.

## 8. Add-on ETS

Comprende:
- RUNTS;
- storico ente avanzato;
- compliance;
- governance;
- soci;
- volontari;
- assemblee;
- convocazioni;
- verbali;
- libri sociali;
- 5x1000;
- fundraising;
- raccolte fondi;
- rendiconto/bilancio ETS;
- relazione di missione;
- bilancio sociale;
- trasparenza;
- regulatory rules versionate.

## 9. Add-on Cultura

Comprende:
- stakeholder culturali;
- luoghi della cultura;
- attività culturali;
- pubblici;
- didattica;
- survey avanzate;
- impact culturale;
- funding/bandi;
- partnership;
- sponsorship;
- fundraising culturale.

## 10. Add-on Museo

Comprende:
- collezioni;
- cataloguing engine ICCD;
- inventario;
- collocazioni;
- movimentazioni;
- restauri;
- condition report;
- prestiti;
- mostre;
- DAM;
- rights/licensing;
- fotografie, audio, video, 3D.

## 11. Add-on Biblioteca

Comprende:
- catalogo;
- authority;
- copie;
- inventario;
- collocazioni;
- utenti;
- prestiti;
- prenotazioni;
- OPAC pubblico;
- ricerca/import SBN;
- Z39.50;
- UNIMARC/MARC21;
- predisposizione SRU/OAI-PMH.

## 12. Add-on Reputation & AI

Comprende:
- sorgenti web/social configurate;
- metriche;
- review analysis;
- sentiment locale;
- brand awareness;
- engagement;
- discoverability;
- content performance;
- benchmark;
- piano 30/90 giorni;
- generazione campagne;
- content calendar;
- Decision Support;
- Knowledge Assistant locale.

Le integrazioni con piattaforme devono usare API ufficiali o import autorizzati. Nessuno scraping fragile come dipendenza core.

## 13. Principi

- SaaS semplice all'ingresso.
- Dati dell'organizzazione separati per tenant.
- AI locale.
- Audit.
- Storico e versioning.
- Nessun fake integration.
- Nessun placeholder.
- Il modulo fiscale già esistente viene preservato e adattato, non riscritto senza motivo.
