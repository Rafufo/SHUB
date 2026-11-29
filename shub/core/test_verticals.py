import io
import json
import tempfile
import wave
import zipfile
from datetime import date, timedelta

from django.contrib.auth import get_user_model
from django.core.files.uploadedfile import SimpleUploadedFile
from django.test import Client, TestCase
from django.utils import timezone

from .models import HeritageCopy, HeritageLoan, HeritageRecord, HeritageTour, Membership, Organization, PublicAppointment, PublicAppointmentFile


class VerticalJourney(TestCase):
    def setUp(self):
        folder=tempfile.TemporaryDirectory();self.addCleanup(folder.cleanup)
        scope=self.settings(PRIVATE_DOCUMENT_ROOT=folder.name);scope.enable();self.addCleanup(scope.disable)
        self.org=Organization.objects.create(name='Semi Antichi · collaudo')
        self.user=get_user_model().objects.create_user('operatore-verticali',password='Only-Test-Verticali-31')
        self.membership=Membership.objects.create(organization=self.org,user=self.user,role='owner')
        self.client.force_login(self.user)
        self.staff=f'/organizations/{self.org.pk}/patrimonio/'
        self.api=f'/api/organizations/{self.org.pk}/documents/'
        self.public='/cultura/semi-antichi/'
        self.today=timezone.localdate()

    def file(self,name,content):
        response=self.client.post(self.api,{'file':SimpleUploadedFile(name,content)})
        self.assertEqual(response.status_code,201)
        return response.json()['version']['id']

    def site(self):
        response=self.client.post(self.staff,{'action':'site','slug':'semi-antichi','title':'Semi Antichi del Sapere',
            'introduction':'Bibliotheca e Antiquarium','online':'on'})
        self.assertEqual(response.status_code,302)

    def record(self,**changes):
        values={'action':'create','kind':'book','inventory':'V-01','title':'Libro di prova','description':'Descrizione pubblicabile',
                'creator':'Autrice','period':'1950','location':'Deposito riservato','private_notes':'Appunto da non pubblicare',
                'meta_publisher':'Editore di prova','rights':'Autorizzazione per la diffusione',**changes}
        response=self.client.post(self.staff,values)
        self.assertEqual(response.status_code,302,response.context and response.context.get('error'))
        return HeritageRecord.objects.get(inventory=values['inventory'])

    def state(self,item,action,expected=302):
        item.refresh_from_db()
        response=self.client.post(self.staff+f'{item.pk}/',{'action':action,'revision':item.revision,'confirmed':'on'})
        self.assertEqual(response.status_code,expected,response.context and response.context.get('error'))

    def test_review_snapshot_audio_tour_and_withdrawal(self):
        self.site()
        master=self.file('originale.txt',b'Originale riservato')
        buffer=io.BytesIO()
        with wave.open(buffer,'wb') as writer:
            writer.setparams((1,2,8000,0,'NONE','not compressed'));writer.writeframes(b'\x00'*640)
        audio=self.file('traccia.wav',buffer.getvalue())
        item=self.record(master=master,audio=audio)
        visitor=Client();url=self.public+f'schede/{item.pk}/'
        self.assertEqual(visitor.get(url).status_code,404)
        self.state(item,'review',400)
        item.transcript='Testo accessibile';item.save(update_fields=['transcript'])
        self.state(item,'review'); self.assertEqual(visitor.get(url).status_code,404)
        self.state(item,'publish')
        response=visitor.get(url)
        self.assertContains(response,'Testo accessibile');self.assertNotContains(response,'Deposito riservato');self.assertNotContains(response,master)
        partial=visitor.get(url+'audio/',HTTP_RANGE='bytes=0-11')
        self.assertEqual((partial.status_code,partial.content),(206,buffer.getvalue()[:12]))
        self.assertTrue(visitor.get(url+'qr/').content.startswith(b'\x89PNG\r\n\x1a\n'))
        item.title='Bozza cambiata';item.save(update_fields=['title'])
        self.assertContains(visitor.get(url),'Libro di prova');self.assertNotContains(visitor.get(self.public),'Bozza cambiata')
        self.assertEqual(visitor.get(self.public+'?format=json&q=Libro').json()['items'][0]['title'],'Libro di prova')
        response=self.client.post(self.staff,{'action':'tour','title':'Percorso','description':'Tappa accessibile','stops':'V-01','online':'on'})
        self.assertEqual(response.status_code,302,response.context and response.context.get('error'))
        self.assertContains(visitor.get(self.public+f'percorsi/{HeritageTour.objects.get().pk}/'),'Libro di prova')
        self.state(item,'withdraw');self.assertEqual(visitor.get(url+'audio/').status_code,404)

    def test_album_hierarchy_and_loan_no_double_booking(self):
        self.site()
        fonds=self.record(kind='archive',inventory='A1',meta_level='fonds')
        child=self.record(kind='archive',inventory='A2',meta_level='series',parent=fonds.pk)
        self.assertEqual(child.parent_id,fonds.pk)
        item=self.record()
        detail=self.staff+f'{item.pk}/'
        self.assertEqual(self.client.post(detail,{'action':'copy','number':'COP-001','location':'Scaffale 8'}).status_code,302)
        copy=HeritageCopy.objects.get()
        loan={'action':'lend','target':copy.pk,'borrower':'Lettore esempio','reference':'Tessera 7','started':str(self.today),
               'due':str(self.today+timedelta(days=14))}
        self.assertEqual(self.client.post(detail,loan).status_code,302)
        self.assertEqual(self.client.post(detail,loan).status_code,400)
        self.assertEqual(self.client.post(detail,{'action':'return','target':copy.pk,'returned':str(self.today)}).status_code,302)
        self.assertEqual(HeritageLoan.objects.get().returned,self.today)

    def test_catalog_csv_preview_validates_and_imports_only_drafts(self):
        self.site()
        upload=SimpleUploadedFile('catalogo.csv',b'tipo;inventario;titolo;autore\nbook;B2;Un libro;Autore\nobject;A6;Urna;\n')
        self.assertEqual(self.client.post(self.staff,{'action':'preview_import','csv':upload}).status_code,302)
        self.assertEqual(HeritageRecord.objects.count(),0)
        data=self.client.get(self.staff).context['preview']
        self.assertEqual(self.client.post(self.staff,{'action':'import','digest':data['digest']}).status_code,302)
        self.assertEqual(HeritageRecord.objects.count(),2)
        self.assertEqual(Client().get(self.public+'?format=json').json()['items'],[])
        duplicates=SimpleUploadedFile('dup.csv',b'tipo,inventario,titolo\nbook,b2,Duplicato\n')
        self.assertContains(self.client.post(self.staff,{'action':'preview_import','csv':duplicates}),'Inventario duplicato',status_code=400)

    def test_pa_fascicolo_publication_evidence_and_scope(self):
        pa=f'/pa/{self.org.pk}/incarichi/'
        self.assertEqual(self.client.post(pa,{'action':'activate','ipa':'c_prova','office':'Personale','confirmed':'on'}).status_code,302)
        act=self.file('atto.pdf',b'%PDF-1.7\nAtto ora redatto')
        cv=self.file('curriculum.pdf',b'%PDF-1.7\nCV oscurato')
        conflict=self.file('verifica.pdf',b'%PDF-1.7\nAttestazione pubblicabile')
        evidence=self.file('ricevuta.txt',b'Riscontro documentale')
        body={'action':'create','appointee':'Consulente Test','tax_code':'VRDNNA80A01H501X','title':'Assistenza archeologica','reason':'Analisi reperti',
              'act':'Determinazione n. 12','awarded':'2026-01-31','starts':'2026-02-01','ends':'2026-02-28','compensation':'1200',
              'other_positions':'Nessuna carica dichiarata','public_act':act,'public_cv':cv,'public_statement':conflict,'confirmed':'on'}
        response=self.client.post(pa,body)
        self.assertEqual(response.status_code,302,response.context and response.context.get('error'))
        item=PublicAppointment.objects.get(); url=pa+f'{item.pk}/'; revision={'revision':item.revision}
        self.assertEqual(self.client.get(url).context['deadline'],date(2026,4,30))
        self.assertEqual(self.client.post(url,{'action':'prepare',**revision}).status_code,302)
        package=PublicAppointmentFile.objects.get()
        response=self.client.get(url+f'?version={package.pk}&pack=pubblico')
        with zipfile.ZipFile(io.BytesIO(b''.join(response.streaming_content))) as content:
            public=json.loads(content.read('incarico.json'))
            self.assertNotIn('tax_code',public)
            self.assertIn('curriculum.pdf',content.namelist());self.assertNotIn('ricevuta.txt',content.namelist())
        base={'action':'event','file':package.pk,'day':'2026-02-04','evidence':evidence,'confirmed':'on',**revision}
        self.assertEqual(self.client.post(url,{**base,'kind':'communicated','reference':'PERLAPA 323'}).status_code,302)
        self.assertTrue(self.client.get(url).context['holds'])
        self.assertEqual(self.client.post(url,{**base,'kind':'published','reference':'WEB 323','url':'https://www.ente.example/trasparenza/'}).status_code,302)
        self.assertFalse(self.client.get(url).context['holds'])
        self.assertEqual(self.client.post(url,{**base,'kind':'rejected','reference':'Rettifica PerlaPA'}).status_code,302)
        self.assertTrue(self.client.get(url).context['holds'])
        self.assertEqual(Client().get(url).status_code,401)
        self.membership.role='viewer';self.membership.save()
        self.assertEqual(self.client.post(url,{'action':'prepare',**revision}).status_code,403)
