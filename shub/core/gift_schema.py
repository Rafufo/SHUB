import re


def install_gifts(c, schema, user):
    if not re.fullmatch('gazie|shub_[0-9a-f]{32}', schema) or not re.fullmatch('shub_lab|s_[0-9a-f]{26}', user):
        raise ValueError('Collegamento non riconosciuto.')
    c.execute('USE '+schema)
    for table, fields in {
        'shub_gift_purpose': 'id INT PRIMARY KEY AUTO_INCREMENT,label VARCHAR(100) NOT NULL UNIQUE,restricted TINYINT NOT NULL,account INT NOT NULL',
        'shub_gift': 'id INT PRIMARY KEY AUTO_INCREMENT,purpose_id INT NOT NULL,person_id INT NULL,donor VARCHAR(100) NOT NULL,tax VARCHAR(16) NOT NULL,note VARCHAR(180) NOT NULL,paid DATE NOT NULL,amount DECIMAL(11,2) NOT NULL,treasury INT NOT NULL,entry_id INT NOT NULL UNIQUE,reversal INT NULL UNIQUE,reversed_on DATE NULL,reason VARCHAR(180) NULL, INDEX(paid),INDEX(reversed_on),FOREIGN KEY(purpose_id) REFERENCES shub_gift_purpose(id)',
    }.items():
        c.execute(f'CREATE TABLE IF NOT EXISTS {table} ({fields}) ENGINE=InnoDB')
        c.execute(f"GRANT INSERT ON {schema}.{table} TO '{user}'@'localhost'")
    c.execute(f"GRANT UPDATE(reversal,reversed_on,reason) ON {schema}.shub_gift TO '{user}'@'localhost'")
    for code,label in [('DON','Incasso donazione monetaria'),('SDO','Storno donazione monetaria')]:
        c.execute('SELECT descri FROM gaz_001caucon WHERE codice=%s',[code])
        old=c.fetchone()
        if old and old[0]!=label: raise ValueError('Causale incompatibile: '+code)
        if not old:c.execute('INSERT INTO gaz_001caucon(codice,descri,insdoc,regiva,operat,pay_schedule) VALUES(%s,%s,0,0,0,0)',[code,label])
