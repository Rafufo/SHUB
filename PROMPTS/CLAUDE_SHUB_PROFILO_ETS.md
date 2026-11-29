# Consegna: frontend profilo ETS e adempimenti (18 novembre 2026)

**ANNULLATA, NON INVIATA.** L'utente ha chiesto di non usare più Claude. Backend, frontend e verifiche di questo modulo sono svolti da Codex; questa bozza non è una consegna attiva.

L'utente ha chiesto di proseguire lo sviluppo e ha già autorizzato la delega a Claude. Codex sta realizzando backend e regole. Questa consegna sostituisce la vecchia coda di lavoro: non riprendere altri moduli.

Root del repository.

## File di tua proprietà

- `shub/core/templates/core/ets_profile.html` (nuovo)
- `shub/core/static/core/ets_profile.css` (facoltativo, nuovo)
- `.dev/claude-ets-profile-result.md` (consegna)

Non modificare altri file. Non usare dati operativi né cambiare database/server. Non fare commit. Puoi leggere codice e template, in particolare team.html, agenda.html e workspace.css. Conserva il design già creato in base alla slide 2. Codex implementa e testa backend, navigazione e browser.

## Pagina e contratto

URL `/organizations/<uuid>/profilo-ets/?year=2026`, contesto:

- `org`, `owner` boolean, `year`, `years` lista di interi; GET form selezione anno.
- `profile`: oggetto ETSProfileVersion oppure None; `.revision`, `.created_at`, `.author`, `.payload` JSON.
- `revision`: stringa token corrente, da includere in ogni POST hidden.
- `profile_form`: Django form con `.as_p` ma preferisci campi raggruppati. Codex lo scrive in `core/ets_profile_forms.py`: attendi che esista, poi leggi i campi. Salva con action=profile, CSRF. Solo owner vede i POST.
- `profile_groups`: lista di dict {title, fields: lista BoundField}; usa questa per organizzare la compilazione in blocchi leggibili senza duplicare la conoscenza dei campi.
- `facts`: lista di tuple (label,value) in testo leggibile per la sintesi del profilo, visibile a tutti.
- `checks`: lista dict con `code`, `title`, `status` ('required','review','not_required','info'), `status_label`, `reason`, `due` date o None, `source_title`, `source_url`, `action_url` interno o '', `action_label`, `completion` testo o '', `can_record` bool, `can_withdraw` bool. Le verifiche vanno visualizzate come percorso leggibile, non griglia di form. Scadenze senza data: 'Nessuna data automatica'. Non suggerire obblighi inesistenti né che il software invia ai portali.
- `evidence_form`: Django form con campi `performed_on`,`reference`,`public_url`,`document`,`confirmed`. Registrazione esterna opzionale, action=evidence, code hidden, revision hidden. Una sezione details per ogni check can_record, con CSRF; evita ID duplicati: meglio un unico form condiviso in fondo con select code tra `recordable_checks` (lista check). Non duplicare gli ID dei Django form.
- Ritiro attestazione per check can_withdraw: POST action=withdraw, code, revision, reason obbligatoria max1000, CSRF.
- `history`: versioni profilo recenti ciascuna con `.revision`, `.created_at`, `.author`, `.payload.reason`; `history_rows`: lista dict {version, facts} per consultare i dati passati in details.
- `events`: elenco di riscontri con `.action` record/withdraw, `.code`, `.performed_on`, `.reference`, `.public_url`, `.author`, `.created_at`, `.reason`, `.profile.revision`. Accessibili a tutti i membri; se serve `.get_action_display` non disponibile.
- `error`, `done` messaggi; gli errori dei form devono restare visibili. `bound_action` stringa: profile/evidence/withdraw/''.
- `rules_version` stringa, `scope_note` testo, `counts` dict required/review/completed.

Header e sidebar con active='ets'. Link agenda. Stato vuoto utile: invita a configurare profilo, non mostra falso 'tutto in regola'. Soglie e motivazioni fornite dal backend, non inventare testi normativi o valori. Owner modifica; editor/viewer consultano. Mobile 390px senza overflow, label esplicite e dettagli progressivi. Non usare dipendenze esterne né emoji decorative. Form in pagina o details, nessuna modale necessaria.

Consegna in `.dev/claude-ets-profile-result.md`: file e verifiche realmente eseguite. Se il backend non è ancora pronto, finisci il template dal contratto e segnala limiti; Codex verifica poi il percorso integrato.
