import hashlib
import json
import os
import re
import secrets
import shutil
import sqlite3
import subprocess
import tempfile
import uuid
import zipfile
from contextlib import closing
from pathlib import Path, PurePosixPath

from django.conf import settings
from django.core.management.base import BaseCommand, CommandError
from django.db import connection, transaction

from core.documents import storage
from core.finance_setup import local_admin
from core.models import DocumentVersion

SCHEMA = re.compile(r'gazie|shub_[0-9a-f]{32}')
KEY = re.compile(r'[0-9a-f-]{36}/[0-9a-f-]{36}/[0-9a-f]{32}')


def tool(name, family):
    binary=shutil.which(name)
    if binary:
        return binary
    program=Path(os.environ.get('ProgramFiles','C:/Program Files'))
    prefix=program/('MySQL' if family=='mysql' else 'PostgreSQL')
    local=sorted(prefix.glob(f'*/bin/{name}.exe'),reverse=True)
    if not local:
        raise CommandError(f'Comando richiesto: {name}.')
    return str(local[0])


def run(argv,env,**streams):
    result=subprocess.run(argv,env=env,stderr=subprocess.PIPE,**streams,check=False,timeout=900)
    if result.returncode:
        raise CommandError(f'{Path(argv[0]).stem} ha restituito il codice {result.returncode}.')


def transfer(source,destination):
    checksum=hashlib.sha256(); size=0
    while data:=source.read(1024*1024):
        checksum.update(data);size+=len(data)
        if destination:
            destination.write(data)
    return {'sha256':checksum.hexdigest(),'size':size}


def mysql_environment(root,password=None):
    file=root/'mysql-admin.key'
    return {**os.environ,'MYSQL_PWD':password if password is not None else file.read_text(encoding='ascii').strip() if file.exists() else ''}


def check_local(cursor,root):
    cursor.execute('SELECT @@datadir,@@port')
    directory,port=cursor.fetchone()
    if Path(directory).resolve()!=(root/'mysql').resolve() or port!=3317:
        raise CommandError('Istanza GAzie diversa dal laboratorio locale.')


def native_books(root):
    books={}
    for path in [root/'connection.json',*(root/'books').glob('*.json')]:
        if path.is_file():
            raw=json.loads(path.read_text(encoding='utf-8'))
            schema=raw.get('database','gazie')
            if not SCHEMA.fullmatch(schema):
                raise CommandError('Database GAzie fuori dal perimetro del laboratorio.')
            books[schema]=str(uuid.UUID(raw['organization']))
    return books


def snapshot_core(cache):
    if connection.vendor=='sqlite':
        filename=cache/'core.sqlite3'
        source=Path(connection.settings_dict['NAME']).resolve(strict=True)
        with closing(sqlite3.connect(source.as_uri()+'?mode=ro',uri=True)) as live,closing(sqlite3.connect(filename)) as dest:
            live.backup(dest)
            if dest.execute('PRAGMA quick_check').fetchone()!=('ok',):
                raise CommandError('Archivio SQLite incoerente.')
            docs=dest.execute('SELECT storage_key,sha256,size FROM core_documentversion').fetchall()
        return filename,docs
    if connection.vendor!='postgresql':
        raise CommandError('Motore del Core non supportato.')
    config=connection.settings_dict
    filename=cache/'core.pg'
    with transaction.atomic(),connection.cursor() as cursor:
        cursor.execute('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY')
        cursor.execute('SELECT pg_export_snapshot()'); snapshot=cursor.fetchone()[0]
        docs=list(DocumentVersion.objects.values_list('storage_key','sha256','size'))
        argv=[tool('pg_dump','pg'),'--format=custom','--no-password',f'--snapshot={snapshot}',f'--file={filename}',
              '-h',config['HOST'] or '127.0.0.1','-p',str(config['PORT'] or 5432),'-U',config['USER'],config['NAME']]
        run(argv,{**os.environ,'PGPASSWORD':config['PASSWORD']})
    return filename,docs


def add_file(archive,manifest,name,stream):
    with archive.open(name,'w',force_zip64=True) as output:
        manifest['files'][name]=transfer(stream,output)


def create_snapshot(destination,root,cache):
    books=native_books(root)
    manifest={'version':1,'books':books,'files':{},'counts':{}}
    with local_admin(root) as conn,conn.cursor() as cursor,zipfile.ZipFile(destination,'x',compression=zipfile.ZIP_DEFLATED) as archive:
        check_local(cursor,root)
        cursor.execute("SELECT GET_LOCK('shub_lab_company_1',15)")
        if cursor.fetchone()[0]!=1:
            raise CommandError('GAzie occupato. Riprova quando le registrazioni sono concluse.')
        core,docs=snapshot_core(cache)
        manifest['core']=core.name
        with core.open('rb') as source:
            add_file(archive,manifest,core.name,source)
        for schema in books:
            cursor.execute(f'SELECT COUNT(*) FROM `{schema}`.`gaz_001tesmov`')
            manifest['counts'][schema]=cursor.fetchone()[0]
            path=cache/(schema+'.sql')
            args=[tool('mysqldump','mysql'),'--protocol=TCP','--host=127.0.0.1','--port=3317','--user=root',
                  '--single-transaction','--no-tablespaces','--set-gtid-purged=OFF','--hex-blob','--skip-lock-tables',schema]
            with path.open('wb') as output:
                run(args,mysql_environment(root),stdout=output)
            with path.open('rb') as source:
                add_file(archive,manifest,'gazie/'+schema+'.sql',source)
        cursor.execute("SELECT RELEASE_LOCK('shub_lab_company_1')")
        for key,sha,size in docs:
            if not KEY.fullmatch(key):
                raise CommandError('Chiave non riconosciuta nell’archivio documentale.')
            name='documents/'+key
            with storage().open(key,'rb') as source:
                add_file(archive,manifest,name,source)
            if manifest['files'][name]!={'sha256':sha,'size':size}:
                raise CommandError('L’impronta di un documento non coincide con l’archivio.')
        archive.writestr('manifest.json',json.dumps(manifest,indent=2,sort_keys=True))
    return manifest


def verify_snapshot(source):
    with zipfile.ZipFile(source,'r') as archive:
        manifest=json.loads(archive.read('manifest.json'))
        files=manifest['files']
        names=archive.namelist()
        if manifest.get('version')!=1 or len(names)!=len(set(names)) or set(names)!=(set(files)|{'manifest.json'}):
            raise CommandError('Indice del backup non valido.')
        for name,expected in files.items():
            path=PurePosixPath(name)
            if path.is_absolute() or '..' in path.parts or '\\' in name:
                raise CommandError('Percorso non valido nel backup.')
            with archive.open(name) as stream:
                if transfer(stream,None)!=expected:
                    raise CommandError(f'Integrità non verificata per {name}.')
        if manifest['core'] not in ('core.sqlite3','core.pg') or manifest['core'] not in files:
            raise CommandError('Backup del Core mancante.')
    return manifest


def test_restore(source,manifest,root,cache):
    with zipfile.ZipFile(source,'r') as archive:
        with archive.open(manifest['core']) as stream,(cache/manifest['core']).open('wb') as output:
            transfer(stream,output)
        if manifest['core']=='core.sqlite3':
            with closing(sqlite3.connect(cache/'core.sqlite3')) as restored:
                if restored.execute('PRAGMA integrity_check').fetchone()!=('ok',) or restored.execute('PRAGMA foreign_key_check').fetchone():
                    raise CommandError('Il Core ripristinato non supera i controlli.')
                for key,sha,size in restored.execute('SELECT storage_key,sha256,size FROM core_documentversion'):
                    if manifest['files'].get('documents/'+key)!={'sha256':sha,'size':size}:
                        raise CommandError('Un documento del Core non è recuperabile.')
        else:
            run([tool('pg_restore','pg'),'--list',str(cache/'core.pg')],os.environ,stdout=subprocess.DEVNULL)
        with local_admin(root) as conn,conn.cursor() as cursor:
            check_local(cursor,root)
            for schema in manifest['books']:
                if not SCHEMA.fullmatch(schema):
                    raise CommandError('Identificativo GAzie sconosciuto.')
                suffix=uuid.uuid4().hex[:16]
                clone='shubcheck'+suffix; user='v_'+suffix; password=secrets.token_urlsafe(32)
                cursor.execute(f'CREATE DATABASE `{clone}` CHARACTER SET utf8mb4')
                created_user=False
                try:
                    cursor.execute(f"CREATE USER '{user}'@'localhost' IDENTIFIED BY %s",[password]);created_user=True
                    cursor.execute(f"GRANT ALL ON `{clone}`.* TO '{user}'@'localhost'")
                    with archive.open('gazie/'+schema+'.sql') as stream, (cache/(clone+'.sql')).open('wb') as output:
                        transfer(stream,output)
                    args=[tool('mysql','mysql'),'--protocol=TCP','--host=127.0.0.1','--port=3317','--user='+user,
                          '--binary-mode','--local-infile=0',clone]
                    with (cache/(clone+'.sql')).open('rb') as stream:
                        run(args,mysql_environment(root,password),stdin=stream,stdout=subprocess.DEVNULL)
                    cursor.execute(f'SELECT COUNT(*) FROM `{clone}`.`gaz_001tesmov`')
                    if cursor.fetchone()[0]!=manifest['counts'][schema]:
                        raise CommandError('Il numero di registrazioni GAzie recuperato non coincide.')
                finally:
                    if created_user:
                        cursor.execute(f"DROP USER '{user}'@'localhost'")
                    cursor.execute(f'DROP DATABASE `{clone}`')


class Command(BaseCommand):
    help='Crea e verifica un backup coordinato del laboratorio SHUB, GAzie e documenti.'

    def add_arguments(self,parser):
        parser.add_argument('operation',choices=['create','verify','restore-test'])
        parser.add_argument('file',type=Path)

    def handle(self,*args,**options):
        if not settings.DEBUG:
            raise CommandError('Comando riservato al laboratorio locale.')
        root=settings.BASE_DIR.parent/'.dev/fiscal-lab'
        destination=options['file'].resolve(); operation=options['operation']
        if operation=='create' and destination.exists():
            raise CommandError('Scegli un archivio nuovo.')
        try:
            with tempfile.TemporaryDirectory(prefix='shub-backup-') as directory:
                cache=Path(directory)
                if operation=='create':
                    staging=cache/'backup.zip'
                    create_snapshot(staging,root,cache)
                    verify_snapshot(staging)
                    with staging.open('rb') as source,destination.open('xb') as target:
                        transfer(source,target)
                manifest=verify_snapshot(destination)
                if operation=='restore-test':
                    test_restore(destination,manifest,root,cache)
        except (OSError,ValueError,KeyError,subprocess.SubprocessError,zipfile.BadZipFile) as exc:
            raise CommandError(f'Backup non completato ({type(exc).__name__}).') from exc
        self.stdout.write(f'Verifica riuscita. {len(manifest["books"])} aziende GAzie e {len(manifest["files"])} file.')
