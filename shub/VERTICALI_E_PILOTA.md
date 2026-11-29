# Verticali e pilota locale

I moduli **Patrimonio** e **Incarichi PA** si aprono dalla scrivania dell’organizzazione. I due percorsi hanno configurazioni proprie. Il portale culturale può essere attivato per una cooperativa, un ETS o un altro cliente senza installare un secondo CMS.

## Patrimonio e portale

- Il catalogo usa schede per biblioteca, antiquarium, archivio, fotografia, patrimonio immateriale, luoghi e media. I profili locali delle schede sono versionati. In biblioteca si registrano gli esemplari, i prestiti e i rientri. L’archivio verifica la gerarchia tra fondi, serie, fascicoli e documenti.
- Le schede partono come bozze. L’operatore prepara un’edizione e il responsabile la pubblica. Una bozza successiva lascia accessibile l’edizione pubblicata. Il portale legge la versione approvata ed esclude collocazioni interne, note riservate e file master.
- Il pubblico consulta le collezioni, i percorsi ordinati, le audioguide con trascrizione e i QR delle schede. La sede decide quali derivati JPEG/PNG e MP3/Ogg/WAV rendere disponibili. Alla scadenza dei diritti o al ritiro, la scheda e i media vengono rimossi dal portale.
- Il personale può scaricare il modello CSV, verificare l’anteprima e importare fino a 250 bozze per lotto. Enti diversi mantengono cataloghi e media propri. I profili locali possono essere mappati agli standard di settore a partire dai tracciati ufficiali.

## Incarichi PA

Lo spazio PA si attiva con codice IPA e ufficio. Il registro gestisce gli incarichi di consulenza e collaborazione esterni nel perimetro dell’art. 15. L’ufficio prepara il fascicolo dai dati registrati, usa allegati verificati per la pubblicazione e scarica i dati riservati per la compilazione assistita in PerlaPA. La revisione registra ricevuta, protocollo e pagina pubblicata. Il prospetto evidenzia l’assenza dei riscontri richiesti prima di liquidare un incarico oneroso. Gli invii e le pubblicazioni ufficiali sono eseguiti dagli operatori abilitati. [ANAC, pubblicazione e PerlaPA](https://www.anticorruzione.it/documents/91439/5b5f342c-9896-7d8e-4746-773f94fa36f7)

## Backup e ripristino

In locale, `python shub/manage.py pilot_snapshot create PERCORSO.zip` registra lo snapshot del Core, i database GAzie collegati e i documenti referenziati. L’archivio contiene dati dell’ente e va custodito come l’originale. Le credenziali dei database restano nei file di configurazione locali.

`pilot_snapshot verify PERCORSO.zip` ricontrolla tutte le impronte. `pilot_snapshot restore-test PERCORSO.zip` verifica SQLite e ripristina GAzie in schemi di prova con credenziali temporanee. Per i dump PostgreSQL il comando verifica il contenuto dell’archivio. `python scripts/test_pilot_postgres.py` applica le migrazioni, collauda il Core e verifica un ripristino effettivo PostgreSQL in un cluster locale temporaneo.

Collaudo concluso con 193 test integrati su SQLite con GAzie e browser e 184 test su PostgreSQL, con ripristino in un database indipendente. Le due nuove aree si aprono sul server locale da desktop e mobile. La pubblicazione e la consultazione anonima sono state provate con contenuti sintetici.

Il passaggio successivo al pilota richiede gli export reali delle collezioni, un ambiente di staging e le prove di distribuzione su Windows e macOS. Il server attivo su Windows resta il laboratorio locale. Le integrazioni PerlaPA, Libib, WordPress e WooCommerce richiedono i canali e le credenziali autorizzati.
