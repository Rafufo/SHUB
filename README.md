# SHUB

Gestionale per enti del Terzo Settore e organizzazioni culturali. L’applicazione Django è in `shub/`. Il motore contabile GAzie 9.13 e le estensioni PHP sono in `vendor/gazie/`. La licenza del motore è inclusa nella sua distribuzione. [Licenza GAzie](vendor/gazie/LICENSE.md)

## Avvio locale

Con Python 3.12, esegui questi comandi dalla radice del repository. Su Windows puoi usare `py -3.12` per creare l’ambiente virtuale e attivarlo con `.\.venv\Scripts\Activate.ps1`. Su macOS attivalo con `source .venv/bin/activate`.

```sh
python -m venv .venv
# Attiva l’ambiente virtuale prima di proseguire.
python -m pip install -r shub/requirements.txt
python shub/manage.py migrate
python shub/manage.py createsuperuser
python shub/manage.py runserver 127.0.0.1:8100
```

Apri [SHUB locale](http://127.0.0.1:8100/) e crea un ente. Nel menu dell’ente trovi la **Guida d’uso**. L’app di sviluppo usa SQLite per gli utenti e gli enti. Il motore contabile richiede uno schema MySQL dedicato. L’avvio del laboratorio Windows già predisposto si effettua con `scripts/start_shub_local.ps1`.

In un secondo terminale, con lo stesso ambiente e la stessa configurazione, avvia il processo che elabora documenti, sincronizzazioni e ricerche.

```sh
python shub/manage.py culture_worker --watch
```

## Configurazione del servizio

- **Contabilità.** `SHUB_ACCOUNTING_CONFIG_DIR` indica la cartella con un file `<uuid-ente>.json` per ente. I campi sono `organization` (UUID con trattini), `database` (`shub_<uuid-senza-trattini>`), `host`, `port`, `user` e `password`. Lo schema contabile deve includere l’azienda 001. Usa credenziali MySQL limitate allo schema dell’ente.
- **IA e documenti.** Imposta `SHUB_AGENT_URL` e `SHUB_AGENT_MODEL`, con `SHUB_AGENT_TOKEN` se richiesto. Le scansioni usano Poppler e Tesseract con il dizionario italiano, oppure l’OCR di Windows se Tesseract è assente. Il laboratorio Windows usa Ollama con `qwen2.5:3b` quando il modello è già installato. Per la ricerca web dei bandi e dei lead è disponibile `SHUB_BRAVE_SEARCH_KEY`.
- **Posta.** Configura la casella nella sezione **Configurazioni dell’ente**. Per il mittente condiviso usa `SHUB_PLATFORM_MAIL_HOST`, `SHUB_PLATFORM_MAIL_PORT`, `SHUB_PLATFORM_MAIL_USER`, `SHUB_PLATFORM_MAIL_PASSWORD` e `SHUB_PLATFORM_MAIL_FROM`. Imposta `SHUB_PUBLIC_ORIGIN` per i link d’invito dell’installazione.
- **Meta.** Imposta `SHUB_META_APP_ID`, `SHUB_META_APP_SECRET`, `SHUB_META_REDIRECT_URI` e, per Facebook Login for Business, `SHUB_META_LOGIN_CONFIG_ID`. Il percorso da autorizzare nell’app Meta è `/connettori/meta/ritorno/` sull’origine HTTPS usata da SHUB. Su Windows è disponibile `scripts/save_shub_meta_local.ps1`.
- **Drive, WooCommerce e WordPress.** Usa il prefisso `SHUB_SYNC_<ID>_` indicato dal profilo del connettore. Drive usa `CLIENT_ID`, `CLIENT_SECRET` e `REFRESH_TOKEN`. WooCommerce e WordPress usano `USER` e `SECRET`.
- **Produzione.** Usa `SHUB_ENV=production` con `SHUB_SECRET_KEY`, `SHUB_ALLOWED_HOSTS` e PostgreSQL configurato tramite `SHUB_DB_NAME`, `SHUB_DB_USER`, `SHUB_DB_PASSWORD`, `SHUB_DB_HOST` e `SHUB_DB_PORT`. Includi database, originali e versioni dei documenti nei backup. Per ripristinare in locale credenziali cifrate, conserva anche `shub/private/smtp.key`.

## Verifiche

```sh
python shub/manage.py check
python shub/manage.py test core
```

I test browser richiedono `shub/requirements-dev.txt` e `python -m playwright install chromium`. Esegui `python manage.py test browser_tests` da `shub/`. I test delle estensioni PHP sono in `tests/` e si avviano con `bash scripts/run_tests.sh` nell’ambiente GAzie configurato. [Servizio OCR PHP](services/ocr/README.md) · [Origine degli schemi XML fiscali](shub/finance/schema/README.md)
