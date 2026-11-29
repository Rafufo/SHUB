import json
from pathlib import Path
from django.conf import settings
from django.core.management.base import BaseCommand, CommandError
from core.finance_setup import local_admin
from core.volunteer_schema import install_volunteers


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
                install_volunteers(c,cfg.get('database','gazie'),cfg.get('user','shub_lab'))
                self.stdout.write('Volontari abilitati: '+cfg['organization'])
