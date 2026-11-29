# Timesheet e costo del personale nei progetti

15 novembre 2026. **Timesheet** collega le ore effettivamente lavorate al prospetto del personale già contabilizzato in GAzie. Produce quote analitiche nei progetti, senza nuove prime note, debiti o pagamenti.

## Percorso

1. Contabilizza il prospetto del personale e definisci progetti/voci di budget.
2. Apri la scheda persona/mese scegliendo prospetto, base mensile in ore:minuti e criterio verificato rispetto alla convenzione. Una sola scheda per codice fiscale e mese nell'ente.
3. Registra giorno, intervallo, attività, voce di progetto e copertura. Le altre attività dell'ente si registrano senza progetto. La ripetizione per giorni della settimana inserisce tutto il gruppo oppure niente in caso di conflitto.
4. Completa l'intera base oraria, comprese le ore fuori progetto, e invia per approvazione. Le ore non possono sovrapporsi, essere future, superare la base o ricadere fuori dal mese/progetto.
5. Il responsabile approva: il sistema rilegge il costo GAzie e verifica budget, concessione, eventuale requisito di saldo e conflitti con il cinque per mille. Genera insieme tutte le quote e una versione stampabile. Se una quota non passa i controlli, nessuna quota viene salvata.
6. Il progetto mostra importo, ore, criterio, fonte contabile e versione della scheda. Ore ancora da approvare impediscono la verifica finale del progetto.

## Calcolo e rettifiche

Il costo è il lordo più gli oneri ente della persona nel prospetto scelto. Le quote sono proporzionali ai minuti per voce/copertura rispetto alla base dichiarata. Centesimi interi e resti maggiori distribuiscono l'arrotondamento: quote di progetto più quota fuori progetto coincidono con il costo totale. Il costo orario a sei decimali è informativo; non viene usato come valore arrotondato per calcolare le quote.

Quote manuali e da ore sono alternative per la stessa fonte. Prima di aprire una scheda si ritirano le quote manuali; finché la scheda è attiva la fonte non può riceverne altre. L'annullamento è possibile solo in bozza; riaprire una scheda annullata richiede il ritiro delle eventuali quote manuali successive.

La riapertura motivata ritira tutte le quote della scheda e conserva le versioni precedenti. Se i progetti sono già verificati, occorre riaprirli prima. Una quota da timesheet non può essere ritirata separatamente dal progetto. Un prospetto stornato o cambiato viene segnalato; dopo la riapertura si può collegare un prospetto sostitutivo della stessa persona/mese mantenendo le ore, poi inviare e approvare nuovamente.

Le versioni approvate conservano attività, criterio, costo, riparto, autore e data; il download verifica l'impronta SHA-256 dell'HTML. Restano fotografie storiche anche quando la fonte cambia. Azioni con audit, revisioni contro richieste obsolete e isolamento per ente. Owner/editor compilano e inviano; solo owner approva, riapre o annulla; viewer consulta. Non è obbligatoria la separazione fra compilatore e approvatore.

## Perimetro

Riparto del costo effettivo mensile, non calcolo paghe, cartellino contrattuale o motore di tariffe standard dei bandi. Base oraria e criterio vanno verificati per la convenzione applicabile. Non gestisce maggiorazioni, ferie/assenze, straordinari, firme del lavoratore o invii al finanziatore. Componenti dello stesso mese in prospetti distinti non vengono aggregate automaticamente: la scheda usa un solo prospetto per persona/mese.

Il controllo con il cinque per mille mantiene l'esclusione prudenziale dell'intera fonte descritta in [Progetti e rendiconti](PROGETTI_RENDICONTI.md): le basi di cassa e competenza non sono ancora unificate.

## Verifica

Migrazione `0022`; nessuna nuova tabella finanziaria GAzie.

```powershell
.dev/shub-venv/Scripts/python.exe shub/manage.py migrate
.dev/shub-venv/Scripts/python.exe shub/manage.py test core.test_timesheets timesheet_acceptance
```

14 prove dedicate superate: riparto/arrotondamenti, sovrapposizioni/ripetizione atomica, rollback di tutte le quote, budget/concessioni/saldo, esclusione cinque per mille, quote manuali, rettifiche/versioni, sostituzione fonte, ruoli/CSRF/isolamento e revisioni. GAzie: assenza di nuove prime note e invalidazione dopo uno storno reale. Browser: apertura, ore, invio, approvazione, download e rendiconto del progetto, anche a larghezza mobile. Dati esclusivamente in enti temporanei. Evidenze: `.dev/timesheets-targeted.log` e `.dev/timesheet-approved.png`.

Verifica dell'app avviata: `.dev/timesheets-smoke.py`, sessione temporanea e sola lettura dei dati dell'ente, percorso scrivania → Timesheet, catalogo GAzie e larghezza mobile; screenshot `.dev/timesheets-live.png`. Durante la regressione sono stati corretti un test della trasparenza con orologi incoerenti e una sovrapposizione delle azioni di salvataggio/revisione nell'archivio. I 16 test specifici di quelle aree sono passati (`.dev/timesheets-regression-fixes.log`).

Regressione finale: **134 test superati** in 240,776 secondi nella suite `core ledger_acceptance browser_tests volunteer_acceptance personnel_acceptance project_acceptance timesheet_acceptance`; log `.dev/timesheets-regression.log`. Migrazioni coerenti e controlli Django senza problemi. Questo esito riguarda il frontend esistente prima del rifacimento affidato a Claude, che richiederà un collaudo di integrazione proprio.
