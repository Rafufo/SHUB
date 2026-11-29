"""Bind a NEW training organization to a dedicated loopback GAzie install only."""
import json
import secrets
from pathlib import Path
import pymysql
from django.conf import settings
from django.contrib.auth import get_user_model
from django.core.management.base import BaseCommand, CommandError
from django.db import transaction
from core.finance import LAB_ISSUER, LAB_NAME
from core.models import Organization, Membership


class Command(BaseCommand):
    help = 'Configura il laboratorio locale isolato, senza toccare le aziende GAzie esistenti.'

    def add_arguments(self, parser):
        parser.add_argument('--owner', required=True)

    def handle(self, *args, **opts):
        if not settings.DEBUG:
            raise CommandError('Disponibile solo in sviluppo.')
        root = settings.BASE_DIR.parent / '.dev' / 'fiscal-lab'
        cfg = root / 'connection.json'
        if cfg.exists():
            raise CommandError('Laboratorio già configurato: nessuna modifica.')
        user = get_user_model().objects.get(username=opts['owner'])
        with pymysql.connect(host='127.0.0.1', port=3317, user='root', database='gazie', autocommit=True) as db, db.cursor() as c:
            c.execute('SELECT @@datadir, @@port')
            actual, port = c.fetchone()
            if Path(actual).resolve() != (root / 'mysql').resolve() or port != 3317:
                raise CommandError('Istanza diversa dal laboratorio dedicato.')
            for table in ['tesdoc','rigdoc','tesmov','rigmoi','rigmoc','paymov','expdoc']:
                c.execute('SELECT COUNT(*) FROM gaz_001'+table)
                if c.fetchone()[0]:
                    raise CommandError('Il laboratorio non è vuoto. Nessuna conversione consentita.')
            for table in ['tesdoc','rigdoc','tesmov','rigmoi','rigmoc','paymov','expdoc']:
                c.execute('ALTER TABLE gaz_001'+table+' ENGINE=InnoDB')
            for t in ['gaz_anagra','gaz_001clfoco']:
                c.execute('ALTER TABLE '+t+' ENGINE=InnoDB')
            c.execute('CREATE TABLE shub_requests (token CHAR(36) PRIMARY KEY, digest CHAR(64) NOT NULL, result TEXT NOT NULL) ENGINE=InnoDB')
            password = secrets.token_urlsafe(32)
            c.execute("CREATE USER 'shub_lab'@'localhost' IDENTIFIED BY %s", [password])
            c.execute("GRANT SELECT ON gazie.* TO 'shub_lab'@'localhost'")
            for table in ['gaz_001tesdoc','gaz_001rigdoc','gaz_001tesmov','gaz_001rigmoi','gaz_001rigmoc','gaz_001paymov','gaz_001expdoc','gaz_anagra','gaz_001clfoco','shub_requests']:
                c.execute("GRANT INSERT,UPDATE ON gazie."+table+" TO 'shub_lab'@'localhost'")
            from core.fee_schema import install_fees
            install_fees(c,'gazie','shub_lab')
            from core.gift_schema import install_gifts
            install_gifts(c,'gazie','shub_lab')
            from core.activity_schema import install_activities
            install_activities(c,'gazie','shub_lab')
            from core.grant_schema import install_grants
            install_grants(c,'gazie','shub_lab')
            from core.loan_schema import install_loans
            install_loans(c,'gazie','shub_lab')
            from core.finance_setup import install_transfer_cause
            install_transfer_cause(c)
            from core.finance_setup import install_quotes
            install_quotes(c,"gazie","shub_lab")
            c.execute('UPDATE gaz_aziend SET ragso1=%s WHERE codice=1 AND ragso1=%s AND codfis=%s',
                [LAB_NAME, *LAB_ISSUER])
        with transaction.atomic():
            org = Organization.objects.create(name='Laboratorio fatturazione · dati di prova')
            Membership.objects.create(user=user, organization=org, role='owner')
            cfg.write_text(json.dumps({'organization': str(org.id), 'password': password}), encoding='utf8')
        self.stdout.write('Laboratorio disponibile per '+user.username)
