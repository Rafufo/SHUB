import re


def install_loans(c,schema,user):
    if not re.fullmatch('gazie|shub_[0-9a-f]{32}',schema) or not re.fullmatch('shub_lab|s_[0-9a-f]{26}',user):
        raise ValueError('Collegamento non riconosciuto.')
    c.execute('USE '+schema)
    tables={
        'shub_loan':'id INT PRIMARY KEY AUTO_INCREMENT,lender VARCHAR(100) NOT NULL,contract_ref VARCHAR(80) NOT NULL,received DATE NOT NULL,capital DECIMAL(11,2) NOT NULL,debt_account INT NOT NULL,interest_account INT NOT NULL, UNIQUE(lender,contract_ref)',
        'shub_loan_due':'id INT PRIMARY KEY AUTO_INCREMENT,loan INT NOT NULL,seq INT NOT NULL,due DATE NOT NULL,capital DECIMAL(11,2) NOT NULL,interest DECIMAL(11,2) NOT NULL,UNIQUE(loan,seq),FOREIGN KEY(loan) REFERENCES shub_loan(id)',
        'shub_loan_move':'id INT PRIMARY KEY AUTO_INCREMENT,loan INT NOT NULL,part INT NULL,posted DATE NOT NULL,capital DECIMAL(11,2) NOT NULL,interest DECIMAL(11,2) NOT NULL,treasury INT NOT NULL,entry_id INT NOT NULL UNIQUE,reversal INT NULL UNIQUE,reversed_on DATE NULL,reason VARCHAR(160) NULL,FOREIGN KEY(loan) REFERENCES shub_loan(id),FOREIGN KEY(part) REFERENCES shub_loan_due(id)',
    }
    for name,fields in tables.items():
        c.execute(f'CREATE TABLE IF NOT EXISTS {name} ({fields}) ENGINE=InnoDB')
        c.execute(f"GRANT INSERT ON {schema}.{name} TO '{user}'@'localhost'")
    c.execute(f"GRANT UPDATE(reversal,reversed_on,reason) ON {schema}.shub_loan_move TO '{user}'@'localhost'")
    for code,label in [('PRE','Erogazione prestito ricevuto'),('RPR','Pagamento rata prestito'),('SPR','Storno movimento prestito')]:
        c.execute('SELECT descri FROM gaz_001caucon WHERE codice=%s',[code])
        old=c.fetchone()
        if old and old[0]!=label: raise ValueError('Causale incompatibile: '+code)
        if not old:c.execute('INSERT INTO gaz_001caucon(codice,descri,insdoc,regiva,operat,pay_schedule) VALUES(%s,%s,0,0,0,0)',[code,label])
