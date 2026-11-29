import json
from pathlib import Path

from django.conf import settings
from django.core.management.base import BaseCommand, CommandError

from core.activity_schema import install_activities
from core.fee_schema import install_fees
from core.finance_setup import local_admin
from core.grant_schema import install_grants


class Command(BaseCommand):
    help = 'Aggiorna le tabelle operative nelle aziende GAzie del laboratorio locale.'

    def handle(self, *args, **options):
        if not settings.DEBUG:
            raise CommandError('Usare la migrazione della propria installazione GAzie.')
        root = settings.BASE_DIR.parent / '.dev/fiscal-lab'
        paths = [root/'connection.json', *(root/'books').glob('*.json')]
        installed = set()
        with local_admin(root) as connection, connection.cursor() as cursor:
            cursor.execute('SELECT @@datadir, @@port')
            directory, port = cursor.fetchone()
            if Path(directory).resolve() != (root/'mysql').resolve() or port != 3317:
                raise CommandError('Istanza locale diversa dal laboratorio GAzie.')
            for path in paths:
                if not path.is_file():
                    continue
                config = json.loads(path.read_text(encoding='utf8'))
                pair = (config.get('database','gazie'), config.get('user','shub_lab'))
                if pair not in installed:
                    install_fees(cursor, *pair)
                    install_activities(cursor, *pair)
                    install_grants(cursor, *pair)
                    installed.add(pair)
        self.stdout.write(f'Aziende GAzie aggiornate: {len(installed)}.')
