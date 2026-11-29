"""Opt-in functional tests on the isolated local demonstration books."""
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


@override_settings(DEBUG=True)
class MembershipFeesJourney(StaticLiveServerTestCase):
    def setUp(self):
        cfg=json.loads((settings.BASE_DIR.parent/'.dev/fiscal-lab/connection.json').read_text())
        self.org=Organization.objects.create(id=cfg['organization'],name='Quote collaudo')
        self.user=get_user_model().objects.create_user('test-fees',password='Only-local-fees-42')
        self.member=Membership.objects.create(user=self.user,organization=self.org,role='owner')
        self.client.force_login(self.user)
        self.api=f'/api/organizations/{self.org.id}/fatture/'
        self.page=f'/organizations/{self.org.id}/quote/'
        self.day=date.today().isoformat();self.year=date.today().year
        self.cat='Collaudo '+uuid.uuid4().hex[:12]

    def send(self,action,**kwargs):
        return self.client.post(self.api,{'action':action,'key':str(uuid.uuid4()),**kwargs},content_type='application/json')

    def test_installments_receipt_reversal_and_permissions(self):
        def get():return self.client.get(self.api,{'fees':self.year}).json()
        data=get()
        master=next(r['codice'] for r in data['accounts'] if int(r['codice'])%1000000==0)
        result=self.send('fee_member',name='Socio di prova',tax='T'+uuid.uuid4().hex[:15].upper(),category=self.cat,admitted=self.day)
        self.assertEqual(result.status_code,200,result.content)
        p=self.send('fee_plan',category=self.cat,year=self.year,decision='Verbale di prova',account=master,amount='60.00',due=self.day)
        self.assertEqual(p.status_code,200,p.content)
        self.assertEqual(self.send('fee_assign',plan=p.json()['id']).json()['assigned'],1)
        self.assertEqual(self.send('fee_assign',plan=p.json()['id']).json()['assigned'],0)
        def position():return next(r for r in get()['positions'] if r['category']==self.cat)
        f=position();self.assertEqual(Decimal(f['residual']),60)
        args=dict(fee=f['id'],treasury=data['treasury'][0]['codice'],date=self.day,amount='25.00',key=str(uuid.uuid4()))
        paid=self.send('fee_collect',**args);self.assertEqual(paid.status_code,200,paid.content)
        self.assertEqual(self.send('fee_collect',**args).json(),paid.json())
        self.assertEqual(Decimal(position()['residual']),35)
        self.assertEqual(self.send('fee_collect',**{**args,'amount':'36','key':str(uuid.uuid4())}).status_code,422)
        self.assertEqual(self.send('fee_collect',**{**args,'amount':'35','key':str(uuid.uuid4())}).status_code,200)
        self.assertEqual(Decimal(position()['residual']),0)
        rid=paid.json()['receipt']
        self.member.role='editor';self.member.save()
        self.assertEqual(self.send('fee_reverse',receipt=rid,date=self.day).status_code,403)
        self.member.role='owner';self.member.save()
        self.assertEqual(self.send('fee_reverse',receipt=rid,date=self.day).status_code,200)
        self.assertEqual(self.send('fee_reverse',receipt=rid,date=self.day).status_code,422)
        self.assertEqual(Decimal(position()['residual']),25)
        receipt=self.page+f'ricevute/{rid}/'
        self.assertContains(self.client.get(receipt),'STORNATA')
        self.member.role='viewer';self.member.save()
        self.assertEqual(self.send('fee_collect',**args).status_code,403)
        self.member.active=False;self.member.save()
        self.assertEqual(self.client.get(receipt).status_code,404)

    def test_browser_member_to_receipt(self):
        with sync_playwright() as p:
            browser=p.chromium.launch(channel='chromium')
            try:
                page=browser.new_page()
                page.goto(self.live_server_url);page.locator('#username').fill(self.user.username)
                page.locator('#password').fill('Only-local-fees-42');page.locator('#loginForm button').click()
                page.locator('#entities button').first.click();page.locator('#financeLink').click()
                page.get_by_role('link',name='Soci e quote annuali').click()
                expect(page.locator('#expected')).not_to_have_text('—')
                page.get_by_text('Registra socio già ammesso').click()
                for k,v in dict(name=self.cat,tax='P'+uuid.uuid4().hex[:15].upper(),category=self.cat,admitted=self.day).items():
                    page.locator(f'#member [name={k}]').fill(v)
                page.locator('#member button').click();expect(page.locator('#notice')).to_contain_text('Socio registrato')
                page.get_by_text('Definisci la quota per una categoria').click()
                for k,v in dict(category=self.cat,amount='50',due=self.day,decision='Verbale collaudo').items():
                    page.locator(f'#plan [name={k}]').fill(v)
                page.locator('#plan select').select_option(index=1)
                page.locator('#plan button').click();expect(page.locator('#notice')).to_contain_text('Tariffa salvata')
                page.once('dialog',lambda d:d.accept())
                page.locator('#plans tr').filter(has_text=self.cat).get_by_role('button').click()
                row=page.locator('#positions tr').filter(has_text=self.cat)
                row.get_by_role('button').click()
                page.locator('#payment [name=amount]').fill('20')
                page.locator('#payment button').click()
                expect(row).to_contain_text('30,00')
                page.locator('#receipts tr').filter(has_text=self.cat).get_by_role('link').click()
                expect(page.locator('article')).to_contain_text('Prima nota')
                expect(page.locator('article')).to_contain_text(self.cat)
            finally:browser.close()
