"""Accounting and browser checks against the dedicated GAzie laboratory."""
import json
import uuid
from datetime import date
from decimal import Decimal

from django.conf import settings
from django.contrib.auth import get_user_model
from django.contrib.staticfiles.testing import StaticLiveServerTestCase
from django.test import override_settings
from playwright.sync_api import expect, sync_playwright

from core.models import Membership, Organization


@override_settings(DEBUG=True)
class LoanJourney(StaticLiveServerTestCase):
    def setUp(self):
        config = settings.BASE_DIR.parent / '.dev/fiscal-lab/connection.json'
        org = Organization.objects.create(id=json.loads(config.read_text())['organization'], name='Collaudo prestiti')
        self.user = get_user_model().objects.create_user('loan-test', password='Local-loan-test-42')
        self.member = Membership.objects.create(user=self.user, organization=org, role='owner')
        self.client.force_login(self.user)
        self.api = f'/api/organizations/{org.id}/fatture/'
        self.day = date.today().isoformat()
        data = self.catalog()
        self.bank = data['treasury'][0]['codice']
        self.debt, self.cost = [next(a['codice'] for a in data['accounts'] if str(a['codice']).startswith(prefix)) for prefix in ('2','3')]
        self.ref = uuid.uuid4().hex

    def catalog(self):
        return self.client.get(self.api, {'loans': 1}).json()

    def post(self, action, **args):
        return self.client.post(self.api, {'key': str(uuid.uuid4()), 'action': action, **args}, content_type='application/json')

    def test_capital_interest_and_reversals(self):
        args = dict(date=self.day, capital='1000', debt=self.debt, cost=self.cost, treasury=self.bank,
                    lender='Finanziatore collaudo', ref=self.ref, parts=[
                        dict(due=self.day, capital='400', interest='20'), dict(due=self.day, capital='600', interest='12')])
        self.assertEqual(self.post('loan_open', **{**args, 'capital':'999'}).status_code, 422)
        draw = self.post('loan_open', **args)
        self.assertEqual(draw.status_code, 200, draw.content)
        self.assertEqual(self.post('loan_open', **args).status_code, 422)
        def rows(movement, side='original'):
            result = self.client.get(self.api, {'loan_entry': movement}).json()[side]
            return {(r['darave'], r['codcon'], Decimal(r['import'])) for r in result}
        opening = draw.json()['movement']
        self.assertEqual(rows(opening), {('D',self.bank,1000),('A',self.debt,1000)})
        def parts():
            return [p for p in self.catalog()['parts'] if p['loan']==draw.json()['loan']]
        pay = dict(part=parts()[0]['id'], date=self.day, capital='250', interest='10', treasury=self.bank, key=str(uuid.uuid4()))
        payment = self.post('loan_pay', **pay)
        self.assertEqual(payment.status_code, 200, payment.content)
        self.assertEqual(self.post('loan_pay', **pay).json(), payment.json())
        self.assertEqual([(Decimal(p['capital_due']),Decimal(p['interest_due'])) for p in parts()], [(150,10),(600,12)])
        movement = payment.json()['movement']
        self.assertEqual(rows(movement), {('D',self.debt,250),('D',self.cost,10),('A',self.bank,260)})
        for field, excess in [('capital','151'),('interest','11')]:
            self.assertEqual(self.post('loan_pay', **{**pay,field:excess,'key':str(uuid.uuid4())}).status_code,422)
        def reverse(m):
            return self.post('loan_reverse', movement=m, date=self.day, reason='Storno collaudo')
        self.assertEqual(reverse(opening).status_code,422)
        self.member.role='editor'
        self.member.save()
        self.assertEqual(reverse(movement).status_code,403)
        self.member.role='owner'
        self.member.save()
        self.assertEqual(reverse(movement).status_code,200)
        self.assertEqual(rows(movement,'reverse'), {('A',self.debt,250),('A',self.cost,10),('D',self.bank,260)})
        self.assertEqual(Decimal(parts()[0]['capital_due']),400)
        self.assertEqual(reverse(opening).status_code,200)
        self.assertEqual(self.post('loan_pay', **{**pay,'key':str(uuid.uuid4())}).status_code,422)

    def test_browser_payment(self):
        with sync_playwright() as pw:
            browser = pw.chromium.launch(channel='chromium')
            try:
                page = browser.new_page()
                page.goto(self.live_server_url)
                page.locator('#username').fill(self.user.username)
                page.locator('#password').fill('Local-loan-test-42')
                page.locator('#loginForm button').click()
                page.locator('#entities button').first.click()
                page.locator('#loanLink').click()
                expect(page.locator('#received')).not_to_have_text('—')
                page.get_by_text('Registra prestito ricevuto').click()
                for field,value in dict(lender='Ente collaudo',ref=self.ref,date=self.day,capital='500').items():
                    page.locator(f'#open [name={field}]').fill(value)
                for field,value in dict(due=self.day,capital='500',interest='15').items():
                    page.locator(f'#rateInputs [data-field={field}]').fill(value)
                page.locator('#open [name=debt]').select_option(str(self.debt))
                page.locator('#open [name=cost]').select_option(str(self.cost))
                page.get_by_text('Contabilizza erogazione').click()
                expect(page.locator('#notice')).to_contain_text('Erogazione registrata')
                page.get_by_text('Paga rata').click()
                page.get_by_text('Registra pagamento rata').click()
                expect(page.locator('#notice')).to_contain_text('Rata contabilizzata')
                expect(page.locator('#debt')).to_contain_text('0,00')
                expect(page.locator('#rates')).to_contain_text('Pagata')
                page.locator('#moves button').first.click()
                expect(page.locator('#ledger')).to_contain_text('515,00')
            finally:
                browser.close()
