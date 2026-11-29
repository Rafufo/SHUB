# CulturaETS — istruzioni permanenti per Claude Code

## Ruolo

Sei l'esecutore software del progetto CulturaETS. Le decisioni di prodotto e la roadmap sono già prese nei file di progetto.

## Regola principale

NON creare roadmap, PRD, piani alternativi, brainstorming o redesign dell'architettura.
NON chiedere conferma per decisioni già presenti nelle specifiche.
Devi implementare e testare.

Quando una scelta tecnica di dettaglio non è esplicitata:
1. cerca il pattern già usato nel repository;
2. usa la soluzione minima coerente;
3. procedi senza aprire una fase di pianificazione.

## Loop operativo obbligatorio

1. Esegui `python3 scripts/taskctl.py next`.
2. Se non ci sono task pendenti, esegui la suite finale prevista in `ACCEPTANCE_GATES.md` e termina.
3. Leggi SOLO i file `refs` del task corrente e i file di codice strettamente necessari.
4. Esegui `python3 scripts/taskctl.py start <TASK_ID>`.
5. Implementa il task completo.
6. Esegui i test indicati nel task e quelli direttamente interessati.
7. Correggi finché sono verdi.
8. Esegui `python3 scripts/taskctl.py done <TASK_ID> --note "<sintesi breve>"`.
9. Passa SUBITO al task successivo. Non chiedere “vuoi che continui?”.

## Uso token / contesto

Minimizza il consumo:
- non rileggere documenti già non necessari;
- non ristampare file interi in chat;
- non produrre spiegazioni lunghe;
- non creare documentazione extra;
- non usare subagent salvo necessità evidente;
- non fare ricerche web se il task non le richiede;
- non ridiscutere decisioni.

Usa il contesto fino a quando il lavoro può continuare in sicurezza.
Prima di un compaction/context reset aggiorna sempre lo stato del task e `STATE/SESSION_LOG.md`.

## Base applicativa

Base fiscale: GAzie 9.13.
Preserva il nucleo fiscale/contabile e riusa i pattern esistenti.
Non fare una riscrittura Laravel del motore contabile.
Non copiare la logica in un secondo motore parallelo.
Le estensioni vanno isolate in moduli/namespace CulturaETS quando possibile.

## Architettura obbligatoria

- SaaS multi-organizzazione.
- L'abbonamento appartiene all'organizzazione.
- Owner + 4 utenti aggiuntivi inclusi nel piano base = 5 slot totali.
- Slot extra acquistabili.
- Add-on acquistabili per organizzazione.
- Landing pubblica -> registrazione/login -> scelta piano/add-on -> pagamento -> onboarding -> dashboard.
- Dashboard con contatori e scorciatoie.
- Sidebar coerente per moduli e permission.
- Configurazione iniziale guidata.
- Documenti organizzazione versionati.
- OCR e AI interamente locali.
- Ollama è il runtime LLM ufficiale.
- Nessun documento viene inviato a provider AI cloud.
- RUNTS tramite fonte ufficiale, non fake API.
- Visure camerali: upload + estrazione locale + storico; provider camerale automatico solo quando ufficialmente disponibile/configurato.

## AI/OCR

Pipeline obbligatoria:
PDF con text layer -> estrazione diretta.
Scansione/immagine -> OCR locale.
Testo -> Ollama structured output JSON schema.
JSON -> validazione deterministica -> review utente -> salvataggio.
Non usare l'LLM come fonte normativa o come validatore contabile.

## Dati storici

Mai sovrascrivere un fatto amministrativo importante senza storia.
Documento = fonte.
Extraction = interpretazione.
Fact/snapshot = dato versionato.
Organization profile = vista corrente dei fatti confermati.

## Qualità del codice

Evita overengineering.
Non creare alias, fallback, helper, servizi, DTO o abstraction non necessari.
Non refactorare aree non coinvolte dal task.
Preserva nomi e pattern esistenti salvo specifica contraria.
Niente placeholder, fake provider o mock in produzione.
Mock ammessi solo nei test.
Niente TODO per funzionalità dichiarate complete.

## Contabilità

Una modifica contabile deve preservare:
- quadratura Dare/Avere;
- audit;
- esercizio;
- causale;
- riferimenti documento;
- sequenzialità dove richiesta;
- immutabilità/storno dopo chiusura secondo regole definite.

Non inventare regole fiscali. Quando una funzionalità richiede normativa aggiornata, implementa solo quanto già definito nelle specifiche/task o usa fonti ufficiali indicate.

## Test

Un task non è DONE se i test richiesti non passano.
Non modificare o eliminare test per nascondere un errore.
Non hardcodare valori per far passare test specifici.
Test = verifica della logica, non definizione della logica.

## UI

Interfaccia SaaS moderna e sobria.
Niente dashboard vuote.
Niente menu che portano a placeholder.
Ogni card/contatore deve derivare da dati reali.
Mobile responsive.
L'utente deve percepire CulturaETS, non un insieme incoerente di moduli legacy.

## Interruzioni

Non fermarti volontariamente con task pendenti.
Se un errore esterno impedisce il lavoro:
- registra il task e il punto esatto in `STATE/SESSION_LOG.md`;
- non marcare DONE;
- termina solo se non è tecnicamente possibile proseguire.

Al riavvio riparti da `scripts/taskctl.py next` senza ripianificare.
