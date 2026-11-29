"""Timesheet acceptance against isolated, real GAzie books; no production records."""
from decimal import Decimal
from pathlib import Path
from django.conf import settings
from django.contrib.staticfiles.testing import StaticLiveServerTestCase
from django.test import override_settings
from playwright.sync_api import sync_playwright,expect
import project_acceptance as fixture
from core.finance import execute
from core.models import TimeSheet,TimeSheetVersion,ProjectAllocation,ProjectReport
from core.project_finance import project_state


@override_settings(DEBUG=True)
class TimesheetAccounting(StaticLiveServerTestCase):
    read=fixture.ProjectAccounting.read
    write=fixture.ProjectAccounting.write
    dues=fixture.ProjectAccounting.dues
    payments=fixture.ProjectAccounting.payments
    journal_count=fixture.ProjectAccounting.entries

    def setUp(self):
        fixture.ProjectAccounting.setUp(self)
        self.payload['lines']=[self.row];execute(self.cfg,self.payload)
        self.source=self.batch+':'+self.row['tax_code']
        self.purl=self.url;self.base=f'/organizations/{self.org.pk}/timesheet/'

    def test_browser_hours_approval_project_report_and_no_duplicate_accounting(self):
        before=self.journal_count()
        with sync_playwright() as pw:
            browser=pw.chromium.launch(channel='chromium');page=browser.new_page(viewport={'width':1440,'height':1000});errors=[]
            page.on('pageerror',lambda exc:errors.append(str(exc)))
            page.goto(self.live_server_url);page.locator('#username').fill('test-personale');page.locator('#password').fill('Only-test-Personnel-21');page.locator('#loginForm button').click()
            expect(page.locator('#entities')).to_be_visible();page.locator('#entities button').click();page.locator('#timesheetsLink').click()
            page.get_by_text('+ Apri scheda mensile',exact=True).click();form=page.locator('#timesheet-create')
            form.locator('[name=source]').select_option(self.source);form.locator('[name=hours]').fill('8:00')
            form.locator('[name=criterion]').fill('Ore effettive secondo convenzione e prospetto mensile verificato');form.get_by_role('button').click()
            for start,end,budget in [('09:00','11:00',str(self.budget.pk)),('11:00','17:00','')]:
                page.get_by_text('+ Registra attività o più giornate',exact=True).click();form=page.locator('#timesheet-entry')
                form.locator('[name=day]').fill(str(self.day.replace(day=1)));form.locator('[name=started]').fill(start);form.locator('[name=ended]').fill(end)
                form.locator('[name=budget]').select_option(budget);form.locator('[name=description]').fill('Laboratorio bambini' if budget else 'Gestione ordinaria dell’ente')
                form.get_by_role('button').click()
            expect(page.locator('#timesheet-distribution')).to_contain_text('650,00')
            form=page.locator('#timesheet-submit');form.locator('[name=confirmed]').check();form.get_by_role('button').click()
            form=page.locator('#timesheet-approve');form.locator('[name=confirmed]').check();form.get_by_role('button').click()
            expect(page.locator('.pill')).to_have_text('Approvato')
            with page.expect_download() as download:page.get_by_role('link',name='Versione ',exact=False).click()
            html=Path(download.value.path()).read_text(encoding='utf8');self.assertIn('Laboratorio bambini',html);self.assertIn('650,00',html)
            page.evaluate('window.scrollTo(0,0)');page.screenshot(path=str(settings.BASE_DIR.parent/'.dev/timesheet-approved.png'),full_page=True)
            page.set_viewport_size({'width':390,'height':844});self.assertTrue(page.evaluate('document.documentElement.scrollWidth<=innerWidth+1'))
            page.goto(self.live_server_url+self.purl);expect(page.locator('#project-costs')).to_contain_text('2:00')
            form=page.locator('#project-complete');form.locator('[name=confirmed]').check();form.get_by_role('button').click()
            expect(page.locator('.pill')).to_have_text('Verificato internamente')
            self.assertFalse(errors,errors);browser.close()
        self.assertEqual(self.journal_count(),before)
        self.assertEqual(ProjectAllocation.objects.get().amount,Decimal('650.00'))
        self.assertEqual(TimeSheetVersion.objects.count(),1);self.assertEqual(ProjectReport.objects.count(),1)

    def test_native_source_reversal_invalidates_allocation_and_preserves_report(self):
        result=self.client.post(self.base,dict(action='create',source=self.source,hours='8:00',criterion='Convenzione e ore effettive'))
        self.assertEqual(result.status_code,302);sheet=TimeSheet.objects.get();url=self.base+str(sheet.pk)+'/'
        def post(action,**values):
            sheet.refresh_from_db();response=self.client.post(url,dict(action=action,revision=sheet.revision,**values))
            self.assertEqual(response.status_code,302,response.content[:300])
        post('entry',day=str(self.day.replace(day=1)),started='09:00',ended='17:00',budget=self.budget.pk,award=0,description='Laboratori')
        post('submit',confirmed='on');before=self.journal_count();post('approve',confirmed='on')
        self.assertEqual(self.journal_count(),before)
        version=TimeSheetVersion.objects.get();original=version.html
        self.write('cancel',reason='Prospetto da correggere')
        self.assertTrue(any('Origine assente o stornata' in issue for issue in project_state(self.project,self.read('project_costs'))['issues']))
        self.assertContains(self.client.get(url),'assente o stornato')
        self.assertEqual(self.client.get(url+f'?version={version.pk}').content.decode(),original)
        post('reopen',reason='Sostituzione prospetto stornato')
        self.assertEqual(ProjectAllocation.objects.filter(withdrawn_at__isnull=True).count(),0)
