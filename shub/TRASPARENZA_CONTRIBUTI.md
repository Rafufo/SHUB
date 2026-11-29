# Trasparenza dei contributi pubblici

Modulo Django disponibile in `/organizations/<id>/trasparenza/`, collegato dalla scrivania ETS, da Contributi per progetto e dal rendiconto per cassa.

## Flusso operativo

1. Scegli l'anno di effettiva percezione. Gli incassi del registro contributi GAzie compaiono automaticamente con data, importo, progetto, atto e prima nota.
2. Verifica la natura del beneficio e l'erogante; completa il codice fiscale e la causale pubblica. La stessa verifica può essere associata agli altri incassi ancora non classificati dello stesso contributo nell'annualità, senza sovrascrivere verifiche precedenti o includere storni.
3. Gli accrediti già collegati al modulo Cinque per mille sono esclusi automaticamente solo se data, importo, movimento e assenza di storno sono coerenti. Per le altre esclusioni occorre una motivazione interna.
4. Integra eventuali benefici in natura con valore e riferimento di valutazione dell'amministrazione, oppure incassi registrati fuori dal registro contributi. Le integrazioni non generano scritture contabili: verificare che non duplichino gli incassi importati.
5. Dopo la chiusura dell'anno, completa le verifiche e conferma ambito e completezza. Il sistema conserva una versione annuale con HTML autonomo e CSV degli stessi dati pubblici. L'anteprima dell'anno corrente resta marcata BOZZA.
6. Pubblica sul sito o portale liberamente accessibile e registra data e URL della versione effettivamente pubblicata. SHUB non pubblica né verifica l'accessibilità remota dell'URL: la registrazione è un'attestazione del responsabile.

## Ambito e regole

Prospetto per i soggetti del comma 125 dell'art.1 L.124/2017: soglia complessiva annua di almeno 10.000 euro, criterio di percezione, termine ordinario 30 giugno dell'anno successivo. Comprende benefici in denaro e in natura. Esclude benefici generali, cinque per mille, corrispettivi, retribuzioni, restituzioni e soggetti eroganti privati fuori dal perimetro normativo. Non applica il diverso regime del comma 125-bis per imprese/cooperative; non sostituisce il dettaglio degli aiuti RNA con la dichiarazione di rinvio al registro.

Fonte: [Circolare MLPS 6 del 25 giugno 2021](https://www.lavoro.gov.it/documenti-e-norme/normative/Documents/2021/Circolare-ministeriale-6-del-25062021.pdf), letta insieme all'art.1 commi 125–129 della L.124/2017 come modificati dall'art.35 DL34/2019.

## Integrità e accesso

- Il ponte PHP `public_support` è in sola lettura e rispetta il collegamento contabile dell'organizzazione.
- Importi e date degli incassi nativi non sono editabili nel prospetto.
- Storni, modifiche e scomparsa degli incassi richiedono una nuova verifica; lo storno non elimina automaticamente la percezione originaria.
- Una impronta dell'incasso protegge la verifica; una impronta dell'intero prospetto collega ogni versione alle origini. Un invio da una pagina non aggiornata viene rifiutato.
- Le versioni archiviate restano scaricabili anche senza disponibilità del motore contabile. Le nuove classificazioni non alterano i file già conservati.
- Il responsabile modifica, prepara e registra pubblicazioni. Gli altri membri attivi consultano. Tutte le operazioni sono circoscritte all'organizzazione, con CSRF e audit delle modifiche.
- L'HTML esportato non include benefici esclusi, motivazioni interne o riferimenti tecnici alla prima nota. Il CSV neutralizza le formule nei campi testuali.
- La verifica del codice fiscale controlla il formato, non l'esistenza del soggetto presso l'Agenzia delle Entrate.

## Verifica del 14 novembre 2026

- Migrazione `0017_public_support` applicata; `manage.py check` e lint PHP superati.
- 15 test del modulo: soglia 9.999,99/10.000,00; integrazioni; esclusione del cinque per mille; storni; dati cambiati o mancanti; versioni e pubblicazioni; permessi e CSRF; esportazioni; associazione di più incassi.
- Suite `manage.py test core ledger_acceptance browser_tests`: 71 test superati.
- Lettura del database locale: 10 incassi nel 2026; nessuna modifica ai dati contabili per il collaudo.
- Browser locale: navigazione dal rendiconto, elenco incassi, verifica nativa, integrazione, download bozza, viewport desktop/mobile. Script `.dev/transparency-browser.py`.

Il modulo importa automaticamente il registro contributi, non ogni movimento bancario o donazione eventualmente contabilizzato altrove. Per dichiarare completa l'annualità serve la verifica delle altre fonti e delle utilità in natura.
