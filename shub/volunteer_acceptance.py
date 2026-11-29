"""Real GAzie verification in a temporary isolated book; includes the user journey."""
import hashlib
import json
import tempfile
import uuid
from datetime import date
from decimal import Decimal
from pathlib import Path

from django.conf import settings
from django.contrib.auth import get_user_model
from django.contrib.staticfiles.testing import StaticLiveServerTestCase
from django.core.files.base import ContentFile
from django.test import override_settings
from django.utils import timezone
from playwright.sync_api import sync_playwright, expect

from core.models import Organization, Membership, Document, DocumentVersion, Volunteer, VolunteerPolicy, VolunteerInsurance, VolunteerClaim, VolunteerExpense
from core.finance_setup import local_admin,provision
from core.finance import binding,execute
from core.documents import storage


@override_settings(DEBUG=True)
class VolunteerAccounting(StaticLiveServerTestCase):
    def setUp(self):
        self.folder=tempfile.TemporaryDirectory();self.addCleanup(self.folder.cleanup)
        self.override=override_settings(PRIVATE_DOCUMENT_ROOT=Path(self.folder.name));self.override.enable();self.addCleanup(self.override.disable)
        self.org=Organization.objects.create(name='ETS test rimborsi')
        self.user=get_user_model().objects.create_user('test-volontari',password='Only-testing-Volunteer-21')
        self.member=Membership.objects.create(organization=self.org,user=self.user,role='owner')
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
        self.config=binding(self.org.pk);self.day=timezone.localdate();self.v=uuid.uuid4()
        self.cat=execute(self.config,dict(action='volunteers',volunteer=str(self.v),actor='test'))
        self.cost=self.cat['costs'][0]['codice'];self.debt=self.cat['debts'][0]['codice'];self.asset=self.cat['assets'][0]['codice'];self.bank=self.cat['treasury'][-1]['codice']
        self.base=f'/organizations/{self.org.pk}/volontari/'
        self.client.force_login(self.user)

    def send(self,action,**values):
        return execute(self.config,dict(action='volunteer_'+action,key=str(uuid.uuid4()),volunteer=str(self.v),actor='test',date=str(self.day),**values))

    def book(self):return execute(self.config,dict(action='volunteers',volunteer=str(self.v),actor='test'))

    def doc(self,text):
        content=text.encode();d=Document.objects.create(organization=self.org,title=text)
        key=storage().save(str(uuid.uuid4()),ContentFile(content))
        return DocumentVersion.objects.create(document=d,storage_key=key,original_name=text+'.txt',sha256=hashlib.sha256(content).hexdigest(),size=len(content),uploaded_by=self.user)

    def test_journal_advances_offsets_returns_reversals_and_replay(self):
        advance=self.send('advance',amount='100',treasury=self.bank,asset=self.asset,area='A',reference='Anticipo visita')
        claim=str(uuid.uuid4())
        payload=dict(action='volunteer_approve',key=str(uuid.uuid4()),volunteer=str(self.v),actor='test',date=str(self.day),
            claim=claim,amount='80',cost=self.cost,debt=self.debt,area='A',due=str(self.day),label='Nota spese 1',evidence_hashes=['a'*64])
        approval=execute(self.config,payload)
        self.assertEqual(execute(self.config,payload),approval)
        with self.assertRaises(ValueError):self.send('approve',claim=str(uuid.uuid4()),amount='80',cost=self.cost,debt=self.debt,area='A',due=str(self.day),label='Duplicato',evidence_hashes=['a'*64])
        use=self.send('offset',claim=claim,advance=advance['movement'],amount='60',reference='Giustificativi verificati')
        pay=self.send('payment',claim=claim,amount='20',treasury=self.bank,reference='Saldo già pagato')
        ret=self.send('return',advance=advance['movement'],amount='40',treasury=self.bank,reference='Restituzione eccedenza')
        book=self.book();self.assertEqual(Decimal(book['claims'][0]['remaining']),0);self.assertEqual(Decimal(book['advances'][0]['remaining']),0)
        for kind,values in [('payment',dict(claim=claim,amount='0.01',treasury=self.bank,reference='Troppo')),
                            ('return',dict(advance=advance['movement'],amount='0.01',treasury=self.bank,reference='Troppo')),
                            ('reverse',dict(movement=advance['movement'],reason='Non ancora possibile')),
                            ('cancel',dict(claim=claim,reason='Non ancora possibile'))]:
            with self.assertRaises(ValueError):self.send(kind,**values)
        report=execute(self.config,dict(action='cash_report',actor='test',year=self.day.year))
        pay_line=next(r for r in report['lines'] if int(r['id_tes'])==pay['entry'])
        self.assertEqual(pay_line['automatic_area'],'A')
        self.assertEqual(sum(Decimal(r['flow']) for r in report['lines']),Decimal('-80'))
        self.assertFalse(any(int(r['id_tes'])==approval['entry'] for r in report['lines']))
        with local_admin(settings.BASE_DIR.parent/'.dev/fiscal-lab') as db,db.cursor() as c:
            c.execute('USE '+self.config['database'])
            c.execute('SELECT SUM(IF(darave="D",import,-import)) FROM gaz_001rigmoc WHERE codcon=%s',[self.cost]);self.assertEqual(c.fetchone()[0],Decimal('80'))
            c.execute('SELECT id_tes FROM gaz_001rigmoc GROUP BY id_tes HAVING SUM(IF(darave="D",import,-import))<>0');self.assertEqual(c.fetchall(),())
        for move in (pay,use,ret):self.send('reverse',movement=move['movement'],reason='Errore di collaudo')
        self.send('cancel',claim=claim,reason='Richiesta rettificata')
        self.send('reverse',movement=advance['movement'],reason='Anticipo registrato per errore')
        report=execute(self.config,dict(action='cash_report',actor='test',year=self.day.year))
        self.assertEqual(sum(Decimal(r['flow']) for r in report['lines']),0)

    def test_browser_documented_claim_to_real_payment(self):
        v=Volunteer.objects.create(id=self.v,organization=self.org,number=1,name='Anna Verdi',tax_code='VRDNNA80A01H501X',
            birth_date=date(1980,1,1),birth_place='Roma',residence='Roma',started=self.day.replace(month=1,day=1))
        policy=VolunteerPolicy.objects.create(organization=self.org,reference='Delibera rimborsi',decided=self.day.replace(month=1,day=1),conditions='Rimborso biglietti del treno per le visite culturali.',document=self.doc('Regolamento'))
        VolunteerInsurance.objects.create(volunteer=v,insurer='Polizza di collaudo',reference='P1',starts=self.day.replace(month=1,day=1),ends=self.day,document=self.doc('Assicurazione'))
        with sync_playwright() as pw:
            browser=pw.chromium.launch(channel='chromium');page=browser.new_page(viewport={'width':1440,'height':1000})
            errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
            page.goto(self.live_server_url)
            page.locator('#username').fill('test-volontari');page.locator('#password').fill('Only-testing-Volunteer-21')
            page.locator('#loginForm button').click();expect(page.locator('#entities')).to_be_visible()
            page.goto(self.live_server_url+self.base+str(v.pk)+'/')
            page.get_by_text('+ Nuova richiesta di rimborso',exact=True).click()
            form=page.locator('#claimForm');form.locator('[name=policy]').select_option(str(policy.pk))
            form.locator('[name=activity]').fill('Visita culturale');form.locator('[name=performed]').fill(str(self.day));form.locator('[name=due]').fill(str(self.day))
            form.get_by_role('button',name='Apri richiesta').click()
            page.get_by_text('+ Aggiungi spesa',exact=True).click();form=page.locator('#expenseForm')
            form.locator('[name=spent]').fill(str(self.day));form.locator('[name=description]').fill('Biglietto treno');form.locator('[name=amount]').fill('40')
            form.locator('[name=file]').set_input_files({'name':'biglietto.txt','mimeType':'text/plain','buffer':b'Giustificativo di viaggio - prova'})
            form.get_by_role('button',name='Aggiungi spesa').click()
            page.locator('[name=checked]').check();page.get_by_role('button',name='Invia per approvazione').click()
            page.get_by_text('Approva e contabilizza la richiesta',exact=True).first.click()
            form=page.locator('#finance-approve');form.locator('[name=date]').fill(str(self.day));form.locator('[name=cost]').select_option(str(self.cost));form.locator('[name=debt]').select_option(str(self.debt));form.locator('[name=area]').select_option('A');form.locator('[name=confirmed]').check()
            form.get_by_role('button').click()
            expect(page.locator('.pill')).to_have_text('Approvata')
            page.get_by_text('Registra pagamento effettuato',exact=True).first.click();form=page.locator('#finance-payment')
            form.locator('[name=date]').fill(str(self.day));form.locator('[name=amount]').fill('25');form.locator('[name=treasury]').select_option(str(self.bank));form.locator('[name=reference]').fill('Bonifico già eseguito');form.locator('[name=confirmed]').check();form.get_by_role('button').click()
            expect(page.locator('.metrics')).to_contain_text('15,00')
            with page.expect_download() as download:page.get_by_role('link',name='Scarica prospetto stampabile della richiesta').click()
            self.assertIn('Biglietto treno',Path(download.value.path()).read_text(encoding='utf-8'))
            page.screenshot(path=str(settings.BASE_DIR.parent/'.dev/volunteers-claim.png'),full_page=True)
            page.set_viewport_size({'width':390,'height':844})
            self.assertTrue(page.evaluate('document.documentElement.scrollWidth<=innerWidth+1'))
            self.assertFalse(errors,errors);browser.close()
        self.assertEqual(Decimal(self.book()['claims'][0]['remaining']),Decimal('15'))
        overview=execute(self.config,dict(action='volunteer_overview',actor='test'))
        self.assertEqual(Decimal(overview['claims'][0]['remaining']),Decimal('15'))
        response=self.client.get(self.base)
        self.assertContains(response,'Da liquidare');self.assertContains(response,'15,00')
