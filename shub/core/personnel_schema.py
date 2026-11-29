import re


def install_personnel(c,schema,user):
    if not re.fullmatch('gazie|shub_[0-9a-f]{32}',schema) or not re.fullmatch('shub_lab|s_[0-9a-f]{26}',user):
        raise ValueError('Collegamento non riconosciuto.')
    c.execute('USE '+schema)
    tables={
        'shub_staff_batch': '''id CHAR(36) PRIMARY KEY, period DATE NOT NULL, reference VARCHAR(100) NOT NULL,
            posted DATE NOT NULL, snapshot JSON NOT NULL, entry_id INT NOT NULL UNIQUE,
            reversal INT NULL UNIQUE, reversed_on DATE NULL, reason VARCHAR(160) NULL,
            UNIQUE(period,reference)''',
        'shub_staff_due': '''id INT PRIMARY KEY AUTO_INCREMENT, batch CHAR(36) NOT NULL,
            name VARCHAR(100) NOT NULL,tax_code CHAR(16) NOT NULL,kind VARCHAR(8) NOT NULL,
            area CHAR(1) NOT NULL,account INT NOT NULL,amount DECIMAL(11,2) NOT NULL,due DATE NOT NULL,
            UNIQUE(batch,tax_code,kind), FOREIGN KEY(batch) REFERENCES shub_staff_batch(id)''',
        'shub_staff_payment': '''id INT PRIMARY KEY AUTO_INCREMENT, due_id INT NOT NULL,
            posted DATE NOT NULL,amount DECIMAL(11,2) NOT NULL,reference VARCHAR(160) NOT NULL,
            entry_id INT NOT NULL UNIQUE,reversal INT NULL UNIQUE,reversed_on DATE NULL,reason VARCHAR(160) NULL,
            FOREIGN KEY(due_id) REFERENCES shub_staff_due(id)'''
    }
    for name,fields in tables.items():
        c.execute(f'CREATE TABLE IF NOT EXISTS {name} ({fields}) ENGINE=InnoDB')
        privileges='INSERT' if name=='shub_staff_due' else 'INSERT,UPDATE(reversal,reversed_on,reason)'
        c.execute(f"GRANT {privileges} ON {schema}.{name} TO '{user}'@'localhost'")
    for code,label in [('ZP1','Costi e debiti personale'),('ZP2','Pagamento debiti personale'),('ZP3','Storno operazione personale')]:
        c.execute('SELECT descri FROM gaz_001caucon WHERE codice=%s',[code]);old=c.fetchone()
        if old and old[0]!=label:raise ValueError('Causale incompatibile: '+code)
        if not old:c.execute('INSERT INTO gaz_001caucon(codice,descri,insdoc,regiva,operat,pay_schedule) VALUES(%s,%s,0,0,0,0)',[code,label])
