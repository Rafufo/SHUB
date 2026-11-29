"""Soci, governance and course refunds on a disposable GAzie company."""
import uuid
from datetime import timedelta
from decimal import Decimal

from django.contrib.staticfiles.testing import StaticLiveServerTestCase
from django.core.files.uploadedfile import SimpleUploadedFile
from django.test import override_settings
from playwright.sync_api import expect, sync_playwright

from core.models import Assembly, NatureGift, RecurringTask
import personnel_acceptance as fixtures


@override_settings(DEBUG=True)
class OperationsAccounting(StaticLiveServerTestCase):
    read = fixtures.PersonnelAccounting.read

    def setUp(self):
        fixtures.PersonnelAccounting.setUp(self)
        self.client.force_login(self.user)
        self.root=f'/organizations/{self.org.pk}/'
        self.soci=self.root+'soci/'
        self.api=f'/api{self.root}fatture/'

    def operation(self,action,url=None,expected=302,**payload):
        url=url or self.soci
        state=self.client.get(url)
        self.assertEqual(state.status_code,200)
        response=self.client.post(url,{'action':action,'revision':state.context['revision'],
            'command':str(uuid.uuid4()),**payload})
        self.assertEqual(response.status_code,expected,response.context and response.context.get('error'))
        return response

    def native(self,action,expected=200,**payload):
        response=self.client.post(self.api,{'action':action,'key':str(uuid.uuid4()),**payload},content_type='application/json')
        self.assertEqual(response.status_code,expected,response.content)
        return response.json()

    def person(self,name,code,day,outcome='admitted'):
        self.operation('apply',date=day,reference='Domanda protocollata',confirmed='on',name=name,tax=code,category='Ordinari')
        application=self.read('member_register')['applications'][0]
        self.operation('decide',url=f'{self.soci}?azione=decide&id={application["id"]}',date=day,reference='Delibera 3',
            confirmed='on',reason='Esame dei requisiti',outcome=outcome)
        return application['id']

    def test_register_reconsideration_assembly_and_fees(self):
        past=(self.day-timedelta(days=130)).isoformat();today=self.day.isoformat()
        self.person('Socio Uno','RSSMRA80A01H501X',past)
        application=self.person('Socio Due','VRDNNA80A01H501X',past,outcome='refused')
        for action,values in [('notify',{}),('appeal',{}),('review',{'outcome':'admitted','reason':'Documenti integrati'})]:
            self.operation(action,url=f'{self.soci}?azione={action}&id={application}',date=past,reference='Documento 123',confirmed='on',**values)
        member_a,member_b=self.read('member_register')['members']
        assembly=self.root+'assemblee/'
        self.operation('create',url=assembly,title='Approvazione bilancio',starts=f'{self.day-timedelta(days=1)}T15:00',place='Sede',notice='Convocazione 7',
            statute='Art. 9 statuto, prima convocazione',voting_months=3,proxy_limit=1,quorum=50,confirmed='on')
        detail=assembly+f'{Assembly.objects.get().pk}/'
        self.operation('presence',url=detail,person=member_a['id'])
        self.operation('presence',url=detail,person=member_b['id'],proxy=member_a['id'],reference='Delega scritta 1')
        values=dict(title='Bilancio',text='Approvazione del bilancio annuale',majority=50,base='represented',strict='on',no=0,abstain=0)
        self.operation('motion',url=detail,expected=400,yes=1,**values)
        self.operation('motion',url=detail,yes=2,**values)
        self.operation('finalize',url=detail,chair='Presidente',secretary='Segretario',proceedings='Relazione e discussione.',confirmed='on')
        self.assertContains(self.client.get(detail+'?verbale=1'),'Approvata')
        self.operation('leave',url=f'{self.soci}?azione=leave&id={member_b["id"]}',date=today,reference='Recesso protocollato',confirmed='on',kind='resigned')
        master=next(a['codice'] for a in self.read('fees',year=self.day.year)['accounts'] if int(a['codice'])%1000000==0)
        plan=self.native('fee_plan',year=self.day.year,category='Ordinari',due=today,amount='50',account=master,decision='Assemblea')['id']
        self.assertEqual(self.native('fee_assign',plan=plan)['assigned'],1)
        self.assertContains(self.client.get(self.soci+'?export=csv'),'Recesso protocollato')
        self.assertEqual(len(Assembly.objects.get().snapshot['participants']),2)

    def test_refunds_with_partial_payment_and_full_payment(self):
        payer=self.native('partner',side='sale',name='Corsi ERP',tax='00000000000',vat_number='00000000000',address='Via Roma 1',
            city='Roma',zip='00100',province='RM')['partner']
        account=self.read('catalog')['defaults']['sale'];day=self.day.isoformat()
        activity=self.native('activity_create',title='Corso digitale',starts=day,capacity=2,mode='invoice',price='100',account=account,vat=1,term=3)['id']
        for index, amount in enumerate(('40.00','122.00'),1):
            booked=self.native('activity_book',activity=activity,participant='Persona '+str(index),reference='P'+str(index),payer=payer)['id']
            invoice=self.native('activity_bill',booking=booked,date=day)['id']
            self.native('settle',source=invoice,amount=amount,date=day,treasury=self.bank)
            args=dict(booking=booked,treasury=self.bank,reason='Corso annullato',reference='Bonifico di prova',date=day,confirmed=True)
            self.native('activity_refund',expected=422,amount='5',**args)
            refund=self.native('activity_refund',amount=amount,**args)
            source=self.read('detail',id=invoice)
            self.assertEqual(Decimal(source['residual']),0)
            self.assertEqual([Decimal(r['amount']) for r in source['schedule'] if r['kind']=='refund'],[Decimal(amount)])
            credit=self.read('detail',id=refund['credit'])
            self.assertEqual(credit['id_parent_doc'],invoice)
            self.assertEqual(Decimal(credit['vat'][0]['impost']),22)
            self.assertEqual(Decimal(self.read('activities',year=self.day.year)['bookings'][0]['refunded']),Decimal(amount))
            self.native('activity_refund',expected=422,amount=amount,**args)
        flows=self.read('cash_report',year=self.day.year)['lines']
        self.assertEqual(sum(Decimal(row['flow']) for row in flows),0)

    def test_nature_donation_post_and_reverse_without_cash(self):
        document=self.client.post(f'/api{self.root}documents/',{'file':SimpleUploadedFile('dichiarazione.pdf',b'Dichiarazione di prova')}).json()['version']['id']
        url=self.root+'donazioni-in-natura/'
        response=self.client.post(url,{'action':'register','donor':'Socio','tax_code':'RSSMRA80A01H501X','goods':'Due vetrine',
            'destination':'Museo','received':self.day.isoformat(),'value':'1200','criteria':'normal','basis':'Stima documentata',
            'confirmed':'on','donor_document':document})
        self.assertEqual(response.status_code,302,response.context and response.context.get('error'))
        accounts=self.read('nature_catalog')['accounts']
        gift=NatureGift.objects.get();asset=next(a for a in accounts if int(a['codice'])//100000000==1)
        revenue=next(a for a in accounts if int(a['codice'])//100000000==4)
        form={'action':'post','target':gift.pk,'debit':asset['codice'],'credit':revenue['codice']}
        response=self.client.post(url,form)
        self.assertEqual(response.status_code,302,response.context and response.context.get('error'))
        gift.refresh_from_db();self.assertTrue(gift.journal)
        posted=self.read('nature_catalog')['postings'][0]
        self.assertEqual(posted['gift'],str(gift.native_key));self.assertEqual(posted['entry'],gift.journal)
        self.assertEqual(self.client.post(url,form).status_code,400)
        self.assertEqual(self.client.post(url,{'action':'reverse','target':gift.pk,'reversed':self.day.isoformat(),'reason':'Reso documentato'}).status_code,302)
        gift.refresh_from_db();self.assertTrue(gift.cancelled)
        self.assertTrue(self.read('nature_catalog')['postings'][0]['reversal'])
        self.assertEqual(self.read('cash_report',year=self.day.year)['lines'],[])

    def test_browser_navigation(self):
        RecurringTask.objects.create(organization=self.org,title='Promemoria di collaudo',starts=self.day,interval=3,reminder_days=5)
        with sync_playwright() as pw:
            browser=pw.chromium.launch(channel='chromium')
            try:
                page=browser.new_page(viewport={'width':390,'height':840});page.goto(self.live_server_url)
                page.locator('#username').fill('test-personale');page.locator('#password').fill('Only-test-Personnel-21')
                page.locator('#loginForm button').click();page.locator('#entities button').click()
                expect(page.locator('#dailyNotices')).to_contain_text('Promemoria di collaudo')
                page.get_by_role('link',name='Gestione ente').click()
                expect(page.get_by_role('heading',name='Libro soci',exact=True)).to_be_visible()
                for link,title in [('Assemblee','Assemblee e verbali'),('Turni','Turni volontari'),('Contratti e presenze','Contratti e presenze'),('Donazioni in natura','Donazioni in natura'),('Promemoria','Promemoria e ricorrenze'),('Inviti','Inviti al team')]:
                    page.get_by_role('navigation',name='Gestione ente').get_by_role('link',name=link,exact=True).click()
                    expect(page.get_by_role('heading',name=title,exact=True)).to_be_visible()
                    assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1'), title
            finally:
                browser.close()
