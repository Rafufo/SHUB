import hashlib
import uuid
from datetime import timedelta
from tempfile import TemporaryDirectory
from unittest.mock import patch

from django.contrib.auth import get_user_model
from django.core.files.uploadedfile import SimpleUploadedFile
from django.core.management import call_command
from django.test import TestCase
from django.utils import timezone

from .annual_projection import fingerprint
from .crm_models import ConnectorLink, Contact
from .culture_models import CultureAgentJob, CulturePublication, CultureSync, WooOrder
from .culture_sources import drive_file
from .heritage_models import HeritageEdition, HeritageRecord, HeritageSite
from .models import Case, CaseItem, DocumentVersion, Membership, Organization


class CultureFlows(TestCase):
    def setUp(self):
        directory=TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        config=self.settings(PRIVATE_DOCUMENT_ROOT=directory.name)
        config.enable()
        self.addCleanup(config.disable)
        self.org=Organization.objects.create(name='Museo prova')
        self.user=get_user_model().objects.create_user('curatore')
        self.member=Membership.objects.create(user=self.user,organization=self.org,role='owner')
        self.client.force_login(self.user)
        self.root=f'/organizations/{self.org.pk}/'
        self.sync=self.root+'connettori/sincronizzazioni/'
        self.site=HeritageSite.objects.create(organization=self.org,slug='museo-prova',title='Museo',online=True)

    def document(self,name,content):
        response=self.client.post(f'/api{self.root}documents/',{'file':SimpleUploadedFile(name,content)})
        self.assertEqual(response.status_code,201)
        return DocumentVersion.objects.get(pk=response.json()['version']['id'])

    def profile(self,provider,namespace,**options):
        input_data={'action':'configure','provider':provider,'namespace':namespace,'interval':0,'confirmed':'on',**options}
        response=self.client.post(self.sync,input_data)
        self.assertEqual(response.status_code,302,response.content[:400])
        return CultureSync.objects.get(provider=provider)

    def queue(self,profile):
        response=self.client.post(self.sync,{'action':'queue','profile':profile.pk})
        self.assertEqual(response.status_code,302)

    @patch('core.culture_sync.drive_token',return_value='read-token')
    @patch('core.culture_sync.drive_rows')
    @patch('core.culture_sync.drive_metadata')
    @patch('core.culture_sync.drive_file')
    def test_drive_run_resumes_pages_versions_bytes_and_preserves_local_original(self,file,meta,rows,_):
        profile=self.profile('drive','cartella-prova',originals='on')
        record={'id':'drive-id-1','url':'https://drive.google.com/open?id=drive-id-1','data':{
            'title':'Inventario','creator':'','description':'','period':'','location':'','kind':'media',
            'fields':{'format':'text/plain'}}}
        rows.side_effect=[([record],'second'),([], ''),([record],''),([record],'')]
        meta.return_value={'id':'drive-id-1','version':'5'}
        file.return_value=('inventario.txt',b'Prima versione')
        self.queue(profile)
        call_command('culture_worker')
        profile.refresh_from_db()
        self.assertEqual(profile.cursor,'second')
        self.assertIsNotNone(profile.due)
        call_command('culture_worker')
        profile.refresh_from_db()
        self.assertEqual(profile.cursor,'')
        self.assertIsNone(profile.due)
        self.assertEqual(rows.call_args.args[2],'second')
        link=ConnectorLink.objects.get()
        asset=link.record
        self.assertEqual(asset.master_id,link.drive_version_id)
        self.assertEqual(link.drive_document.versions.count(),1)
        self.assertContains(self.client.get(self.root+f'connettori/drive/{link.pk}/'),'inventario.txt')
        self.queue(profile);call_command('culture_worker')
        self.assertEqual(file.call_count,1)
        private=self.document('originale-curato.txt',b'Curato')
        asset.master=private;asset.save(update_fields=['master'])
        meta.return_value={'id':'drive-id-1','version':'6'}
        file.return_value=('inventario.txt',b'Nuova versione')
        self.queue(profile);call_command('culture_worker')
        link.refresh_from_db();asset.refresh_from_db()
        self.assertEqual(link.drive_document.versions.count(),2)
        self.assertEqual(asset.master_id,private.pk)
        self.assertEqual(link.drive_version.sha256,hashlib.sha256(b'Nuova versione').hexdigest())

    @patch('core.culture_sources.drive_metadata',return_value={'version':'7'})
    @patch('core.culture_sources.exchange',return_value=(b'exported-bytes',{}))
    def test_google_native_document_uses_export(self,request,_):
        name,raw=drive_file({'id':'x','version':'7','name':'Verbale','mimeType':'application/vnd.google-apps.document'},'folder','access-token')
        self.assertEqual((name,raw),('Verbale.docx',b'exported-bytes'))
        self.assertEqual(request.call_args.args[1],'/drive/v3/files/x/export')
        self.assertIn('wordprocessingml',request.call_args.args[2]['mimeType'])

    @patch('core.culture_sources.site_auth',return_value='Basic sample')
    @patch('core.culture_sources.read_json')
    def test_orders_sync_updates_existing_and_links_contact(self,read,_):
        profile=self.profile('woo_orders','https://negozio.example')
        contact=Contact.objects.create(organization=self.org,kind='person',name='Ada',email='ada@example.org')
        order={'id':42,'number':'W-42','status':'processing','currency':'EUR','total':'24.50',
            'date_created_gmt':'2026-11-03T09:00:00','date_modified_gmt':'2026-11-03T09:00:01',
            'customer_id':0,'billing':{'first_name':'Ada','email':contact.email},
            'line_items':[{'name':'Catalogo','sku':'A-1','total':'24.50','quantity':1}]}
        read.return_value=([order],{'x-wp-totalpages':'1'})
        self.queue(profile);call_command('culture_worker')
        item=WooOrder.objects.get()
        self.assertEqual(item.contact_id,contact.pk)
        self.assertEqual(read.call_args.args[1],'/wp-json/wc/v3/orders')
        order.update(status='refunded',date_modified_gmt='2026-11-03T10:00:00',
            refunds=[{'id':9,'total':'-24.50','reason':'Reso'}])
        self.queue(profile);call_command('culture_worker')
        item.refresh_from_db()
        self.assertEqual(WooOrder.objects.count(),1)
        self.assertEqual(item.state,'refunded')
        self.assertContains(self.client.get(self.root+f'ordini-web/{item.pk}/'),'Reso')
        self.assertContains(self.client.get(self.root+f'crm/{contact.pk}/'),'Ordini WooCommerce del contatto')

    @patch('core.culture_publish.wordpress_post',return_value=(63,'https://museo.example/post'))
    def test_publish_only_approved_public_edition_and_retract_expired(self,wordpress):
        profile=self.profile('wordpress','https://museo.example',collection='posts')
        record=HeritageRecord.objects.create(site=self.site,kind='media',inventory='M-1',title='Titolo interno',
            private_notes='Dettagli archivio riservato')
        url=self.root+f'connettori/wordpress/{record.pk}/'
        request={'profile':profile.pk,'confirmed':'on','action':'publish'}
        self.assertEqual(self.client.post(url,request).status_code,400)
        data={'title':'Mostra approvata','description':'Contenuto <privato> trattato come testo.'}
        edition=HeritageEdition.objects.create(record=record,number=1,data=data,digest=fingerprint(data),author=self.user)
        record.publication=edition;record.save(update_fields=['publication'])
        self.assertEqual(self.client.post(url,{**request,'edition':edition.pk}).status_code,302)
        target=CulturePublication.objects.get()
        self.assertEqual(target.remote_id,63)
        self.assertEqual(wordpress.call_args.args[1],f'shub-{record.pk.hex}')
        self.assertEqual(wordpress.call_args.args[3]['title'],'Mostra approvata')
        self.assertNotIn('Dettagli archivio',str(wordpress.call_args))
        self.assertIn('&lt;privato&gt;',wordpress.call_args.args[3]['content'])
        self.assertEqual(self.client.post(url,{**request,'edition':edition.pk}).status_code,302)
        wordpress.assert_called_once()
        edition.expires=timezone.localdate()-timedelta(days=1)
        edition.save(update_fields=['expires'])
        call_command('culture_worker')
        target.refresh_from_db()
        self.assertEqual((target.state,wordpress.call_args.args[3]),('withdrawn',{'status':'draft'}))

    @patch.dict('os.environ',{'SHUB_AGENT_URL':'http://127.0.0.1:11434/v1/chat/completions','SHUB_AGENT_MODEL':'test-local'})
    @patch('core.culture_agents.query_agent')
    def test_case_agent_verifies_citations_and_keeps_case_unchanged(self,model):
        doc=self.document('relazione.txt',b'La mostra apre il 24 giugno.')
        case=Case.objects.create(organization=self.org,title='Mostra')
        CaseItem.objects.create(case=case,label='Relazione',version=doc)
        CaseItem.objects.create(case=case,label='Delibera')
        url=self.root+'agenti/'
        self.assertContains(self.client.get(url+f'?fascicolo={case.pk}'),'Avvia analisi')
        values={'kind':'case','case':case.pk,'confirmed':'on'}
        response=self.client.post(url,values)
        self.assertEqual(response.status_code,302)
        model.return_value={'summary':'Sintesi','findings':[{'label':'Data','text':'24 giugno','source':'D1','quote':'testo inventato'}],'missing':[]}
        call_command('culture_worker')
        job=CultureAgentJob.objects.get()
        self.assertEqual(job.status,'failed')
        self.assertEqual(self.client.post(response.url,{'action':'retry'}).status_code,302)
        model.return_value['findings'][0]['quote']='La mostra apre il 24 giugno.'
        model.return_value['missing']=['Delibera']
        call_command('culture_worker')
        job.refresh_from_db()
        self.assertEqual(job.status,'done')
        self.assertEqual(job.result['findings'][0]['version'],str(doc.pk))
        self.assertEqual(model.call_args.args[3][1]['label'],'Delibera')
        self.assertContains(self.client.get(response.url),'Evidenze nelle fonti')
        case.refresh_from_db()
        self.assertEqual(case.status,'draft')
        self.assertFalse(case.items.filter(checked=True).exists())
        other=Organization.objects.create(name='Altro')
        Membership.objects.create(organization=other,user=self.user,role='owner')
        self.assertEqual(self.client.get(response.url.replace(str(self.org.pk),str(other.pk))).status_code,404)
