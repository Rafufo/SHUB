# Setup Claude Code

1. Copiare l'intero contenuto del pacchetto nella root del repository di lavoro CulturaETS.
2. Clonare/posizionare GAzie 9.13 secondo il task `P000`.
3. Rendere eseguibili:
   - `.claude/hooks/continue-until-done.sh`
   - `scripts/claude-autopilot.sh`
   - `scripts/taskctl.py`
4. Verificare che `python3` sia disponibile.
5. `jq` è consigliato per hook/autopilot.
6. Avviare Claude Code nella root.
7. Inviare il testo di `PROMPTS/START.md`.

## Modalità consigliata

Per sviluppo interattivo:
`claude`

Poi incollare `PROMPTS/START.md`.

Per wrapper non interattivo opzionale:
`bash scripts/claude-autopilot.sh`

Nota: Claude Code `-p`/Agent SDK può avere un regime di crediti/limiti diverso dalle sessioni interattive del piano. Il wrapper non può conoscere con certezza l'istante di reset; riprova a intervallo configurabile (`CLAUDE_RETRY_SECONDS`, default 900 secondi).

## Stop hook

`.claude/settings.json` attiva un Stop hook deterministico:
- se task queue completata: lascia terminare;
- se task pendenti: chiede a Claude di continuare.

Se si desidera disattivarlo temporaneamente, rinominare `.claude/settings.json` o rimuovere il blocco `Stop`.
