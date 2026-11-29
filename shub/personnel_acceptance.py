"""Real GAzie bookkeeping and browser checks in disposable isolated organizations."""
import csv
import io
import tempfile
import uuid
from datetime import date
from decimal import Decimal
from pathlib import Path
from django.conf import settings
from django.contrib.auth import get_user_model
from django.contrib.staticfiles.testing import StaticLiveServerTestCase
from django.test import override_settings
from django.utils import timezone
from playwright.sync_api import sync_playwright,expect
from core.models import Organization,Membership,PersonnelBatch,PersonnelCommand
from core.finance_setup import local_admin,provision
from core.finance import binding,execute
from core.personnel_forms import COLUMNS


@override_settings(DEBUG=True)
class PersonnelAccounting(StaticLiveServerTestCase):
    def setUp(self):
        folder=tempfile.TemporaryDirectory();self.addCleanup(folder.cleanup)
        config=override_settings(PRIVATE_DOCUMENT_ROOT=Path(folder.name));config.enable();self.addCleanup(config.disable)
        self.org=Organization.objects.create(name='ETS collaudo personale')
        self.user=get_user_model().objects.create_user('test-personale',password='Only-test-Personnel-21')
        Membership.objects.create(organization=self.org,user=self.user,role='owner')
        root=settings.BASE_DIR.parent/'.dev/fiscal-lab';schema='shub_'+self.org.pk.hex
        def cleanup():
            with local_admin(root) as db,db.cursor() as c:
                c.execute('SELECT @@datadir,@@port');directory,port=c.fetchone()
                assert Path(directory).resolve()==(root/'mysql').resolve() and port==3317
                c.execute('DROP DATABASE IF EXISTS '+schema)
                c.execute(f"DROP USER IF EXISTS 's_{self.org.pk.hex[:26]}'@'localhost'")
            (root/'books'/f'{self.org.pk}.json').unlink(missing_ok=True)
        self.addCleanup(cleanup)
        provision(self.org,{'name':self.org.name,'tax':'00000000000','vat':'00000000000'})
        self.cfg=binding(self.org.pk);self.day=timezone.localdate();self.batch=str(uuid.uuid4())
        self.cat=self.read('staff_catalog');self.cost=self.cat['costs'][0]['codice'];self.bank=self.cat['treasury'][-1]['codice']
        self.debts=[r['codice'] for r in self.cat['debts'][:3]]
        self.row=dict(name='Anna Verdi',tax_code='VRDNNA80A01H501X',kind='employee',area='A',gross='2000',employer='600',net='1500',tax='300',social='800')
        self.row2=dict(name='Mario Rossi',tax_code='RSSMRA80A01H501X',kind='collaborator',area='E',gross='1000',employer='300',net='750',tax='150',social='400')
        self.payload=dict(action='staff_post',key=str(uuid.uuid4()),batch=self.batch,actor='test',date=str(self.day),period=str(self.day.replace(day=1)),reference='Paghe 1',
            gross_account=self.cost,employer_account=self.cost,net_account=self.debts[0],tax_account=self.debts[1],social_account=self.debts[2],
            net_due=str(self.day),tax_due=str(self.day),social_due=str(self.day),lines=[self.row,self.row2])
        self.base=f'/organizations/{self.org.pk}/personale/'

    def read(self,action,**values):return execute(self.cfg,dict(action=action,actor='test',**values))
    def write(self,action,**values):return execute(self.cfg,dict(action='staff_'+action,actor='test',key=str(uuid.uuid4()),batch=self.batch,date=str(self.day),**values))
    def dues(self):return self.read('staff_catalog')['dues']
    def payments(self):return self.read('staff_detail',batch=self.batch)['payments']

    def test_costs_liabilities_partial_bulk_payments_and_reversals(self):
        posted=execute(self.cfg,self.payload);self.assertEqual(execute(self.cfg,self.payload),posted)
        with self.assertRaises(ValueError):execute(self.cfg,{**self.payload,'key':str(uuid.uuid4()),'batch':str(uuid.uuid4())})
        due=next(d for d in self.dues() if d['tax_code']==self.row['tax_code'] and d['kind']=='net')
        part=self.write('pay',treasury=self.bank,reference='Bonifico parziale',payments=[dict(due=due['id'],amount='500',expected=due['remaining'])])
        due=next(d for d in self.dues() if d['id']==due['id']);self.assertEqual(Decimal(due['remaining']),1000)
        with self.assertRaises(ValueError):self.write('pay',treasury=self.bank,reference='Eccedenza',payments=[dict(due=due['id'],amount='1001',expected=due['remaining'])])
        with self.assertRaises(ValueError):self.write('cancel',reason='Pagamenti ancora attivi')
        dues=self.dues();before=len(self.payments())
        with self.assertRaises(ValueError):self.write('pay',treasury=self.bank,reference='Gruppo non valido',payments=[dict(due=dues[0]['id'],amount='1',expected=dues[0]['remaining']),dict(due=dues[1]['id'],amount='1',expected='0')])
        self.assertEqual(len(self.payments()),before)
        with self.assertRaises(ValueError):self.write('pay',treasury=self.bank,reference='Altro prospetto',payments=[dict(due=9999999,amount='1',expected='1')])
        for kind in ('net','tax','social'):
            rows=[d for d in self.dues() if d['kind']==kind and Decimal(d['remaining'])>0]
            self.write('pay',treasury=self.bank,reference='Saldo '+kind,payments=[dict(due=d['id'],amount=d['remaining'],expected=d['remaining']) for d in rows])
        self.assertEqual(sum(Decimal(d['remaining']) for d in self.dues()),0)
        report=self.read('cash_report',year=self.day.year)
        self.assertEqual(sum(Decimal(r['flow']) for r in report['lines']),Decimal('-3900'))
        self.assertEqual(sum(Decimal(r['flow']) for r in report['lines'] if r['automatic_area']=='A'),Decimal('-2600'))
        self.assertFalse(any(int(r['id_tes'])==posted['entry'] for r in report['lines']))
        with local_admin(settings.BASE_DIR.parent/'.dev/fiscal-lab') as db,db.cursor() as c:
            c.execute('USE '+self.cfg['database'])
            c.execute('SELECT SUM(IF(darave="D",import,-import)) FROM gaz_001rigmoc WHERE codcon=%s',[self.cost]);self.assertEqual(c.fetchone()[0],Decimal('3900'))
            c.execute('SELECT id_tes FROM gaz_001rigmoc GROUP BY id_tes HAVING SUM(IF(darave="D",import,-import))<>0');self.assertEqual(c.fetchall(),())
        for payment in self.payments():self.write('reverse',payment=payment['id'],reason='Rettifica di collaudo')
        self.assertEqual(sum(Decimal(d['remaining']) for d in self.dues()),Decimal('3900'))
        self.write('cancel',reason='Rettifica prospetto')
        self.assertEqual(self.dues(),[])
        report=self.read('cash_report',year=self.day.year);self.assertEqual(sum(Decimal(r['flow']) for r in report['lines']),0)

    def test_invalid_summary_does_not_create_journal(self):
        with self.assertRaises(ValueError):execute(self.cfg,{**self.payload,'lines':[self.row,{**self.row2,'net':'751'}]})
        self.assertEqual(self.read('staff_catalog')['batches'],[])
        with self.assertRaises(ValueError):execute(self.cfg,{**self.payload,'lines':[self.row,self.row]})
        self.assertEqual(self.read('staff_catalog')['batches'],[])
        with self.assertRaises(ValueError):execute(self.cfg,{**self.payload,'tax_account':self.debts[0]})

    def test_browser_csv_posting_payment_report(self):
        out=io.StringIO(newline='');writer=csv.DictWriter(out,fieldnames=COLUMNS,delimiter=';');writer.writeheader();writer.writerow(self.row)
        with sync_playwright() as pw:
            browser=pw.chromium.launch(channel='chromium');page=browser.new_page(viewport={'width':1440,'height':1000});errors=[]
            page.on('pageerror',lambda exc:errors.append(str(exc)))
            page.goto(self.live_server_url);page.locator('#username').fill('test-personale');page.locator('#password').fill('Only-test-Personnel-21');page.locator('#loginForm button').click()
            expect(page.locator('#entities')).to_be_visible();page.locator('#entities button').click()
            page.locator('#personnelLink').click()
            page.get_by_text('+ Nuovo prospetto retributivo',exact=True).click()
            form=page.locator('#staff-create');form.locator('[name=period]').fill(self.day.strftime('%Y-%m'));form.locator('[name=reference]').fill('Paghe browser');form.get_by_role('button').click()
            page.get_by_text('Importa riepilogo paghe CSV',exact=True).click();form=page.locator('#staff-import')
            form.locator('[name=file]').set_input_files({'name':'paghe.csv','mimeType':'text/csv','buffer':out.getvalue().encode()});form.get_by_role('button',name='Importa e mostra anteprima').click()
            expect(page.locator('#staff-lines')).to_contain_text('Anna Verdi');expect(page.locator('.pill')).to_have_text('Da verificare')
            page.get_by_text('Verifica e contabilizza il prospetto',exact=True).first.click();form=page.locator('#staff-post')
            for field in ['date','net_due','tax_due','social_due']:form.locator('[name='+field+']').fill(str(self.day))
            for k in ('gross','employer'):form.locator('[name='+k+'_account]').select_option(str(self.cost))
            for k,account in zip(('net','tax','social'),self.debts):form.locator('[name='+k+'_account]').select_option(str(account))
            form.locator('[name=confirmed]').check();form.get_by_role('button').click();expect(page.locator('.pill')).to_have_text('Contabilizzato')
            page.get_by_text('Registra pagamento parziale o saldo individuale',exact=True).first.click();form=page.locator('#staff-pay')
            due=next(d for d in self.dues() if d['kind']=='net')
            form.locator('[name=due]').select_option(str(due['id']));form.locator('[name=date]').fill(str(self.day));form.locator('[name=amount]').fill('500')
            form.locator('[name=treasury]').select_option(str(self.bank));form.locator('[name=reference]').fill('Bonifico già eseguito');form.locator('[name=confirmed]').check();form.get_by_role('button').click()
            expect(page.locator('.metrics')).to_contain_text('2.100,00')
            page.get_by_text('Registra saldo complessivo per categoria',exact=True).first.click();form=page.locator('#staff-bulk')
            form.locator('[name=kind]').select_option('tax');form.locator('[name=date]').fill(str(self.day));form.locator('[name=treasury]').select_option(str(self.bank));form.locator('[name=reference]').fill('Quietanza versamento');form.locator('[name=confirmed]').check();form.get_by_role('button').click()
            expect(page.locator('.metrics')).to_contain_text('1.800,00')
            with page.expect_download() as download:page.get_by_role('link',name='Scarica prospetto stampabile').click()
            self.assertIn('Quietanza versamento',Path(download.value.path()).read_text(encoding='utf8'))
            page.screenshot(path=str(settings.BASE_DIR.parent/'.dev/personnel-claim.png'),full_page=True)
            page.set_viewport_size({'width':390,'height':844});self.assertTrue(page.evaluate('document.documentElement.scrollWidth<=innerWidth+1'))
            self.assertFalse(errors,errors);browser.close()
        self.assertEqual(PersonnelBatch.objects.get(organization=self.org).status,'posted')
        self.assertEqual(PersonnelCommand.objects.filter(status='done').count(),3)
