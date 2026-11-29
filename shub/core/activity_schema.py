import re


def install_cause(cursor, code, label):
    cursor.execute('SELECT descri,regiva,insdoc,pay_schedule,operat FROM gaz_001caucon WHERE codice=%s',[code])
    existing=cursor.fetchone()
    if existing is None:
        cursor.execute('INSERT INTO gaz_001caucon(codice,descri,regiva,insdoc,pay_schedule,operat) VALUES(%s,%s,0,0,0,0)',[code,label])
    elif existing!=(label,0,0,0,0):
        raise ValueError('Causale GAzie già utilizzata con configurazione diversa: '+code)


def install_activities(c,schema,user):
    if not re.fullmatch('gazie|shub_[0-9a-f]{32}',schema) or not re.fullmatch('shub_lab|s_[0-9a-f]{26}',user):
        raise ValueError('Collegamento non riconosciuto.')
    c.execute('USE '+schema)
    tables={
        'shub_activity': 'id INT PRIMARY KEY AUTO_INCREMENT,title VARCHAR(90) NOT NULL, starts DATE NOT NULL,capacity INT NOT NULL,price DECIMAL(10,2) NOT NULL,vat INT NULL,account INT NULL,term INT NULL',
        'shub_booking': 'id INT PRIMARY KEY AUTO_INCREMENT, activity INT NOT NULL,participant VARCHAR(80) NOT NULL,person_ref VARCHAR(40) NOT NULL,payer INT NULL,active TINYINT NULL DEFAULT 1,cancel_reason VARCHAR(150) NULL,invoice INT NULL UNIQUE, UNIQUE(activity,person_ref,active), FOREIGN KEY(activity) REFERENCES shub_activity(id)',
        'shub_booking_refund': 'booking INT PRIMARY KEY,credit INT NOT NULL UNIQUE,entry INT NOT NULL UNIQUE,amount DECIMAL(11,2) NOT NULL,paid DATE NOT NULL,reference VARCHAR(100) NOT NULL,FOREIGN KEY(booking) REFERENCES shub_booking(id)',
        'shub_nature_posting': 'gift CHAR(36) PRIMARY KEY,entry INT NOT NULL UNIQUE,amount DECIMAL(11,2) NOT NULL,debit INT NOT NULL,credit INT NOT NULL,posted DATE NOT NULL,reversal INT NULL UNIQUE',
    }
    for t,fields in tables.items():
        c.execute(f'CREATE TABLE IF NOT EXISTS {t} ({fields}) ENGINE=InnoDB')
        c.execute(f"GRANT INSERT ON {schema}.{t} TO '{user}'@'localhost'")
    c.execute(f"GRANT UPDATE(active,cancel_reason,invoice) ON {schema}.shub_booking TO '{user}'@'localhost'")
    c.execute(f"GRANT UPDATE(reversal) ON {schema}.shub_nature_posting TO '{user}'@'localhost'")
    for code,label in [('RCO','Rimborso iscrizione corso'),('LNA','Liberalita in natura'),('SLN','Storno liberalita in natura')]:
        install_cause(c,code,label)
