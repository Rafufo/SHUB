"""Project reporting with real GAzie sources in disposable organizations."""
import json
import uuid
from decimal import Decimal
from datetime import timedelta
from pathlib import Path
from django.conf import settings
from django.contrib.staticfiles.testing import StaticLiveServerTestCase
from django.test import override_settings
from playwright.sync_api import sync_playwright,expect
import personnel_acceptance as fixture
import volunteer_acceptance as volunteer_fixture
from core.finance import execute
from core.finance_setup import local_admin
from core.models import (CulturalProject, ProjectBudget, ProjectAllocation, ProjectReport, FiveMilleGrant,
                         FiveMilleExpense, Membership, Volunteer, VolunteerClaim, VolunteerPolicy, VolunteerExpense)
from core.five_mille import allocate
from core.project_finance import project_state
from core.projects import read_catalog
from core.volunteers import snapshot


@override_settings(DEBUG=True)
class ProjectAccounting(StaticLiveServerTestCase):
    read=fixture.PersonnelAccounting.read
    write=fixture.PersonnelAccounting.write
    dues=fixture.PersonnelAccounting.dues
    payments=fixture.PersonnelAccounting.payments
    def setUp(self):
        fixture.PersonnelAccounting.setUp(self)
        self.client.force_login(self.user)
        self.project=CulturalProject.objects.create(organization=self.org,title='Museo aperto',objective='Laboratori accessibili',lead='Anna',audience='Scuole',
            starts=self.day.replace(month=1,day=1),ends=self.day.replace(month=12,day=31),budget=3000,indicator='Visitatori',unit='persone',target=100)
        self.budget=ProjectBudget.objects.create(project=self.project,title='Attività culturali',amount=3000,conditions='Convenzione: costi documentati delle attività',require_paid=False)
        self.base=f'/organizations/{self.org.pk}/progetti/';self.url=self.base+str(self.project.pk)+'/'

    def op(self,action,**values):return execute(self.cfg,dict(action=action,key=str(uuid.uuid4()),actor='test',date=str(self.day),**values))
    def post(self,action,**values):
        self.project.refresh_from_db();return self.client.post(self.url,dict(action=action,revision=self.project.revision,**values))
    def assign(self,source,value,award=0):return self.post('allocate',budget=self.budget.pk,source=source,award=award,amount=value,basis='Attività e riparto verificati',eligible='on')
    def entries(self):
        with local_admin(settings.BASE_DIR.parent/'.dev/fiscal-lab') as db,db.cursor() as c:
            c.execute('SELECT COUNT(*) FROM '+self.cfg['database']+'.gaz_001tesmov');return c.fetchone()[0]

    def invoice(self):
        catalog=self.read('catalog')
        supplier=self.op('partner',side='purchase',name='Fornitore test',tax='00000000000',address='Via Test 1',city='Roma',zip='00100',province='RM')['partner']
        vat=next(v for v in catalog['vat'] if Decimal(v['aliquo'])==22)['codice']
        term=catalog['terms'][0]['codice']
        result=self.op('issue',side='purchase',partner=supplier,term=term,number='F-1',lines=[dict(description='Laboratori',quantity='1',price='1000',vat=vat,account=self.cost)])
        return result['id'],vat

    def test_invoice_legacy_project_and_five_mille_controls_with_credit(self):
        invoice,vat=self.invoice()
        self.op('settle',source=invoice,amount='100',treasury=self.bank)
        income=self.read('grants')['accounts'][0]['codice']
        grant=self.op('grant_award',project='Convenzione museo',funder='Comune',act_ref='Atto progetto 1',awarded=str(self.day),amount='2000',account=income,conditions='Costi documentati',parts=[dict(label='Unica',due=str(self.day),amount='2000')])['award']
        legacy=self.op('grant_cost',award=grant,doc=invoice,amount='200',basis='Quota originaria')['allocation']
        self.assertEqual(self.post('attach',kind='grant',source=grant).status_code,302)
        self.assertEqual(self.post('adopt',legacy=legacy,budget=self.budget.pk,basis='Classificazione quota preesistente',eligible='on').status_code,302)
        before=self.entries();self.assertEqual(self.assign('invoice|'+str(invoice),300,grant).status_code,302);self.assertEqual(self.entries(),before)
        self.assertEqual(Decimal(project_state(self.project,self.read('project_costs'))['total']),500)
        api=f'/api/organizations/{self.org.pk}/fatture/'
        cmd=dict(action='grant_cost',key=str(uuid.uuid4()),award=grant,doc=invoice,amount='600',basis='Tentativo eccedenza',project_reserved='0')
        response=self.client.post(api,json.dumps(cmd),content_type='application/json');self.assertEqual(response.status_code,422,response.content[:200])
        ledger=self.read('five_mille_ledger',kind='expenses',**{'from':str(self.day),'to':str(self.day)})
        row=next(r for r in ledger['rows'] if any(s['kind']=='invoice' and str(s['source_key'])==str(invoice) for s in r.get('source_keys',[])))
        self.assertTrue(row['other_funding'])
        five=FiveMilleGrant.objects.create(organization=self.org,fiscal_year=self.day.year,credit_line=9999,received=self.day,amount=2000)
        with self.assertRaises(ValueError):allocate(five,dict(phase='A',category='3',reference='Spesa',amount=Decimal('1')),row,self.day)
        self.assertEqual(self.post('complete',confirmed='on').status_code,302)
        report=ProjectReport.objects.get();original=report.html
        self.op('credit',source=invoice,number='NC-1',lines=[dict(description='Rettifica laboratori',quantity='1',price='600',vat=vat,account=self.cost)])
        state=project_state(self.project,self.read('project_costs'));self.assertTrue(any('Costo ridotto' in issue for issue in state['issues']))
        self.assertEqual(self.client.get(self.url+f'?version={report.pk}').content.decode(),original)

    def test_staff_payment_reversal_invalidates_project_and_five_mille_source(self):
        self.payload['lines']=[self.row];execute(self.cfg,self.payload)
        dues=self.dues();self.write('pay',treasury=self.bank,reference='Saldo stipendi e versamenti',payments=[dict(due=d['id'],amount=d['remaining'],expected=d['remaining']) for d in dues])
        self.budget.require_paid=True;self.budget.save()
        source='staff|'+self.batch+':'+self.row['tax_code'];self.assertEqual(self.assign(source,1000).status_code,302)
        catalog=self.read('project_costs');self.assertTrue(next(s for s in catalog['sources'] if s['kind']=='staff')['paid'])
        payment=self.payments()[0];self.write('reverse',payment=payment['id'],reason='Pagamento errato')
        catalog=self.read('project_costs');self.assertTrue(any('Saldo' in x for x in project_state(self.project,catalog)['issues']))
        data=self.read('five_mille_ledger',kind='expenses',**{'from':str(self.day),'to':str(self.day)})
        self.assertFalse(any(int(r['entry'])==payment['entry_id'] for r in data['rows']))
        self.assertEqual(self.post('complete',confirmed='on').status_code,400)

    def test_volunteer_reimbursement_project_and_five_mille(self):
        volunteer = Volunteer.objects.create(organization=self.org, number=1, name='Anna Verdi',
            tax_code=self.row['tax_code'], birth_date=self.day.replace(year=1980, month=1, day=1),
            birth_place='Roma', residence='Roma', started=self.day - timedelta(days=3))
        policy = VolunteerPolicy.objects.create(organization=self.org, reference='Delibera rimborsi',
            decided=self.day - timedelta(days=3), conditions='Spese documentate',
            document=volunteer_fixture.VolunteerAccounting.doc(self, 'Delibera del progetto'))
        claim = VolunteerClaim.objects.create(volunteer=volunteer, policy=policy, activity='Visita al museo',
            performed=self.day, due=self.day, status='submitted', created_by=self.user)
        for day, description, amount in ((self.day - timedelta(days=1), 'Viaggio', 60), (self.day, 'Materiale', 20)):
            VolunteerExpense.objects.create(claim=claim, spent=day, description=description, amount=amount,
                evidence=volunteer_fixture.VolunteerAccounting.doc(self, description))
        key = f'volunteer|{claim.pk}'
        original = f'/organizations/{self.org.pk}/volontari/{volunteer.pk}/rimborsi/{claim.pk}/'
        member = Membership.objects.get(organization=self.org, user=self.user)
        cat = self.read('volunteers', volunteer=str(volunteer.pk))
        asset = cat['assets'][0]['codice']

        def move(action, **kwargs):
            return self.op('volunteer_' + action, volunteer=str(volunteer.pk), **kwargs)

        def expense(entry):
            ledger = self.read('five_mille_ledger', kind='expenses', **{'from': str(self.day), 'to': str(self.day)})
            return next(row for row in ledger['rows'] if int(row['entry']) == entry)

        # An advance alone is not a cost. The approved request contributes exactly 80 euros.
        advance = move('advance', amount='60', treasury=self.bank, asset=asset, area='A', reference='Anticipo visita')
        self.assertEqual(self.assign(key, '40').status_code, 400)
        posted = move('approve', claim=str(claim.pk), amount='80', cost=self.cost, debt=self.debts[0],
                      area='A', due=str(self.day), label='Anna Verdi · Visita al museo',
                      evidence_hashes=list(claim.expenses.values_list('evidence__sha256', flat=True)))
        claim.status = 'approved'
        claim.approved_snapshot = snapshot(claim)
        claim.save(update_fields=['status', 'approved_snapshot'])
        self.budget.require_paid = True
        self.budget.save(update_fields=['require_paid'])
        self.assertContains(self.assign(key, '40'), 'richiede il saldo', status_code=400)
        applied = move('offset', claim=str(claim.pk), advance=advance['movement'], amount='60', reference='Copertura spese')
        self.assertEqual(self.assign(key, '40').status_code, 400)
        paid = move('payment', claim=str(claim.pk), amount='20', treasury=self.bank, reference='Saldo')
        self.project.starts = self.day
        self.project.save(update_fields=['starts'])
        self.assertContains(self.assign(key, '40'), 'Tutte le spese', status_code=400)
        self.project.starts = self.day - timedelta(days=1)
        self.project.save(update_fields=['starts'])

        five = FiveMilleGrant.objects.create(organization=self.org, fiscal_year=self.day.year,
            credit_line=9999, received=self.day, amount=100)
        values = dict(phase='A', category='3', reference='Spesa volontari', amount=Decimal('5'))
        advance_expense = expense(advance['entry'])
        allocate(five, values, advance_expense, self.day)
        self.assertContains(self.assign(key, '40'), 'utilizzata nel cinque per mille', status_code=400)
        FiveMilleExpense.objects.get(grant=five).delete()

        before = self.entries()
        self.assertEqual(self.assign(key, '40').status_code, 302)
        self.assertEqual(self.entries(), before)
        self.assertContains(self.assign(key, '40.01'), 'Costo disponibile insufficiente', status_code=400)
        for entry in (advance['entry'], paid['entry']):
            with self.assertRaisesMessage(ValueError, 'imputata a un contributo o progetto'):
                allocate(five, values, expense(entry), self.day)

        page = self.client.get(self.url)
        self.assertContains(page, original)
        self.assertContains(page, 'Compensazione con anticipo')
        state = project_state(self.project, read_catalog(member))
        self.assertEqual(state['rows'][0]['entry'], posted['entry'])
        self.assertEqual(len(state['rows'][0]['settlements']), 2)
        self.assertEqual(self.post('complete', confirmed='on').status_code, 302)
        report = ProjectReport.objects.get(project=self.project)
        self.assertIn('Compensazione con anticipo', report.html)
        self.assertIn('Visita al museo', report.html)

        move('reverse', movement=paid['movement'], reason='Pagamento da rettificare')
        self.assertEqual(self.post('reopen', reason='Verifica esito contabile').status_code, 302)
        self.assertContains(self.post('complete', confirmed='on'), 'pagamento stornato', status_code=400)
        move('reverse', movement=applied['movement'], reason='Compensazione da rettificare')
        move('cancel', claim=str(claim.pk), reason='Nota spese annullata')
        self.assertContains(self.client.get(self.url), 'Origine assente o stornata')
        self.assertEqual(self.client.get(self.url + f'?version={report.pk}').content.decode(), report.html)

    def test_browser_personnel_cost_to_versioned_project_report(self):
        self.payload['lines']=[self.row];execute(self.cfg,self.payload)
        source='staff|'+self.batch+':'+self.row['tax_code']
        with sync_playwright() as pw:
            browser=pw.chromium.launch(channel='chromium');page=browser.new_page(viewport={'width':1440,'height':1000});errors=[]
            page.on('pageerror',lambda exc:errors.append(str(exc)))
            page.goto(self.live_server_url);page.locator('#username').fill('test-personale');page.locator('#password').fill('Only-test-Personnel-21');page.locator('#loginForm button').click()
            expect(page.locator('#entities')).to_be_visible();page.locator('#entities button').click();page.locator('#projectsLink').click()
            page.get_by_role('link',name='Museo aperto',exact=True).click()
            page.get_by_text('+ Attribuisci un costo già contabilizzato',exact=True).click();form=page.locator('#project-allocation')
            form.locator('[name=budget]').select_option(str(self.budget.pk));form.locator('[name=source]').select_option(source);form.locator('[name=amount]').fill('1000')
            form.locator('[name=basis]').fill('Quota delle attività culturali secondo convenzione e registro attività');form.locator('[name=eligible]').check();form.get_by_role('button').click()
            expect(page.locator('#project-costs')).to_contain_text('Anna Verdi')
            page.get_by_text('Registra una rilevazione',exact=True).click();form=page.locator('#project-observation');form.locator('[name=observed]').fill(str(self.day));form.locator('[name=value]').fill('25');form.locator('[name=evidence]').fill('Registro visitatori verificato');form.get_by_role('button').click()
            form=page.locator('#project-complete');form.locator('[name=confirmed]').check();form.get_by_role('button').click();expect(page.locator('.pill')).to_have_text('Verificato internamente')
            with page.expect_download() as download:page.get_by_role('link',name='Versione ',exact=False).click()
            text=Path(download.value.path()).read_text(encoding='utf8');self.assertIn('Registro visitatori verificato',text);self.assertIn('Anna Verdi',text)
            page.evaluate('window.scrollTo(0,0)');page.screenshot(path=str(settings.BASE_DIR.parent/'.dev/project-reporting.png'),full_page=True)
            page.set_viewport_size({'width':390,'height':844});self.assertTrue(page.evaluate('document.documentElement.scrollWidth<=innerWidth+1'))
            self.assertFalse(errors,errors);browser.close()
        self.assertEqual(ProjectReport.objects.count(),1)
