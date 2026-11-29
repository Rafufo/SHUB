import re


def install_grants(c,schema,user):
    if not re.fullmatch('gazie|shub_[0-9a-f]{32}',schema) or not re.fullmatch('shub_lab|s_[0-9a-f]{26}',user):
        raise ValueError('Collegamento non riconosciuto.')
    c.execute('USE '+schema)
    tables={
        'shub_award':'id INT PRIMARY KEY AUTO_INCREMENT,project VARCHAR(100) NOT NULL,funder VARCHAR(100) NOT NULL,act_ref VARCHAR(80) NOT NULL,awarded DATE NOT NULL,amount DECIMAL(11,2) NOT NULL,account INT NOT NULL,conditions_text VARCHAR(250) NOT NULL, UNIQUE(funder,act_ref)',
        'shub_award_part':'id INT PRIMARY KEY AUTO_INCREMENT,award INT NOT NULL,seq INT NOT NULL,label VARCHAR(80) NOT NULL,due DATE NOT NULL,amount DECIMAL(11,2) NOT NULL, UNIQUE(award,seq), FOREIGN KEY(award) REFERENCES shub_award(id)',
        'shub_award_payment':'id INT PRIMARY KEY AUTO_INCREMENT,part INT NOT NULL,paid DATE NOT NULL,amount DECIMAL(11,2) NOT NULL,treasury INT NOT NULL,reference_text VARCHAR(100) NOT NULL,entry_id INT NOT NULL UNIQUE,reversal INT NULL UNIQUE,reversed_on DATE NULL,reason VARCHAR(160) NULL,FOREIGN KEY(part) REFERENCES shub_award_part(id)',
        'shub_award_cost':'id INT PRIMARY KEY AUTO_INCREMENT,award INT NOT NULL,doc INT NOT NULL,amount DECIMAL(11,2) NOT NULL,basis VARCHAR(160) NOT NULL,actor VARCHAR(20) NOT NULL,created TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,withdrawn_by VARCHAR(20) NULL,withdraw_reason VARCHAR(160) NULL,INDEX(doc),FOREIGN KEY(award) REFERENCES shub_award(id)',
        'shub_award_change':'id INT PRIMARY KEY AUTO_INCREMENT,award INT NOT NULL,effective DATE NOT NULL,amount DECIMAL(11,2) NOT NULL,reference_text VARCHAR(160) NOT NULL,evidence CHAR(36) NOT NULL,actor VARCHAR(20) NOT NULL,UNIQUE(award,reference_text),FOREIGN KEY(award) REFERENCES shub_award(id)',
        'shub_award_return':'id INT PRIMARY KEY AUTO_INCREMENT,award INT NOT NULL,paid DATE NOT NULL,amount DECIMAL(11,2) NOT NULL,treasury INT NOT NULL,reference_text VARCHAR(100) NOT NULL,evidence CHAR(36) NOT NULL,entry_id INT NOT NULL UNIQUE,reversal INT NULL UNIQUE,reversed_on DATE NULL,reason VARCHAR(160) NULL,UNIQUE(award,reference_text),FOREIGN KEY(award) REFERENCES shub_award(id)',
    }
    for name,fields in tables.items():
        c.execute(f'CREATE TABLE IF NOT EXISTS {name} ({fields}) ENGINE=InnoDB')
        c.execute(f"GRANT INSERT ON {schema}.{name} TO '{user}'@'localhost'")
    c.execute(f"GRANT UPDATE(reversal,reversed_on,reason) ON {schema}.shub_award_payment TO '{user}'@'localhost'")
    c.execute(f"GRANT UPDATE(withdrawn_by,withdraw_reason) ON {schema}.shub_award_cost TO '{user}'@'localhost'")
    c.execute("SHOW COLUMNS FROM shub_award_return LIKE 'reverse_evidence'")
    if not c.fetchone():
        c.execute('ALTER TABLE shub_award_return ADD reverse_evidence CHAR(36) NULL')
    c.execute(f"GRANT UPDATE(reversal,reversed_on,reason,reverse_evidence) ON {schema}.shub_award_return TO '{user}'@'localhost'")
    for code,label in [('CFT','Incasso contributo a fondo perduto'),('SCF','Storno incasso contributo'),('RCF','Restituzione contributo'),('SRF','Storno restituzione contributo')]:
        c.execute('SELECT descri FROM gaz_001caucon WHERE codice=%s',[code])
        existing=c.fetchone()
        if existing and existing[0]!=label: raise ValueError('Causale incompatibile: '+code)
        if not existing:c.execute('INSERT INTO gaz_001caucon(codice,descri,insdoc,regiva,operat,pay_schedule) VALUES(%s,%s,0,0,0,0)',[code,label])
