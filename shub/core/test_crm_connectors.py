from datetime import date, timedelta
from unittest.mock import patch

from django.contrib.auth import get_user_model
from django.core.files.uploadedfile import SimpleUploadedFile
from django.test import TestCase
from django.utils import timezone

from .agenda_sources import enrich
from .connector_sources import PublicHTTPS, canonical_site
from .crm_models import ConnectorBatch, ConnectorLink, Contact, ContactInteraction, ContactPermission
from .heritage_models import HeritageRecord, HeritageSite
from .models import Membership, Organization, Volunteer


class ContactsAndConnectors(TestCase):
    def setUp(self):
        self.org=Organization.objects.create(name='Museo e ragazzi')
        self.user=get_user_model().objects.create_user('referente-crm')
        self.member=Membership.objects.create(organization=self.org,user=self.user,role='owner')
        self.client.force_login(self.user)
        self.base=f'/organizations/{self.org.pk}/'
        self.crm=self.base+'crm/'
        self.connect=self.base+'connettori/'
        self.site=HeritageSite.objects.create(organization=self.org,slug='museo-ragazzi',title='Museo e ragazzi',online=True)
        self.day=timezone.localdate()

    def upload(self,provider,data,namespace='collezione'):
        return self.client.post(self.connect,{'action':'read','provider':provider,f'{provider}-namespace':namespace,
            f'{provider}-upload':SimpleUploadedFile('export.csv',data.encode())})

    def stage(self,response):
        self.assertEqual(response.status_code,302,response.content[:500])
        return response.url

    def apply(self,url):
        self.assertEqual(self.client.post(url,{'action':'apply'}).status_code,302)
        return ConnectorBatch.objects.get(pk=url.rstrip('/').rsplit('/',1)[-1])

    def test_libib_replay_updates_and_local_edits_are_preserved(self):
        header='Item ID,Title,Authors,UPC/ISBN13,Description,Publisher\n'
        row='1,Guida al museo,Ada,9780000000002,Testo,Editore\n'
        url=self.stage(self.upload('libib',header+row))
        self.assertEqual(HeritageRecord.objects.count(),0)
        self.assertContains(self.client.get(url),'Da creare')
        self.apply(url)
        self.apply(url)
        record=HeritageRecord.objects.get()
        self.assertEqual((record.title,record.fields['identifier']),('Guida al museo','9780000000002'))
        self.assertIsNone(record.publication)
        self.assertEqual(ConnectorLink.objects.count(),1)
        self.assertContains(self.client.get(self.base+f'patrimonio/{record.pk}/'),'Libib')
        same=self.stage(self.upload('libib',header+row))
        self.assertEqual(self.apply(same).summary,{'same':1})
        incoming=self.stage(self.upload('libib',header+row.replace('Testo','Edizione aggiornata')))
        self.assertEqual(self.apply(incoming).summary,{'update':1})
        record.refresh_from_db()
        self.assertEqual(record.description,'Edizione aggiornata')
        record.title='Titolo curato';record.save(update_fields=['title'])
        conflicted=self.stage(self.upload('libib',header+row.replace('Testo','Nuovo testo')))
        self.assertContains(self.client.get(conflicted),'modificata in SHUB')
        self.assertEqual(self.apply(conflicted).summary,{'conflict':1})
        record.refresh_from_db()
        self.assertEqual(record.title,'Titolo curato')

    def test_csv_links_existing_contact_and_blocks_stale_preview(self):
        contact=Contact.objects.create(organization=self.org,kind='person',name='Nome verificato',email='soci@example.org')
        rows='id;nome;email;telefono;codice_fiscale;tipo\n1;Nome esterno;SOCI@example.org;123;;persona\n'
        url=self.stage(self.upload('contacts',rows))
        self.assertContains(self.client.get(url),'Collega al contatto esistente')
        contact.revision+=1;contact.save(update_fields=['revision'])
        self.assertContains(self.client.post(url,{'action':'apply'}),'Dati modificati',status_code=400)
        self.assertFalse(ConnectorLink.objects.exists())
        url=self.stage(self.upload('contacts',rows))
        self.apply(url)
        contact.refresh_from_db()
        self.assertEqual(contact.name,'Nome verificato')
        self.assertEqual(contact.connector_links.count(),1)
        self.assertEqual(Contact.objects.count(),1)

    @patch('core.connector_sources.read_json')
    def test_external_sources_pagination_secrets_and_destination(self, api):
        api.return_value=([{'id':1,'title':{'rendered':'Mostra &amp; museo'},'content':{'rendered':'<p>Opera</p>'},
            'link':'https://museo.example/mostra','date':'2026-08-01'}],{'x-wp-totalpages':'2'})
        url=self.stage(self.client.post(self.connect,{'action':'read','provider':'wordpress','wordpress-site':'https://museo.example/wp',
            'wordpress-page':'1','wordpress-size':'50','wordpress-collection':'posts'}))
        batch=self.apply(url)
        self.assertEqual(api.call_args.args[1],'/wp/wp-json/wp/v2/posts')
        self.assertEqual(batch.continuation,'2')
        self.assertContains(self.client.get(self.connect+'?continua='+str(batch.pk)),'value="2"')
        self.assertTrue(HeritageRecord.objects.filter(title='Mostra & museo',description='Opera').exists())
        api.return_value=({'files':[{'id':'drive-item-1','name':'Inventario', 'mimeType':'application/pdf'}],
                           'nextPageToken':'cursor-a'}, {})
        url=self.stage(self.client.post(self.connect,{'action':'read','provider':'drive','drive-folder':'cartella-prova',
            'drive-size':'20','drive-secret':'oauth-test-1'}))
        batch=self.apply(url)
        self.assertEqual(api.call_args.args[0],'www.googleapis.com')
        self.assertIn("'cartella-prova' in parents",api.call_args.args[2]['q'])
        self.assertEqual(batch.continuation,'cursor-a')
        self.assertNotContains(self.client.get(url),'oauth-test-1')
        self.assertTrue(ConnectorLink.objects.filter(provider='drive',external_url__startswith='https://drive.google.com').exists())
        api.return_value=([{'id':24,'first_name':'Marta','last_name':'Rossi','email':'marta@example.org',
                            'billing':{'phone':'123'}}],{})
        url=self.stage(self.client.post(self.connect,{'action':'read','provider':'woo','woo-site':'https://museo.example',
            'woo-page':'1','woo-size':'70','woo-user':'key-example','woo-secret':'secret-example'}))
        self.apply(url)
        self.assertEqual(api.call_args.args[1],'/wp-json/wc/v3/customers')
        self.assertTrue(api.call_args.args[3].startswith('Basic '))
        self.assertEqual(Contact.objects.get(email='marta@example.org').name,'Marta Rossi')
        self.assertFalse(ContactPermission.objects.exists())
        self.assertNotContains(self.client.get(url),'secret-example')

    def test_scope_permissions_invalid_source_and_private_dns(self):
        foreign=Organization.objects.create(name='Ente diverso')
        Membership.objects.create(organization=foreign,user=self.user,role='owner')
        url=self.stage(self.upload('contacts','id,nome,email\n1,Ada,ada@example.org\n'))
        self.assertEqual(self.client.get(url.replace(str(self.org.pk),str(foreign.pk))).status_code,404)
        self.member.role='editor';self.member.save(update_fields=['role'])
        self.assertEqual(self.client.post(url,{'action':'apply'}).status_code,403)
        self.assertEqual(self.client.get(self.connect).status_code,403)
        self.assertTrue(self.client.get(self.crm).status_code==200)
        for value in ('https://host.example/a/../b','http://host.example','https://user@host.example','https://host.example:81/'):
            with self.assertRaises(ValueError):
                canonical_site(value)
        with patch('core.connector_sources.socket.getaddrinfo',return_value=[(2,1,6,'',('127.0.0.1',443))]):
            with self.assertRaisesRegex(ValueError,'indirizzi pubblici'):
                PublicHTTPS('site.example').connect()

    @patch('core.crm.register',return_value={'members':[{'id':7,'name':'Anna Verdi','tax':'VRDNNA80A01H501X'}]})
    def test_native_identity_interactions_agenda_and_revocation(self,_register):
        volunteer=Volunteer.objects.create(organization=self.org,number=1,name='Anna Verdi',tax_code='VRDNNA80A01H501X',
            birth_date=date(1980,1,1),birth_place='Roma',residence='Roma',started=self.day)
        self.assertEqual(self.client.post(self.crm,{'action':'members'}).status_code,302)
        self.assertEqual(self.client.post(self.crm,{'action':'volunteers'}).status_code,302)
        contact=Contact.objects.get()
        self.assertEqual((contact.member_number,contact.volunteer_id),(7,volunteer.pk))
        url=self.crm+str(contact.pk)+'/'
        self.assertContains(self.client.get(url),'Registro volontari')
        event={'action':'interaction','kind':'education','day':self.day,'title':'Visita scolastica','note':'Concordare i gruppi',
               'due':self.day+timedelta(days=2)}
        self.assertEqual(self.client.post(url,event).status_code,302)
        task=ContactInteraction.objects.get()
        agenda_key=f'crm:{task.pk}'
        self.assertTrue(any(row['key']==agenda_key and row['state']=='open' for row in enrich(self.org.pk,None)))
        self.assertEqual(self.client.post(url,{'action':'done','task':task.pk,'outcome':'Data confermata'}).status_code,302)
        self.assertTrue(any(row['key']==agenda_key and row['state']=='done' for row in enrich(self.org.pk,None)))
        grant={'action':'permission','purpose':'newsletter','effective':self.day,'reference':'Modulo compilato','granted':'yes'}
        self.assertEqual(self.client.post(url,grant).status_code,302)
        self.assertEqual(self.client.post(url,{**grant,'granted':'no','reference':'Richiesta della persona'}).status_code,302)
        self.assertContains(self.client.get(url),'Revocato o negato')
        self.assertEqual(list(contact.permissions.order_by('pk').values_list('granted',flat=True)),[True,False])
