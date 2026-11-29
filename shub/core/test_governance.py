from datetime import timedelta
from tempfile import TemporaryDirectory
from unittest.mock import patch

from django.contrib.auth import get_user_model
from django.core.files.uploadedfile import SimpleUploadedFile
from django.test import TestCase
from django.utils import timezone

from .coordination import operational_rows
from .models import Assembly, AssemblyResolution, DocumentVersion, GovernanceBody, GovernanceChange, GovernanceMandate, Membership, Organization


class GovernanceJourney(TestCase):
    def setUp(self):
        storage=TemporaryDirectory()
        self.addCleanup(storage.cleanup)
        settings=self.settings(PRIVATE_DOCUMENT_ROOT=storage.name)
        settings.enable()
        self.addCleanup(settings.disable)
        self.org=Organization.objects.create(name='Circolo ETS')
        user=get_user_model().objects.create_user('responsabile-governance')
        self.member=Membership.objects.create(organization=self.org,user=user,role='owner')
        self.client.force_login(user)
        self.root=f'/organizations/{self.org.pk}/'
        self.day=timezone.localdate()
        self.past=self.day-timedelta(days=8)
        request=self.client.post(f'/api{self.root}documents/',{'file':SimpleUploadedFile('atto.txt',b'Atto originale')})
        self.act=DocumentVersion.objects.get(pk=request.json()['version']['id'])

    def body(self,kind):
        response=self.client.post(self.root+'organi/',dict(action='body',name=kind,kind=kind,statute='Art. 8'))
        self.assertEqual(response.status_code,302)
        return GovernanceBody.objects.get(kind=kind),response.url

    def nominate(self,url,**options):
        data=dict(action='appoint',name='Anna Verdi',tax_code='VRDNNA80A01H501X',role='Presidente',votes='on',
            representation='sole',starts=str(self.past),reason='Nomina 1',confirmed='on',act=self.act.pk)
        return self.client.post(url,{**data,**options})

    def meeting(self,body):
        date=self.day-timedelta(days=1)
        params=f'?organo={body.pk}' if body else ''
        response=self.client.post(self.root+'assemblee/'+params,dict(action='create',title='Riunione',starts=f'{date}T10:00',place='Sala',
            notice='Convocazione e ordine del giorno',statute='Art. 8',quorum='50',proxy_limit=0,voting_months=0,confirmed='on'))
        self.assertEqual(response.status_code,302)
        return response.url

    def minute(self,url,person):
        def post(action,**kwargs):
            revision=self.client.get(url).context['revision']
            return self.client.post(url,dict(action=action,revision=revision,**kwargs))
        self.assertEqual(post('presence',person=person).status_code,302)
        self.assertEqual(post('motion',title='Approvazione',text='Delibera approvata',majority=50,base='cast',
            strict='on',yes=1,no=0,abstain=0).status_code,302)
        self.assertEqual(post('finalize',chair='Anna',secretary='Marco',proceedings='Seduta conclusa',confirmed='on').status_code,302)
        return Assembly.objects.get(pk=int(url.rstrip('/').rsplit('/',1)[-1]))

    def test_independent_books_immutable_minutes_and_resolution_handoff(self):
        board,board_url=self.body('board')
        control,control_url=self.body('control')
        self.assertEqual(self.nominate(board_url).status_code,302)
        self.assertContains(self.nominate(board_url),'mandato sovrapposto',status_code=400)
        self.assertEqual(self.nominate(control_url,role='Sindaco unico').status_code,302)
        board_mandate=board.mandates.get()
        url=self.meeting(board)
        current=self.client.get(url)
        self.assertContains(current,'Componente con diritto di voto')
        self.assertNotContains(current,'Sindaco unico')
        self.assertEqual(self.client.post(url,dict(action='presence',revision=current.context['revision'],
            person=control.mandates.get().pk)).status_code,400)
        first=self.minute(url,board_mandate.pk)
        second=self.minute(self.meeting(control),control.mandates.get().pk)
        with patch('core.member_operations.register',return_value={'members':[
            {'id':123,'name':'Socio A','terms':[{'starts':str(self.past),'ends':None}]}
        ]}):
            third=self.minute(self.meeting(None),123)
        self.assertEqual((first.serial,second.serial,third.serial),(1,1,1))
        self.assertEqual(self.client.post(url,{'action':'signed','document':self.act.pk}).status_code,302)
        motion=first.motions.get()
        self.assertEqual(self.nominate(board_url,tax_code='ABCDEF12G34H567Z',role='Consigliere',starts=str(self.day),
            resolution=motion.pk,act='').status_code,302)
        self.assertEqual(GovernanceChange.objects.filter(resolution=motion).count(),1)
        before=self.client.get(url+'?verbale=1')
        self.assertContains(before,'Delibera approvata')
        response=self.client.post(board_url,dict(action='end',mandate=board_mandate.pk,reason='Dimissioni',
            effective=str(self.day),act=self.act.pk,confirmed='on'))
        self.assertEqual(response.status_code,302)
        self.assertContains(self.client.get(board_url),'Cessato')
        self.assertEqual(self.client.get(url+'?verbale=1').content,before.content)
        export=self.client.get(self.root+f'assemblee/?organo={board.pk}&registro=csv')
        self.assertIn(first.digest,export.content.decode('utf-8-sig'))
        self.assertNotIn(second.digest,export.content.decode('utf-8-sig'))
        first.snapshot['quorum']='101'
        first.save(update_fields=['snapshot'])
        self.assertEqual(self.client.get(url+'?verbale=1').status_code,409)
        self.assertEqual(self.client.get(self.root+f'assemblee/?organo={board.pk}&registro=csv').status_code,409)

    def test_runts_deadline_resubmission_and_tenant_roles(self):
        board,url=self.body('board')
        fields=dict(runts='on',birth_date='1980-01-01',birthplace='Roma',domicile='Roma',citizenship='Italiana')
        self.assertContains(self.nominate(url,**fields),'ha ricevuto notizia',status_code=400)
        notice=self.day-timedelta(days=4)
        response=self.nominate(url,**fields,notified=str(notice))
        self.assertEqual(response.status_code,302)
        change=GovernanceChange.objects.get()
        self.assertEqual(change.due,notice+timedelta(days=30))
        self.assertEqual(change.kind,'appoint')
        self.assertIn('VRDNNA80A01H501X',self.client.get(response.url+'?export=csv').content.decode('utf-8-sig'))
        self.assertTrue(any(row['phase']=='Variazione da trasmettere' for row in operational_rows(self.org.pk)))
        form=dict(action='receipt',date=str(self.day),protocol='RUNTS-8',document=self.act.pk)
        self.assertEqual(self.client.post(response.url,{**form,'status':'accepted'}).status_code,400)
        self.assertEqual(self.client.post(response.url,{**form,'status':'sent'}).status_code,302)
        self.assertFalse(any(row['key']==f'operations:governance-{change.pk}' for row in operational_rows(self.org.pk)))
        self.assertEqual(self.client.post(response.url,{**form,'status':'rejected','note':'Integrare domicilio'}).status_code,302)
        self.assertTrue(any(row['phase']=='Integrazione della variazione' for row in operational_rows(self.org.pk)))
        self.assertEqual(self.client.post(response.url,{**form,'status':'sent'}).status_code,400)
        added=self.client.post(f'/api{self.root}documents/',{'file':SimpleUploadedFile('integrazione.txt',b'Nuovo protocollo')})
        self.assertEqual(self.client.post(response.url,{**form,'status':'sent','document':added.json()['version']['id']}).status_code,302)
        self.assertEqual(self.client.post(response.url,{**form,'status':'accepted'}).status_code,302)
        self.assertContains(self.client.get(response.url),'Accolta')
        foreign=Organization.objects.create(name='Ente distinto')
        Membership.objects.create(organization=foreign,user=self.member.user,role='owner')
        self.assertEqual(self.client.get(response.url.replace(str(self.org.pk),str(foreign.pk))).status_code,404)
        self.member.role='viewer'
        self.member.save(update_fields=['role'])
        self.assertEqual(self.client.get(response.url+'?export=csv').status_code,403)
        self.assertEqual(self.client.post(response.url,{**form,'status':'sent'}).status_code,403)
