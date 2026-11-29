"""Provision independent local books. Copy reference accounts only, never business records."""
import json
import re
import secrets
from pathlib import Path
import pymysql
from django.conf import settings


def local_admin(root):
    secret=root/'mysql-admin.key'
    return pymysql.connect(host='127.0.0.1',port=3317,user='root',
        password=secret.read_text(encoding='ascii').strip() if secret.exists() else '',
        database='gazie',connect_timeout=3,autocommit=True)


def provision(org, profile):
    if not settings.DEBUG:
        raise ValueError('Attivazione disponibile solo in sviluppo locale.')
    name=profile.get('name','').strip()
    tax=profile.get('tax','').strip().upper()
    vat=profile.get('vat','').strip()
    if not 1<=len(name)<=50 or not re.fullmatch(r'(?:\d{11}|[A-Z0-9]{16})',tax) or not re.fullmatch(r'\d{11}',vat):
        raise ValueError('Indicare denominazione, codice fiscale e partita IVA italiana dell’ente.')
    root=settings.BASE_DIR.parent/'.dev/fiscal-lab'
    directory=root/'books'
    directory.mkdir(exist_ok=True)
    destination=directory/f'{org.id}.json'
    schema='shub_'+org.id.hex
    user='s_'+org.id.hex[:26]
    with local_admin(root) as conn,conn.cursor() as c:
        c.execute('SELECT @@datadir,@@port')
        actual,port=c.fetchone()
        if Path(actual).resolve()!=(root/'mysql').resolve() or port!=3317:
            raise ValueError('Istanza di sviluppo non riconosciuta.')
        c.execute('SELECT GET_LOCK(%s,5)',[schema])
        if c.fetchone()[0]!=1: raise ValueError('Configurazione già in corso.')
        if destination.exists(): return
        c.execute('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=%s',[schema])
        if c.fetchone(): raise ValueError('Archivi preesistenti: verificare il collegamento prima di proseguire.')
        c.execute('CREATE DATABASE '+schema+' CHARACTER SET utf8mb4')
        c.execute('SET SESSION sql_mode=""')
        c.execute('USE '+schema)
        tables=['aziend','country','config','anagra']+['001'+t for t in ('tesdoc','tesmov','rigdoc','rigmoc','rigmoi','paymov','expdoc','clfoco','caucon','caucon_rows','aliiva','pagame','company_config','assets','artico')]
        for t in tables:
            c.execute(f'CREATE TABLE gaz_{t} LIKE gazie.gaz_{t}')
        for t in ['gaz_anagra','gaz_001clfoco','gaz_001tesdoc','gaz_001tesmov','gaz_001rigdoc','gaz_001rigmoc','gaz_001rigmoi','gaz_001paymov','gaz_001expdoc']:
            c.execute('ALTER TABLE '+t+' ENGINE=InnoDB')
        for t in ['country','001aliiva','001pagame','001caucon','001caucon_rows']:
            c.execute(f'INSERT INTO gaz_{t} SELECT * FROM gazie.gaz_{t}')
        defaults='economic_result,operating_profit,operating_losses,opening_balance,closing_balance,mascli,masfor,masban,cassa_,impven,impacq,ivaven,ivaacq,ivacor,impvar,boleff,taxstamp_account,taxstamp_vat,c_ritenute,c_ritenute_autonomi,split_payment'
        c.execute(f'INSERT INTO gaz_aziend (codice,ragso1,codfis,pariva,{defaults}) SELECT 1,%s,%s,%s,{defaults} FROM gazie.gaz_aziend WHERE codice=1',[name,tax,vat])
        c.execute('SELECT masban FROM gaz_aziend WHERE codice=1')
        bank=c.fetchone()[0]
        c.execute('INSERT INTO gaz_001clfoco(codice,descri,ceedar,ceeave) SELECT codice,descri,ceedar,ceeave FROM gazie.gaz_001clfoco WHERE COALESCE(id_anagra,0)=0 AND (codice DIV 1000000<>%s OR MOD(codice,1000000)=0)',[bank])
        c.execute('INSERT INTO gaz_001clfoco(codice,descri) VALUES (%s,%s)',[bank*1000000+1,'Banca c/c'])
        c.execute('CREATE TABLE shub_requests LIKE gazie.shub_requests')
        password=secrets.token_urlsafe(32)
        c.execute(f"CREATE USER '{user}'@'localhost' IDENTIFIED BY %s",[password])
        c.execute(f"GRANT SELECT ON {schema}.* TO '{user}'@'localhost'")
        for t in ['gaz_anagra','gaz_001clfoco','gaz_001tesdoc','gaz_001tesmov','gaz_001rigdoc','gaz_001rigmoc','gaz_001rigmoi','gaz_001paymov','gaz_001expdoc','shub_requests']:
            c.execute(f"GRANT INSERT,UPDATE ON {schema}.{t} TO '{user}'@'localhost'")
        from .fee_schema import install_fees
        install_fees(c,schema,user)
        from core.gift_schema import install_gifts
        install_gifts(c,schema,user)
        from core.activity_schema import install_activities
        install_activities(c,schema,user)
        from core.grant_schema import install_grants
        install_grants(c,schema,user)
        from core.loan_schema import install_loans
        install_loans(c,schema,user)
        from core.volunteer_schema import install_volunteers
        install_volunteers(c,schema,user)
        from core.personnel_schema import install_personnel
        install_personnel(c,schema,user)
        install_transfer_cause(c)
        install_quotes(c,schema,user)
        tmp=destination.with_suffix('.tmp')
        tmp.write_text(json.dumps({'organization':str(org.id),'user':user,'database':schema,'password':password}),encoding='utf8')
        tmp.replace(destination)

def install_transfer_cause(cursor):
    cursor.execute("SELECT descri,regiva,insdoc,pay_schedule FROM gaz_001caucon WHERE codice='GIR'")
    expected = ('Giroconto di tesoreria',0,0,0)
    existing = cursor.fetchone()
    if existing is None:
        cursor.execute("INSERT INTO gaz_001caucon(codice,descri,regiva,insdoc,pay_schedule,operat) VALUES('GIR',%s,0,0,0,0)",[expected[0]])
    elif existing != expected:
        raise ValueError('La causale GIR è già utilizzata con una configurazione diversa.')

def install_quotes(c,schema,user):
    if not re.fullmatch('gazie|shub_[0-9a-f]{32}',schema) or not re.fullmatch('shub_lab|s_[0-9a-f]{26}',user):
        raise ValueError('Archivio preventivi non riconosciuto.')
    for table in ('gaz_001tesbro','gaz_001rigbro'):
        if schema!='gazie':
            c.execute(f'CREATE TABLE IF NOT EXISTS {schema}.{table} LIKE gazie.{table}')
        c.execute('SELECT ENGINE FROM information_schema.tables WHERE table_schema=%s AND table_name=%s',[schema,table])
        if c.fetchone()[0]!='InnoDB':
            c.execute(f'ALTER TABLE {schema}.{table} ENGINE=InnoDB')
        c.execute(f"GRANT INSERT ON {schema}.{table} TO '{user}'@'localhost'")
    c.execute(f'CREATE TABLE IF NOT EXISTS {schema}.shub_quote (quote_id INT PRIMARY KEY, invoice INT UNIQUE, cancelled BOOLEAN NOT NULL DEFAULT 0) ENGINE=InnoDB')
    c.execute("SELECT 1 FROM information_schema.columns WHERE table_schema=%s AND table_name='shub_quote' AND column_name='order_id'",[schema])
    if not c.fetchone():
        c.execute(f'ALTER TABLE {schema}.shub_quote ADD order_id INT NULL UNIQUE')
    c.execute(f"GRANT INSERT,UPDATE(invoice,cancelled,order_id) ON {schema}.shub_quote TO '{user}'@'localhost'")
    c.execute(f"""CREATE TABLE IF NOT EXISTS {schema}.shub_order_billing (
        order_id INT NOT NULL, line_id INT NOT NULL, invoice INT NOT NULL, quantity DECIMAL(12,2) NOT NULL,
        PRIMARY KEY(line_id,invoice), INDEX(order_id,invoice)) ENGINE=InnoDB""")
    c.execute(f"GRANT INSERT ON {schema}.shub_order_billing TO '{user}'@'localhost'")
