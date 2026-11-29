import json
from pathlib import Path
from django.conf import settings
from django.core.management.base import BaseCommand, CommandError
from core.finance_setup import local_admin
from core.finance_setup import install_quotes
import re


class Command(BaseCommand):
    def handle(self,*args,**opts):
        root=settings.BASE_DIR.parent/'.dev/fiscal-lab'
        if not settings.DEBUG: raise CommandError('Solo locale.')
        with local_admin(root) as db,db.cursor() as c:
            c.execute('SELECT @@datadir,@@port')
            directory,port=c.fetchone()
            if Path(directory).resolve()!=(root/'mysql').resolve() or port!=3317: raise CommandError('Istanza inattesa.')
            for f in [root/'connection.json',*(root/'books').glob('*.json')]:
                cfg=json.loads(f.read_text(encoding='utf8'))
                schema=cfg.get('database','gazie')
                if not re.fullmatch('gazie|shub_[0-9a-f]{32}',schema): raise CommandError('Archivio inatteso.')
                c.execute('USE '+schema)
                install_quotes(c,schema,cfg.get('user','shub_lab'))
                self.stdout.write('Preventivi abilitati: '+cfg['organization'])
