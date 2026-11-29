from copy import deepcopy
from datetime import date
from decimal import Decimal
from unittest.mock import patch
from django.contrib.auth import get_user_model
from django.test import TestCase,Client
from .models import (Organization,Membership,CulturalProject,ProjectBudget,ProjectAllocation,ProjectSource,ProjectReport,ProjectChange,FiveMilleGrant,FiveMilleExpense)
from .project_finance import project_state,grant_operation
from .five_mille import allocate


class ProjectJourney(TestCase):
    def setUp(self):
        self.org=Organization.objects.create(name='ETS progetti')
        self.user=get_user_model().objects.create_user('responsabile-progetti')
        self.member=Membership.objects.create(organization=self.org,user=self.user,role='owner');self.client.force_login(self.user)
        self.plan=dict(title='Museo aperto',objective='Visite e laboratori',lead='Anna',audience='Scuole',starts=date(2026,1,1),ends=date(2026,12,31),budget='1000',indicator='Partecipanti',unit='persone',target='30')
        self.project=CulturalProject.objects.create(organization=self.org,**self.plan)
        self.budget=ProjectBudget.objects.create(project=self.project,title='Servizi',amount='1000',conditions='Convenzione art. 5',require_paid=True)
        self.base=f'/organizations/{self.org.pk}/progetti/';self.url=self.base+str(self.project.pk)+'/'
        self.source=dict(kind='invoice',key='12',label='Fattura 8 · Fornitore',starts='2026-10-01',ends='2026-10-01',amount='1000.00',legacy='0.00',paid=True,entry=123)
        self.catalog={'sources':[self.source,dict(kind='staff',key='batch:PERSONA',label='Anna · Ottobre',starts='2026-10-01',ends='2026-10-31',amount='2600.00',legacy='0.00',paid=True,entry=124)],
            'legacy':[],'grant':[dict(id=2,title='Bando cultura',act_ref='Atto 2',funder='Comune',amount='500.00',received='400.00',costs='0.00')],
            'activity':[dict(id=9,title='Visite',starts='2026-10-01',capacity=20,enrolled=10)],
            'payments':[dict(entry=55,kind='invoice',source_key='12'),dict(entry=56,kind='staff',source_key='batch:PERSONA')]}
        reader=patch('core.projects.read_catalog',side_effect=lambda member:self.catalog);reader.start();self.addCleanup(reader.stop)

    def post(self,action,**values):
        self.project.refresh_from_db();return self.client.post(self.url,dict(action=action,revision=self.project.revision,**values))
    def assign(self,**extra):
        data=dict(budget=self.budget.pk,source='invoice|12',award='0',amount='400',basis='Due laboratori su cinque, attività verificata',eligible='on');data.update(extra)
        return self.post('allocate',**data)
    def five(self,entry=55):
        grant=FiveMilleGrant.objects.create(organization=self.org,fiscal_year=2025,credit_line=1,received=date(2026,1,1),amount='1000')
        FiveMilleExpense.objects.create(grant=grant,journal_line=77,entry=entry,paid=date(2026,10,1),category='3',phase='A',reference='Spesa',amount='100')
        return grant

    def test_pages_create_and_report_preview(self):
        self.assertContains(self.client.get(self.url),'Museo aperto')
        response=self.client.get(self.url+'?export=preview');self.assertContains(response,'BOZZA');self.assertIn('no-store',response['Cache-Control'])
        response=self.client.post(self.base,dict(action='create',**{**self.plan,'title':'Secondo progetto'}));self.assertEqual(response.status_code,302)
        self.assertEqual(ProjectChange.objects.count(),1)

    def test_partial_allocations_across_projects_cannot_exceed_cost(self):
        self.assertEqual(self.assign(amount='700').status_code,302)
        other=CulturalProject.objects.create(organization=self.org,**self.plan);budget=ProjectBudget.objects.create(project=other,title='Altri servizi',amount=1000,conditions='Accordo',require_paid=True)
        url=self.base+str(other.pk)+'/'
        response=self.client.post(url,dict(action='allocate',revision=0,budget=budget.pk,source='invoice|12',award=0,amount=301,basis='Riparto',eligible='on'))
        self.assertEqual(response.status_code,400);self.assertEqual(ProjectAllocation.objects.count(),1)
        self.assertEqual(self.assign(amount=301).status_code,400)

    def test_paid_period_and_verification_required(self):
        self.source['paid']=False;self.assertEqual(self.assign().status_code,400)
        self.source['paid']=True;self.assertEqual(self.assign(eligible='').status_code,400)
        self.source['starts']=self.source['ends']='2025-01-01';self.assertEqual(self.assign().status_code,400)
        self.assertEqual(ProjectAllocation.objects.count(),0)

    def test_budget_revisions_cannot_hide_used_costs(self):
        self.assign(amount=700)
        self.assertEqual(self.post('budget',budget_id=self.budget.pk,title='Servizi',amount=600,conditions='Convenzione',require_paid='on',reason='Riduzione').status_code,400)
        self.assertEqual(self.post('budget',title='Altra voce',amount=1,conditions='Convenzione',require_paid='on').status_code,400)
        self.assertEqual(self.post('budget',budget_id=self.budget.pk,title='Servizi aggiornati',amount=1000,conditions='Nuova convenzione',require_paid='on',reason='Rettifica descrizione').status_code,302)
        self.assertTrue(ProjectChange.objects.filter(reason='Rettifica descrizione').exists())

    def test_funding_cap_and_grant_cannot_link_two_projects(self):
        self.assertEqual(self.post('attach',kind='grant',source=2).status_code,302)
        self.assertEqual(self.assign(award=2,amount=501).status_code,400)
        self.assertEqual(self.assign(award=2,amount=500).status_code,302)
        other=CulturalProject.objects.create(organization=self.org,**self.plan)
        self.assertEqual(self.client.post(self.base+str(other.pk)+'/',dict(action='attach',revision=0,kind='grant',source=2)).status_code,400)
        self.assertEqual(self.post('detach',kind='grant',source=2,reason='Test').status_code,400)

    def test_adopt_legacy_without_double_reservation(self):
        self.post('attach',kind='grant',source=2)
        self.source['legacy']='200';self.catalog['grant'][0]['costs']='200'
        self.catalog['legacy']=[dict(id=8,doc=12,award=2,amount='200',basis='Quota precedente')]
        self.assertEqual(self.post('complete',confirmed='on').status_code,400)
        self.assertEqual(self.post('adopt',legacy=8,budget=self.budget.pk,basis='Quota verificata',eligible='on').status_code,302)
        self.assertEqual(self.assign(award=2,amount=300).status_code,302)
        self.assertEqual(Decimal(project_state(self.project,self.catalog)['total']),500)
        self.assertEqual(self.assign(award=2,amount=1).status_code,400)
        self.assertEqual(self.post('adopt',legacy=8,budget=self.budget.pk,basis='Duplicata',eligible='on').status_code,400)
        self.catalog['legacy']=[];self.assertTrue(project_state(self.project,self.catalog)['issues'])

    def test_completion_freezes_version_and_later_credit_blocks_new_verification(self):
        self.assign();self.assertEqual(self.post('complete',confirmed='on').status_code,302)
        report=ProjectReport.objects.get();content=self.client.get(self.url+f'?version={report.pk}').content
        self.assertEqual(self.assign(amount=20).status_code,400)
        self.source['amount']='300';self.assertContains(self.client.get(self.url),'Costo ridotto')
        self.assertEqual(self.client.get(self.url+f'?version={report.pk}').content,content)
        self.assertEqual(self.post('reopen',reason='Nota di credito ricevuta').status_code,302)
        self.assertEqual(self.post('complete',confirmed='on').status_code,400)
        allocation=ProjectAllocation.objects.get();self.assertEqual(self.post('withdraw',allocation=allocation.pk,reason='Aggiornamento quota').status_code,302)
        self.assertEqual(self.assign(amount=300).status_code,302)
        self.assertEqual(self.post('complete',confirmed='on').status_code,302);self.assertEqual(ProjectReport.objects.count(),2)
        report.html+='alterazione';report.save(update_fields=['html'])
        self.assertEqual(self.client.get(self.url+f'?version={report.pk}').status_code,409)

    def test_five_mille_exclusion_both_directions(self):
        grant=self.five();self.assertEqual(self.assign().status_code,400)
        grant.expenses.all().delete();self.assertEqual(self.assign().status_code,302)
        row=dict(line_id=77,entry=55,day='2026-10-01',amount='1220',bank_payment=1,source_keys=[dict(kind='invoice',source_key='12')])
        values=dict(phase='A',amount=Decimal('1'),category='3',reference='Tentativo')
        with self.assertRaises(ValueError):allocate(grant,values,row,date(2026,11,14))
        ProjectAllocation.objects.all().delete()
        row['other_funding']=True
        with self.assertRaises(ValueError):allocate(grant,values,row,date(2026,11,14))

    def test_grant_api_guard_uses_server_reservations(self):
        self.post('attach',kind='grant',source=2);self.assign(award=2,amount=200)
        calls=[]
        def engine(cfg,payload):
            calls.append(deepcopy(payload));return self.catalog if payload['action']=='project_costs' else {'allocation':1}
        command=dict(action='grant_cost',actor='test',doc=12,award=2,project_reserved='0',project_award_reserved='0')
        grant_operation(self.member,{},command,engine)
        self.assertEqual(Decimal(calls[-1]['project_reserved']),200);self.assertEqual(Decimal(calls[-1]['project_award_reserved']),200)
        self.five()
        with self.assertRaises(ValueError):grant_operation(self.member,{},command,engine)

    def test_staff_source_reversal_and_nonpaid_report(self):
        self.assertEqual(self.assign(source='staff|batch:PERSONA').status_code,302)
        self.catalog['sources'][1]['paid']=False
        self.assertEqual(self.post('complete',confirmed='on').status_code,400)
        self.catalog['sources'].pop();self.assertContains(self.client.get(self.url),'Origine assente o stornata')

    def test_roles_scope_csrf_and_stale(self):
        self.assign();self.assertEqual(self.client.post(self.url,dict(action='withdraw',revision=0,allocation=ProjectAllocation.objects.get().pk,reason='Ritiro')).status_code,400)
        self.member.role='editor';self.member.save();self.assertEqual(self.assign().status_code,403)
        self.assertEqual(self.post('observe',observed='2026-10-01',value=12,evidence='Registro presenze').status_code,302)
        self.member.role='viewer';self.member.save();self.assertEqual(self.post('observe',observed='2026-10-01',value=12,evidence='Registro').status_code,403)
        other=Organization.objects.create(name='Altro')
        self.assertEqual(self.client.get(f'/organizations/{other.pk}/progetti/{self.project.pk}/').status_code,404)
        client=Client(enforce_csrf_checks=True);client.force_login(self.user);self.assertEqual(client.post(self.url,dict(action='complete')).status_code,403)

    def test_incomplete_budget_prevents_final_report(self):
        self.budget.amount=900;self.budget.save()
        self.assertEqual(self.post('complete',confirmed='on').status_code,400)
        self.assertEqual(ProjectReport.objects.count(),0)
