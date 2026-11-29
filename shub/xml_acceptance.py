"""Explicit opt-in: end-to-end against the dedicated local training books."""
import base64
import json
import uuid
from datetime import date, timedelta
from pathlib import Path
from django.conf import settings
from django.contrib.auth import get_user_model
from django.contrib.staticfiles.testing import StaticLiveServerTestCase
from django.test import override_settings
from playwright.sync_api import sync_playwright, expect
from core.models import Organization, Membership
from core.finance_setup import local_admin


@override_settings(DEBUG=True)
class PurchaseXMLJourney(StaticLiveServerTestCase):
    def setUp(self):
        root=settings.BASE_DIR.parent/'.dev/fiscal-lab'
        config=json.loads((root/'connection.json').read_text())
        self.org=Organization.objects.create(id=config['organization'],name='Ente test XML')
        self.user=get_user_model().objects.create_user('xml-test',password='Only-test-XML-456')
        self.member=Membership.objects.create(user=self.user,organization=self.org,role='owner')
        self.client.force_login(self.user)
        self.api=f'/api/organizations/{self.org.id}/fatture/'
        with local_admin(root) as cx,cx.cursor() as c:
            c.execute('SELECT pariva FROM gaz_aziend WHERE codice=1')
            vat=c.fetchone()[0]
        d=date.today()
        self.number='XML-'+uuid.uuid4().hex[:10]
        self.xml=f'''<?xml version="1.0" encoding="UTF-8"?>
<p:FatturaElettronica xmlns:p="http://ivaservizi.agenziaentrate.gov.it/docs/xsd/fatture/v1.2" versione="FPR12">
<FatturaElettronicaHeader><DatiTrasmissione><IdTrasmittente><IdPaese>IT</IdPaese><IdCodice>99999999999</IdCodice></IdTrasmittente><ProgressivoInvio>00001</ProgressivoInvio><FormatoTrasmissione>FPR12</FormatoTrasmissione><CodiceDestinatario>0000000</CodiceDestinatario></DatiTrasmissione>
<CedentePrestatore><DatiAnagrafici><IdFiscaleIVA><IdPaese>IT</IdPaese><IdCodice>99999999999</IdCodice></IdFiscaleIVA><Anagrafica><Denominazione>Fornitore sintetico XML</Denominazione></Anagrafica><RegimeFiscale>RF01</RegimeFiscale></DatiAnagrafici><Sede><Indirizzo>Via Prova 1</Indirizzo><CAP>00100</CAP><Comune>Roma</Comune><Provincia>RM</Provincia><Nazione>IT</Nazione></Sede></CedentePrestatore>
<CessionarioCommittente><DatiAnagrafici><IdFiscaleIVA><IdPaese>IT</IdPaese><IdCodice>{vat}</IdCodice></IdFiscaleIVA><Anagrafica><Denominazione>Ente test</Denominazione></Anagrafica></DatiAnagrafici><Sede><Indirizzo>Via Ente 1</Indirizzo><CAP>00100</CAP><Comune>Roma</Comune><Provincia>RM</Provincia><Nazione>IT</Nazione></Sede></CessionarioCommittente></FatturaElettronicaHeader>
<FatturaElettronicaBody><DatiGenerali><DatiGeneraliDocumento><TipoDocumento>TD01</TipoDocumento><Divisa>EUR</Divisa><Data>{d-timedelta(days=1)}</Data><Numero>{self.number}</Numero><ImportoTotaleDocumento>122.00</ImportoTotaleDocumento></DatiGeneraliDocumento></DatiGenerali>
<DatiBeniServizi><DettaglioLinee><NumeroLinea>1</NumeroLinea><Descrizione>Materiale didattico</Descrizione><Quantita>2.00</Quantita><PrezzoUnitario>50.000000</PrezzoUnitario><PrezzoTotale>100.00</PrezzoTotale><AliquotaIVA>22.00</AliquotaIVA></DettaglioLinee>
<DatiRiepilogo><AliquotaIVA>22.00</AliquotaIVA><ImponibileImporto>100.00</ImponibileImporto><Imposta>22.00</Imposta></DatiRiepilogo></DatiBeniServizi><DatiPagamento><CondizioniPagamento>TP01</CondizioniPagamento>{''.join(f'<DettaglioPagamento><ModalitaPagamento>MP05</ModalitaPagamento><DataScadenzaPagamento>{d+timedelta(days=i)}</DataScadenzaPagamento><ImportoPagamento>61.00</ImportoPagamento></DettaglioPagamento>' for i in (30,60))}</DatiPagamento></FatturaElettronicaBody></p:FatturaElettronica>'''.encode()
        self.vat=vat

    def send(self,xml,action='preview_xml'):
        payload=dict(action=action,xml=base64.b64encode(xml).decode(),accounts=['330000001'],registration_date=date.today().isoformat(),key=str(uuid.uuid4()))
        return self.client.post(self.api,payload,content_type='application/json')

    def test_rejections_and_no_writes(self):
        before=self.client.get(self.api).json()['documents']
        self.assertEqual(self.send(self.xml).status_code,200)
        for raw in [self.xml.replace(b'122.00',b'123.00'),self.xml.replace(b'61.00',b'60.00',1),
                    self.xml.replace(b'<IdCodice>'+self.vat.encode()+b'</IdCodice>',b'<IdCodice>WRONG</IdCodice>'),
                    self.xml.replace(b'TD01',b'TD04'),self.xml.replace(b'<p:Fattura',b'<!DOCTYPE test><p:Fattura',1)]:
            self.assertEqual(self.send(raw,'import_xml').status_code,422)
        self.assertEqual(self.client.get(self.api).json()['documents'],before)
        self.member.role='viewer';self.member.save()
        self.assertEqual(self.send(self.xml,'import_xml').status_code,403)

    def test_import_download_and_duplicate(self):
        with sync_playwright() as pw:
            browser=pw.chromium.launch(channel='chromium')
            try:
                page=browser.new_page()
                page.goto(self.live_server_url)
                page.locator('#username').fill('xml-test');page.locator('#password').fill('Only-test-XML-456')
                page.locator('#loginForm button').click();page.locator('#entities button').first.click();page.locator('#financeLink').click()
                page.locator('#xmlBox summary').click()
                page.locator('#xmlFile').set_input_files({'name':'test.xml','mimeType':'application/xml','buffer':self.xml})
                page.locator('#xmlRead button').click()
                expect(page.locator('#xmlHeading')).to_contain_text(self.number)
                expect(page.locator('#xmlDates')).to_contain_text('61,00')
                page.locator('#xmlConfirm button').click()
                expect(page.locator('#docName')).to_contain_text(self.number)
                expect(page.locator('#residual')).to_contain_text('122,00')
                expect(page.locator('#schedule tbody tr')).to_have_count(2)
                with page.expect_download() as event: page.get_by_text('Scarica XML originale').click()
                self.assertEqual(Path(event.value.path()).read_bytes(),self.xml)
            finally: browser.close()
        self.assertEqual(self.send(self.xml,'import_xml').status_code,422)
