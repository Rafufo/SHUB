"""Explicit tests against the dedicated local training books."""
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
class GrantJourney(StaticLiveServerTestCase):
    def setUp(self):
        self.root=settings.BASE_DIR.parent/'.dev/fiscal-lab'
        cfg=json.loads((self.root/'connection.json').read_text())
        self.org=Organization.objects.create(id=cfg['organization'],name='Collaudo contributi')
        self.user=get_user_model().objects.create_user('test-grants',password='Only-local-grants-42')
        self.m=Membership.objects.create(user=self.user,organization=self.org,role='owner')
        self.client.force_login(self.user)
        self.api=f'/api/organizations/{self.org.id}/fatture/'
        self.project='Restauro '+uuid.uuid4().hex[:12];self.day=date.today().isoformat()
    def catalog(self):return self.client.get(self.api,{'grants':1}).json()
    def send(self,action,**params):return self.client.post(self.api,{'action':action,'key':str(uuid.uuid4()),**params},content_type='application/json')
    def test_grant_lifecycle(self):
        def counts():
            with local_admin(self.root) as db,db.cursor() as c:
                c.execute('SELECT (SELECT COUNT(*) FROM gaz_001tesmov),(SELECT COUNT(*) FROM gaz_001tesdoc),(SELECT COUNT(*) FROM gaz_001rigmoi)')
                return c.fetchone()
        before=counts()
        data=self.catalog();acc=next(a['codice'] for a in data['accounts'] if str(a['codice']).startswith('4'));bank=data['treasury'][0]['codice']
        parts=[dict(label='Acconto',due=self.day,amount='600'),dict(label='Saldo',due=self.day,amount='400')]
        args=dict(project=self.project,funder='Fondazione di collaudo',act_ref=self.project,amount='1000',account=acc,awarded=self.day,parts=parts)
        self.assertEqual(self.send('grant_award',**{**args,'amount':'999'}).status_code,422)
        result=self.send('grant_award',**args);self.assertEqual(result.status_code,200,result.content)
        self.assertEqual(self.send('grant_award',**args).status_code,422)
        self.assertEqual(counts(),before)
        def selected():return sorted((p for p in self.catalog()['parts'] if p['award']==result.json()['award']),key=lambda p:p['seq'])
        p=selected()[0];pay=dict(part=p['id'],date=self.day,amount='250',reference='Bonifico di prova',treasury=bank,key=str(uuid.uuid4()))
        first=self.send('grant_collect',**pay);self.assertEqual(first.status_code,200,first.content)
        self.assertEqual(self.send('grant_collect',**pay).json(),first.json())
        self.assertEqual([Decimal(row['residual']) for row in selected()],[350,400])
        self.assertEqual(self.send('grant_collect',**{**pay,'amount':'351','key':str(uuid.uuid4())}).status_code,422)
        reverse=dict(payment=first.json()['id'],date=self.day,reason='Dato di collaudo')
        self.m.role='editor';self.m.save()
        self.assertEqual(self.send('grant_reverse',**reverse).status_code,403)
        self.m.role='owner';self.m.save()
        self.assertEqual(self.send('grant_reverse',**reverse).status_code,200)
        self.assertEqual(self.send('grant_reverse',**reverse).status_code,422)
        self.assertEqual([Decimal(row['residual']) for row in selected()],[600,400])
        lines=self.client.get(self.api,{'grant_entry':first.json()['id']}).json()
        for rows,d,a in [(lines['original'],bank,acc),(lines['reverse'],acc,bank)]:
            self.assertEqual({r['darave']:(r['codcon'],Decimal(r['import'])) for r in rows},{'D':(d,250),'A':(a,250)})
        self.assertEqual(counts(),(before[0]+2,before[1],before[2]))
        self.m.active=False;self.m.save()
        self.assertEqual(self.client.get(self.api,{'grant_entry':first.json()['id']}).status_code,404)

    def test_cost_allocation_across_projects_and_credit(self):
        cat=self.client.get(self.api).json()
        partner=next(p['codice'] for p in cat['partners'] if p['side']=='purchase')
        inv=self.send('issue',side='purchase',partner=partner,number='G-'+uuid.uuid4().hex[:10],
            term=3,date=self.day,lines=[dict(description='Materiali di prova',quantity='1',price='100',vat=1)])
        self.assertEqual(inv.status_code,200,inv.content);doc=inv.json()['id']
        grants=[]
        for i in range(2):
            r=self.send('grant_award',project=self.project+str(i),funder='Fondazione di collaudo',act_ref=self.project+str(i),amount='100',account=420000006,awarded=self.day,parts=[dict(label='Unica',due=self.day,amount='100')])
            self.assertEqual(r.status_code,200,r.content);grants.append(r.json()['award'])
        def alloc(i,amount):return self.send('grant_cost',award=grants[i],doc=doc,amount=amount,basis='Materiali progetto')
        r=alloc(0,'70');self.assertEqual(r.status_code,200,r.content)
        self.assertEqual(alloc(1,'31').status_code,422)
        rest=alloc(1,'30');self.assertEqual(rest.status_code,200,rest.content)
        nc=self.send('credit',source=doc,date=self.day,number='NC-'+uuid.uuid4().hex[:10],lines=[dict(description='Riduzione',quantity='1',price='20',vat=1)])
        self.assertEqual(nc.status_code,200,nc.content)
        def source():return next(s for s in self.catalog()['sources'] if s['id_tes']==doc)
        self.assertEqual(Decimal(source()['base_net']),80)
        self.assertEqual(Decimal(source()['allocated']),100)
        self.assertEqual(alloc(1,'1').status_code,422)
        self.assertEqual(self.send('grant_unassign',allocation=rest.json()['allocation'],reason='Nota di credito').status_code,200)
        self.assertEqual(Decimal(source()['allocated']),70)
        self.assertEqual(alloc(1,'10').status_code,200)

    def test_browser(self):
        with sync_playwright() as pw:
            browser=pw.chromium.launch(channel='chromium')
            try:
                page=browser.new_page();page.goto(self.live_server_url)
                page.locator('#username').fill(self.user.username);page.locator('#password').fill('Only-local-grants-42')
                page.locator('#loginForm button').click();page.locator('#entities button').first.click();page.locator('#grantLink').click()
                expect(page.locator('#awarded')).not_to_have_text('—');page.get_by_text('Registra concessione').click()
                for k,v in dict(project=self.project,funder='Ente di prova',act_ref=self.project,amount='800',awarded=self.day).items():page.locator(f'#award [name={k}]').fill(v)
                page.locator('#award select').select_option('420000006')
                for k,v in dict(label='Unica soluzione',due=self.day,amount='800').items():page.locator(f'#partsInput [data-field={k}]').fill(v)
                page.get_by_role('button',name='Salva concessione').click()
                expect(page.locator('#balance')).to_contain_text('800,00')
                page.locator('#parts button').click()
                page.locator('#collect [name=amount]').fill('300');page.locator('#collect [name=reference]').fill('Incasso dimostrativo')
                page.locator('#collect button').click();expect(page.locator('#balance')).to_contain_text('500,00')
                page.locator('#payments button').first.click();expect(page.locator('#ledger')).to_contain_text('300,00')
            finally:browser.close()
