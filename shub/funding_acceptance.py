"""Verified funding conventions and receipts against a disposable native GAzie book."""
import io
import json
import uuid
import zipfile
from decimal import Decimal

from django.test import override_settings
from django.contrib.staticfiles.testing import StaticLiveServerTestCase
from playwright.sync_api import expect, sync_playwright

import personnel_acceptance as fixture
import project_acceptance as projects
import volunteer_acceptance as volunteers
from core.five_mille import allocate
from core.models import FiveMilleGrant, Membership, ProjectAllocation
from core.funding_models import FundingAgreement, FundingOutcome, FundingPackage


@override_settings(DEBUG=True)
class FundingJourney(StaticLiveServerTestCase):
    setUp = projects.ProjectAccounting.setUp
    read = fixture.PersonnelAccounting.read
    op = projects.ProjectAccounting.op
    post = projects.ProjectAccounting.post
    assign = projects.ProjectAccounting.assign
    invoice = projects.ProjectAccounting.invoice
    doc = volunteers.VolunteerAccounting.doc

    def award(self, amount):
        self.income=self.read('grants')['accounts'][0]['codice']
        self.award_id=self.op('grant_award',project=self.project.title,funder='Comune',act_ref='Atto iniziale',
            awarded=str(self.day),amount=amount,account=self.income,
            parts=[dict(label='Unica',due=str(self.day),amount=amount)])['award']
        self.assertEqual(self.post('attach',kind='grant',source=self.award_id).status_code,302)
        self.url_funding=self.url+f'finanziatori/{self.award_id}/'
        self.external=self.doc('Convenzione firmata')

    def fund(self, action, **values):
        current=FundingAgreement.objects.order_by('-version').first()
        self.project.refresh_from_db()
        return self.client.post(self.url_funding,dict(action=action,version=current.version if current else 0,
            revision=self.project.revision,confirmed='on',evidence=self.external.pk,key=str(uuid.uuid4()),**values))

    def convention(self, rate, needs_proof):
        key=f'rule_{self.budget.pk}_'
        return self.fund('convention',reference='Atto iniziale',starts=str(self.project.starts),ends=str(self.day),
            deadline=str(self.day),rate=rate,clauses='Spese documentate',**{
                key+'limit':'700',key+'kinds':['invoice'],key+'paid':'on',key+'proof':needs_proof
            })

    def outcome(self, packet, status, detail=''):
        return self.fund('outcome',packet=packet.pk,status=status,date=str(self.day),reference='Protocollo '+status,note=detail)

    def test_convention_real_invoice_package_outcomes_and_shared_ceiling(self):
        self.award('1000')
        invoice,_=self.invoice()
        self.op('settle',source=invoice,amount='1220',treasury=self.bank)
        src='invoice|'+str(invoice)
        self.assertContains(self.client.get(self.url),'Convenzione e fascicoli')
        self.assertContains(self.client.get(self.url_funding),'Configura convenzione')
        self.assertEqual(self.convention(50,'on').status_code,302)
        self.assertEqual(self.assign(src,'701',self.award_id).status_code,400)
        self.assertEqual(self.assign(src,'300',self.award_id).status_code,302)
        sal=dict(stage='sal',through=str(self.day))
        self.assertContains(self.fund('prepare',**sal),'sopra il limite',status_code=400)
        self.assertEqual(self.assign(src,'300').status_code,302)
        self.assertContains(self.fund('prepare',**sal),'manca un giustificativo',status_code=400)
        cost=ProjectAllocation.objects.get(award=self.award_id)
        self.assertEqual(self.fund('attach',allocation=cost.pk).status_code,302)

        movements=self.read('five_mille_ledger',kind='expenses',**{'from':str(self.day),'to':str(self.day)})
        row=next(row for row in movements['rows'] if row.get('shared_invoice'))
        self.assertEqual(row['shared_invoice']['key'],str(invoice))
        five=FiveMilleGrant.objects.create(organization=self.org,fiscal_year=self.day.year,credit_line=9999,
            received=self.day,amount=2000)
        values=dict(phase='A',category='3',reference='Quota cinque per mille')
        with self.assertRaises(ValueError):
            allocate(five,{**values,'amount':Decimal('400.01')},row,self.day)
        allocate(five,{**values,'amount':Decimal('400.00')},row,self.day)
        self.assertEqual(self.assign(src,'0.01').status_code,400)

        self.assertEqual(self.fund('prepare',**sal).status_code,302)
        original=FundingPackage.objects.get()
        response=self.client.get(self.url_funding+f'?download={original.pk}')
        self.assertEqual(response.status_code,200)
        with zipfile.ZipFile(io.BytesIO(b''.join(response.streaming_content))) as archive:
            payload=json.loads(archive.read('indice.json'))
            self.assertEqual(payload['requested'],'300.00')
            self.assertEqual(payload['sha256'],original.digest)
            self.assertIn(str(self.external.pk),payload['costs'][0]['proofs'])
            self.assertTrue(any(name.startswith('allegati/') for name in archive.namelist()))
        self.assertEqual(self.outcome(original,'accepted').status_code,400)
        self.assertEqual(self.outcome(original,'sent').status_code,302)
        self.assertEqual(self.fund('prepare',stage='saldo',through=str(self.day)).status_code,400)
        self.assertEqual(self.outcome(original,'rejected','Richiesta correzione descrizione').status_code,302)
        self.assertEqual(self.fund('prepare',**sal).status_code,302)
        second=FundingPackage.objects.latest('pk')
        self.assertNotEqual(second.digest,original.digest)
        self.assertEqual(self.outcome(second,'sent').status_code,302)
        self.assertEqual(self.outcome(second,'accepted').status_code,302)
        self.assertEqual(self.fund('prepare',**sal).status_code,400)
        self.assertEqual(self.fund('prepare',stage='saldo',through=str(self.day)).status_code,302)
        saldo=FundingPackage.objects.latest('pk')
        self.assertEqual(Decimal(saldo.payload['requested']),0)
        self.assertEqual(saldo.payload['accepted_sal'][0]['sha256'],second.digest)
        self.assertEqual(self.outcome(saldo,'sent').status_code,302)
        self.assertEqual(self.outcome(saldo,'accepted').status_code,302)
        agenda=f'/organizations/{self.org.pk}/agenda/?state=closed'
        self.assertContains(self.client.get(agenda),'Saldo accolto')
        self.assertEqual(FundingOutcome.objects.count(),6)

        cookie=self.client.cookies['sessionid'].value
        with sync_playwright() as playwright, playwright.chromium.launch() as browser:
            page=browser.new_page()
            page.context.add_cookies([{'name':'sessionid','value':cookie,'url':self.live_server_url}])
            page.goto(self.live_server_url+self.url)
            page.get_by_role('link',name='Convenzione e fascicoli').click()
            expect(page.get_by_role('heading',name='Comune')).to_be_visible()
            expect(page.get_by_role('link',name='Scarica ZIP')).to_have_count(3)
        Membership.objects.filter(organization=self.org,user=self.user).update(role='viewer')
        self.assertEqual(self.fund('prepare',**sal).status_code,403)

    def test_variation_refund_reversal_and_revocation_in_native_journal(self):
        self.award('100')
        part=self.read('grants')['parts'][0]['id']
        payment=self.op('grant_collect',part=part,amount='80',treasury=self.bank,reference='Acconto')['id']
        day=str(self.day)
        response=self.fund('change',amount='50',reference='Riduzione',date=day)
        self.assertEqual(response.status_code,302,response.content[:240])
        self.assertEqual(Decimal(self.read('grants')['parts'][0]['residual']),0)
        self.assertEqual(self.fund('return',amount='30.01',reference='Eccedenza',date=day,treasury=self.bank).status_code,400)
        response=self.fund('return',amount='30',reference='Bonifico restitutivo',date=day,treasury=self.bank)
        self.assertEqual(response.status_code,302,response.content[:240])
        journal=self.read('grants')
        award=journal['awards'][0]
        returned=journal['returns'][0]
        self.assertEqual((Decimal(award['effective_amount']),Decimal(award['collected']),Decimal(award['returned'])),(50,80,30))
        report=self.read('cash_report',year=self.day.year)
        row=next(row for row in report['lines'] if row['id_tes']==returned['entry_id'])
        self.assertEqual((row['award'],row['codcon'],Decimal(row['flow'])),(self.award_id,self.income,-30))
        self.assertEqual(self.fund('return',amount='1',reference='Duplicato',date=day,treasury=self.bank).status_code,400)
        self.assertEqual(self.fund('reverse',payment=returned['id'],reason='Rettifica confermata',date=day).status_code,302)
        returned=self.read('grants')['returns'][0]
        self.assertEqual(returned['reverse_evidence'],str(self.external.pk))
        self.assertEqual(Decimal(self.read('grants')['awards'][0]['returned']),0)
        self.assertEqual(self.fund('change',amount='0',reference='Revoca integrale',date=day).status_code,302)
        self.assertEqual(self.fund('return',amount='80',reference='Restituzione integrale',date=day,treasury=self.bank).status_code,302)
        with self.assertRaises(ValueError):
            self.op('grant_reverse',payment=payment,reason='Incasso da rettificare')
        self.assertEqual(self.fund('change',amount='150',reference='Nuovo massimale',date=day,due=day).status_code,302)
        updated=self.read('grants')
        self.assertEqual(sum(Decimal(row['amount']) for row in updated['parts']),150)
        self.assertEqual(sum(Decimal(row['residual']) for row in updated['parts']),70)
