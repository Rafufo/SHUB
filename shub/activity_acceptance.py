"""Opt-in: only the dedicated local training books."""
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
class ActivityJourney(StaticLiveServerTestCase):
    def setUp(self):
        self.root=settings.BASE_DIR.parent/'.dev/fiscal-lab'
        cfg=json.loads((self.root/'connection.json').read_text())
        self.org=Organization.objects.create(id=cfg['organization'],name='Collaudo attività')
        self.u=get_user_model().objects.create_user('test-corsi',password='Only-local-corsi-42')
        self.m=Membership.objects.create(user=self.u,organization=self.org,role='owner')
        self.client.force_login(self.u)
        self.api=f'/api/organizations/{self.org.id}/fatture/'
        self.day=date.today().isoformat();self.year=date.today().year;self.title='Laboratorio '+uuid.uuid4().hex[:12]
    def post(self,action,**fields):
        return self.client.post(self.api,{'key':str(uuid.uuid4()),'action':action,**fields},content_type='application/json')
    def catalog(self):return self.client.get(self.api,{'activities':self.year}).json()
    def test_capacity_accounting_and_cancellation(self):
        def counts():
            with local_admin(self.root) as db,db.cursor() as c:
                c.execute('SELECT (SELECT COUNT(*) FROM gaz_001tesdoc),(SELECT COUNT(*) FROM gaz_001tesmov),(SELECT COUNT(*) FROM shub_fee)')
                return c.fetchone()
        before=counts();payer=self.catalog()['payers'][0]['codice']
        args=dict(title=self.title,starts=self.day,capacity=1,mode='invoice',price='100',account=420000006,vat=1,term=3)
        course=self.post('activity_create',**args)
        self.assertEqual(course.status_code,200,course.content)
        fields=dict(activity=course.json()['id'],payer=payer,participant='Partecipante di prova',reference='P01')
        b=self.post('activity_book',**fields);self.assertEqual(b.status_code,200,b.content);bid=b.json()['id']
        self.assertEqual(self.post('activity_book',**fields).status_code,422)
        self.assertEqual(self.post('activity_book',**{**fields,'reference':'P02'}).status_code,422)
        self.assertEqual(counts(),before)
        invoice=self.post('activity_bill',booking=bid,date=self.day);self.assertEqual(invoice.status_code,200,invoice.content)
        inv=invoice.json()['id']
        self.assertEqual(self.post('activity_bill',booking=bid,date=self.day).json()['id'],inv)
        self.assertEqual(counts(),(before[0]+1,before[1]+1,before[2]))
        cancel=self.post('activity_cancel',booking=bid,reason='Rinuncia di prova',date=self.day)
        self.assertEqual(cancel.status_code,200,cancel.content);self.assertTrue(cancel.json()['credit'])
        self.assertEqual(Decimal(self.client.get(self.api,{'id':inv}).json()['residual']),0)
        second=self.post('activity_book',**fields).json()['id']
        inv2=self.post('activity_bill',booking=second,date=self.day).json()['id']
        pay=dict(source=inv2,date=self.day,amount='40',key=str(uuid.uuid4()))
        self.assertEqual(self.post('settle',**pay).status_code,200);self.assertEqual(self.post('settle',**pay).status_code,200)
        self.assertEqual(self.post('activity_cancel',booking=second,date=self.day,reason='Prova').status_code,422)
        linked=next(b for b in self.catalog()['bookings'] if b['id']==second)
        self.assertEqual(Decimal(linked['residual']),82)
        self.assertEqual(counts(),(before[0]+3,before[1]+4,before[2]))
        self.m.role='viewer';self.m.save()
        self.assertEqual(self.post('activity_book',**fields).status_code,403)
        self.m.active=False;self.m.save();self.assertEqual(self.client.get(self.api,{'activities':self.year}).status_code,404)

    def test_free_activity_in_browser(self):
        with sync_playwright() as pw:
            browser=pw.chromium.launch(channel='chromium')
            try:
                page=browser.new_page();page.goto(self.live_server_url)
                page.locator('#username').fill(self.u.username);page.locator('#password').fill('Only-local-corsi-42')
                page.locator('#loginForm button').click();page.locator('#entities button').first.click();page.locator('#activitiesLink').click()
                expect(page.locator('#courses')).not_to_be_empty()
                page.get_by_text('Nuova attività').click()
                for k,v in dict(title=self.title,starts=self.day,capacity='2').items():page.locator(f'#create [name={k}]').fill(v)
                page.locator('#create button').click();expect(page.locator('#notice')).to_contain_text('Attività creata')
                page.locator('#courses tr').filter(has_text=self.title).get_by_role('button').click()
                page.locator('#book [name=participant]').fill('Ospite sintetico');page.locator('#book [name=reference]').fill('O-01')
                page.locator('#book button').click()
                row=page.locator('#bookings tr').filter(has_text=self.title);expect(row).to_contain_text('Iscrizione confermata')
                expect(row.get_by_text('Prepara fattura')).to_have_count(0)
                row.get_by_text('Annulla iscrizione').click();page.locator('#cancelForm [name=reason]').fill('Rinuncia')
                page.locator('#cancelForm button').click();expect(row).to_contain_text('Annullata · Rinuncia')
            finally:browser.close()
