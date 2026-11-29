"""Opt-in end-to-end test. Writes only to the dedicated, visible training books."""
import json
import uuid
from decimal import Decimal
from datetime import date
from django.conf import settings
from django.test import override_settings
from django.contrib.auth import get_user_model
from django.contrib.staticfiles.testing import StaticLiveServerTestCase
from playwright.sync_api import sync_playwright, expect
from core.models import Organization, Membership
from core.finance import execute
from core.finance import binding


@override_settings(DEBUG=True)
class FiscalJourney(StaticLiveServerTestCase):
    def setUp(self):
        self.config = json.loads((settings.BASE_DIR.parent/'.dev/fiscal-lab/connection.json').read_text())
        self.org = Organization.objects.create(id=self.config['organization'],name='Collaudo economico')
        self.user = get_user_model().objects.create_user('test-finance',password='Local-test-account-21')
        self.member = Membership.objects.create(user=self.user,organization=self.org,role='owner')
        self.api = f'/api/organizations/{self.org.id}/fatture/'
        self.client.force_login(self.user)

    def test_browser(self):
        errors=[]
        with sync_playwright() as pw:
            browser=pw.chromium.launch(channel='chromium')
            try:
                page=browser.new_page()
                page.on('pageerror',lambda exc: errors.append(str(exc)))
                page.goto(self.live_server_url)
                page.locator('#username').fill('test-finance')
                page.locator('#password').fill('Local-test-account-21')
                page.locator('#loginForm button').click()
                page.locator('#entities button').first.click()
                page.locator('#financeLink').click()
                page.get_by_role('button',name='+ Fattura di vendita').click()
                page.locator('#term').select_option('3')
                page.locator('[data-field=description]').fill('Prestazione sintetica di collaudo')
                page.locator('[data-field=quantity]').fill('2')
                page.locator('[data-field=price]').fill('50')
                page.locator('[data-field=vat]').select_option('1')
                page.locator('#confirmDoc').click()
                expect(page.locator('#total')).to_contain_text('122,00')
                expect(page.locator('#journal')).to_contain_text('100,00')
                page.get_by_role('button',name='Registra incasso').click()
                page.locator('#amount').fill('40')
                page.locator('#confirmPayment').click()
                expect(page.locator('#residual')).to_contain_text('82,00')
                page.get_by_role('button',name='Registra nota di credito').click()
                page.locator('[data-field=description]').fill('Abbuono su prestazione')
                page.locator('[data-field=price]').fill('10')
                page.locator('[data-field=vat]').select_option('1')
                page.locator('#confirmDoc').click()
                expect(page.locator('#docName')).to_contain_text('Nota di credito')
                expect(page.locator('#total')).to_contain_text('12,20')
                page.get_by_role('button',name='+ Fattura di acquisto').click()
                page.locator('#external').fill('TEST-'+uuid.uuid4().hex[:10])
                page.locator('#term').select_option('3')
                page.locator('[data-field=description]').fill('Servizio acquistato')
                page.locator('[data-field=price]').fill('200')
                page.locator('[data-field=vat]').select_option('1')
                page.locator('#confirmDoc').click()
                expect(page.locator('#total')).to_contain_text('244,00')
                number = page.locator('#docName').inner_text().split(' n. ')[-1]
                page.locator('#dueDirection').select_option('AFA')
                rates = page.locator('#dueList tbody tr').filter(has_text=number)
                rates.first.get_by_role('button',name='Paga rata').click()
                expect(page.locator('#amount')).to_have_value(rates.first.locator('td').nth(5).inner_text().split()[0].replace(',','.'))

                page.locator('#amount').fill('100')
                page.locator('#confirmPayment').click()
                expect(page.locator('#residual')).to_contain_text('144,00')
                number = page.locator('#docName').inner_text().split(' n. ')[-1]
                page.locator('#docSearch').fill(number)
                page.locator('#docSide').select_option('purchase')
                page.locator('#docStatus').select_option('open')
                row = page.locator('#list tbody tr')
                expect(row).to_have_count(1)
                expect(row).to_contain_text('244,00')
                expect(row).to_contain_text('144,00')
                row.get_by_role('button',name='Apri').click()
                expect(page.locator('#schedule')).to_contain_text('100,00')

                page.get_by_role('button',name='Registra nota di credito').click()
                page.locator('#external').fill('NC-'+uuid.uuid4().hex[:10])
                page.locator('[data-field=description]').fill('Rettifica acquisto')
                page.locator('[data-field=price]').fill('10')
                page.locator('[data-field=vat]').select_option('1')
                page.locator('#confirmDoc').click()
                expect(page.locator('#docName')).to_contain_text('Nota di credito da fornitore')
                self.assertEqual(errors,[])
            finally:
                browser.close()

    def test_fifo_idempotency_rollback_and_access(self):
        def send(**data):
            return self.client.post(self.api,data,content_type='application/json')
        day=date.today().isoformat()
        code=next(p['codice'] for p in execute(self.config,{'action':'catalog','actor':'test'})['partners'] if p['side']=='sale')
        inv=dict(action='issue',side='sale',partner=code,term=3,date=day,key=str(uuid.uuid4()),
                 lines=[dict(description='Test transazione',quantity='1',price='100',vat=1)])
        first=send(**inv)
        self.assertEqual(first.status_code,200,first.content)
        self.assertEqual(send(**inv).json(),first.json())
        ident=first.json()['id']
        def detail(): return self.client.get(self.api,{'id':ident}).json()
        self.assertEqual(send(**{**inv,'term':4}).status_code,422)
        pay=dict(action='settle',date=day,source=ident,amount='40',key=str(uuid.uuid4()))
        dues = [d for d in self.client.get(self.api).json()['dues'] if d['id_tes']==ident]
        self.assertTrue(dues)
        self.assertEqual(send(**{**pay,'installment':-1}).status_code,422)
        pay['installment']=dues[0]['installment']
        self.assertEqual(send(**pay).status_code,200)
        self.assertEqual(send(**pay).status_code,200)
        self.assertEqual(Decimal(detail()['residual']),Decimal('82'))
        credit=dict(action='credit',source=ident,date=day,key=str(uuid.uuid4()),lines=inv['lines'])
        before=self.client.get(self.api).json()['documents']
        self.assertEqual(send(**credit).status_code,422)
        self.assertEqual(self.client.get(self.api).json()['documents'],before)
        self.assertEqual(Decimal(detail()['residual']),Decimal('82'))
        ok={**credit,'key':str(uuid.uuid4()),'lines':[dict(description='Storno parziale',quantity='1',price='10',vat=1)]}
        self.assertEqual(send(**ok).status_code,200)
        self.assertEqual(Decimal(detail()['residual']),Decimal('69.80'))
        self.assertEqual(send(**{**pay,'installment':None,'key':str(uuid.uuid4()),'amount':'69.80'}).status_code,200)
        self.assertEqual(Decimal(detail()['residual']),0)
        self.member.role='viewer';self.member.save()
        self.assertEqual(send(**inv).status_code,403)
        self.member.active=False;self.member.save()
        self.assertEqual(self.client.get(self.api).status_code,404)

    def provision_test_book(self):
        from pathlib import Path
        org=Organization.objects.create(name='Ente sintetico di collaudo')
        Membership.objects.create(user=self.user,organization=org,role='owner')
        url=f'/api/organizations/{org.id}/fatture/'
        root=settings.BASE_DIR.parent/'.dev/fiscal-lab'
        key=root/'books'/f'{org.id}.json'
        schema='shub_'+org.id.hex
        self.assertFalse(key.exists())
        def cleanup():
            from core.finance_setup import local_admin
            with local_admin(root) as db,db.cursor() as c:
                c.execute('SELECT @@datadir')
                self.assertEqual(Path(c.fetchone()[0]).resolve(),(root/'mysql').resolve())
                c.execute(f'DROP DATABASE IF EXISTS {schema}')
                c.execute(f"DROP USER IF EXISTS 's_{org.id.hex[:26]}'@'localhost'")
            key.unlink(missing_ok=True)
        self.addCleanup(cleanup)
        response=self.client.post(f'/organizations/{org.id}/fatture/attiva/',{'name':org.name,'vat':'00000000000','tax':'00000000000'})
        self.assertEqual(response.status_code,302,response.content)
        return org, url

    def test_mixed_invoice_payments_and_archive(self):
        import tempfile
        from core.documents import storage
        from core.models import Case
        org, url = self.provision_test_book()
        base = f'/organizations/{org.pk}/contabilita/rendiconto/'
        day = date.today()
        period = {"year": day.year}
        def post(**payload):
            response = self.client.post(url, {**payload, "key":str(uuid.uuid4())}, content_type="application/json")
            self.assertEqual(response.status_code, 200, response.content)
            return response.json()

        def cash_rows():
            page = self.client.get(base,period)
            self.assertEqual(page.status_code,200)
            self.assertFalse(any(c["difference"] for c in page.context["checks"]))
            return [r for g in page.context["groups"] for r in g["items"]]

        for side, sign in [("sale",1), ("purchase",-1)]:
            partner = post(action="partner",side=side,name="Controparte collaudo",tax="00000000000",
                vat_number="00000000000",address="Via Prova 1",city="Roma",zip="00100",province="RM")["partner"]
            doc = post(action="issue",side=side,partner=partner,number="123",term=3,date=day.isoformat(),
                       lines=[dict(description=label, quantity="1", price=price, vat=1)
                              for label,price in [("Laboratorio","100"),("Raccolta fondi","50")]])["id"]
            source_url = base+f"origini/?tipo=invoice&fattura={doc}"
            page = self.client.get(source_url)
            lines = page.context["invoice_lines"]
            self.assertEqual([l["amount"] for l in lines], [Decimal("122"), Decimal("61")])
            form = {f"line_{l['id']}": k for l,k in zip(lines,["A","C"])}
            self.assertEqual(self.client.post(source_url,{**form,"action":"lines","line_999999":"D"}).status_code,400)
            self.assertEqual(self.client.post(source_url,{**form,"action":"lines"}).status_code,302)
            entries = [post(action="settle",source=doc,amount=amount,date=day.isoformat())["entry"] for amount in ["30.01","152.99"]]
            rows = sorted((r for r in cash_rows() if r["invoice"]==doc),key=lambda r:r["id_tes"])
            self.assertEqual([r["id_tes"] for r in rows], entries)
            self.assertEqual([r["parts"] for r in rows], [
                {"A":sign*Decimal("20.01"),"C":sign*Decimal("10.00")},
                {"A":sign*Decimal("101.99"),"C":sign*Decimal("51.00")}])
            self.assertContains(self.client.get(base,period),"IVA contabilizzata")
            manual = {**period,"action":"split","journal_line":rows[0]["id_rig"],"part_A":"25","part_C":"5.01"}
            self.assertEqual(self.client.post(base,{**manual,"part_A":"24"}).status_code,400)
            self.assertEqual(self.client.post(base, manual).status_code,302)
            self.assertEqual(next(r for r in cash_rows() if r["id_rig"]==rows[0]["id_rig"])["parts"],
                             {"A":sign*Decimal("25"),"C":sign*Decimal("5.01")})
            self.assertEqual(self.client.post(base,{**period,"action":"override","journal_line":rows[0]["id_rig"],"category":"inherit"}).status_code,302)
        case = Case.objects.create(organization=org,title="Bilancio di prova")
        with tempfile.TemporaryDirectory() as directory, override_settings(PRIVATE_DOCUMENT_ROOT=directory):
            archived = self.client.post(base,{**period,"action":"archive_checked","case":case.pk})
            self.assertEqual(archived.status_code,200)
            with storage().open(archived.context["saved_version"].storage_key,"rb") as output:
                self.assertIn(b";C;-51.00;",output.read())

    def test_new_organization_starts_empty_and_cannot_read_other_books(self):
        import pymysql
        org, url = self.provision_test_book()
        clean=self.client.get(url).json()
        self.assertEqual(clean['documents'],[])
        self.assertEqual(clean['partners'],[])
        self.assertEqual(self.client.get(url,{'id':1}).status_code,422)
        req=dict(action='partner',key=str(uuid.uuid4()),side='sale',name='Cliente sintetico',
                 tax='00000000000',vat_number='00000000000',address='Via Prova 1',city='Roma',zip='00100',province='RM')
        created=self.client.post(url,req,content_type='application/json')
        self.assertEqual(created.status_code,200,created.content)
        payload=dict(action='issue',key=str(uuid.uuid4()),side='sale',partner=created.json()['partner'],term=3,
            date=date.today().isoformat(),lines=[dict(description='Servizio',quantity='1',price='100',vat=1)])
        issued=self.client.post(url,payload,content_type='application/json')
        self.assertEqual(issued.status_code,200,issued.content)
        opened=self.client.get(url).json()
        self.assertEqual(len(opened['documents']),1)
        self.assertEqual(Decimal(opened['dues'][0]['residual']),Decimal('122.00'))
        bank=next(t['codice'] for t in clean['treasury'] if t['descri']=='Banca c/c')
        paid=self.client.post(url,dict(action='settle',source=issued.json()['id'],amount='22',
            treasury=bank,date=date.today().isoformat(),key=str(uuid.uuid4())),content_type='application/json')
        self.assertEqual(paid.status_code,200,paid.content)
        self.assertEqual(Decimal(self.client.get(url).json()['dues'][0]['residual']),Decimal('100.00'))
        # Verify issuer setup, generation, and actual download on fresh company books.
        import xml.etree.ElementTree as ET
        make=dict(action='export_xml',id=issued.json()['id'],destination='0000000',key=str(uuid.uuid4()))
        self.assertEqual(self.client.post(url,make,content_type='application/json').status_code,422)
        with sync_playwright() as pw:
            browser=pw.chromium.launch(channel='chromium')
            try:
                page=browser.new_page();page.goto(self.live_server_url)
                page.locator('#username').fill('test-finance');page.locator('#password').fill('Local-test-account-21')
                page.locator('#loginForm button').click()
                page.locator('#entities button').filter(has_text=org.name).click()
                page.locator('#financeLink').click();page.locator('#issuerBox summary').click()
                for k,v in dict(indspe='Via del Test 1',capspe='00100',citspe='Roma',prospe='RM').items():
                    page.locator(f'#issuerForm [name={k}]').fill(v)
                page.locator('#issuerForm select').select_option('RF01')
                page.locator('#issuerForm button').click()
                expect(page.locator('#message')).to_contain_text('Profilo di emissione salvato')
                page.locator('#list button').first.click()
                page.locator('#actionButtons input').fill('0000000')
                page.get_by_role('button',name='Genera XML FPR12').click()
                expect(page.locator('#message')).to_contain_text('XML generato')
                with page.expect_download() as download:page.get_by_text('Scarica XML di vendita').click()
                binary=Path(download.value.path()).read_bytes()
                self.assertTrue(download.value.suggested_filename.startswith('IT00000000000_'))
            finally: browser.close()
        root_xml=ET.fromstring(binary)
        self.assertEqual(root_xml.findtext('.//TipoDocumento'),'TD01')
        self.assertEqual(root_xml.findtext('.//ImportoTotaleDocumento'),'122.00')
        self.assertEqual(root_xml.findtext('.//ImportoPagamento'),'122.00')
        self.assertEqual(root_xml.findtext('.//Imposta'),'22.00')
        self.assertEqual(self.client.post(url,make,content_type='application/json').status_code,200)
        self.assertEqual(self.client.get(url,{'id':issued.json()['id'],'original':'1'}).content,binary)
        credit=self.client.post(url,dict(action='credit',source=issued.json()['id'],date=date.today().isoformat(),
            key=str(uuid.uuid4()),lines=[dict(description='Rettifica',quantity='1',price='10',vat=1)]),content_type='application/json')
        self.assertEqual(credit.status_code,200,credit.content)
        result=self.client.post(url,{**make,'id':credit.json()['id'],'key':str(uuid.uuid4())},content_type='application/json')
        self.assertEqual(result.status_code,200,result.content)
        nc=ET.fromstring(self.client.get(url,{'id':credit.json()['id'],'original':'1'}).content)
        self.assertEqual(nc.findtext('.//TipoDocumento'),'TD04')
        self.assertEqual(nc.findtext('.//ImportoTotaleDocumento'),'12.20')
        self.assertEqual(nc.findtext('.//DatiFattureCollegate/IdDocumento'),root_xml.findtext('.//Numero'))
        # Exercise the annual close only inside this disposable organization.
        from datetime import timedelta
        close_day = date.today().replace(month=1,day=1)-timedelta(days=1)
        dated = {**payload,'date':close_day.isoformat(),'key':str(uuid.uuid4())}
        prior = self.client.post(url,dated,content_type='application/json')
        self.assertEqual(prior.status_code,200,prior.content)
        closing=f'/organizations/{org.id}/contabilita/chiusura/'
        preview=self.client.get(closing,{'date':dated['date']})
        self.assertEqual(preview.context['result'],100)
        command=dict(date=dated['date'],preview=preview.context['preview'],key=str(uuid.uuid4()))
        done=self.client.post(closing,command)
        self.assertEqual(done.status_code,302,done.content)
        self.assertEqual(self.client.post(closing,command).status_code,302)
        historical=self.client.get(f'/organizations/{org.id}/contabilita/prospetti/balance/',
            {'start':close_day.replace(month=1,day=1).isoformat(),'end':dated['date']})
        self.assertEqual(historical.context['totals']['Risultato economico del periodo'],100)
        history=self.client.get(closing).context['history']
        self.assertEqual([r['caucon'] for r in history].count('APE'),1)
        reissue=self.client.post(url,{**dated,'key':str(uuid.uuid4())},content_type='application/json')
        self.assertEqual(reissue.status_code,422)
        self.assertIn('chiuso',reissue.json()['error'])

    def test_quote_conversion_and_cancellation(self):
        def send(action,**params):
            return self.client.post(self.api,{'action':action,'key':str(uuid.uuid4()),**params},content_type='application/json')
        catalog=self.client.get(self.api).json()
        code=next(p['codice'] for p in catalog['partners'] if p['side']=='sale')
        day=date.today().isoformat()
        draft=dict(side='sale',partner=code,term=3,date=day,lines=[dict(description='Servizio a preventivo',quantity='2',price='50',vat=1)])
        def create():
            response=send('quote_create',**draft)
            self.assertEqual(response.status_code,200,response.content)
            return response.json()['quote']
        ident=create()
        after=self.client.get(self.api).json()
        self.assertEqual(after['documents'],catalog['documents'])
        self.assertEqual(after['dues'],catalog['dues'])
        payload=dict(quote=ident,date=day,key=str(uuid.uuid4()))
        billed=send('quote_bill',**payload)
        self.assertEqual(billed.status_code,200,billed.content)
        self.assertEqual(send('quote_bill',**payload).json(),billed.json())
        self.assertEqual(send('quote_bill',quote=ident,date=day).status_code,422)
        detail=self.client.get(self.api,{'id':billed.json()['id']}).json()
        self.assertEqual(Decimal(detail['residual']),122)
        self.assertEqual(detail['lines'][0]['descri'],'Servizio a preventivo')
        accepted=create()
        accept=dict(quote=accepted,date=day,key=str(uuid.uuid4()))
        before=self.client.get(self.api).json()
        order=send('quote_order',**accept)
        self.assertEqual(order.status_code,200,order.content)
        self.assertEqual(send('quote_order',**accept).json(),order.json())
        after=self.client.get(self.api).json()
        self.assertEqual(before['dues'],after['dues'])
        self.assertEqual(before['documents'],after['documents'])
        self.assertEqual(send('quote_bill',quote=accepted,date=day).status_code,422)
        self.assertEqual(send('quote_order',quote=accepted,date=day).status_code,422)
        order_id=order.json()['order']
        line=next(r['id_rig'] for r in after['quote_lines'] if r['id_tes']==order_id)
        partial=dict(quote=accepted,date=day,quantities={str(line):'0.75'},key=str(uuid.uuid4()))
        first=send('order_bill',**partial)
        self.assertEqual(first.status_code,200,first.content)
        self.assertEqual(send('order_bill',**partial).json(),first.json())
        self.assertEqual(Decimal(self.client.get(self.api,{'id':first.json()['id']}).json()['residual']),Decimal('45.75'))
        for quantities in [{str(line):'1.26'},{str(line):'0'},{'999999999':'1'}]:
            self.assertEqual(send('order_bill',quote=accepted,date=day,quantities=quantities).status_code,422)
        billed_order=send('order_bill',quote=accepted,date=day)
        self.assertEqual(billed_order.status_code,200,billed_order.content)
        self.assertEqual(Decimal(self.client.get(self.api,{'id':billed_order.json()['id']}).json()['residual']),Decimal('76.25'))
        final=self.client.get(self.api).json()
        self.assertEqual(len([r for r in final['order_invoices'] if r['order_id']==order_id]),2)
        self.assertEqual(Decimal(next(r['remaining'] for r in final['quote_lines'] if r['id_rig']==line)),0)
        self.assertEqual(send('order_bill',quote=accepted,date=day).status_code,422)
        cancelled=create()
        self.assertEqual(send('quote_order',quote=cancelled,date=day).status_code,200)
        self.assertEqual(send('order_cancel',quote=cancelled).status_code,200)
        self.assertEqual(send('order_bill',quote=cancelled,date=day).status_code,422)
        other=create()
        self.assertEqual(send('quote_cancel',quote=other).status_code,200)
        self.assertEqual(send('quote_bill',quote=other,date=day).status_code,422)

    def test_browser_quote_to_invoice(self):
        with sync_playwright() as pw:
            browser=pw.chromium.launch(channel='chromium')
            try:
                page=browser.new_page()
                page.goto(self.live_server_url)
                page.locator('#username').fill(self.user.username)
                page.locator('#password').fill('Local-test-account-21')
                page.locator('#loginForm button').click()
                page.locator('#entities button').first.click()
                page.locator('#financeLink').click()
                page.get_by_role('button',name='+ Preventivo',exact=True).click()
                page.locator('#term').select_option('3')
                page.locator('[data-field=description]').fill('Visita guidata')
                page.locator('[data-field=quantity]').fill('2')
                page.locator('[data-field=price]').fill('50')
                page.locator('[data-field=vat]').select_option('1')
                page.get_by_role('button',name='Salva preventivo').click()
                expect(page.locator('#quoteTotal')).to_contain_text('122,00')
                page.get_by_role('button',name='Conferma ordine cliente',exact=True).click()
                page.locator('#confirmQuoteDecision').click()
                expect(page.locator('#quoteName')).to_contain_text('Ordine n.')
                expect(page.locator('#quoteLines')).to_contain_text('Visita guidata')
                expect(page.locator('#quoteTotal')).to_contain_text('122,00')
                page.get_by_role('button',name='Genera fattura',exact=True).click()
                page.locator('#billQuantities input').fill('1')
                page.locator('#confirmQuoteDecision').click()
                expect(page.locator('#docName')).to_contain_text('Fattura di vendita')
                expect(page.locator('#residual')).to_contain_text('61,00')
                page.get_by_role('button',name='Apri ordine di origine').click()
                page.get_by_role('button',name='Genera fattura',exact=True).click()
                expect(page.locator('#billQuantities input')).to_have_value('1')
                page.locator('#confirmQuoteDecision').click()
                expect(page.locator('#message')).to_contain_text('Fattura generata')
                page.get_by_role('button',name='Apri ordine di origine').click()
                expect(page.locator('#quoteActions').get_by_role('button',name='Apri fattura',exact=False)).to_have_count(2)
            finally:
                browser.close()
