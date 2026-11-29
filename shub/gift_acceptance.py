"""Explicit isolated training books only."""
import json
import uuid
from datetime import date
from decimal import Decimal
from django.conf import settings
from django.contrib.auth import get_user_model
from django.contrib.staticfiles.testing import StaticLiveServerTestCase
from django.test import override_settings
from playwright.sync_api import sync_playwright,expect
from core.models import Organization,Membership
from core.finance_setup import local_admin


@override_settings(DEBUG=True)
class GiftJourney(StaticLiveServerTestCase):
    def setUp(self):
        self.root=settings.BASE_DIR.parent/'.dev/fiscal-lab'
        cfg=json.loads((self.root/'connection.json').read_text())
        self.org=Organization.objects.create(id=cfg['organization'],name='Donazioni collaudo')
        self.u=get_user_model().objects.create_user('test-gifts',password='Only-local-gifts-42')
        self.m=Membership.objects.create(user=self.u,organization=self.org,role='owner')
        self.client.force_login(self.u);self.api=f'/api/organizations/{self.org.id}/fatture/'
        self.path=f'/organizations/{self.org.id}/donazioni/'
        self.year=date.today().year;self.day=date.today().isoformat()
        self.label='Prova '+uuid.uuid4().hex[:12]
    def send(self,action,**kwargs):
        return self.client.post(self.api,{'action':action,'key':str(uuid.uuid4()),**kwargs},content_type='application/json')
    def test_accounting_years_and_access(self):
        d=self.client.get(self.api,{'gifts':self.year}).json()
        cash=d['treasury'][0]['codice'];account=next(a['codice'] for a in d['accounts'] if str(a['codice']).startswith('4') and int(a['codice'])%1000000!=0)
        def counts():
            with local_admin(self.root) as db, db.cursor() as c:
                c.execute('SELECT (SELECT COUNT(*) FROM gaz_001tesdoc),(SELECT COUNT(*) FROM shub_fee),(SELECT COUNT(*) FROM gaz_001rigmoi)')
                return c.fetchone()
        before=counts()
        p=self.send('gift_purpose',label=self.label,restricted=True,account=account)
        self.assertEqual(p.status_code,200,p.content)
        self.m.role='editor';self.m.save()
        args=dict(purpose=p.json()['id'],amount='150.00',date=self.day,treasury=cash,anonymous=True,note='restauro',key=str(uuid.uuid4()))
        self.assertEqual(self.send('gift_collect',**args,donor='Incompatibile').status_code,422)
        r=self.send('gift_collect',**args);self.assertEqual(r.status_code,200,r.content)
        self.assertEqual(self.send('gift_collect',**args).json(),r.json())
        receipt=self.path+f"ricevute/{r.json()['receipt']}/"
        self.assertContains(self.client.get(receipt),'donatore anonimo')
        reverse=dict(receipt=r.json()['receipt'],date=f'{self.year+1}-01-01',reason='Errore di attribuzione sintetico')
        self.assertEqual(self.send('gift_reverse',**reverse).status_code,403)
        self.m.role='owner';self.m.save()
        s=self.send('gift_reverse',**reverse);self.assertEqual(s.status_code,200,s.content)
        self.assertEqual(self.send('gift_reverse',**reverse).status_code,422)
        for y in [self.year,self.year+1]:
            rows=self.client.get(self.api,{'gifts':y}).json()['gifts']
            record=next(i for i in rows if i['id']==r.json()['receipt'])
            self.assertEqual(Decimal(record['amount']),150);self.assertEqual(record['reversed_on'],reverse['date'])
        with local_admin(self.root) as db,db.cursor() as c:
            for entry,debit,credit in [(r.json()['entry'],cash,account),(s.json()['entry'],account,cash)]:
                c.execute('SELECT darave,codcon,`import` FROM gaz_001rigmoc WHERE id_tes=%s ORDER BY darave',[entry])
                self.assertEqual(c.fetchall(),(('A',credit,Decimal('150')),('D',debit,Decimal('150'))))
        self.assertEqual(counts(),before)
        self.m.active=False;self.m.save()
        self.assertEqual(self.client.get(receipt).status_code,404)
    def test_browser_to_receipt(self):
        with sync_playwright() as pw:
            browser=pw.chromium.launch(channel='chromium')
            try:
                page=browser.new_page();page.goto(self.live_server_url)
                page.locator('#username').fill(self.u.username);page.locator('#password').fill('Only-local-gifts-42')
                page.locator('#loginForm button').click();page.locator('#entities button').first.click()
                page.locator('#giftsLink').click();expect(page.locator('#gross')).not_to_have_text('—')
                page.get_by_text('Configura una destinazione').click()
                page.locator('#purpose [name=label]').fill(self.label)
                page.locator('#purpose [name=account]').select_option('420000000')
                page.locator('#purpose button').click();expect(page.locator('#notice')).to_contain_text('Destinazione configurata')
                page.locator('#collect [name=amount]').fill('45.25')
                page.locator('#collect [name=purpose]').select_option(label=self.label+' · libera')
                page.locator('#collect [name=donor]').fill(self.label)
                page.locator('#collect button').click();expect(page.locator('#notice')).to_contain_text('Incasso registrato')
                page.locator('#gifts tr').filter(has_text=self.label).get_by_role('link').click()
                expect(page.locator('article')).to_contain_text(self.label)
                expect(page.locator('article')).to_contain_text('Prima nota')
            finally:browser.close()
