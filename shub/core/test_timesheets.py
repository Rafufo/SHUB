from copy import deepcopy
from datetime import date
from decimal import Decimal
from unittest.mock import patch
from django.contrib.auth import get_user_model
from django.test import Client,TestCase
from .models import (Organization,Membership,CulturalProject,ProjectBudget,ProjectAllocation,
    ProjectSource,TimeSheet,TimeEntry,TimeSheetVersion,FiveMilleGrant,FiveMilleExpense)
from .project_finance import project_state
from .timesheet_service import distribution


class TimesheetJourney(TestCase):
    def setUp(self):
        self.org=Organization.objects.create(name='ETS ore')
        self.user=get_user_model().objects.create_user('responsabile-ore')
        self.member=Membership.objects.create(organization=self.org,user=self.user,role='owner')
        self.client.force_login(self.user)
        self.project=CulturalProject.objects.create(organization=self.org,title='Museo aperto',objective='Visite',lead='Anna',audience='Scuole',
            starts=date(2026,1,1),ends=date(2026,12,31),budget=3000,indicator='Visitatori',unit='persone',target=100)
        self.budget=ProjectBudget.objects.create(project=self.project,title='Laboratori',amount=3000,conditions='Convenzione verificata',require_paid=False)
        self.source=dict(kind='staff',key='batch:VRDNNA80A01H501X',label='Anna Verdi · Ottobre',starts='2026-10-01',ends='2026-10-31',amount='2600.00',legacy='0.00',paid=False,entry=124)
        self.catalog=dict(sources=[self.source],legacy=[],grant=[dict(id=2,title='Bando',act_ref='Atto 2',amount='500',costs='0',received='0')],activity=[],payments=[dict(entry=56,kind='staff',source_key=self.source['key'])])
        for target in ('core.timesheets.read_catalog','core.projects.read_catalog'):
            reader=patch(target,side_effect=lambda member:self.catalog);reader.start();self.addCleanup(reader.stop)
        self.base=f'/organizations/{self.org.pk}/timesheet/'
        self.purl=f'/organizations/{self.org.pk}/progetti/{self.project.pk}/'
        self.sheet=None

    def create(self,hours='8:00'):
        response=self.client.post(self.base,dict(action='create',source=self.source['key'],hours=hours,criterion='Costo effettivo e ore verificate secondo convenzione'))
        self.assertEqual(response.status_code,302,response.content[:300])
        self.sheet=TimeSheet.objects.get(organization=self.org);self.url=self.base+str(self.sheet.pk)+'/'

    def post(self,action,**values):
        self.sheet.refresh_from_db()
        return self.client.post(self.url,dict(action=action,revision=self.sheet.revision,**values))

    def entry(self,**values):
        fields=dict(day='2026-10-01',started='09:00',ended='11:00',budget=self.budget.pk,award='0',description='Laboratorio scuole')
        fields.update(values);return self.post('entry',**fields)

    def fill(self):
        self.assertEqual(self.entry().status_code,302)
        self.assertEqual(self.entry(started='11:00',ended='17:00',budget='').status_code,302)

    def approve(self):
        self.assertEqual(self.post('submit',confirmed='on').status_code,302)
        response=self.post('approve',confirmed='on');self.assertEqual(response.status_code,302,response.content[:300])

    def project_post(self,action,**values):
        self.project.refresh_from_db();return self.client.post(self.purl,dict(action=action,revision=self.project.revision,**values))

    def assign(self):
        return self.project_post('allocate',budget=self.budget.pk,source='staff|'+self.source['key'],award=0,amount=100,basis='Quota manuale',eligible='on')

    def test_hours_generate_exact_cost_and_version_only_after_approval(self):
        self.create();self.fill()
        self.assertEqual(ProjectAllocation.objects.count(),0)
        self.assertEqual(self.project_post('complete',confirmed='on').status_code,400)
        self.approve();allocation=ProjectAllocation.objects.get()
        self.assertEqual(allocation.amount,Decimal('650.00'));self.assertEqual(allocation.time_basis['hours'],'2:00')
        self.assertEqual(allocation.time_basis['period_hours'],'8:00')
        self.assertFalse(project_state(self.project,self.catalog)['issues'])
        version=TimeSheetVersion.objects.get();content=self.client.get(self.url+f'?version={version.pk}')
        self.assertContains(content,'Laboratorio scuole');self.assertIn('no-store',content['Cache-Control'])
        self.assertEqual(self.post('approve',confirmed='on').status_code,400)
        self.assertEqual(ProjectAllocation.objects.count(),1)
        version.html+='tampered';version.save(update_fields=['html'])
        self.assertEqual(self.client.get(self.url+f'?version={version.pk}').status_code,409)

    def test_largest_remainder_cents_conserved_across_projects_and_nonproject(self):
        self.source['amount']='0.05';self.create('0:03')
        other=ProjectBudget.objects.create(project=self.project,title='Visite',amount=100,conditions='Accordo',require_paid=False)
        for start,end,budget in [('09:00','09:01',self.budget.pk),('09:01','09:02',other.pk),('09:02','09:03','')]:
            self.assertEqual(self.entry(started=start,ended=end,budget=budget).status_code,302)
        data=distribution(self.sheet,self.source)
        self.assertEqual(sum(Decimal(g['amount']) for g in data['groups']),Decimal('0.05'))
        self.approve();self.assertEqual(sorted(ProjectAllocation.objects.values_list('amount',flat=True)),[Decimal('.01'),Decimal('.02')])

    def test_complete_hours_required_and_invalid_entries_leave_no_rows(self):
        self.create();self.assertEqual(self.post('submit',confirmed='on').status_code,400)
        for values in [dict(ended='08:00'),dict(started='09:00:01'),dict(day='2026-09-30'),dict(ended='18:00'),dict(budget='',award=2)]:
            self.assertEqual(self.entry(**values).status_code,400)
        self.assertEqual(TimeEntry.objects.count(),0)
        self.assertEqual(self.entry().status_code,302)
        self.assertEqual(self.entry(started='10:00',ended='12:00').status_code,400)
        self.assertEqual(self.post('submit',confirmed='on').status_code,400)

    def test_repetition_is_atomic_and_removal_revision_checked(self):
        self.create('16:00');self.assertEqual(self.entry(day='2026-10-02').status_code,302)
        self.assertEqual(self.entry(until='2026-10-05',weekdays=['0','1','2','3','4']).status_code,400)
        self.assertEqual(TimeEntry.objects.count(),1)
        self.assertEqual(self.entry(started='11:00',ended='12:00',until='2026-10-05',weekdays=['0','1','2','3','4']).status_code,302)
        self.assertEqual(TimeEntry.objects.count(),4)
        response=self.client.post(self.url,dict(action='remove',revision=0,entry=TimeEntry.objects.first().pk))
        self.assertEqual(response.status_code,400);self.assertEqual(TimeEntry.objects.count(),4)
        self.assertEqual(self.post('remove',entry=TimeEntry.objects.first().pk).status_code,302)

    def test_approval_rolls_back_all_groups_when_later_budget_exceeded(self):
        self.create();other=ProjectBudget.objects.create(project=self.project,title='Altro',amount=10,conditions='Accordo',require_paid=False)
        self.assertEqual(self.entry().status_code,302)
        self.assertEqual(self.entry(started='11:00',ended='17:00',budget=other.pk).status_code,302)
        self.assertEqual(self.post('submit',confirmed='on').status_code,302)
        self.assertEqual(self.post('approve',confirmed='on').status_code,400)
        self.assertEqual(ProjectAllocation.objects.count(),0);self.assertEqual(TimeSheetVersion.objects.count(),0)
        self.sheet.refresh_from_db();self.project.refresh_from_db()
        self.assertEqual(self.sheet.status,'submitted');self.assertEqual(self.project.revision,0)

    def test_paid_funding_and_five_mille_controls_applied_to_hours(self):
        ProjectSource.objects.create(project=self.project,kind='grant',external_id=2)
        self.create();self.assertEqual(self.entry(award=2).status_code,302)
        self.assertEqual(self.entry(started='11:00',ended='17:00',budget='').status_code,302)
        self.assertEqual(self.post('submit',confirmed='on').status_code,302)
        self.assertEqual(self.post('approve',confirmed='on').status_code,400) # 650 > 500 grant
        self.catalog['grant'][0]['amount']='1000';self.budget.require_paid=True;self.budget.save()
        self.assertEqual(self.post('approve',confirmed='on').status_code,400)
        self.source['paid']=True
        grant=FiveMilleGrant.objects.create(organization=self.org,fiscal_year=2025,credit_line=1,received=date(2026,1,1),amount=1000)
        expense=FiveMilleExpense.objects.create(grant=grant,journal_line=77,entry=56,paid=date(2026,10,1),category='1',phase='A',reference='Costo',amount=100)
        self.assertEqual(self.post('approve',confirmed='on').status_code,400)
        expense.delete();self.assertEqual(self.post('approve',confirmed='on').status_code,302)

    def test_manual_and_hourly_allocations_mutually_exclusive(self):
        self.assertEqual(self.assign().status_code,302)
        payload=dict(action='create',source=self.source['key'],hours='8:00',criterion='Ore verificate')
        self.assertEqual(self.client.post(self.base,payload).status_code,400)
        allocation=ProjectAllocation.objects.get();self.project_post('withdraw',allocation=allocation.pk,reason='Passaggio al riparto per ore')
        self.create();self.assertEqual(self.assign().status_code,400)
        self.post('cancel',reason='Scheda annullata');self.assertEqual(self.assign().status_code,302)
        self.assertEqual(self.post('reopen',reason='Ripristino ore').status_code,400)

    def test_reopen_withdraws_all_costs_preserves_versions_and_closed_projects(self):
        self.create();self.fill();self.approve();version=TimeSheetVersion.objects.get();original=version.html
        allocation=ProjectAllocation.objects.get()
        self.assertEqual(self.project_post('withdraw',allocation=allocation.pk,reason='Ritiro singolo').status_code,400)
        self.assertEqual(self.project_post('complete',confirmed='on').status_code,302)
        self.assertEqual(self.post('reopen',reason='Rettifica ore').status_code,400)
        self.assertEqual(self.project_post('reopen',reason='Rettifica ore').status_code,302)
        self.assertEqual(self.post('reopen',reason='Rettifica ore').status_code,302)
        self.assertEqual(ProjectAllocation.objects.filter(withdrawn_at__isnull=True).count(),0)
        self.assertEqual(self.client.get(self.url+f'?version={version.pk}').content.decode(),original)
        self.approve();self.assertEqual(TimeSheetVersion.objects.count(),2)
        self.assertEqual(ProjectAllocation.objects.filter(withdrawn_at__isnull=True).count(),1)

    def test_changed_source_requires_resubmission_and_replacement_keeps_hours(self):
        self.create();self.fill();self.post('submit',confirmed='on');self.source['amount']='2700'
        self.assertEqual(self.post('approve',confirmed='on').status_code,400)
        self.post('reopen',reason='Prospetto corretto');self.approve();self.assertEqual(ProjectAllocation.objects.get().amount,Decimal('675'))
        self.catalog['sources']=[];self.assertContains(self.client.get(self.url),'assente o stornato')
        self.assertEqual(self.post('reopen',reason='Storno del prospetto').status_code,302)
        self.source['key']='replacement:VRDNNA80A01H501X';self.source['entry']=125;self.catalog['sources']=[self.source]
        self.assertEqual(self.post('settings',source=self.source['key'],hours='8:00',criterion='Criterio verificato',reason='Prospetto sostitutivo').status_code,302)
        self.approve();self.assertEqual(TimeEntry.objects.count(),2)

    def test_roles_scope_csrf_and_unique_person_month(self):
        self.create();self.fill()
        self.assertEqual(self.client.post(self.base,dict(action='create',source=self.source['key'],hours='8:00',criterion='Duplicato')).status_code,400)
        self.member.role='editor';self.member.save();self.assertEqual(self.post('submit',confirmed='on').status_code,302)
        self.assertEqual(self.post('approve',confirmed='on').status_code,403)
        self.assertEqual(self.post('reopen',reason='Test').status_code,403)
        self.member.role='viewer';self.member.save();self.assertEqual(self.entry().status_code,403)
        other=Organization.objects.create(name='Altro ente')
        self.assertEqual(self.client.get(f'/organizations/{other.pk}/timesheet/{self.sheet.pk}/').status_code,404)
        client=Client(enforce_csrf_checks=True);client.force_login(self.user)
        self.assertEqual(client.post(self.url,dict(action='approve')).status_code,403)

    def test_cross_organization_budget_cannot_be_selected(self):
        other=Organization.objects.create(name='Ente estraneo');project=deepcopy(self.project);project.pk=None;project.organization=other;project.save()
        budget=ProjectBudget.objects.create(project=project,title='Altro',amount=3000,conditions='Test',require_paid=False)
        self.create();self.assertEqual(self.entry(budget=budget.pk).status_code,400)
        self.assertEqual(TimeEntry.objects.count(),0)

    def test_project_dates_changed_after_entry_block_approval(self):
        self.create();self.fill();self.post('submit',confirmed='on')
        self.project.starts=date(2026,10,2);self.project.save()
        self.assertEqual(self.post('approve',confirmed='on').status_code,400)
        self.assertEqual(TimeSheetVersion.objects.count(),0)
