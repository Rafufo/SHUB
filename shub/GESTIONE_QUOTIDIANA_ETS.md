# Gestione quotidiana dell’ente

Apri **Gestione ente** dalla scrivania. Il libro soci usa le anagrafiche delle quote GAzie. I movimenti economici di corsi e donazioni in natura vengono scritti in prima nota GAzie.

| Percorso | Operazioni disponibili |
|---|---|
| Libro soci | Domande, delibere motivate, comunicazione, riesame, cessazioni e nuove ammissioni con storico. Esportazione CSV. L’assegnazione delle quote usa il periodo di iscrizione valido alla data di riferimento e conserva le quote già attribuite. |
| Assemblee | Convocazione, elettorato calcolato dal libro soci, presenze, deleghe, quorum e computo delle votazioni. Verbale numerato, stampabile, con impronta e collegamento all’originale firmato. Il percorso usa un voto per socio e registra le soglie previste dallo statuto. |
| Organi e cariche | Libri separati per amministrazione, controllo e altri organi statutari. Mandati con decorrenza, termine, cessazione e atto collegato. Le riunioni ricavano dai mandati gli aventi diritto, quindi numerano e rendono esportabili i verbali e le delibere. |
| Variazioni RUNTS | Dati della carica esportabili, collegamento all’atto, scadenza in agenda, trasmissione assistita e riscontri con storico. Per le nomine degli amministratori soggette a iscrizione la data parte dalla notizia della nomina. |
| Volontari | Programmazione sul registro esistente, verifica della copertura assicurativa e degli orari sovrapposti, registrazione dell’esito e dei minuti effettivi. |
| Personale | Registro dei contratti sottoscritti, presenze, ferie, permessi, assenze, rettifiche con storico e CSV mensile per le paghe. |
| Corsi | Annullamento senza incasso e nota di credito se necessaria. Con incasso ordinario parziale o integrale, l’operatore registra il rimborso effettivo e GAzie crea nota di credito, uscita di tesoreria e chiusura della partita. Per note di credito già emesse separatamente si verifica la partita. |
| Donazioni in natura | Beni, destinazione, valutazione, dichiarazione del donatore e perizia quando richiesta. Attestazione stampabile e scrittura GAzie di competenza, oppure associazione di una scrittura esistente. Storno per le scritture generate dal modulo. |
| Agenda e accessi | Assemblee, turni, scadenze dei contratti e attività ricorrenti in agenda. Promemoria in scrivania e inviti revocabili a uso singolo. Il responsabile condivide il link con il destinatario. |

La pubblicazione dei verbali, le firme, le comunicazioni e l’esecuzione del rimborso restano operazioni dell’ente. I turni e le presenze producono dati operativi per chi elabora le paghe. Il libro soci e quello delle assemblee seguono il percorso associativo ordinario, con regole di convocazione dichiarate. Quorum, ammissioni, voti e deleghe vanno applicati secondo lo statuto. [Codice del Terzo settore, artt. 15, 23–25](https://www.lavoro.gov.it/documenti-e-norme/normative/Documents/2017/Decreto-legislativo-03072017-n-117-Codice-del-Terzo-settore.pdf)

In **Gestione ente → Organi e cariche**, registra l’organo e collega ogni nomina o cessazione a una delibera approvata del libro sociale o all’atto esterno. Le sedute degli organi usano la presenza diretta e un voto per titolare abilitato. Le regole statutarie particolari, comprese proroghe e voto ponderato, richiedono una gestione dedicata.

Quando la delibera riguarda il bilancio, scegli il PDF preparato in SHUB nella votazione. Il verbale conserva l’impronta del documento votato. Nel fascicolo annuale **Usa la delibera del libro sociale** genera l’estratto PDF dalla votazione approvata sullo stesso documento.

Per le variazioni soggette a comunicazione, il responsabile conferma l’applicabilità e raccoglie dati, atto e riscontri nel fascicolo. La scadenza ordinaria è calcolata a trenta giorni dalla notizia della nomina per gli amministratori e dalla modifica per le altre variazioni registrate. Firma e invio si effettuano sul portale RUNTS, che rilascia i riscontri da associare alla pratica. [Codice del Terzo settore, artt. 26 e 48](https://www.lavoro.gov.it/documenti-e-norme/normative/Documents/2017/Decreto-legislativo-03072017-n-117-Codice-del-Terzo-settore.pdf) · [Manuale ufficiale RUNTS](https://servizi.lavoro.gov.it/Runts/Manuali/ManualeRUNTS.pdf)

Le valutazioni delle liberalità in natura usano i valori documentati dal donatore. Il modulo controlla presenza e data della perizia sul percorso che la richiede. [Decreto 28 novembre 2019 sulle erogazioni liberali in natura](https://www.gazzettaufficiale.it/eli/id/2020/01/30/20A00570/SG)

## Installazione e collaudo locale

- `python shub/manage.py setup_organization_operations` installa tabelle e causali nelle aziende già collegate al laboratorio GAzie. Le nuove aziende le ricevono all’attivazione.
- `python shub/manage.py migrate` applica `0027_organization_operations`, `0030_governance_organs` e `0031_annual_book_resolution` all’archivio applicativo.
- `python shub/manage.py test core operations_acceptance` collauda flussi amministrativi, scritture e storni su aziende GAzie temporanee, permessi e navigazione browser.
