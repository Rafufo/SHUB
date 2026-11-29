"""Open positions and operational actions on disposable GAzie books and Django DB."""
import uuid
import os
from unittest.mock import patch
from decimal import Decimal
from pathlib import Path
from django.conf import settings
from django.contrib.staticfiles.testing import StaticLiveServerTestCase
from django.test import override_settings
from playwright.sync_api import sync_playwright,expect
import project_acceptance as fixture
from core.finance import execute
from core.models import AgendaFollowup,AgendaTask,Membership


@override_settings(DEBUG=True)
class AgendaAccounting(StaticLiveServerTestCase):
    read=fixture.ProjectAccounting.read
    write=fixture.ProjectAccounting.write
    dues=fixture.ProjectAccounting.dues
    payments=fixture.ProjectAccounting.payments
    op=fixture.ProjectAccounting.op
    invoice=fixture.ProjectAccounting.invoice
    journal_count=fixture.ProjectAccounting.entries

    def setUp(self):
        fixture.ProjectAccounting.setUp(self)
        self.url=f'/organizations/{self.org.pk}/agenda/'

    def rows(self):return self.client.get(self.url+'?state=all').context['page'].paginator.object_list
    def item(self,key):return next(r for r in self.rows() if r['key']==key)

    def seed_sources(self):
        self.doc,_=self.invoice()
        self.payload['lines']=[self.row];execute(self.cfg,self.payload)
        fee=self.read('fees',year=self.day.year-1);revenue=fee['accounts'][0]['codice']
        self.op('fee_member',name='Socio agenda',tax='T'+uuid.uuid4().hex[:15].upper(),category='Ordinario',admitted=str(self.day.replace(year=self.day.year-1,month=1,day=1)))
        plan=self.op('fee_plan',category='Ordinario',year=self.day.year-1,decision='Delibera quota',account=revenue,amount='60',due=str(self.day.replace(year=self.day.year-1,month=12,day=31)))['id']
        self.op('fee_assign',plan=plan)
        self.fee=self.read('fees',year=self.day.year-1)['positions'][0]['id']
        income=self.read('grants')['accounts'][0]['codice']
        self.op('grant_award',project='Convenzione cultura',funder='Comune',act_ref='Delibera agenda',awarded=str(self.day),amount='500',account=income,conditions='Convenzione',parts=[dict(label='Saldo',due=str(self.day),amount='500')])
        self.grant=self.read('grants')['parts'][0]['id']
        self.loan=self.op('loan_open',lender='Banca',ref='Prestito agenda',capital='1000',debt=self.debts[0],cost=self.cost,treasury=self.bank,parts=[dict(due=str(self.day),capital='1000',interest='20')])
        self.part=self.read('loans')['parts'][0]['id']
        self.volunteer=str(uuid.uuid4());self.claim=str(uuid.uuid4())
        self.op('volunteer_approve',volunteer=self.volunteer,claim=self.claim,label='Trasferta culturale',due=str(self.day),amount='80',cost=self.cost,debt=self.debts[0],area='A',evidence_hashes=['a'*64])

    def test_all_subledgers_partial_payments_and_reversals(self):
        self.seed_sources();before=self.journal_count();rows=self.rows()
        self.assertEqual({r['kind'] for r in rows},{'invoice','fee','grant','loan','staff','volunteer','project'})
        self.assertEqual(self.journal_count(),before)
        invoice=next(r for r in rows if r['kind']=='invoice');key=invoice['key']
        response=self.client.post(self.url,dict(action='assign',key=key,digest=invoice['digest'],revision=0,note='Riconciliare',assignee=Membership.objects.get(user=self.user,organization=self.org).pk))
        self.assertEqual(response.status_code,302);self.assertEqual(self.journal_count(),before)
        self.op('settle',source=self.doc,amount='220',treasury=self.bank)
        self.assertEqual(Decimal(self.item(key)['amount']),1000)
        self.op('settle',source=self.doc,amount='1000',treasury=self.bank)
        self.assertEqual(self.item(key)['state'],'closed_source')
        receipt=self.op('fee_collect',fee=self.fee,amount='60',treasury=self.bank)['receipt']
        self.assertFalse(any(r['kind']=='fee' for r in self.rows()))
        self.op('fee_reverse',receipt=receipt)
        self.assertEqual(Decimal(self.item('fee:'+str(self.fee))['amount']),60)
        self.op('grant_collect',part=self.grant,amount='200',treasury=self.bank,reference='Bonifico contributo')
        self.assertEqual(Decimal(self.item('grant:'+str(self.grant))['amount']),300)
        paid=self.op('loan_pay',part=self.part,capital='1000',interest='20',treasury=self.bank)
        self.assertFalse(any(r['kind']=='loan' for r in self.rows()))
        self.op('loan_reverse',movement=paid['movement'],reason='Rettifica')
        self.assertEqual(Decimal(self.item('loan:'+str(self.part))['amount']),1020)
        self.op('loan_reverse',movement=self.loan['movement'],reason='Storno contratto')
        self.assertFalse(any(r['kind']=='loan' for r in self.rows()))
        due=next(d for d in self.dues() if d['kind']=='net')
        self.write('pay',treasury=self.bank,reference='Parziale',payments=[dict(due=due['id'],amount='500',expected=due['remaining'])])
        self.assertEqual(Decimal(self.item('staff:'+str(due['id']))['amount']),1000)
        for payment in self.payments():self.write('reverse',payment=payment['id'],reason='Rettifica')
        self.write('cancel',reason='Annullato')
        self.assertFalse(any(r['kind']=='staff' for r in self.rows()))
        self.op('volunteer_payment',volunteer=self.volunteer,claim=self.claim,amount='50',reference='Parziale',treasury=self.bank)
        self.assertEqual(Decimal(self.item('volunteer:'+self.claim)['amount']),30)

    def test_browser_filters_previous_fee_year_manual_task_and_read_only_role(self):
        self.seed_sources()
        with patch.dict(os.environ,{'DJANGO_ALLOW_ASYNC_UNSAFE':'true'}),sync_playwright() as pw:
            browser=pw.chromium.launch(channel='chromium');page=browser.new_page(viewport={'width':1440,'height':1000});errors=[]
            page.on('pageerror',lambda error:errors.append(str(error)))
            page.goto(self.live_server_url);page.locator('#username').fill('test-personale');page.locator('#password').fill('Only-test-Personnel-21');page.locator('#loginForm button').click()
            expect(page.locator('#entities')).to_be_visible();page.locator('#entities button').click();page.locator('#agendaLink').click()
            expect(page.locator('#agenda-table')).to_contain_text('Socio agenda')
            page.locator('#agenda-table').get_by_role('link',name='Quota ',exact=False).click()
            page.get_by_role('link',name='Apri il modulo di origine').click()
            expect(page.locator('#year')).to_have_value(str(self.day.year-1))
            expect(page.locator('main')).to_contain_text('Socio agenda')
            page.goto(self.live_server_url+self.url)
            page.get_by_text('+ Pianifica attività dell’ente',exact=True).click();form=page.locator('#agenda-create')
            form.locator('[name=title]').fill('Invio rendiconto convenzione');form.locator('[name=due]').fill(str(self.day))
            form.locator('[name=reference]').fill('Convenzione art. 4, scadenza verificata');form.get_by_role('button').click()
            page.get_by_text('Assegna e annota',exact=True).click();form=page.locator('#agenda-assign')
            member=Membership.objects.get(user=self.user,organization=self.org)
            form.locator('[name=assignee]').select_option(str(member.pk));form.locator('[name=note]').fill('Controllare la ricevuta');form.get_by_role('button').click()
            form=page.locator('#agenda-complete');form.locator('[name=reason]').fill('Ricevuta protocollo 25');form.get_by_role('button',name='Segna attività completata').click()
            expect(page.locator('.agenda-detail .pill')).to_have_text('Completata')
            with page.expect_download() as download:page.get_by_role('link',name='Esporta CSV',exact=True).click()
            self.assertIn('Socio agenda',Path(download.value.path()).read_text(encoding='utf-8-sig'))
            page.screenshot(path=str(settings.BASE_DIR.parent/'.dev/agenda-detail.png'),full_page=True)
            page.set_viewport_size({'width':390,'height':844});self.assertTrue(page.evaluate('document.documentElement.scrollWidth<=innerWidth+1'))
            member.role='viewer';member.save();page.reload()
            expect(page.locator('#agenda-reopen')).to_have_count(0)
            expect(page.locator('#agenda-assign')).to_have_count(0)
            self.assertFalse(errors,errors);browser.close()
        self.assertEqual(AgendaTask.objects.get().status,'done');self.assertEqual(AgendaFollowup.objects.count(),1)
