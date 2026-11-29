from datetime import date, timedelta
from urllib.parse import urlsplit
from unittest.mock import patch

from django.contrib.auth import get_user_model
from django.core.files.uploadedfile import SimpleUploadedFile
from django.test import Client, TestCase
from django.utils import timezone

from .agenda_sources import enrich
from .models import (DocumentVersion, EmploymentAgreement, EmploymentPresence, Membership, NatureGift,
                     Organization, RecurringTask, TeamInvitation, Volunteer, VolunteerInsurance, VolunteerShift)


class OrganizationOperations(TestCase):
    def setUp(self):
        import tempfile
        folder=tempfile.TemporaryDirectory();self.addCleanup(folder.cleanup)
        scope=self.settings(PRIVATE_DOCUMENT_ROOT=folder.name);scope.enable();self.addCleanup(scope.disable)
        self.org=Organization.objects.create(name='Circolo ETS')
        self.user=get_user_model().objects.create_user('owner',email='owner@example.org')
        self.member=Membership.objects.create(organization=self.org,user=self.user,role='owner')
        self.client.force_login(self.user)
        self.root=f'/organizations/{self.org.pk}/'
        self.today=timezone.localdate()

    def document(self,name):
        response=self.client.post(f'/api{self.root}documents/',{'file':SimpleUploadedFile(name,b'Originale esterno di prova')})
        self.assertEqual(response.status_code,201)
        return DocumentVersion.objects.get(pk=response.json()['version']['id'])

    def test_single_use_invitation_and_revocation(self):
        url=self.root+'inviti/'
        response=self.client.post(url,{'action':'invite','email':'new@example.org','role':'editor'})
        self.assertEqual(response.status_code,200)
        parsed=urlsplit(response.context['link'])
        self.assertNotEqual(TeamInvitation.objects.get().token_hash,parsed.fragment)
        stranger=Client();body={'token':parsed.fragment,'password':'Oro-Vetro-pezza-2026!','confirm':'Oro-Vetro-pezza-2026!'}
        self.assertEqual(stranger.post(parsed.path,body).status_code,302)
        self.assertTrue(Membership.objects.filter(organization=self.org,user__email='new@example.org',role='editor').exists())
        self.assertEqual(stranger.post(parsed.path,body).status_code,400)
        response=self.client.post(url,{'action':'invite','email':'viewer@example.org','role':'viewer'})
        parsed=urlsplit(response.context['link']);pending=TeamInvitation.objects.get(email='viewer@example.org')
        self.assertEqual(self.client.post(url,{'action':'revoke','target':pending.pk}).status_code,302)
        self.assertEqual(Client().post(parsed.path,{**body,'token':parsed.fragment}).status_code,400)

    def test_invitation_to_existing_user_requires_matching_login(self):
        url=self.root+'inviti/'
        user=get_user_model().objects.create_user('collaborator',email='collaborator@example.org')
        parsed=urlsplit(self.client.post(url,{'action':'invite','email':user.email,'role':'viewer'}).context['link'])
        self.assertEqual(self.client.post(parsed.path,{'token':parsed.fragment}).status_code,400)
        recipient=Client();recipient.force_login(user)
        self.assertEqual(recipient.post(parsed.path,{'token':parsed.fragment}).status_code,302)
        self.assertEqual(recipient.get(url).status_code,403)

    @patch('core.coordination.outgoing_mail_mode',return_value='own')
    @patch('core.coordination.send_organization_mail')
    def test_invites_use_direct_mail_and_the_configured_public_origin(self, send, _):
        url = self.root+'inviti/'
        data = {'action':'invite_email','email':'socio+gruppo@example.org','role':'viewer'}
        with self.settings(ALLOWED_HOSTS=['testserver','localhost'], SHUB_PUBLIC_ORIGIN='https://shub.example.org'):
            self.assertContains(self.client.get(url,HTTP_HOST='localhost'),'Invia invito')
            response = self.client.post(url,data,HTTP_HOST='localhost')
        self.assertContains(response,'Email di invito accettata dal server di posta')
        self.assertNotContains(response,'mailto:')
        link = urlsplit(response.context['link'])
        self.assertEqual(f'{link.scheme}://{link.netloc}','https://shub.example.org')
        send.assert_called_once()
        self.assertEqual(send.call_args.args[2],data['email'])
        self.assertIn(response.context['link'],send.call_args.args[4])

    @patch('core.coordination.outgoing_mail_mode',return_value='own')
    @patch('core.coordination.send_organization_mail',side_effect=ValueError('Invio email non confermato.'))
    def test_invite_keeps_its_pending_status_if_direct_sending_fails(self,send,_):
        response = self.client.post(self.root+'inviti/',{'action':'invite_email','email':'socio@example.org','role':'editor'})
        self.assertContains(response,'Invito in attesa',status_code=400)
        self.assertNotContains(response,'mailto:',status_code=400)
        self.assertIn(response.context['link'],send.call_args.args[4])
        self.assertEqual(TeamInvitation.objects.filter(organization=self.org).count(),1)

    @patch('django.utils.timezone.localdate',return_value=date(2026,2,28))
    def test_recurrence_month_end_scope_and_reminder(self,_):
        url=self.root+'promemoria/'
        response=self.client.post(url,{'action':'create','title':'Controllo mensile','starts':'2026-02-28','interval':1,
            'reminder_days':5,'owner':self.member.pk})
        self.assertEqual(response.status_code,302)
        rule=RecurringTask.objects.get();rule.starts=date(2026,1,31);rule.save()
        api=f'/api{self.root}notifiche/'
        self.assertEqual(self.client.get(api).json()['items'][0]['due'],'2026-01-31')
        self.assertEqual(self.client.post(url,{'action':'complete','target':rule.pk,'due':'2026-01-31','outcome':'Conferma gennaio'}).status_code,302)
        self.assertEqual(self.client.get(api).json()['items'][0]['due'],'2026-02-28')
        self.assertEqual(self.client.post(url,{'action':'complete','target':rule.pk,'due':'2026-02-28','outcome':'Conferma febbraio'}).status_code,302)
        self.assertEqual(self.client.get(api).json()['count'],0)
        row=next(row for row in enrich(self.org.pk,None) if row['kind']=='operations')
        self.assertEqual((row['due'],row['assignee']),('2026-03-31',self.member.pk))

    def test_insured_shifts_and_overlap(self):
        day=self.today-timedelta(days=2)
        volunteer=Volunteer.objects.create(organization=self.org,number=1,name='Volontaria',tax_code='VRDNNA80A01H501X',
            birth_date=date(1980,1,1),birth_place='Roma',residence='Roma',started=day)
        url=self.root+'turni/'
        values={'action':'create','volunteer':volunteer.pk,'activity':'Visite','place':'Museo','starts':f'{day}T09:00','ends':f'{day}T11:00'}
        self.assertContains(self.client.post(url,values),'serve l’assicurazione',status_code=400)
        VolunteerInsurance.objects.create(volunteer=volunteer,insurer='Polizza',reference='RIF-1',starts=day,ends=self.today,
            document=self.document('polizza.txt'))
        self.assertEqual(self.client.post(url,values).status_code,302)
        self.assertContains(self.client.post(url,values),'sovrapposto',status_code=400)
        shift=VolunteerShift.objects.get()
        self.assertEqual(self.client.post(url,{'action':'outcome','target':shift.pk,'outcome':'done','attended_from':f'{day}T09:03',
            'attended_until':f'{day}T11:03','break_minutes':'15'}).status_code,302)
        self.assertContains(self.client.get(url),'105 minuti effettivi')

    def test_contract_attendance_correction_and_monthly_export(self):
        day=self.today.isoformat(); document=self.document('contratto.pdf')
        url=self.root+'presenze/'
        values={'action':'agreement','name':'Dipendente','tax_code':'VRDNNA80A01H501X','kind':'employee','reference':'Contratto 8',
            'starts':day,'terms':'36 ore settimanali','document':document.pk}
        self.assertEqual(self.client.post(url,values).status_code,302)
        row=EmploymentAgreement.objects.get();detail=url+f'{row.pk}/'
        attendance={'action':'attendance','day':day,'minutes':420,'kind':'worked','note':''}
        self.assertEqual(self.client.post(detail,attendance).status_code,302)
        original=EmploymentPresence.objects.get()
        self.assertEqual(self.client.post(detail,attendance).status_code,400)
        self.assertEqual(self.client.post(detail,{**attendance,'action':'correct','minutes':400,'target':original.pk,'note':'Correzione orario'}).status_code,302)
        original.refresh_from_db();self.assertTrue(original.cancelled)
        output=self.client.get(detail+'?export=csv').content.decode('utf-8-sig')
        self.assertIn('400;Correzione orario',output);self.assertNotIn(';420;',output)

    def test_nature_gift_requires_appraisal_and_produces_attestation(self):
        donor=self.document('dichiarazione.pdf'); appraisal=self.document('perizia.pdf')
        url=self.root+'donazioni-in-natura/'
        values={'action':'register','donor':'Donatore','tax_code':'VRDNNA80A01H501X','goods':'Tre vetrine','destination':'Museo',
            'received':self.today.isoformat(),'value':'30000.01','criteria':'normal','basis':'Valutazione allegata','confirmed':'on',
            'donor_document':donor.pk}
        self.assertContains(self.client.post(url,values),'serve una perizia',status_code=400)
        values.update(criteria='appraisal',appraisal=appraisal.pk,appraised=(self.today-timedelta(days=91)).isoformat())
        self.assertContains(self.client.post(url,values),'90 giorni',status_code=400)
        values['appraised']=(self.today-timedelta(days=90)).isoformat()
        self.assertEqual(self.client.post(url,values).status_code,302)
        self.assertEqual(self.client.post(url,values).status_code,400)
        gift=NatureGift.objects.get()
        self.assertContains(self.client.get(url+f'?ricevuta={gift.pk}'),'Tre vetrine')
        other=Organization.objects.create(name='Altro ETS')
        self.assertEqual(self.client.get(f'/organizations/{other.pk}/donazioni-in-natura/?ricevuta={gift.pk}').status_code,404)
