import json
import uuid
from datetime import date
from decimal import Decimal

from django.conf import settings
from django.contrib.auth import get_user_model
from django.test import TestCase, override_settings
from core.models import Organization, Membership
from core.finance_setup import local_admin


@override_settings(DEBUG=True)
class TreasuryTransfer(TestCase):
    def setUp(self):
        self.root = settings.BASE_DIR.parent / '.dev/fiscal-lab'
        config = json.loads((self.root/'connection.json').read_text())
        self.org = Organization.objects.create(id=config['organization'],name='Laboratorio tesoreria')
        self.user = get_user_model().objects.create_user('tesoriere')
        self.member = Membership.objects.create(organization=self.org,user=self.user,role='editor')
        self.client.force_login(self.user)
        self.path = f'/organizations/{self.org.id}/tesoreria/'
        page = self.client.get(self.path)
        cash,bank = [a['codice'] for a in page.context['accounts'][:2]]
        self.values = dict(source=cash,destination=bank,amount='123.45',date=date.today().isoformat(),
                           description='Versamento di collaudo',key=str(uuid.uuid4()))

    def test_post_replay_and_open_journal(self):
        with local_admin(self.root) as db, db.cursor() as c:
            counts = 'SELECT (SELECT COUNT(*) FROM gaz_001tesmov),(SELECT COUNT(*) FROM gaz_001tesdoc),(SELECT COUNT(*) FROM gaz_001paymov),(SELECT COUNT(*) FROM gaz_001rigmoi)'
            c.execute(counts)
            before=c.fetchone()
        result=self.client.post(self.path,self.values)
        self.assertEqual(result.status_code,302,result.content)
        self.assertEqual(self.client.post(self.path,self.values).url,result.url)
        page=self.client.get(result.url)
        entry=page.context['selected']
        self.assertContains(page,'class="selected"')
        day=self.values['date']
        journal=self.client.get(self.path.replace('tesoreria','contabilita'),dict(start=day,end=day,account=self.values['destination'],entry=entry))
        self.assertEqual({(r['darave'],int(r['codcon']),Decimal(r['import'])) for r in journal.context['entry']},
                         {('A',self.values['source'],Decimal('123.45')),('D',self.values['destination'],Decimal('123.45'))})
        with local_admin(self.root) as db,db.cursor() as c:
            c.execute(counts)
            self.assertEqual(c.fetchone(),(before[0]+1,*before[1:]))

    def test_invalid_and_read_only(self):
        for change in [dict(source=self.values['destination']),dict(destination='1'),dict(amount='0')]:
            self.assertEqual(self.client.post(self.path,{**self.values,**change}).status_code,422)
        self.member.role='viewer'
        self.member.save()
        self.assertNotContains(self.client.get(self.path),'Registra giroconto')
        self.assertEqual(self.client.post(self.path,self.values).status_code,403)
        self.member.delete()
        self.assertEqual(self.client.get(self.path).status_code,404)

    def test_cashbook_reconciles_transfer_across_accounts(self):
        path = self.path + 'giornale/'
        period = dict(start=self.values['date'], end=self.values['date'])
        before = self.client.get(path,period)
        self.assertContains(before,'Disponibilità contabile finale')
        balances = {a['codice']:a['closing'] for a in before.context['accounts']}
        response = self.client.post(self.path,self.values)
        self.assertEqual(response.status_code,302)
        entry = self.client.get(response.url).context['selected']
        self.member.role='viewer'
        self.member.save()
        for field, sign in [('source',-1),('destination',1)]:
            account = self.values[field]
            page = self.client.get(path,{**period,'account':account})
            self.assertEqual(page.context['current']['closing'], balances[account]+sign*Decimal('123.45'))
            self.assertEqual(page.context['total'],before.context['total'])
            rows = page.context['lines']
            line = next(r for r in rows if str(r['id_tes'])==entry)
            self.assertEqual(line['incoming' if sign==1 else 'outgoing'], Decimal('123.45'))
            self.assertEqual(rows[-1]['running'],page.context['current']['closing'])
            self.assertContains(page,'#scrittura')
        self.assertEqual(self.client.get(path,{**period,'account':1}).status_code,400)
        self.member.delete()
        self.assertEqual(self.client.get(path,period).status_code,404)

    def test_statement_import_and_match(self):
        from django.core.files.uploadedfile import SimpleUploadedFile
        from core.models import BankStatementLine
        transfer=self.client.post(self.path,self.values)
        entry=self.client.get(transfer.url).context["selected"]
        path=self.path+"riconciliazione/"
        account=self.values["destination"]
        def upload(rows):
            content=("riferimento;data;importo;descrizione\n"+rows).encode()
            return self.client.post(path,dict(action="import",account=account,file=SimpleUploadedFile("banca.csv",content)))
        day=self.values["date"]
        record=f"ABC;{day};123,45;Versamento\n"
        self.assertEqual(upload(record).status_code,302)
        self.assertEqual(upload(record).status_code,302)
        self.assertEqual(upload(f"XYZ;{day};1;Altra\nABC;{day};123,46;Versamento\n").status_code,422)
        self.assertEqual(BankStatementLine.objects.count(),1)
        line=BankStatementLine.objects.get()
        query=dict(account=account,line=line.pk)
        choices=self.client.get(path,query).context["candidates"]
        candidate=next(c for c in choices if str(c["id_tes"])==entry)
        match=dict(**query,journal_line=candidate["id_rig"])
        self.assertEqual(self.client.post(path,{**match,"action":"match"}).status_code,302)
        self.assertEqual(upload(record.replace("ABC","DEF")).status_code,302)
        other=BankStatementLine.objects.get(reference="DEF")
        self.assertEqual(self.client.post(path,{**match,"line":other.pk,"action":"match"}).status_code,422)
        self.assertEqual(self.client.post(path,{**match,"action":"undo"}).status_code,302)
        line.refresh_from_db()
        self.assertIsNone(line.journal_line)
        self.member.role='viewer'
        self.member.save()
        self.assertEqual(self.client.post(path,{**match,"action":"match"}).status_code,403)
    def test_group_match_requires_exact_total_and_releases_all_parts(self):
        from core.models import BankStatementLine
        entries = []
        for amount in ('33.11','66.89'):
            response = self.client.post(self.path,{**self.values,'key':str(uuid.uuid4()),'amount':amount})
            entries.append(self.client.get(response.url).context['selected'])
        path = self.path+'riconciliazione/'
        account = self.values['destination']
        line = BankStatementLine.objects.create(organization=self.org,account=account,amount=100,
            booked=self.values['date'],reference='BONIFICO-100',description='Pagamento cumulativo')
        query = dict(account=account,line=line.pk)
        choices = self.client.get(path,query).context['candidates']
        ids = [r['id_rig'] for r in choices if str(r['id_tes']) in entries]
        self.assertEqual(len(ids),2)
        for bad in [ids[:1],[ids[0],ids[0]]]:
            response = self.client.post(path,{**query,'action':'match','journal_line':bad})
            self.assertEqual(response.status_code,422)
            self.assertFalse(line.parts.exists())
        result = self.client.post(path,{**query,'action':'match','journal_line':ids})
        self.assertEqual(result.status_code,302)
        self.assertSetEqual(set(line.parts.values_list('journal_line',flat=True)),set(map(int,ids)))
        other = BankStatementLine.objects.create(organization=self.org,account=account,amount=100,
            booked=self.values['date'],reference='ALTRO',description='Seconda distinta')
        self.assertEqual(self.client.post(path,{**query,'line':other.pk,'action':'match','journal_line':ids}).status_code,422)
        line.refresh_from_db()
        self.assertEqual(self.client.post(path,{**query,'action':'undo','journal_line':line.journal_line}).status_code,302)
        self.assertFalse(line.parts.exists())
        self.assertEqual(self.client.post(path,{**query,'line':other.pk,'action':'match','journal_line':ids}).status_code,302)

    def test_net_receipt_matches_only_with_verified_deduction(self):
        from core.models import BankStatementLine
        path = self.path+'riconciliazione/'
        account = self.values['destination']
        entries = []
        for origin,destination,amount in [(self.values['source'],account,'100'),(account,self.values['source'],'2.75')]:
            response = self.client.post(self.path,{**self.values,'source':origin,'destination':destination,
                                                  'amount':amount,'key':str(uuid.uuid4())})
            entries.append(self.client.get(response.url).context['selected'])
        line = BankStatementLine.objects.create(organization=self.org,account=account,amount=Decimal('97.25'),
            booked=self.values['date'],reference='NET-TEST',description='Accredito netto di prova')
        query = dict(account=account,line=line.pk)
        ordinary = self.client.get(path,query)
        self.assertFalse(any(str(r['id_tes']) in entries for r in ordinary.context['candidates']))
        net = self.client.get(path,{**query,'mode':'net'})
        rows = [r for r in net.context['candidates'] if str(r['id_tes']) in entries]
        self.assertEqual({r['signed'] for r in rows},{Decimal('100'),Decimal('-2.75')})
        ids = [r['id_rig'] for r in rows]
        command = {**query,'journal_line':ids,'action':'match'}
        self.assertEqual(self.client.post(path,command).status_code,422)
        self.assertEqual(self.client.post(path,{**command,'journal_line':ids[:1],'mode':'net'}).status_code,422)
        self.assertFalse(line.parts.exists())
        self.assertEqual(self.client.post(path,{**command,'mode':'net'}).status_code,302)
        self.assertEqual(line.parts.count(),2)

    def test_period_distinguishes_unmatched_from_cross_date_match(self):
        from datetime import timedelta
        from core.models import BankStatementLine
        result = self.client.post(self.path,self.values)
        entry = self.client.get(result.url).context['selected']
        day = date.fromisoformat(self.values['date'])
        account = self.values['destination']
        other_day = day + timedelta(days=1)
        base = self.path+'riconciliazione/'
        path = base+'periodo/'
        statement = BankStatementLine.objects.create(organization=self.org,account=account,
            booked=other_day,amount=Decimal('123.45'),reference='CROSS',description='Versamento')
        def report(d):
            return self.client.get(path,dict(account=account,start=d,end=d))
        before = report(day)
        row = next(r for r in before.context['ledger_open'] if str(r['id_tes'])==entry)
        self.assertEqual(report(other_day).context['bank_open'],[statement])
        self.assertEqual(self.client.post(base,dict(account=account,line=statement.pk,
            action='match',journal_line=row['id_rig'])).status_code,302)
        after = report(day)
        self.assertFalse(any(str(r['id_tes'])==entry for r in after.context['ledger_open']))
        self.assertEqual(after.context['difference'],before.context['difference'])
        self.assertFalse(report(other_day).context['bank_open'])
        self.assertEqual(report(other_day).context['bank_total'],Decimal('123.45'))
        self.assertEqual(self.client.get(path,dict(account=1)).status_code,400)
        self.member.delete()
        self.assertEqual(report(day).status_code,404)
