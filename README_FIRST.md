# CulturaETS — Claude Development Package

## Punto di ingresso del progetto (verifica 18 settembre 2026)

Il codice applicativo è in `vendor/gazie/modules/culturets/`, non nella radice di questo pacchetto.
Non eliminare `vendor`: contiene sia il motore GAzie sia le estensioni sviluppate localmente.

- `app.php`: interfaccia e azioni del gestionale CulturaETS.
- `classes/`: servizi ETS/culturali e adattatori verso le anagrafiche, fatture e contabilità GAzie.
- `views/` e `public/`: schermate native e tema.
- `migrations/`: schema delle estensioni CulturaETS.
- `vendor/gazie/modules/contab`, `vendit`, `acquis`: motore contabile e documentale da riusare.
- `tests/`: verifiche automatiche; `STATE/`: storico delle lavorazioni, non prova di completezza del prodotto.

L'istanza di sviluppo rilevata risponde su `http://127.0.0.1:8092/modules/culturets/app.php`.
Le specifiche sottostanti descrivono il prodotto desiderato. La coda storica completa e i test
di servizio non certificano che tutti i flussi dell'interfaccia siano completi o pronti per produzione.
Vedere `STATE/RELEASE_STATUS.md` per i limiti rilevati nella revisione attuale.

Questo pacchetto contiene le decisioni di prodotto, architettura, roadmap, task atomici, criteri di accettazione, skill e meccanismi di continuità per sviluppare CulturaETS con Claude Code senza chiedere a Claude di progettare il prodotto.

## Decisione di base

La base fiscale/contabile da usare è **GAzie 9.13** (GPL-2.0), verificata come release pubblicata il 25/04/2026. Va usato come nucleo gestionale/fiscale italiano, preservando e riutilizzando ciò che è già affidabile: anagrafiche, ciclo attivo/passivo, fatture elettroniche, prima nota, cespiti, registro IVA, libro giornale, magazzino e documenti.

CulturaETS NON deve diventare “GAzie con nuove pagine”. Deve avere un nuovo flusso SaaS, una UX coerente, tenancy per organizzazione, abbonamenti, add-on e moduli culturali/ETS.

## Ordine di lettura umano

1. `CLAUDE.md`
2. `PRODUCT_SPEC.md`
3. `ARCHITECTURE.md`
4. `ROADMAP.md`
5. `TASK_QUEUE.json`

Claude non deve leggere tutto a ogni sessione. Deve usare `scripts/taskctl.py next`, leggere solo i riferimenti del task corrente e implementare.

## Avvio con Claude Code

Prompt iniziale:

`Leggi CLAUDE.md ed esegui il task corrente. Non creare piani. Continua con i task successivi finché la coda non è completa o un limite tecnico esterno interrompe la sessione.`

È disponibile anche `PROMPTS/START.md`.

## Continuità

Lo stato persistente è in `STATE/WORK_STATE.json`.

Claude deve:
- iniziare il task con `python3 scripts/taskctl.py start <ID>`;
- implementare;
- eseguire i test richiesti;
- marcare completato solo dopo test verdi con `python3 scripts/taskctl.py done <ID> --note "..."`;
- passare immediatamente al task successivo.

Il `Stop` hook opzionale impedisce a Claude Code di fermarsi volontariamente finché esistono task pendenti.

## Limiti di utilizzo / quota

Un prompt non può riavviare da solo un processo Claude dopo che la piattaforma lo ha realmente terminato per quota o indisponibilità. Il pacchetto include `scripts/claude-autopilot.sh` per Claude Code CLI: mantiene un session id, riprova sui messaggi di rate/quota limit e riprende la sessione. Il comportamento effettivo dipende dal piano, dalla CLI e dai limiti Anthropic in vigore.

Per sessioni interattive normali, alla riapertura basta lanciare Claude nella stessa cartella: `CLAUDE.md` + `STATE/WORK_STATE.json` consentono la ripresa senza nuova pianificazione.

## Fonti tecniche verificate al 09/09/2026

- GAzie: https://github.com/marcor/gazie
- Release GAzie: https://sourceforge.net/projects/gazie/files/gazie/
- RUNTS lista enti: https://servizi.lavoro.gov.it/runts/it-it/Lista-enti
- Ollama structured outputs: https://ollama.com/blog/structured-outputs
- PaddleOCR: https://github.com/PaddlePaddle/PaddleOCR
- Claude Code project memory: https://code.claude.com/docs/en/memory
- Claude Code skills: https://code.claude.com/docs/en/skills
- Claude Code hooks: https://code.claude.com/docs/en/hooks
- Claude Code CLI: https://code.claude.com/docs/en/cli-usage
