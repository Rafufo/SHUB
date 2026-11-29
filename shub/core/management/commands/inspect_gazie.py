import json
from django.core.management.base import BaseCommand, CommandError
from core.gazie import connect, inspect_company


class Command(BaseCommand):
    help = 'Verifica in sola lettura collegamenti documento/contabilità/scadenze di una azienda GAzie.'

    def add_arguments(self, parser):
        parser.add_argument('--company', required=True, type=int)

    def handle(self, *args, **options):
        try:
            with connect() as connection:
                report = inspect_company(connection, options['company'])
        except (ValueError, KeyError) as error:
            raise CommandError(str(error))
        self.stdout.write(json.dumps(report, ensure_ascii=False, indent=2, default=str))
