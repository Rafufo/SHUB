# Collaboratori e ruoli dell'ente

Rotta: `organizations/<uuid>/collaboratori/` (`core/team_urls.py`, da includere nella root). Vista `core/team.py`, form `core/team_forms.py`, template `core/team.html`.

## Cosa fa
- Elenca le appartenenze dell'ente: nome utente, nome completo se presente, ruolo (Responsabile / Operatore / Lettore).
- Responsabile: vede anche appartenenze sospese e account disattivati, lo stato e lo storico delle ultime 50 operazioni sul team.
- Operatore e lettore: consultano solo i collaboratori attivi, senza comandi né storico.
- Solo il responsabile attivo può:
  - aggiungere un account **già esistente** indicando il nome utente esatto;
  - cambiare ruolo;
  - sospendere (disattivare) e riattivare un'appartenenza, con casella di conferma obbligatoria.

## Regole
- Isolamento per ente: `session_required` + `membership_for` prima di leggere o scrivere; i bersagli sono cercati solo tra le appartenenze dell'ente (altrimenti 404).
- Ogni mutazione avviene in transazione con lock sulla `Organization`; il modulo porta un digest SHA-256 dello stato del team (id, utente, ruolo, attivo, `user.is_active`) ricontrollato sotto lock: modulo obsoleto → 409.
- L'ente conserva sempre almeno un responsabile attivo con account attivo: bloccati declassamento e sospensione dell'ultimo (anche su se stessi). Con un altro responsabile attivo l'autodeclassamento è ammesso.
- Non diventano responsabili né vengono riattivati account disattivati sulla piattaforma; un'appartenenza sospesa va riattivata prima di cambiarne il ruolo.
- Aggiunta: account inesistente, disattivato, con password inutilizzabile (account di servizio), staff o superuser producono lo stesso messaggio generico, senza rivelare quale caso ricorra. Duplicati bloccati (vincolo `unique_organization_member` più controllo applicativo); un'appartenenza sospesa si recupera con «Riattiva».
- CSRF, `never_cache`, PRG con `?esito=`.

## Storico
`AuditEvent` con `action` = `team.add|role|deactivate|reactivate` e `target` = `member:<id> user:<id> <prima>><dopo>`. Lo storico è limitato: non registra motivazioni (lo schema non ha un campo dedicato e non è stato modificato).

## Fuori perimetro (voluto)
Nessuna creazione o cancellazione di account, nessuna cancellazione di appartenenze, nessun reset password, nessun invito o email, nessuna ricerca o elenco degli utenti della piattaforma, nessuna esposizione di email, flag staff/superuser o dati di altri enti.

## Test
- `core/test_team.py` (ROOT_URLCONF=`core.team_urls`): anonimi, non membri/cross-ente, owner/editor/viewer, CSRF, account non disponibili, duplicati, ultimo responsabile, autodeclassamento, account disattivati, digest obsoleto, audit.
- `team_acceptance.py`: Playwright su dati Django temporanei con sessione di test; aggiunta, cambio ruolo, sospensione/riattivazione, blocco ultimo responsabile, desktop e mobile, vista operatore senza comandi.
