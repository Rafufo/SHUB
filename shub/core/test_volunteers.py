import hashlib
import json
import subprocess
import tempfile
import uuid
from datetime import date
from decimal import Decimal
from pathlib import Path
from unittest.mock import patch

from django.contrib.auth import get_user_model
from django.core.files.base import ContentFile
from django.core.files.uploadedfile import SimpleUploadedFile
from django.test import TestCase, Client, override_settings

from .models import (Organization, Membership, Document, DocumentVersion, Volunteer, VolunteerInsurance,
                     VolunteerPolicy, VolunteerClaim, VolunteerExpense, VolunteerAccountingCommand, VolunteerRegisterEvent)
from .documents import storage
from .volunteers import validate_claim, finish_command


class VolunteerJourney(TestCase):
    def setUp(self):
        folder=tempfile.TemporaryDirectory();self.addCleanup(folder.cleanup)
        config=override_settings(PRIVATE_DOCUMENT_ROOT=Path(folder.name));config.enable();self.addCleanup(config.disable)
        self.org=Organization.objects.create(name='Associazione culturale')
        self.user=get_user_model().objects.create_user('responsabile')
        self.member=Membership.objects.create(user=self.user,organization=self.org,role='owner')
        self.client.force_login(self.user)
        self.v=Volunteer.objects.create(organization=self.org,number=1,name='Anna Verdi',tax_code='VRDNNA80A01H501X',
            birth_date=date(1980,1,1),birth_place='Roma',residence='Roma, via Test 1',started=date(2025,1,1))
        self.policy=VolunteerPolicy.objects.create(organization=self.org,reference='Delibera 1',decided=date(2025,1,1),
            conditions='Viaggi documentati e piccole spese per le visite culturali.',self_declaration=True,document=self.doc('Regolamento'))
        VolunteerInsurance.objects.create(volunteer=self.v,insurer='Compagnia di prova',reference='Polizza 1',starts=date(2025,1,1),ends=date(2026,12,31),document=self.doc('Polizza'))
        self.root=f'/organizations/{self.org.pk}/volontari/'
        self.url=self.root+str(self.v.pk)+'/'
        self.book={'claims':[],'advances':[],'moves':[],
            'costs':[{'codice':300000001,'descri':'Rimborsi volontari'}],
            'debts':[{'codice':200000001,'descri':'Debiti volontari'}],
            'assets':[{'codice':100000001,'descri':'Anticipi volontari'}],
            'treasury':[{'codice':102000001,'descri':'Banca'}]}
        reader=patch('core.volunteers.read_book',side_effect=lambda *a:self.book);reader.start();self.addCleanup(reader.stop)
        bind=patch('core.volunteers.binding',return_value={});bind.start();self.addCleanup(bind.stop)
        self.engine=patch('core.volunteers.execute',return_value={'entry':101}).start();self.addCleanup(patch.stopall)
        clock=patch('core.volunteers.timezone.localdate',return_value=date(2026,11,14));clock.start();self.addCleanup(clock.stop)

    def doc(self,label):
        body=label.encode();d=Document.objects.create(organization=self.org,title=label)
        key=storage().save(str(uuid.uuid4()),ContentFile(body))
        return DocumentVersion.objects.create(document=d,storage_key=key,original_name=label+'.txt',
            sha256=hashlib.sha256(body).hexdigest(),size=len(body),uploaded_by=self.user)

    def claim(self,amount='40.00',kind='documented',spent=date(2026,11,1),evidence=None):
        c=VolunteerClaim.objects.create(volunteer=self.v,policy=self.policy,activity='Visita culturale a Roma',
            performed=date(2026,11,1),due=date(2026,11,14),created_by=self.user)
        VolunteerExpense.objects.create(claim=c,spent=spent,description='Treno',amount=amount,kind=kind,
            evidence=evidence or self.doc('Ricevuta '+str(uuid.uuid4())))
        return c

    def post(self,claim,action,**values):
        claim.refresh_from_db()
        return self.client.post(self.url+f'rimborsi/{claim.pk}/',dict(action=action,revision=claim.revision,**values))

    def submit(self,c):return self.post(c,'submit',checked='on')

    def approve(self,c,**extra):
        values=dict(command=str(uuid.uuid4()),date='2026-11-14',cost='300000001',debt='200000001',area='A',confirmed='on')
        values.update(extra)
        return self.post(c,'approve',**values)

    def test_pages_and_register_export(self):
        for url in (self.root,self.url,self.url+f'rimborsi/{self.claim().pk}/'):
            self.assertEqual(self.client.get(url).status_code,200)
        response=self.client.get(self.root+'?export=register')
        self.assertContains(response,'Anna Verdi')
        self.assertIn('no-store',response['Cache-Control'])

    def test_worklist_uses_native_remaining_and_survives_book_unavailability(self):
        c=self.claim();c.status='approved';c.save()
        waiting=self.claim();waiting.status='submitted';waiting.activity='Richiesta in verifica';waiting.save()
        paid=self.claim();paid.status='approved';paid.activity='Rimborso già saldato';paid.save()
        outsider=Organization.objects.create(name='Altro ente')
        other=Volunteer.objects.create(organization=outsider,number=1,name='Persona riservata',tax_code='VRDNNA80A01H501X',
            birth_date=self.v.birth_date,birth_place='Roma',residence='Roma',started=self.v.started)
        VolunteerClaim.objects.create(volunteer=other,policy=self.policy,activity='Non visibile',performed=c.performed,due=c.due,status='submitted',created_by=self.user)
        self.engine.return_value={'claims':[{'id':str(c.pk),'remaining':'15.00'},{'id':str(paid.pk),'remaining':'0.00'}]}
        response=self.client.get(self.root)
        self.assertContains(response,'15,00');self.assertContains(response,'Richiesta in verifica')
        self.assertNotContains(response,'Rimborso già saldato');self.assertNotContains(response,'Persona riservata')
        self.assertEqual(self.engine.call_args.args[1]['action'],'volunteer_overview')
        self.engine.side_effect=ValueError('Connessione interrotta')
        response=self.client.get(self.root)
        self.assertContains(response,'Residui contabili non disponibili')
        self.assertContains(response,'Da verificare');self.assertContains(response,'Rimborso già saldato')

    def test_request_to_approval_and_immutable_snapshot(self):
        c=self.claim()
        self.assertEqual(self.submit(c).status_code,302)
        self.assertEqual(self.approve(c).status_code,302)
        c.refresh_from_db();self.assertEqual(c.status,'approved')
        self.assertEqual(Decimal(c.approved_snapshot['total']),Decimal('40'))
        command=VolunteerAccountingCommand.objects.get()
        self.assertEqual(command.status,'done')
        self.assertEqual(Decimal(command.payload['amount']),Decimal('40'))
        self.assertEqual(command.payload['evidence_hashes'],[c.expenses.get().evidence.sha256])
        self.assertEqual(self.approve(c).status_code,400)
        self.assertEqual(self.post(c,'remove',expense=c.expenses.get().pk).status_code,400)
        self.assertEqual(c.expenses.count(),1)
        self.assertContains(self.client.get(self.url+f'rimborsi/{c.pk}/?export=claim'),'Anna Verdi')

    def test_submit_requires_real_docs_and_confirmed_conditions(self):
        c=self.claim()
        self.assertEqual(self.post(c,'submit').status_code,400)
        evidence=c.expenses.get().evidence
        storage().delete(evidence.storage_key)
        self.assertEqual(self.submit(c).status_code,400)
        c.refresh_from_db();self.assertEqual(c.status,'draft')

    def test_no_insurance_or_activity_outside_service_period(self):
        c=self.claim()
        self.v.ended=date(2026,10,31);self.v.save()
        self.assertEqual(self.submit(c).status_code,400)
        self.v.ended=None;self.v.save()
        self.v.insurance.update(ends=date(2026,10,31))
        self.assertEqual(self.submit(c).status_code,400)

    def test_self_declarations_enforce_daily_and_monthly_aggregate(self):
        c=self.claim('10','self');self.assertEqual(self.submit(c).status_code,302)
        extra=self.claim('0.01','self');self.assertEqual(self.submit(extra).status_code,400)
        for day in range(2,16):
            claim=self.claim('10','self',date(2026,10,day));claim.status='submitted';claim.save()
        last=self.claim('10','self',date(2026,10,16));self.assertEqual(self.submit(last).status_code,302)
        excess=self.claim('0.01','self',date(2026,10,17));self.assertEqual(self.submit(excess).status_code,400)

    def test_self_declaration_requires_prior_policy(self):
        c=self.claim('10','self');self.policy.self_declaration=False;self.policy.save()
        self.assertEqual(self.submit(c).status_code,400)
        self.policy.self_declaration=True;self.policy.decided=date(2026,11,2);self.policy.save()
        self.assertEqual(self.submit(c).status_code,400)

    def test_same_evidence_cannot_be_claimed_twice_even_as_new_version(self):
        c=self.claim();self.assertEqual(self.submit(c).status_code,302)
        e=c.expenses.get().evidence
        duplicate=self.doc('different');duplicate.sha256=e.sha256;duplicate.save()
        other=self.claim(evidence=duplicate)
        self.assertEqual(self.submit(other).status_code,400)

    def test_reopen_allows_correction_but_rejects_stale_page(self):
        c=self.claim();self.submit(c)
        self.assertEqual(self.post(c,'reopen',note='Manca una spiegazione').status_code,302)
        response=self.client.post(self.url+f'rimborsi/{c.pk}/',dict(action='submit',revision=0,checked='on'))
        self.assertEqual(response.status_code,400)
        self.assertEqual(self.submit(c).status_code,302)

    def test_uncertain_accounting_can_resume_original_key(self):
        c=self.claim();self.submit(c)
        self.engine.side_effect=subprocess.TimeoutExpired('php',30)
        self.assertEqual(self.approve(c).status_code,400)
        c.refresh_from_db();self.assertEqual(c.status,'posting')
        cmd=VolunteerAccountingCommand.objects.get();self.assertEqual(cmd.status,'pending')
        payload=cmd.payload.copy()
        self.assertEqual(self.post(c,'reopen',note='Cambio').status_code,400)
        self.engine.side_effect=None
        response=self.client.post(self.url+f'rimborsi/{c.pk}/',dict(action='resume',command=str(cmd.pk)))
        self.assertEqual(response.status_code,302)
        self.engine.assert_called_with({},payload)
        c.refresh_from_db();self.assertEqual(c.status,'approved')
        self.assertEqual(VolunteerAccountingCommand.objects.count(),1)

    def test_invalid_json_is_uncertain_not_a_declared_rollback(self):
        c=self.claim();self.submit(c)
        self.engine.side_effect=json.JSONDecodeError('truncated','',0)
        self.assertEqual(self.approve(c).status_code,400)
        self.assertEqual(VolunteerAccountingCommand.objects.get().status,'pending')

    def test_definite_engine_rejection_restores_review_status(self):
        c=self.claim();self.submit(c);self.engine.side_effect=ValueError('Periodo contabile chiuso.')
        self.assertEqual(self.approve(c).status_code,400)
        c.refresh_from_db();self.assertEqual(c.status,'submitted')
        self.assertEqual(VolunteerAccountingCommand.objects.get().status,'failed')

    def test_editor_submits_but_owner_approves_and_outsider_cannot_read(self):
        c=self.claim();self.member.role='editor';self.member.save()
        self.assertEqual(self.submit(c).status_code,302)
        self.assertEqual(self.approve(c).status_code,403)
        self.member.role='viewer';self.member.save()
        self.assertEqual(self.post(c,'reopen',note='x').status_code,403)
        self.assertEqual(self.client.get(self.url).status_code,200)
        self.member.active=False;self.member.save()
        self.assertEqual(self.client.get(self.url).status_code,404)
        self.assertEqual(self.client.get(self.root+'?export=register').status_code,404)
        self.client.logout();self.assertEqual(self.client.get(self.url).status_code,401)

    def test_evidence_is_scoped_to_organization(self):
        c=self.claim();other=Organization.objects.create(name='Altro');doc=self.doc('Segreto')
        doc.document.organization=other;doc.document.save()
        r=self.post(c,'expense',spent='2026-11-01',description='Spesa',amount='1',kind='documented',evidence=doc.pk)
        self.assertEqual(r.status_code,400)

    def test_inline_upload_is_archived_and_linked(self):
        c=self.claim();r=self.post(c,'expense',spent='2026-11-01',description='Biglietto',amount='5',kind='documented',
            file=SimpleUploadedFile('biglietto.txt',b'Giustificativo del viaggio'))
        self.assertEqual(r.status_code,302,r.content[:200])
        e=c.expenses.get(description='Biglietto')
        self.assertEqual(storage().open(e.evidence.storage_key).read(),b'Giustificativo del viaggio')

    def test_registration_keeps_number_and_history_and_cessation_checks_claims(self):
        c=self.claim();self.submit(c)
        data=dict(action='profile',name='Anna Verdi corretta',tax_code=self.v.tax_code,birth_date='1980-01-01',
            birth_place='Roma',residence='Via nuova 2',started='2025-01-01',ended='2026-10-31',reason='Cessazione',compatible='on')
        self.assertEqual(self.client.post(self.url,data).status_code,400)
        data['ended']='2026-11-14'
        self.assertEqual(self.client.post(self.url,data).status_code,302)
        self.v.refresh_from_db();self.assertEqual(self.v.number,1)
        self.assertEqual(VolunteerRegisterEvent.objects.get().snapshot['name'],'Anna Verdi corretta')

    def test_csrf_required(self):
        client=Client(enforce_csrf_checks=True);client.force_login(self.user)
        self.assertEqual(client.post(self.url,{'action':'advance'}).status_code,403)
