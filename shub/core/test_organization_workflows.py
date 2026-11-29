import json
import smtplib
from pathlib import Path
from tempfile import TemporaryDirectory
from unittest.mock import patch

from django.contrib.auth import get_user_model
from django.core import mail
from django.core.files.uploadedfile import SimpleUploadedFile
from django.http import Http404
from django.test import TestCase, override_settings
from django.utils import timezone

from .finance import binding
from .mail_autoconfig import discover_mail_provider, parse_autoconfig
from .models import (Contact, CulturalProject, DocumentReading, DocumentVersion, FundingApplication, HeritageRecord, HeritageSite,
                     Membership, Opportunity, Organization, OrganizationMailConnection, OrganizationSettings, SalesXmlProfile,
                     TeamInvitation)
from .organization_mail import public_smtp_socket
from .organization_settings import mail_connection


class OrganizationWorkflows(TestCase):
    def setUp(self):
        self.org=Organization.objects.create(name='Museo di prova')
        self.other=Organization.objects.create(name='Altro ente')
        self.owner=get_user_model().objects.create_user('responsabile')
        self.member=Membership.objects.create(organization=self.org,user=self.owner,role='owner')
        self.client.force_login(self.owner)
        self.root=f'/organizations/{self.org.pk}/'
        directory=TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        settings=self.settings(PRIVATE_DOCUMENT_ROOT=directory.name, MAIL_KEY_PATH=Path(directory.name)/'smtp.key')
        settings.enable()
        self.addCleanup(settings.disable)

    def upload(self, title):
        response=self.client.post(f'/api{self.root}documents/',{'title':title,'file':SimpleUploadedFile(title+'.txt',b'Test.')})
        self.assertEqual(response.status_code,201)
        return DocumentVersion.objects.get(pk=response.json()['version']['id'])

    @patch('core.organization_settings.binding',side_effect=Http404)
    def test_settings_share_invoice_profile_and_use_the_organization_invitation_sender(self,_):
        settings=self.root+'configurazioni/'
        response=self.client.post(settings,{'action':'contact','sender_name':'Museo','sender_email':'ufficio@example.org',
            'invitation_email':'team@example.org','reply_to':'risposte@example.org','billing_email':'conti@example.org',
            'billing_pec':'pec@example.org','recipient_code':'ABCDEFG'})
        self.assertEqual(response.status_code,302)
        self.assertEqual(self.client.post(settings,{'action':'invoice','indspe':'Via Roma, 1','capspe':'80100',
            'citspe':'Napoli','prospe':'NA','regime':'RF01'}).status_code,302)
        self.assertEqual(SalesXmlProfile.objects.get(organization=self.org).citspe,'Napoli')
        self.assertEqual(OrganizationSettings.objects.get(organization=self.org).recipient_code,'ABCDEFG')
        OrganizationMailConnection.objects.create(organization=self.org,host='smtp.example.org',port=587,
            username='ufficio@example.org',encrypted_password='fixture',verified_at=timezone.now())
        with patch('core.organization_settings.mail_connection',return_value=mail.get_connection('django.core.mail.backends.locmem.EmailBackend')) as backend:
            response=self.client.post(self.root+'inviti/',{'action':'invite_email','email':'collaboratore@example.org','role':'editor'})
            self.assertContains(response,'Email di invito accettata dal server di posta')
            self.assertEqual(mail.outbox[0].from_email,'Museo <team@example.org>')
            self.assertEqual(mail.outbox[0].reply_to,['risposte@example.org'])
            self.assertEqual(backend.call_args.args[1],'team@example.org')
            self.assertEqual(self.client.post(self.root+'inviti/',{'action':'invite_email','email':'collaboratore@example.org',
                'role':'editor'}).status_code,400)
            self.assertEqual(len(mail.outbox),1)
        self.member.role='editor'
        self.member.save(update_fields=['role'])
        self.assertEqual(self.client.get(settings).status_code,403)

    def test_smtp_allowlist_is_bound_to_organization(self):
        prefix=f'SHUB_MAIL_{self.org.pk.hex.upper()}_'
        with patch.dict('os.environ',{prefix+'HOST':'smtp.example.org',prefix+'PORT':'465',
            prefix+'USER':'ufficio@example.org',prefix+'PASSWORD':'password-test',prefix+'SENDERS':'team@example.org'}):
            self.assertTrue(mail_connection(self.org,'team@example.org').use_ssl)
            with self.assertRaises(ValueError):
                mail_connection(self.org,'altro@example.org')
            with self.assertRaises(ValueError):
                mail_connection(self.other,'team@example.org')

    @patch('core.organization_settings.binding',side_effect=Http404)
    def test_owner_can_save_verify_and_edit_mail_connection_in_the_app(self,_):
        url = self.root+'configurazioni/'
        submitted = {'action':'smtp','host':'smtp.example.org','port':'587','username':'ufficio@example.org',
                     'password':'segreto-di-prova', 'aliases':'team@example.org\naltro@example.org'}
        self.assertContains(self.client.get(url),'Salva e collega')
        self.assertNotContains(self.client.get(url),'SHUB_MAIL_')
        self.assertEqual(self.client.post(url,submitted).status_code,302)
        connection = OrganizationMailConnection.objects.get(organization=self.org)
        self.assertNotIn(submitted['password'],connection.encrypted_password)
        self.assertNotContains(self.client.get(url),submitted['password'])
        self.assertNotContains(self.client.get(url),connection.encrypted_password)
        backend = mail_connection(self.org,'team@example.org')
        self.assertTrue(backend.use_tls)
        self.assertEqual(backend.password,submitted['password'])
        with self.assertRaises(ValueError):
            mail_connection(self.other,'team@example.org')
        with patch('core.organization_settings.connection_backend') as factory:
            backend = factory.return_value
            checked = self.client.post(url,{'action':'check_mail'})
            self.assertEqual(checked.status_code,302)
            backend.open.assert_called_once_with()
            backend.close.assert_called_once_with()
            backend.send_messages.assert_not_called()
        connection.refresh_from_db()
        self.assertIsNotNone(connection.verified_at)
        token = connection.encrypted_password
        change = {**submitted,'password':'','host':'smtp.nuovo.example.org'}
        self.assertContains(self.client.post(url,change),'Inserisci la password',status_code=400)
        self.assertEqual(self.client.post(url,{**submitted,'password':'','aliases':'team@example.org'}).status_code,302)
        connection.refresh_from_db()
        self.assertEqual(connection.host,submitted['host'])
        self.assertEqual(connection.encrypted_password,token)
        with patch('core.organization_settings.connection_backend') as factory:
            factory.return_value.open.side_effect = smtplib.SMTPAuthenticationError(535,b'server diagnostics')
            response = self.client.post(url,{'action':'check_mail'})
        self.assertContains(response,'La casella ha rifiutato l’accesso',status_code=400)
        self.assertNotContains(response,'server diagnostics',status_code=400)
        connection.refresh_from_db()
        self.assertIsNone(connection.verified_at)
        self.member.role = 'editor'
        self.member.save(update_fields=['role'])
        self.assertEqual(self.client.post(url,submitted).status_code,403)

    @patch('core.organization_settings.binding',side_effect=Http404)
    def test_connect_mail_checks_access_before_saving(self,_):
        url = self.root+'configurazioni/'
        form = {'action':'connect_mail','host':'smtp.example.org','port':'587',
                'username':'ente@example.org','password':'segreto-di-prova'}
        with patch('core.organization_settings.verify_connection',side_effect=ValueError('Controlla la password.')):
            self.assertContains(self.client.post(url,form),'Controlla la password.',status_code=400)
        self.assertFalse(OrganizationMailConnection.objects.filter(organization=self.org).exists())
        with patch('core.organization_settings.verify_connection') as verify:
            self.assertRedirects(self.client.post(url,form),url+'?salvato=connect_mail#posta',fetch_redirect_response=False)
        self.assertEqual(verify.call_args.args[0].password,form['password'])
        self.assertIsNotNone(OrganizationMailConnection.objects.get(organization=self.org).verified_at)

    @patch('core.organization_settings.binding',side_effect=Http404)
    def test_email_alone_selects_provider_and_prefills_sender(self,_):
        path = self.root+'configurazioni/'
        response = self.client.get(path+'posta/ricerca/',{'domain':'GMAIL.COM'})
        self.assertEqual(response.json()['authentication'],'app_password')
        self.assertEqual(response.json()['provider'],'Gmail')
        submitted = {'action':'connect_auto','email':'ente@gmail.com','password':'password-app-prova',
                     'host':'alternativo.example.org','port':'587'}
        with patch('core.organization_settings.verify_connection') as verify:
            self.assertEqual(self.client.post(path,submitted).status_code,302)
        backend = verify.call_args.args[0]
        self.assertEqual((backend.host,backend.port,backend.username),('smtp.gmail.com',465,'ente@gmail.com'))
        self.assertTrue(backend.use_ssl)
        connection = OrganizationMailConnection.objects.get(organization=self.org)
        self.assertEqual(connection.host,'smtp.gmail.com')
        self.assertEqual(OrganizationSettings.objects.get(organization=self.org).sender_email,'ente@gmail.com')
        with patch('core.organization_settings.verify_connection') as verify:
            self.assertContains(self.client.post(path,{**submitted,'email':'ente@outlook.com'}),
                                'richiede l’accesso con il pulsante del gestore',status_code=400)
            verify.assert_not_called()
        connection.refresh_from_db()
        self.assertEqual(connection.username,'ente@gmail.com')

    def test_discovery_uses_domain_and_accepts_only_protected_settings(self):
        xml = b'''<clientConfig version="1.1"><emailProvider id="museo.example">
            <domain>museo.example</domain><displayName>Posta Museo</displayName>
            <outgoingServer type="smtp"><hostname>mail.museo.example</hostname><port>25</port>
            <socketType>plain</socketType><authentication>password-cleartext</authentication></outgoingServer>
            <outgoingServer type="smtp"><hostname>mail.museo.example</hostname><port>587</port>
            <socketType>STARTTLS</socketType><authentication>password-cleartext</authentication>
            <username>%EMAILLOCALPART%</username></outgoingServer>
            </emailProvider></clientConfig>'''
        with patch('core.mail_autoconfig.read_autoconfig',return_value=xml) as read:
            provider = discover_mail_provider('museo.example')
        self.assertEqual((provider.host,provider.port,provider.username),('mail.museo.example',587,'%EMAILLOCALPART%'))
        read.assert_called_once_with('autoconfig.thunderbird.net','/v1.1/museo.example')
        self.assertIsNone(parse_autoconfig(xml,'altro.example'))
        self.assertIsNone(parse_autoconfig(b'<!DOCTYPE clientConfig [<!ENTITY demo "Dati">]>'+xml,'museo.example'))

    @patch.dict('os.environ',{'SHUB_PLATFORM_MAIL_HOST':'smtp.example.org','SHUB_PLATFORM_MAIL_USER':'shub',
                              'SHUB_PLATFORM_MAIL_PASSWORD':'demo','SHUB_PLATFORM_MAIL_PORT':'587',
                              'SHUB_PLATFORM_MAIL_FROM':'inviti@example.org'})
    def test_platform_sends_invites_and_supports_mail_tests_from_loopback(self):
        path = self.root+'inviti/'
        with patch('core.organization_settings.PublicEmailBackend',return_value=mail.get_connection(
                'django.core.mail.backends.locmem.EmailBackend')) as backend:
            self.assertContains(self.client.get(path),'Invia invito')
            response = self.client.post(path,{'action':'invite_email','email':'nuovo@example.org','role':'viewer'})
            self.assertContains(response,'Email di invito accettata dal server di posta')
            self.assertEqual(mail.outbox[0].from_email,'Museo di prova <inviti@example.org>')
            self.assertEqual(mail.outbox[0].to,['nuovo@example.org'])
            self.assertFalse(OrganizationMailConnection.objects.filter(organization=self.org).exists())
            OrganizationSettings.objects.create(organization=self.org,sender_email='direzione@example.org')
            with self.settings(ALLOWED_HOSTS=['testserver','localhost'],SHUB_PUBLIC_ORIGIN=''):
                self.assertContains(self.client.get(path,HTTP_HOST='localhost'),'Invia email di prova')
                response = self.client.post(path,{'action':'invite_email','email':'prova@example.org','role':'viewer'},
                                            HTTP_HOST='localhost')
                self.assertContains(response,'indirizzo raggiungibile dai destinatari',status_code=400)
                result = self.client.post(self.root+'configurazioni/',{'action':'test_mail'},HTTP_HOST='localhost')
            self.assertEqual(result.status_code,302)
            self.assertEqual(TeamInvitation.objects.filter(organization=self.org).count(),1)
            self.assertEqual(backend.call_count,2)
        self.assertEqual(len(mail.outbox),2)
        self.assertEqual(mail.outbox[1].to,['direzione@example.org'])

    def test_mail_connection_rejects_private_dns_addresses_before_connecting(self):
        with (patch('core.organization_mail.socket.getaddrinfo',return_value=[(2,1,6,'',('127.0.0.1',587))]),
              patch('core.organization_mail.socket.socket') as connect):
            with self.assertRaisesMessage(ValueError,'server di posta pubblico'):
                public_smtp_socket('smtp.example.org',587,8)
            connect.assert_not_called()

    @patch('core.organization_settings.binding',side_effect=Http404)
    def test_organization_pdf_is_scoped_and_fields_save_in_existing_forms(self,_):
        url = self.root+'configurazioni/'
        uploaded = self.client.post(f'/api{self.root}documents/',{'title':'Certificato sede',
            'reading_profile':'organization','file':SimpleUploadedFile('certificato.pdf',b'%PDF-1.7\nfixture')})
        self.assertEqual(uploaded.status_code,201)
        job = DocumentReading.objects.get(profile='organization')
        self.assertEqual(job.status,'queued')
        page = self.client.get(url)
        self.assertContains(page,f'value="{job.version_id}"')
        self.assertContains(page,'data-document-targets="#organization-name-form, #organization-contact-form, #organization-invoice-form"')
        Membership.objects.create(organization=self.other,user=self.owner,role='owner')
        self.assertNotContains(self.client.get(f'/organizations/{self.other.pk}/configurazioni/'),str(job.version_id))
        self.assertFalse(OrganizationSettings.objects.filter(organization=self.org).exists())
        self.assertEqual(self.client.post(url,{'action':'identity','name':'Museo Civico APS'}).status_code,302)
        self.org.refresh_from_db()
        self.assertEqual(self.org.name,'Museo Civico APS')

    @override_settings(DEBUG=False)
    def test_dedicated_accounting_binding_works_without_debug(self):
        with TemporaryDirectory() as directory, patch.dict('os.environ',{'SHUB_ACCOUNTING_CONFIG_DIR':directory}):
            path=Path(directory)/f'{self.org.pk}.json'
            config={'organization':str(self.org.pk),'database':f'shub_{self.org.pk.hex}','user':'accounting_owner',
                    'password':'fixture','host':'mysql.internal','port':3307}
            path.write_text(json.dumps(config),encoding='utf-8')
            self.assertEqual(binding(self.org.pk)['port'],3307)
            with self.assertRaises(Http404):
                binding(self.other.pk)
            path.write_text(json.dumps({**config,'database':f'shub_{self.other.pk.hex}'}),encoding='utf-8')
            with self.assertRaises(ValueError):
                binding(self.org.pk)

    def test_application_reuses_verified_case_and_creates_one_linked_project(self):
        source=Opportunity.objects.create(organization=self.org,kind='funding',source='https://example.org/bando',
            source_key='bando-1',title='Digitalizzazione')
        url=self.root+f'crm/opportunita/{source.pk}/candidatura/'
        for _ in range(2):
            self.assertEqual(self.client.post(url,{'action':'open'}).status_code,302)
        application=FundingApplication.objects.get(opportunity=source)
        self.assertEqual(application.case.items.count(),3)
        self.assertContains(self.client.get(url),str(application.case_id))
        self.assertEqual(self.client.post(url,{'action':'draft','objective':'Digitalizzare la collezione','requested':'700'}).status_code,302)
        today=timezone.localdate().isoformat()
        submitted={'action':'submit','submitted_on':today,'submission':'Protocollo 7'}
        self.assertEqual(self.client.post(url,submitted).status_code,400)
        endpoint=f'/api{self.root}cases/{application.case_id}/'
        for i,item in enumerate(application.case.items.all()):
            version=self.upload(f'documento {i+1}')
            self.assertEqual(self.client.post(endpoint,{'action':'update_item','item_id':item.pk,
                'version_id':str(version.pk),'checked':True},content_type='application/json').status_code,200)
        for action in ('review','approve'):
            self.assertEqual(self.client.post(endpoint,{'action':action},content_type='application/json').status_code,200)
        self.assertEqual(self.client.post(url,submitted).status_code,302)
        application.refresh_from_db()
        self.assertEqual(len(application.submitted_documents),3)
        decision=self.upload('decreto')
        self.assertEqual(self.client.post(url,{'action':'outcome','outcome':'awarded','decision':decision.pk,
            'award_amount':'600'}).status_code,302)
        inputs={'action':'project','title':'Digitalizzazione','objective':'Catalogo digitale','lead':'Ada',
            'audience':'Soci','starts':today,'ends':today,'budget':'700','indicator':'Schede','unit':'schede','target':'12'}
        self.assertEqual(self.client.post(url,inputs).status_code,302)
        self.assertEqual(self.client.post(url,inputs).status_code,400)
        self.assertEqual(CulturalProject.objects.count(),1)
        application.refresh_from_db()
        self.assertEqual(application.project.organization,self.org)
        self.assertContains(self.client.get(url),f'/progetti/{application.project_id}/')

    def test_catalog_links_only_local_contacts_and_keeps_them_out_of_publication(self):
        site=HeritageSite.objects.create(organization=self.org,slug='museo-prova',title='Museo',online=True)
        record=HeritageRecord.objects.create(site=site,kind='book',inventory='B1',title='Libro',
            description='Esemplare di prova',rights='Pubblicazione autorizzata')
        contact=Contact.objects.create(organization=self.org,kind='person',name='Contatto interno')
        outsider=Contact.objects.create(organization=self.other,kind='person',name='Altro contatto')
        url=self.root+f'patrimonio/{record.pk}/'
        self.assertEqual(self.client.post(url,{'action':'connect','contact':outsider.pk,'role':'Autore'}).status_code,400)
        self.assertEqual(self.client.post(url,{'action':'connect','contact':contact.pk,'role':'Autore'}).status_code,302)
        self.assertContains(self.client.get(url),'Contatto interno')
        for action in ('review','publish'):
            record.refresh_from_db()
            self.assertEqual(self.client.post(url,{'action':action,'revision':record.revision,'confirmed':'on'}).status_code,302)
        self.assertNotContains(self.client.get(f'/cultura/{site.slug}/schede/{record.pk}/'),'Contatto interno')
