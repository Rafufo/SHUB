import tempfile
from decimal import Decimal
from pathlib import Path
from unittest.mock import patch
from urllib.parse import urlparse

from django.contrib.auth import get_user_model
from django.core.files.uploadedfile import SimpleUploadedFile
from django.test import TestCase, override_settings
from django.urls import reverse

from .document_reading import run_reading, structure
from .models import BankStatementLine, DocumentReading, Membership, Organization
from .personnel import read_payroll_pdf
from .reconcile import import_pdf_statement


class DocumentReadingTests(TestCase):
    def setUp(self):
        root = tempfile.TemporaryDirectory()
        self.addCleanup(root.cleanup)
        config = override_settings(PRIVATE_DOCUMENT_ROOT=Path(root.name))
        config.enable()
        self.addCleanup(config.disable)
        self.org = Organization.objects.create(name='Ente A')
        self.other = Organization.objects.create(name='Ente B')
        self.user = get_user_model().objects.create_user('operatore')
        self.membership = Membership.objects.create(user=self.user,organization=self.org,role='owner')
        Membership.objects.create(user=self.user,organization=self.other,role='owner')
        self.client.force_login(self.user)
        self.model = (urlparse('http://127.0.0.1:11434/v1/chat/completions'),'local','')

    def upload(self, profile=None):
        payload = {'file':SimpleUploadedFile('originale.pdf',b'%PDF-1.5\nfixture')}
        if profile:
            payload['reading_profile'] = profile
        return self.client.post(f'/api/organizations/{self.org.pk}/documents/',payload)

    def test_upload_reads_pdf_and_excludes_unverified_values(self):
        result = self.upload('expense')
        self.assertEqual(result.status_code,201)
        job = DocumentReading.objects.get(profile='expense',status='queued')
        pages = [{'page':1,'origin':'ocr','text':'Data 05/11/2026 Totale pagato: 1.042,50 euro'}]
        proposal = {'fields':{
            'spent':{'value':'05/11/2026','page':1,'quote':'Data 05/11/2026'},
            'amount':{'value':'1.042,50','page':1,'quote':'Totale pagato: 1.042,50 euro'},
            'description':{'value':'biglietto','page':1,'quote':'biglietto'},
        }}
        with (patch('core.document_reading.read_pdf',return_value=(pages,[])),
              patch('core.document_reading.agent_config',return_value=self.model),
              patch('core.document_reading.model_chat',return_value=proposal)):
            run_reading(job.pk)
        url = f'/api/organizations/{self.org.pk}/lettura-pdf/{job.version_id}/'
        data = self.client.get(url,{'profile':'expense'}).json()
        self.assertEqual(data['status'],'ready')
        self.assertEqual(data['fields']['spent']['value'],'2026-11-05')
        self.assertEqual(data['fields']['amount']['value'],'1042.50')
        self.assertNotIn('description',data['fields'])
        self.assertEqual(self.client.get(url.replace(str(self.org.pk),str(self.other.pk))).status_code,404)
        self.assertContains(self.client.get(reverse('document-reading',args=[self.org.pk,job.version_id])),'1042.50')
        self.membership.role = 'viewer'
        self.membership.save(update_fields=['role'])
        self.assertEqual(self.client.post(url,{'profile':'expense','retry':'1'}).status_code,403)

    def test_retries_preserve_text_when_model_is_unavailable(self):
        self.assertEqual(self.upload('wrong_profile').status_code,400)
        self.assertEqual(self.upload().status_code,201)
        job = DocumentReading.objects.get(profile='archive')
        pages = [{'page':1,'origin':'pdf','text':'Verbale con testo digitale'}]
        with (patch('core.document_reading.read_pdf',return_value=(pages,[])),
              patch('core.document_reading.agent_config',return_value=None)):
            run_reading(job.pk)
        job.refresh_from_db()
        self.assertEqual(job.status,'failed')
        self.assertEqual(job.result['pages'],pages)
        url = f'/api/organizations/{self.org.pk}/lettura-pdf/{job.version_id}/'
        self.assertEqual(self.client.post(url,{'profile':'archive','retry':'1'}).json()['status'],'queued')

    def test_statement_requires_evidence_and_links_original_without_duplicates(self):
        self.assertEqual(self.upload('statement').status_code,201)
        job = DocumentReading.objects.get()
        quote = 'MOV123 06/11/2026 -42,50 Abbonamento'
        ambiguous = 'MOV124 07/11/2026 18,00 Acquisto'
        pages = [{'page':1,'origin':'ocr','text':f'{quote} {ambiguous}'}]
        rows = [
            {'reference':'MOV123','date':'06/11/2026','bank_amount':'-42,50','description':'Abbonamento','page':1,'quote':quote},
            {'reference':'MOV124','date':'07/11/2026','bank_amount':'18,00','description':'Acquisto','page':1,'quote':ambiguous},
        ]
        with patch('core.document_reading.model_chat',return_value={'fields':{},'rows':rows}):
            job.result = structure('statement',pages,self.model)
        self.assertEqual(len(job.result['table_warnings']),1)
        job.status = 'ready'
        job.save(update_fields=['status','result'])
        self.assertEqual(import_pdf_statement(self.org,10,str(job.pk)),1)
        self.assertEqual(import_pdf_statement(self.org,10,str(job.pk)),0)
        item = BankStatementLine.objects.get()
        self.assertEqual(item.source_pdf_id,job.version_id)
        self.assertEqual(item.amount,Decimal('-42.50'))
        with self.assertRaises(ValueError):
            import_pdf_statement(self.other,10,str(job.pk))

    def test_payroll_pdf_uses_native_validation(self):
        self.assertEqual(self.upload('payroll').status_code,201)
        job = DocumentReading.objects.get()
        row = {'name':'Ada Rossi','tax_code':'RSSDAA90A01H501X','kind':'employee',
            'gross':'1000','employer':'100','net':'800','tax':'100','social':'200'}
        job.status = 'ready'
        job.result = {'rows':[row]}
        job.save(update_fields=['status','result'])
        values, original = read_payroll_pdf(self.org,str(job.pk),'A')
        self.assertEqual(original.pk,job.version_id)
        self.assertEqual(values[0]['net'],Decimal('800'))
        with self.assertRaises(ValueError):
            read_payroll_pdf(self.org,str(job.pk),'')
        row['net'] = '790'
        job.save(update_fields=['result'])
        with self.assertRaisesMessage(ValueError,'deve coincidere'):
            read_payroll_pdf(self.org,str(job.pk),'A')

    def test_single_worker_payroll_can_cite_page_when_model_quote_differs(self):
        text = ('Ada Rossi RSSDAA90A01H501X Rapporto dipendente Lordo 1.000,00 '
                'Contributi ente 100,00 Netto 800,00 Ritenute 100,00 Contributi totali 200,00')
        row = {'name':'Ada Rossi','tax_code':'RSSDAA90A01H501X','kind':'Tipo di rapporto',
               'gross':'1.000,00','employer':'100,00','net':'800,00','tax':'100,00','social':'200,00',
               'page':1,'quote':'Trascrizione abbreviata del prospetto'}
        with patch('core.document_reading.model_chat',return_value={'fields':{},'rows':[row]}):
            result = structure('payroll',[{'page':1,'text':text}],self.model)
        self.assertEqual(result['rows'][0]['kind'],'employee')
        self.assertEqual(result['rows'][0]['gross'],'1000.00')
        self.assertEqual(result['rows'][0]['quote'],text)

    def test_organization_profile_validates_codes_and_runts_choices(self):
        line = ('Ente Museo APS. Partita IVA IT01234567890. Codice fiscale 01234567890. '
                'Sede Via Roma 1, CAP 80100, Napoli NA. PEC museo@example.org. RF01.')
        fields = {'name':'Museo APS','vat':'IT01234567890','tax':'01234567890','indspe':'Via Roma 1',
                  'capspe':'80100','prospe':'NA','billing_pec':'museo@example.org','regime':'RF01'}
        with patch('core.document_reading.model_chat',return_value=fields):
            result = structure('organization',[{'page':1,'text':line}],self.model)['fields']
        self.assertEqual(result['vat']['value'],'01234567890')
        self.assertEqual(result['tax']['value'],'01234567890')
        self.assertEqual(result['billing_pec']['value'],'museo@example.org')
        self.assertNotIn('sender_email',result)
        line = 'Stato Iscritto. Sezione Associazioni di promozione sociale. Iscrizione 15/11/2026 n. 412.'
        fields = {'runts_status':'Iscritto','section':'Associazioni di promozione sociale',
                  'registered_on':'15/11/2026','registration':'412'}
        with patch('core.document_reading.model_chat',return_value=fields):
            result = structure('organization_ets',[{'page':1,'text':line}],self.model)['fields']
        self.assertEqual(result['section']['value'],'aps')
        self.assertEqual(result['section']['display'],'Associazioni di promozione sociale')
        self.assertEqual(result['runts_status']['value'],'registered')
        self.assertEqual(result['registered_on']['value'],'2026-11-15')

    def test_purchase_uses_native_issue_once_and_exposes_original(self):
        self.assertEqual(self.upload('purchase').status_code,201)
        job = DocumentReading.objects.get()
        job.status = 'ready'
        job.save(update_fields=['status'])
        url = f'/api/organizations/{self.org.pk}/fatture/'
        body = {'action':'issue','side':'purchase','purchase_reading':job.pk,'date':'2026-11-27',
                'document_date':'2026-11-15'}
        with (patch('core.finance.binding'),
              patch('core.finance.ordinary_sales_block',return_value=None),
              patch('core.finance.execute',return_value={'id':43}) as engine):
            self.assertEqual(self.client.post(url,body,content_type='application/json').json()['id'],43)
            self.assertTrue(self.client.post(url,body,content_type='application/json').json()['already_recorded'])
            foreign = url.replace(str(self.org.pk),str(self.other.pk))
            self.assertEqual(self.client.post(foreign,body,content_type='application/json').status_code,422)
            engine.assert_called_once()
            self.assertEqual(engine.call_args.args[1]['document_date'],'2026-11-15')
            engine.return_value = {'id_tes':43}
            detail = self.client.get(url,{'id':'43'}).json()
        self.assertEqual(detail['original_pdf_url'],
            reverse('document-download',args=[self.org.pk,job.version.document_id,job.version_id]))
