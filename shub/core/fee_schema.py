"""Add membership subledger references to one already-authorized local GAzie schema."""
import re


def install_fees(c, schema, user):
    if not re.fullmatch('gazie|shub_[0-9a-f]{32}',schema) or not re.fullmatch('shub_lab|s_[0-9a-f]{26}',user):
        raise ValueError('Collegamento non riconosciuto.')
    tables={
        'shub_soci': 'id INT PRIMARY KEY AUTO_INCREMENT,person_id INT NOT NULL UNIQUE,category VARCHAR(50) NOT NULL, admitted DATE NOT NULL',
        'shub_fee_plan': 'id INT PRIMARY KEY AUTO_INCREMENT,yr SMALLINT NOT NULL,category VARCHAR(50) NOT NULL,amount DECIMAL(11,2) NOT NULL,due DATE NOT NULL,revenue INT NOT NULL,decision_ref VARCHAR(100) NOT NULL, UNIQUE(yr,category)',
        'shub_fee': 'id INT PRIMARY KEY AUTO_INCREMENT, member_id INT NOT NULL,plan_id INT NOT NULL,yr SMALLINT NOT NULL, UNIQUE(member_id,yr), FOREIGN KEY(member_id) REFERENCES shub_soci(id), FOREIGN KEY(plan_id) REFERENCES shub_fee_plan(id)',
        'shub_fee_receipt': 'id INT PRIMARY KEY AUTO_INCREMENT,fee_id INT NOT NULL,entry_id INT NOT NULL UNIQUE,amount DECIMAL(11,2) NOT NULL,paid DATE NOT NULL,treasury INT NOT NULL,reversal INT NULL UNIQUE,FOREIGN KEY(fee_id) REFERENCES shub_fee(id)',
        'shub_member_application': "id INT PRIMARY KEY AUTO_INCREMENT,tax VARCHAR(16) NOT NULL,name VARCHAR(50) NOT NULL,category VARCHAR(50) NOT NULL,received DATE NOT NULL,source VARCHAR(200) NOT NULL,status VARCHAR(12) NOT NULL DEFAULT 'pending',decision DATE NULL,ref VARCHAR(200) NULL,reason VARCHAR(500) NULL,notified DATE NULL,notice_ref VARCHAR(200) NULL,appeal DATE NULL,appeal_ref VARCHAR(200) NULL,appeal_decision DATE NULL,appeal_outcome VARCHAR(12) NULL,appeal_decision_ref VARCHAR(200) NULL,appeal_reason VARCHAR(500) NULL,member_id INT NULL, INDEX(tax,status),FOREIGN KEY(member_id) REFERENCES shub_soci(id)",
        'shub_member_term': 'id INT PRIMARY KEY AUTO_INCREMENT,member_id INT NOT NULL,starts DATE NOT NULL,category VARCHAR(50) NOT NULL,admission_ref VARCHAR(200) NOT NULL,ends DATE NULL,exit_kind VARCHAR(12) NULL,exit_ref VARCHAR(200) NULL, UNIQUE(member_id,starts),FOREIGN KEY(member_id) REFERENCES shub_soci(id)',
    }
    c.execute('USE '+schema)
    for name,fields in tables.items():
        c.execute(f'CREATE TABLE IF NOT EXISTS {name} ({fields}) ENGINE=InnoDB')
        c.execute(f"GRANT INSERT ON {schema}.{name} TO '{user}'@'localhost'")
    c.execute(f"GRANT UPDATE(reversal) ON {schema}.shub_fee_receipt TO '{user}'@'localhost'")
    c.execute(f"GRANT UPDATE(status,decision,ref,reason,notified,notice_ref,appeal,appeal_ref,appeal_decision,appeal_outcome,appeal_decision_ref,appeal_reason,member_id) ON {schema}.shub_member_application TO '{user}'@'localhost'")
    c.execute(f"GRANT UPDATE(ends,exit_kind,exit_ref) ON {schema}.shub_member_term TO '{user}'@'localhost'")
    for code,label in [('QAS','Incasso quota associativa'),('SQA','Storno incasso quota associativa')]:
        c.execute('SELECT descri FROM gaz_001caucon WHERE codice=%s',[code])
        existing=c.fetchone()
        if existing and existing[0]!=label: raise ValueError('Causale preesistente incompatibile: '+code)
        if not existing:
            c.execute('INSERT INTO gaz_001caucon(codice,descri,insdoc,regiva,operat,pay_schedule) VALUES(%s,%s,0,0,0,0)',[code,label])
