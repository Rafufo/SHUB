Leggi `CLAUDE.md`. Non creare o proporre piani: il piano è già in `ROADMAP.md` e `TASK_QUEUE.json`.

Avvia subito il loop operativo:
1. `python3 scripts/taskctl.py next`
2. leggi solo i `refs` del task corrente;
3. implementa;
4. testa;
5. marca DONE soltanto con test verdi;
6. passa al task successivo.

Continua autonomamente finché `taskctl.py next` restituisce `ALL_DONE` o un limite tecnico esterno rende impossibile proseguire. Non chiedermi se vuoi continuare.
