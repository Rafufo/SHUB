"""Enable transactional GAzie XML instalments in existing SHUB local books."""
import json
import re
from pathlib import Path
from django.conf import settings
from django.core.management.base import BaseCommand, CommandError
from core.finance_setup import local_admin


class Command(BaseCommand):
    help = 'Abilita le scadenze XML negli archivi GAzie locali già attivati.'

    def handle(self, *args, **kwargs):
        root=settings.BASE_DIR.parent/'.dev/fiscal-lab'
        if not settings.DEBUG: raise CommandError('Solo sviluppo locale.')
        with local_admin(root) as db,db.cursor() as c:
            c.execute('SELECT @@datadir,@@port')
            directory,port=c.fetchone()
            if Path(directory).resolve()!=(root/'mysql').resolve() or port!=3317:
                raise CommandError('Istanza non riconosciuta.')
            for f in [root/'connection.json',*(root/'books').glob('*.json')]:
                cfg=json.loads(f.read_text(encoding='utf8'))
                schema,user=cfg.get('database','gazie'),cfg.get('user','shub_lab')
                if not re.fullmatch('gazie|shub_[0-9a-f]{32}',schema) or not re.fullmatch('shub_lab|s_[0-9a-f]{26}',user):
                    raise CommandError('Collegamento non valido.')
                c.execute('SELECT ENGINE FROM information_schema.tables WHERE table_schema=%s AND table_name=%s',[schema,'gaz_001expdoc'])
                if c.fetchone()[0]!='InnoDB':
                    c.execute(f'SELECT COUNT(*) FROM {schema}.gaz_001expdoc')
                    if c.fetchone()[0]: raise CommandError('Tabella preesistente popolata: migrazione non eseguita.')
                    c.execute(f'ALTER TABLE {schema}.gaz_001expdoc ENGINE=InnoDB')
                c.execute(f"GRANT INSERT ON {schema}.gaz_001expdoc TO '{user}'@'localhost'")
                self.stdout.write(f'{schema}: scadenze XML abilitate.')
