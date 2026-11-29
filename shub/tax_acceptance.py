"""Fiscal journeys using temporary Django data and disposable GAzie companies."""
import io
import json
import uuid
import zipfile
from datetime import date
from decimal import Decimal
from unittest.mock import patch
from xml.etree import ElementTree

from django.contrib.staticfiles.testing import StaticLiveServerTestCase
from django.core.files.uploadedfile import SimpleUploadedFile
from django.test import override_settings
from django.utils import timezone
from playwright.sync_api import expect, sync_playwright

from core.finance import execute
from core.fiscal_models import FiscalFile, SdiAttempt, TaxConservation
from core.models import DocumentVersion, ETSProfileVersion
from core.test_ets_profile import profile_data
import personnel_acceptance as fixture


@override_settings(DEBUG=True)
class FiscalAccounting(StaticLiveServerTestCase):
    read = fixture.PersonnelAccounting.read
    write = fixture.PersonnelAccounting.write
    dues = fixture.PersonnelAccounting.dues
    payments = fixture.PersonnelAccounting.payments

    def setUp(self):
        fixture.PersonnelAccounting.setUp(self)
        self.client.force_login(self.user)
        self.day = date(2026, 3, 10)
        self.clock = patch('django.utils.timezone.localdate', return_value=date(2027, 4, 30))
        self.clock.start()
        self.addCleanup(self.clock.stop)
        self.root = f'/organizations/{self.org.pk}/'
        self.api = f'/api{self.root}fatture/'
        self.vat = self.root + 'adempimenti/iva/?year=2026'
        self.staff = self.root + 'adempimenti/personale/?year=2026'
        self.sdi = self.root + 'adempimenti/sdi/?year=2026'
        self.profile('ordinary')

    def profile(self, regime):
        payload = profile_data(tax_status='noncommercial', tax_regime=regime, regime_since='2026-01-01')
        payload.pop('confirmed')
        return ETSProfileVersion.objects.create(organization=self.org, author=self.user, year=2026,
              revision=ETSProfileVersion.objects.filter(organization=self.org).count()+1, payload=payload)

    def post_api(self, expected=200, **values):
        response = self.client.post(self.api, {'key':str(uuid.uuid4()), **values}, content_type='application/json')
        self.assertEqual(response.status_code, expected, response.content)
        return response.json()

    def invoice(self, side, price, **values):
        partner = self.post_api(action='partner', side=side, name=side, tax='00000000000',
            vat_number='00000000000', address='Via Test 1', city='Roma', zip='00100', province='RM')['partner']
        return self.post_api(action='issue', side=side, partner=partner, number='FOR-001', term=3, date=str(self.day),
            lines=[dict(description='Servizio', quantity='1', price=price, vat=1)], **values)

    def action(self, url, action, expected=302, **values):
        current = self.client.get(url)
        self.assertEqual(current.status_code, 200, current.content[:250])
        self.assertFalse(current.context['error'], current.context['error'])
        response = self.client.post(url, {'revision':current.context['revision'], 'action':action, **values})
        self.assertEqual(response.status_code, expected, response.context and response.context.get('error'))
        return response

    def document(self, name, data):
        response = self.client.post(f'/api{self.root}documents/', {'file':SimpleUploadedFile(name,data)})
        self.assertEqual(response.status_code,201,response.content)
        return DocumentVersion.objects.get(pk=response.json()['version']['id'])

    def test_vat_f24_versions_and_regime(self):
        sale = self.invoice('sale', '1000')
        self.invoice('purchase', '100')
        self.post_api(action='credit', source=sale['id'], date=str(self.day),
            lines=[dict(description='Abbuono', quantity='1', price='50', vat=1)])
        self.action(self.vat,'configure', vat_frequency='month', deduction_mode='individual',
            opening_credit='0', vat_notes='Verifica separazione delle attività', confirmed='on')
        state = self.client.get(self.vat).context['state']
        self.assertEqual(len(state['rows']), 3, state)
        line = next(r for r in state['rows'] if r['side']=='purchase')
        self.assertEqual(line['issue'], 'Detraibilità da confermare')
        self.action(self.vat, 'lipe', 400, period=1)
        self.action(self.vat, 'deduction', line=line['line'], ratio=50, explanation='Uso promiscuo verificato')
        row = self.client.get(self.vat).context['state']['periods'][2]
        self.assertEqual((row['vp2'], row['vp3'], row['vp4'], row['vp5'], row['pay'], row['code']),
                         (Decimal('950'), Decimal('100'), Decimal('209'), Decimal('11'), Decimal('198'), '6003'))
        self.action(self.vat,'lipe',period=1)
        self.action(self.vat,'lipe',period=1)
        self.action(self.vat,'f24_iva',period=3)
        self.assertEqual(FiscalFile.objects.count(),2)
        file = FiscalFile.objects.get(kind='f24_iva')
        downloaded = self.client.get(self.vat+f'&download={file.pk}')
        self.assertEqual(downloaded.status_code,200)
        with zipfile.ZipFile(io.BytesIO(b''.join(downloaded.streaming_content))) as archive:
            payload = json.loads(archive.read('indice.json'))
            self.assertEqual(payload['rows'][0]['importo'],'198.00')
            self.assertIn('6003', archive.read('prospetto.csv').decode())
        evidence = self.document('ricevuta-f24.txt', b'Ricevuta simulata')
        self.action(self.vat,'outcome',file=file.pk,evidence=evidence.pk,outcome='accepted',
            date=timezone.localtime(file.created_at).date().isoformat(),protocol='F24-001',confirmed='on')
        from core.agenda_sources import source_rows
        row = next(r for r in source_rows(self.org.pk,None) if r['key']=='fiscal:f24_iva-2026-3')
        self.assertEqual(row['state'],'done')
        self.profile('art86')
        self.assertIn('art. 86', self.client.get(self.vat).context['state']['issue'])
        detail = self.client.get(self.api).json()
        payer = next(r['codice'] for r in detail['partners'] if r['side']=='sale')
        error = self.post_api(422, action='issue', side='sale',partner=payer,term=3,date=str(self.day),
            lines=[dict(description='Servizio',quantity='1',price='10',vat=1)])
        self.assertIn('regime ETS', error['error'])
        self.assertEqual(len(self.client.get(self.api).json()['documents']), 3)

    def test_sdi_rejection_retry_delivery_and_conservation(self):
        self.post_api(action='issuer_profile', indspe='Via Test 1', capspe='00100', citspe='Roma', prospe='RM', regime='RF01')
        inv = self.invoice('sale','100')['id']
        url = self.sdi+f'&invoice={inv}'
        self.action(url,'prepare',destination='0000000',confirmed='on')
        first = SdiAttempt.objects.get(invoice_id=inv)
        def receipt(kind, attempt, identifier):
            return self.document(f'{kind}-{identifier}.xml', f'<{kind}><IdentificativoSdI>{identifier}</IdentificativoSdI>'
                f'<NomeFile>{attempt}</NomeFile><DataOraRicezione>2026-03-10T15:19:35</DataOraRicezione>'
                f'<ListaErrori><Errore><Codice>00311</Codice><Descrizione>Codice destinatario</Descrizione></Errore></ListaErrori></{kind}>'.encode())
        invalid = receipt('NotificaScarto','IT00000000000_other.xml',1)
        self.action(url,'receipt',400,evidence=invalid.pk,confirmed='on')
        rejected = receipt('NotificaScarto',first.filename,2)
        self.action(url,'receipt',evidence=rejected.pk,confirmed='on')
        self.action(url,'prepare',destination='ABC1234',confirmed='on')
        retry = SdiAttempt.objects.latest('pk')
        self.assertNotEqual(retry.filename,first.filename)
        original = ElementTree.fromstring(bytes(first.xml))
        resent = ElementTree.fromstring(bytes(retry.xml))
        for field in ('Numero','Data','Imposta','ImportoTotaleDocumento'):
            self.assertEqual(resent.findtext('.//'+field), original.findtext('.//'+field))
        self.assertEqual(resent.findtext('.//CodiceDestinatario'),'ABC1234')
        self.assertEqual(self.client.get(self.api,{'id':inv,'original':1}).content,bytes(first.xml))
        self.assertEqual(len(self.client.get(self.api).json()['documents']),1)
        delivered = receipt('RicevutaConsegna',retry.filename,3)
        self.action(url,'receipt',evidence=delivered.pk,confirmed='on')
        preservation = self.document('conservazione.txt', b'Rapporto di versamento simulato')
        self.action(url,'preserve',date='2026-04-01',service='Servizio di collaudo',reference='RAP-1',evidence=preservation.pk,confirmed='on')
        self.assertEqual(TaxConservation.objects.get(invoice_id=inv).sha256,retry.sha256)
        self.assertEqual(self.client.get(url+f'&download={retry.pk}').content,bytes(retry.xml))

    def test_payroll_liabilities_with_actual_sources(self):
        execute(self.cfg, {**self.payload, 'date':str(self.day), 'period':'2026-03-01',
            'net_due':str(self.day),'tax_due':'2026-04-16','social_due':'2026-04-16','lines':[self.row]})
        net = next(d for d in self.dues() if d['kind']=='net')
        self.write('pay',treasury=self.bank,reference='Bonifico collaudo',payments=[dict(due=net['id'],amount=net['remaining'],expected=net['remaining'])])
        base = self.staff+'&period=3'
        item = self.client.get(base).context['state']['items'][0]
        self.assertEqual(item['payment_month'],'2026-03')
        self.action(base,'uniemens',400,period=3)
        self.action(base+'&source='+item['key'], 'facts', withholding_month='2026-03', withholding_code='1001',
            income_year=2026, taxable_income='1777', insurance_base='2030', worker_contribution='200',
            position='0123456789', contract='Codici verificati', office='7000', contribution_code='DM10',
            source='Prospetto paghe marzo', confirmed='on')
        preview = self.client.get(self.staff+'&kind=cu')
        self.assertContains(preview, 'Imponibile fiscale')
        self.assertContains(preview, '1777')
        for kind, period in [('uniemens',3),('f24_personale',4),('cu',0),('770',0)]:
            self.action(f'{self.staff}&kind={kind}&period={period}',kind,period=period)
        self.assertEqual(FiscalFile.objects.get(kind='cu').payload['rows'][0]['imponibile_fiscale'],'1777')
        self.assertEqual(FiscalFile.objects.get(kind='uniemens').payload['rows'][0]['imponibile_previdenziale'],'2030')
        f24 = FiscalFile.objects.get(kind='f24_personale').payload['rows']
        self.assertEqual({line['codice']:Decimal(line['importo']) for line in f24},{'1001':Decimal('300'),'DM10':Decimal('800')})
        tax = next(d for d in self.dues() if d['kind']=='tax')
        self.day = date(2026,4,16)
        self.write('pay',treasury=self.bank,reference='F24 simulato',payments=[dict(due=tax['id'],amount='300',expected=tax['remaining'])])
        self.action(self.staff+'&kind=770','770',period=0)
        self.assertEqual(Decimal(FiscalFile.objects.filter(kind='770').latest('pk').payload['rows'][0]['versato']),300)

    def test_navigation_in_browser(self):
        with sync_playwright() as pw:
            browser = pw.chromium.launch(channel='chromium')
            try:
                page = browser.new_page(viewport={'width':1280,'height':900})
                page.goto(self.live_server_url)
                page.locator('#username').fill('test-personale')
                page.locator('#password').fill('Only-test-Personnel-21')
                page.locator('#loginForm button').click()
                page.locator('#entities button').click()
                page.get_by_role('link',name='Adempimenti fiscali',exact=True).click()
                expect(page.get_by_role('heading',name='IVA e liquidazioni')).to_be_visible()
                page.get_by_role('link',name='F24, CU, 770 e UniEmens').click()
                expect(page.get_by_role('heading',name='Fisco e previdenza del personale')).to_be_visible()
                page.get_by_role('link',name='SdI e conservazione').click()
                expect(page.get_by_role('heading',name='SdI e conservazione')).to_be_visible()
            finally:
                browser.close()
