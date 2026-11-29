"""Run the Core suite and verify a real PostgreSQL restore in a disposable local cluster."""
import os
import secrets
import shutil
import socket
import subprocess
import sys
import tempfile
from pathlib import Path


def binaries():
    configured=os.environ.get('SHUB_PG_BIN')
    installed=shutil.which('initdb')
    if configured or installed:
        return Path(configured) if configured else Path(installed).parent
    if os.name=='nt':
        candidates=sorted((Path(os.environ['ProgramFiles'])/'PostgreSQL').glob('*/bin/initdb.exe'),reverse=True)
        if candidates:
            return candidates[0].parent
    raise SystemExit('Installare i binari locali PostgreSQL o impostare SHUB_PG_BIN.')


def run_pilot():
    root=Path(__file__).resolve().parent.parent
    base=root/'.dev'
    base.mkdir(exist_ok=True)
    pg=binaries()
    suffix='.exe' if os.name=='nt' else ''

    def postgres(program,*args,**kwargs):
        return subprocess.run([str(pg/(program+suffix)),*args],check=True,timeout=120,**kwargs)

    with tempfile.TemporaryDirectory(dir=base,prefix='pg-scratch-') as directory:
        scratch=Path(directory).resolve()
        if scratch.parent!=base.resolve():
            raise RuntimeError('Cartella temporanea fuori dal workspace.')
        password=secrets.token_urlsafe(38)
        secret=scratch/'password'
        secret.write_text(password+'\n',encoding='ascii')
        data=scratch/'cluster'
        with socket.socket() as assigned:
            assigned.bind(('127.0.0.1',0))
            port=assigned.getsockname()[1]
        postgres('initdb','-D',str(data),'-U','shub_pilot','-A','scram-sha-256','-E','UTF8','--no-locale','--pwfile='+str(secret))
        secret.unlink()
        postgres('pg_ctl','start','-D',str(data),'-l',str(scratch/'server.log'),'-o',f'-p {port} -h 127.0.0.1','-w')
        try:
            env={**os.environ,'SHUB_ENV':'development','SHUB_DB_NAME':'shub_pilot','SHUB_DB_USER':'shub_pilot','SHUB_DB_PASSWORD':password,
                 'SHUB_DB_HOST':'127.0.0.1','SHUB_DB_PORT':str(port),'PGPASSWORD':password}
            connect=['-h','127.0.0.1','-p',str(port),'-U','shub_pilot']
            manage=[sys.executable,str(root/'shub/manage.py')]
            postgres('createdb',*connect,'shub_pilot',env=env)
            subprocess.run([*manage,'migrate','--noinput'],cwd=root,check=True,env=env,timeout=120)
            subprocess.run([*manage,'test','core','--verbosity','1'],cwd=root,check=True,env=env,timeout=500)
            postgres('psql',*connect,'-d','shub_pilot','-v','ON_ERROR_STOP=1','-c',
                "INSERT INTO core_organization (id,name,created_at) VALUES ('00000000-0000-0000-0000-000000000001','Ente collaudo',CURRENT_TIMESTAMP)",env=env)
            postgres('pg_dump',*connect,'-Fc','-f',str(scratch/'pilot.pg'),'shub_pilot',env=env)
            postgres('createdb',*connect,'shub_pilot_restore',env=env)
            postgres('pg_restore',*connect,'--exit-on-error','--no-owner','-d','shub_pilot_restore',str(scratch/'pilot.pg'),env=env)
            restored=postgres('psql',*connect,'-d','shub_pilot_restore','-Atc','SELECT name FROM core_organization',env=env,text=True,capture_output=True)
            if restored.stdout.strip()!='Ente collaudo':
                raise RuntimeError('Il record di collaudo PostgreSQL non è stato ripristinato.')
            print('PostgreSQL: test del Core e ripristino su database distinto verificati.')
        finally:
            postgres('pg_ctl','stop','-D',str(data),'-m','fast','-w')


if __name__=='__main__':
    run_pilot()
