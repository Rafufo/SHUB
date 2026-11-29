# Incarico di sviluppo: collaboratori e ruoli dell'ente

Richiesta esplicita dell'utente a Codex: assegnare a Claude task di sviluppo. Implementa questo modulo completo, senza fermarti a proporre un piano. Codex lavora contemporaneamente all'agenda unica. La grafica già rifatta va conservata.

Progetto nella radice del repository.

## Funzioni e controlli

Gestione team per ogni organizzazione usando gli esistenti Organization, Membership, AuditEvent e utenti Django. Pagina con appartenenze, ruoli, stato attivo/disattivo. Solo owner può aggiungere un account GIÀ ESISTENTE tramite username esatto, cambiare ruolo, disattivare e riattivare appartenenze. Editor/viewer possono consultare il team dell'ente, senza dati sensibili inutili. Un ente deve conservare almeno un owner attivo: bloccare anche l'autodeclassamento/autodisattivazione quando è l'ultimo. Nessuna cancellazione di account, password o appartenenze storiche. Nessuna email, invito esterno, creazione/reset password o acquisizione di altri account: documentare questo perimetro.

Membership e utenti inattivi non possono essere scelti come nuovi responsabili. Evita duplicati (vincolo già presente); riattivazione esplicita con motivazione. Isola ogni lettura e scrittura per ente PRIMA di usare i dati richiesti. Usa CSRF, no-cache, session_required/membership_for. Transazione con lock Organization per tutte le mutazioni. Proteggi da moduli obsoleti: digest deterministico dello stato corrente del team (include role/active e user.is_active), controllato sotto lock. Salva audit con operazione e target; motivazioni e valori prima/dopo devono essere registrabili senza aggiungere modelli o cambiare schema: se necessario usa un nuovo file di modello SOLO dopo aver coordinato con Codex, non alterare il modello AuditEvent per iniziativa. È accettabile usare AuditEvent per operazione/target e mostrare il suo storico, senza fingere che contenga motivazioni non persistite: in tal caso evita campi motivo inutili e dichiara lo storico limitato.

Non mostrare una lista di tutti gli utenti della piattaforma né consentire ricerche generiche. Aggiunta solo per username esatto noto al responsabile. Non rivelare email, superuser/staff o dati di altre organizzazioni. Non esporre account di servizio con password inutilizzabile. Visualizza nome account e ruolo senza inventare invii o conferme d'identità.

## File di tua competenza esclusiva

- shub/core/team.py e, se utile, team_forms.py
- shub/core/team_urls.py: urlpatterns autonomi, con percorso organizations/<uuid:organization_id>/collaboratori/, pronti per include dalla root
- shub/core/test_team.py: test con override ROOT_URLCONF=core.team_urls
- shub/team_acceptance.py: browser su dati Django temporanei, nessun GAzie necessario
- shub/core/templates/core/team.html: usa workspace.css e _sidebar.html già esistenti; active='team'. Non modificare CSS condiviso.
- shub/TEAM_COLLABORATORI.md e .dev/claude-team-result.md

Non modificare modelli, migrazioni, config/urls.py, _sidebar.html, workspace.html/js/css, file agenda, contabilità, test altrui o documenti di stato condivisi. Codex integrerà la rotta e i link dopo consegna. Non modificare dati dell'ente reale né configurazioni/credenziali. Non accedere a .dev/fiscal-lab/*.json. Test solo su database di test Django; non creare utenti di prova sul database reale.

## Test e consegna

Verifica owner/editor/viewer, anonimi, CSRF, tentativi cross-ente, appartenenze e utenti disattivati, duplicati, ultimo owner, autodeclassamento con altro owner presente, digest obsoleto e audit. Nel browser verifica aggiunta account precreato nel test, cambio ruolo, disattivazione/riattivazione e blocco ultimo owner, desktop e mobile. Usa root URLconf di test che include anche le rotte correnti o sessione Django temporanea; non modificare config/urls.py per eseguire i test. Python: .dev/shub-venv/Scripts/python.exe.

Scrivi un breve avanzamento nel rapporto .dev/claude-team-result.md e a fine lavoro elenca file, esiti reali e limiti. Non avviare altri task della vecchia coda CLAUDE.md: questo incarico esplicito ha priorità.
