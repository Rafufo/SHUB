import hashlib
import json
import uuid
from datetime import date
from tempfile import TemporaryDirectory
from unittest.mock import patch

from django.contrib.auth import get_user_model
from django.core.files.uploadedfile import SimpleUploadedFile
from django.http import Http404
from django.test import TestCase

from .fiscal_models import SdiAttempt, SdiChannel, SdiEvent, SdiTransmission
from .models import Membership, Organization
from .sdi_clients import TransportError, acube_receipt, acube_send, pec_send


XML=b'''<FatturaElettronica versione="FPR12"><FatturaElettronicaHeader>
<CedentePrestatore><DatiAnagrafici><IdFiscaleIVA><IdCodice>11111111111</IdCodice></IdFiscaleIVA></DatiAnagrafici></CedentePrestatore>
<CessionarioCommittente><DatiAnagrafici><CodiceFiscale>RSSMRA80A01H501U</CodiceFiscale></DatiAnagrafici></CessionarioCommittente>
</FatturaElettronicaHeader><FatturaElettronicaBody><DatiGenerali><DatiGeneraliDocumento>
<TipoDocumento>TD01</TipoDocumento><Numero>1</Numero><Data>2026-02-01</Data>
</DatiGeneraliDocumento></DatiGenerali></FatturaElettronicaBody></FatturaElettronica>'''
PEC={'address':'ente@example.org','user':'ente@example.org','host':'smtp.example.org','password':'secret','port':'465'}
PROVIDER_ID=str(uuid.uuid4())


def receipt(filename):
    return (f'<RicevutaConsegna><NomeFile>{filename}</NomeFile><IdentificativoSdI>1234567</IdentificativoSdI>'
            '<DataOraConsegna>2026-02-10T17:30:00</DataOraConsegna></RicevutaConsegna>').encode()


class ChannelJourney(TestCase):
    def setUp(self):
        storage=TemporaryDirectory()
        self.addCleanup(storage.cleanup)
        setting=self.settings(PRIVATE_DOCUMENT_ROOT=storage.name)
        setting.enable()
        self.addCleanup(setting.disable)
        self.org=Organization.objects.create(name='Circolo ETS')
        self.user=get_user_model().objects.create_user('responsabile-sdi')
        self.member=Membership.objects.create(organization=self.org,user=self.user,role='owner')
        self.client.force_login(self.user)
        self.base=f'/organizations/{self.org.pk}/'
        self.editor=self.base+'adempimenti/sdi/canale/'
        self.url=self.base+'adempimenti/sdi/?year=2026&invoice=1'
        row={'id':1,'numfat':'1','datfat':'2026-02-01','tipdoc':'FAI','has_xml':True,'entry':101,'partner':'Cliente'}
        for path,result in [('core.sdi.book',[row]),('django.utils.timezone.localdate',date(2026,2,10))]:
            mock=patch(path,return_value=result)
            mock.start()
            self.addCleanup(mock.stop)
        self.attempt=SdiAttempt.objects.create(organization=self.org,author=self.user,invoice_id=1,
            filename='IT11111111111_00001.xml',xml=XML,sha256=hashlib.sha256(XML).hexdigest())

    def configure(self,method,environment='sandbox',**other):
        values={'method':method,'environment':environment,'confirmed':'on',**other}
        return self.client.post(self.editor,values)

    def post(self,action,**values):
        revision=self.client.get(self.url).context['revision']
        return self.client.post(self.url,{'action':action,'revision':revision,**values})

    def test_sdi_page_can_configure_channel_before_connecting_the_book(self):
        url = self.base + 'adempimenti/sdi/'
        with patch('core.sdi.book', side_effect=Http404):
            response = self.client.get(url)
            self.assertContains(response, 'Registro fatture da collegare')
            self.assertContains(response, f'href="{self.editor}"')
            self.assertNotContains(response, 'Nessuna corrispondenza')
            self.assertEqual(self.client.get(self.url + '&download=1').status_code, 404)
            self.assertEqual(self.client.get(self.url + '&transport=1&file=receipt').status_code, 404)
            self.assertEqual(self.client.post(self.url, {'action': 'send'}).status_code, 404)
            self.member.active = False
            self.member.save(update_fields=['active'])
            self.assertEqual(self.client.get(url).status_code, 404)

    def document(self,name,raw):
        response=self.client.post(f'/api{self.base}documents/',{'file':SimpleUploadedFile(name,raw)})
        self.assertEqual(response.status_code,201)
        return response.json()['version']['id']

    @patch('core.sdi_transport.credentials',return_value=PEC)
    @patch('core.sdi_transport.pec_send',side_effect=lambda config,recipient,reference,filename,content:reference)
    def test_pec_selected_by_owner_and_exact_attachment_only_once(self,send,_):
        self.assertEqual(self.configure('pec',pec_recipient='sdi03@pec.fatturapa.it').status_code,302)
        self.assertContains(self.client.get(self.url),'Invia via PEC')
        self.assertEqual(self.post('send',channel='acube:sandbox',confirmed='on').status_code,400)
        self.assertEqual(self.post('send',channel='pec',confirmed='on').status_code,302)
        self.assertEqual(self.post('send',channel='pec',confirmed='on').status_code,400)
        send.assert_called_once()
        self.assertEqual(send.call_args.args[1],'sdi03@pec.fatturapa.it')
        self.assertEqual(send.call_args.args[-2:],(self.attempt.filename,XML))
        transport=SdiTransmission.objects.get()
        self.assertEqual(SdiEvent.objects.get().outcome,'submitted')
        file=self.document('ricevuta.xml',receipt(self.attempt.filename))
        self.assertEqual(self.post('receipt',evidence=file,confirmed='on').status_code,302)
        transport.refresh_from_db()
        self.assertEqual(transport.state,'delivered')
        self.assertContains(self.client.get(self.url),'Consegnato')

    @patch('core.sdi_transport.credentials',return_value={'email':'example@example.org','password':'secret'})
    @patch('core.sdi_transport.acube_send',return_value=PROVIDER_ID)
    def test_sandbox_isolated_and_production_bound_to_provider_original(self,send,_):
        self.assertEqual(self.configure('acube').status_code,302)
        self.assertEqual(self.post('send',channel='acube:sandbox',confirmed='on').status_code,302)
        sandbox=SdiTransmission.objects.get()
        self.assertTrue(sandbox.sandbox)
        self.assertFalse(SdiEvent.objects.exists())
        name='IT00000000000ACB26_00001.xml'
        with patch('core.sdi_transport.acube_receipt',return_value=(name,receipt(name),b'','delivered','RC')):
            self.assertEqual(self.post('refresh_transport',transport=sandbox.pk).status_code,302)
        self.assertFalse(SdiEvent.objects.exists())
        self.assertEqual(self.configure('acube','production').status_code,302)
        self.assertEqual(self.post('send',channel='acube:production',confirmed='on').status_code,302)
        live=SdiTransmission.objects.get(sandbox=False)
        self.assertEqual([c.args[2] for c in send.call_args_list],['sandbox','production'])
        with patch('core.sdi_transport.acube_receipt',return_value=(name,receipt(name),XML+b'\n','delivered','RC')):
            self.assertEqual(self.post('refresh_transport',transport=live.pk).status_code,302)
        self.assertEqual(list(self.attempt.events.order_by('pk').values_list('outcome',flat=True)),['submitted','delivered'])
        self.assertEqual(self.client.get(self.url+f'&transport={live.pk}&file=original').content,XML+b'\n')
        self.assertEqual(self.client.get(self.url+f'&transport={live.pk}&file=receipt').content,receipt(name))
        evidence=self.document('conservazione.txt',b'Rapporto di conservazione di prova')
        self.assertEqual(self.post('preserve',date='2026-02-10',service='Conservatore',reference='P1',
            evidence=evidence,confirmed='on').status_code,302)
        from .fiscal_models import TaxConservation
        self.assertEqual(TaxConservation.objects.get().sha256,hashlib.sha256(XML+b'\n').hexdigest())

    @patch('core.sdi_transport.credentials',return_value=PEC)
    @patch('core.sdi_transport.pec_send',side_effect=TransportError('Timeout',uncertain=True))
    def test_unknown_delivery_blocks_retry_until_documented(self,send,_):
        self.assertEqual(self.configure('pec').status_code,302)
        self.assertEqual(self.post('send',channel='pec',confirmed='on').status_code,302)
        self.assertContains(self.client.get(self.url),'Invio da verificare')
        self.assertEqual(self.post('send',channel='pec',confirmed='on').status_code,400)
        other=Organization.objects.create(name='Altro')
        Membership.objects.create(organization=other,user=self.user,role='owner')
        response=self.client.post(f'/api/organizations/{other.pk}/documents/',{
            'file':SimpleUploadedFile('prova.txt',b'Esito estraneo')})
        foreign=response.json()['version']['id']
        transport=SdiTransmission.objects.get()
        values={'transport':transport.pk,'note':'Verifica PEC','confirmed':'on'}
        self.assertEqual(self.post('recover',proof=foreign,**values).status_code,400)
        local=self.document('verifica.txt',b'Prova di mancato invio')
        self.assertEqual(self.post('recover',proof=local,**values).status_code,302)
        transport.refresh_from_db()
        self.assertEqual(transport.state,'failed')
        send.assert_called_once()
        self.assertEqual(SdiEvent.objects.count(),0)

    def test_channel_is_tenant_scoped_and_validates_sdi_recipient(self):
        self.assertEqual(self.configure('pec',pec_recipient='mail@example.org').status_code,400)
        self.assertFalse(SdiChannel.objects.exists())
        self.member.role='editor'
        self.member.save(update_fields=['role'])
        self.assertEqual(self.configure('acube').status_code,403)
        self.assertEqual(self.client.get(self.editor).status_code,403)


class SdiClients(TestCase):
    @patch('core.sdi_clients.acube_token',return_value='Bearer token')
    @patch('core.sdi_clients.api_request')
    def test_acube_outbound_xml_acknowledgment_and_notification_xml(self,api,_):
        api.return_value=json.dumps({'uuid':PROVIDER_ID}).encode()
        self.assertEqual(acube_send(uuid.uuid4(),{},'sandbox',XML),PROVIDER_ID)
        self.assertEqual(api.call_args.args,('api-sandbox.acubeapi.com','/invoices'))
        self.assertEqual(api.call_args.kwargs['data'],XML)
        filename='IT00000000000ACB26_00001.xml'
        notice=str(uuid.uuid4())
        api.side_effect=[json.dumps({'uuid':PROVIDER_ID,'filename':filename,'marking':'delivered'}).encode(),
                         json.dumps([{'type':'RC','uuid':notice,'invoice_uuid':PROVIDER_ID}]).encode(),
                         receipt(filename),XML]
        self.assertEqual(acube_receipt(uuid.uuid4(),{},'production',PROVIDER_ID),
            (filename,receipt(filename),XML,'delivered','RC'))
        self.assertEqual(api.call_args_list[-2].args[1],f'/notifications/{notice}')

    @patch('core.sdi_clients.smtplib.SMTP_SSL')
    def test_pec_builds_single_xml_attachment_for_sdi(self,client):
        reference='<shub-test@pec.example.org>'
        self.assertEqual(pec_send(PEC,'sdi01@pec.fatturapa.it',reference,'IT11111111111_00001.xml',XML),reference)
        client.return_value.login.assert_called_once_with(PEC['user'],PEC['password'])
        message=client.return_value.send_message.call_args.args[0]
        self.assertEqual(str(message['Message-ID']),reference)
        self.assertEqual(str(message['To']),'sdi01@pec.fatturapa.it')
        attached,=message.iter_attachments()
        self.assertEqual(attached.get_payload(decode=True),XML)
