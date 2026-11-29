import re


def install_volunteers(c, schema, user):
    if not re.fullmatch('gazie|shub_[0-9a-f]{32}',schema) or not re.fullmatch('shub_lab|s_[0-9a-f]{26}',user):
        raise ValueError('Collegamento non riconosciuto.')
    c.execute('USE '+schema)
    tables = {
        'shub_volunteer_claim': '''id CHAR(36) PRIMARY KEY, volunteer CHAR(36) NOT NULL,
            label VARCHAR(200) NOT NULL, approved DATE NOT NULL, due DATE NOT NULL,
            amount DECIMAL(11,2) NOT NULL, cost INT NOT NULL, debt INT NOT NULL, area CHAR(1) NOT NULL,
            entry_id INT NOT NULL UNIQUE, reversal INT NULL UNIQUE, reversed_on DATE NULL, reason VARCHAR(160) NULL''',
        'shub_volunteer_evidence': '''claim CHAR(36) NOT NULL, digest CHAR(64) NOT NULL, PRIMARY KEY(claim,digest), INDEX(digest), FOREIGN KEY(claim) REFERENCES shub_volunteer_claim(id)''',
        'shub_volunteer_move': '''id INT PRIMARY KEY AUTO_INCREMENT,volunteer CHAR(36) NOT NULL,
            claim CHAR(36) NULL, advance_id INT NULL, kind VARCHAR(12) NOT NULL,
            posted DATE NOT NULL, amount DECIMAL(11,2) NOT NULL, asset INT NULL, treasury INT NULL,
            area CHAR(1) NOT NULL, reference_text VARCHAR(160) NOT NULL, entry_id INT NOT NULL UNIQUE,
            reversal INT NULL UNIQUE, reversed_on DATE NULL, reason VARCHAR(160) NULL,
            FOREIGN KEY(claim) REFERENCES shub_volunteer_claim(id),
            FOREIGN KEY(advance_id) REFERENCES shub_volunteer_move(id)'''
    }
    for name, fields in tables.items():
        c.execute(f'CREATE TABLE IF NOT EXISTS {name} ({fields}) ENGINE=InnoDB')
        privileges="INSERT" if name=="shub_volunteer_evidence" else "INSERT,UPDATE(reversal,reversed_on,reason)"
        c.execute(f"GRANT {privileges} ON {schema}.{name} TO '{user}'@'localhost'")
    for code,label in [('ZV1','Rimborso volontario approvato'),('ZV2','Pagamento rimborso volontario'),
                       ('ZV3','Anticipo spese volontario'),('ZV4','Restituzione anticipo volontario'),
                       ('ZV5','Compensazione anticipo volontario'),('ZV6','Storno operazione volontario')]:
        c.execute('SELECT descri FROM gaz_001caucon WHERE codice=%s',[code]); old=c.fetchone()
        if old and old[0]!=label:
            raise ValueError('Causale incompatibile: '+code)
        if not old:
            c.execute('INSERT INTO gaz_001caucon(codice,descri,insdoc,regiva,operat,pay_schedule) VALUES(%s,%s,0,0,0,0)',[code,label])
