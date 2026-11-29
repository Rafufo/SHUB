"""End-to-end annual closing and RUNTS workspace on a disposable GAzie company."""
import hashlib
import io
import uuid
import zipfile
from datetime import date
from decimal import Decimal
from pathlib import Path
from unittest.mock import patch

from django.conf import settings
from django.contrib.staticfiles.testing import StaticLiveServerTestCase
from django.core.files.uploadedfile import SimpleUploadedFile
from django.test import override_settings
from pypdf import PdfReader
from playwright.sync_api import expect, sync_playwright

import personnel_acceptance as fixture
from core.ets_rules import assess
from core.finance_setup import local_admin
from core.models import AnnualFiling, AnnualDepositPackage, ClosingAsset, ClosingEntry, SocialReport, ETSProfileVersion
from core.social_report import ITEMS
from core.test_ets_profile import profile_data


@override_settings(DEBUG=True)
class AnnualAccounting(StaticLiveServerTestCase):
    read = fixture.PersonnelAccounting.read

    def setUp(self):
        fixture.PersonnelAccounting.setUp(self)
        self.client.force_login(self.user)
        self.root = f'/organizations/{self.org.pk}/contabilita/'
        adjustment_accounts = self.read('closing_accounts')
        assets = [int(row['codice']) for row in adjustment_accounts if int(row['codice']) // 100000000 == 1]
        self.asset, self.fund, self.deferral = assets[:3]
        self.cost = next(int(row['codice']) for row in adjustment_accounts if int(row['codice']) // 100000000 == 3)
        self.income = next(int(row['codice']) for row in adjustment_accounts if int(row['codice']) // 100000000 == 4)
        self.book = settings.BASE_DIR.parent / '.dev/fiscal-lab'
        self.clock = patch('django.utils.timezone.localdate', return_value=date(2027, 4, 30))
        self.clock.start(); self.addCleanup(self.clock.stop)

    def seed(self, day, cause, lines):
        with local_admin(self.book) as connection, connection.cursor() as cursor:
            cursor.execute('SELECT @@datadir,@@port')
            datadir, port = cursor.fetchone()
            assert Path(datadir).resolve() == (self.book / 'mysql').resolve() and port == 3317
            assert self.cfg['database'] == 'shub_' + self.org.pk.hex
            cursor.execute('USE ' + self.cfg['database'])
            cursor.execute('INSERT INTO gaz_001tesmov (caucon,descri,datreg,datdoc,seziva,id_doc,protoc,clfoco,operat) VALUES (%s,%s,%s,%s,0,0,0,0,0)',
                           (cause, 'Collaudo annuale', day, day))
            entry = cursor.lastrowid
            cursor.executemany('INSERT INTO gaz_001rigmoc (id_tes,codcon,darave,import,id_orderman) VALUES (%s,%s,%s,%s,0)',
                               [(entry, account, side, amount) for account, side, amount in lines])
            connection.commit()
        return entry

    def profile(self, schema, **changes):
        data = profile_data(previous_revenue='200000' if schema == 'D' else '350000', **changes)
        data.update(regime_since=None)
        data.pop('confirmed')
        return ETSProfileVersion.objects.create(organization=self.org, author=self.user, year=2026, revision=1, payload=data)

    def state(self, url):
        page = self.client.get(url)
        self.assertEqual(page.status_code, 200, page.context and page.context.get('error'))
        return page.context

    def annual_post(self, url, action, **values):
        context = self.state(url)
        revision = context['pdf_hash'] if action == 'approve' else context['digest']
        response = self.client.post(url, dict(action=action, revision=revision, **values))
        self.assertEqual(response.status_code, 302, response.context and response.context.get('error'))

    def approve(self, url):
        self.annual_post(url, 'approve', meeting='2027-03-01', body='Assemblea', place='Sede',
                         resolution='Organo competente. Delibera 7/2027 approvata.', confirm='on')

    def test_native_d_social_and_deposit_receipt(self):
        profile = self.profile('D', current_revenue='1000000.01')
        for year, amount in ((2025, '200000.00'), (2026, '1000000.01')):
            self.seed(f'{year}-05-20', 'QAS', [(self.bank, 'D', amount), (self.income, 'A', amount)])
        url = self.root + 'rendiconto/pratica/?year=2026&schema=D'
        self.assertFalse(self.state(url)['ready'])
        from core.models import CashReportRule
        for year in (2025, 2026):
            CashReportRule.objects.create(organization=self.org, year=year, cause='QAS', counterpart=self.income, category='A')
        context = self.state(url)
        self.assertTrue(context['ready'], context['issues'])
        self.assertEqual(context['net'], [Decimal('1000000.01'), Decimal('200000.00')])
        detail = next(row for row in context['details'] if row['period'] == 0)
        self.annual_post(url, 'detail', key=detail['key'], target='A.I.1', secondary='A.I.4', amount='1000000')
        context = self.state(url)
        self.assertEqual(context['groups'][0]['right'][3][2][0], Decimal('0.01'))
        self.assertEqual(context['net'][0], Decimal('1000000.01'))
        self.annual_post(url, 'prepare', basis='200000', eligible='on', complete='on')
        self.approve(url)
        annual = AnnualFiling.objects.get(organization=self.org)
        self.assertEqual(annual.schema, 'D')
        content = bytes(annual.report_pdf)
        self.assertIn('Modello D', ''.join(page.extract_text() for page in PdfReader(io.BytesIO(content)).pages))

        portal = self.root + 'rendiconto/deposito/?year=2026'
        choices = dict(control_exists='no', audit_exists='no', campaigns_exists='no', confirmed='on')
        response = self.client.post(portal, dict(action='package', revision=self.state(portal)['revision'], **choices))
        self.assertContains(response, 'profilo richiede il bilancio sociale', status_code=400)
        social_url = self.root + 'rendiconto/sociale/?year=2026'
        text = {key: 'Contenuto verificato per esercizio di collaudo.' for _, key in ITEMS}
        response = self.client.post(social_url, dict(action='generate', revision='0', **text))
        self.assertEqual(response.status_code, 302, response.context and response.context.get('error'))
        social = SocialReport.objects.get(organization=self.org)
        response = self.client.post(social_url, dict(action='approve', revision=social.revision, confirmed='on',
            meeting='2027-03-01', body='Assemblea', reference='Delibera di collaudo', pdf=social.pdf_sha256))
        self.assertEqual(response.status_code, 302, response.context and response.context.get('error'))
        social.refresh_from_db()
        response = self.client.post(portal, dict(action='package', revision=self.state(portal)['revision'], **choices))
        self.assertEqual(response.status_code, 302, response.context and response.context.get('error'))
        package = AnnualDepositPackage.objects.get(filing=annual)
        with zipfile.ZipFile(io.BytesIO(bytes(package.archive))) as archive:
            self.assertEqual(archive.read('bilancio-D-2026.pdf'), content)
            self.assertEqual(hashlib.sha256(archive.read('bilancio-sociale-2026.pdf')).hexdigest(), social.pdf_sha256)
        for outcome in ('rejected', 'deposited'):
            response = self.client.post(portal, dict(action='outcome', revision=self.state(portal)['revision'], package=package.pk,
                outcome=outcome, note='Esito portale di collaudo', filed='2027-04-30', protocol='RUNTS-7', confirmed='on',
                receipt=SimpleUploadedFile('ricevuta.eml', b'Ricevuta di collaudo')))
            self.assertEqual(response.status_code, 302, response.context and response.context.get('error'))
            annual.refresh_from_db()
            self.assertEqual(bool(annual.filing_date), outcome == 'deposited')
        self.assertFalse(next(c for c in assess(profile) if c['code'] == 'social')['completion'])
        response = self.client.post(social_url, dict(action='publish', revision=social.revision, confirmed='on',
            published_on='2027-04-30', public_url='https://example.org/bilancio-sociale'))
        self.assertEqual(response.status_code, 302, response.context and response.context.get('error'))
        self.assertIn('pubblicato', next(c for c in assess(profile) if c['code'] == 'social')['completion'])
        self.browser_verify(portal, social_url)
        if settings.DEBUG:
            (self.book.parent / 'annual-collaudo-D.pdf').write_bytes(content)

    def browser_verify(self, portal, social_url):
        cookie = self.client.cookies[settings.SESSION_COOKIE_NAME].value
        with sync_playwright() as playwright:
            browser = playwright.chromium.launch(channel='chromium')
            context = browser.new_context(viewport={'width': 1440, 'height': 900})
            context.add_cookies([{'name': settings.SESSION_COOKIE_NAME, 'value': cookie, 'url': self.live_server_url}])
            page = context.new_page()
            errors = []
            page.on('pageerror', lambda error: errors.append(str(error)))
            self.assertEqual(page.goto(self.live_server_url + portal).status, 200)
            expect(page.get_by_role('heading', name='Fascicolo RUNTS 2026')).to_be_visible()
            with page.expect_download() as download:
                page.get_by_role('link', name='Scarica i documenti del fascicolo').click()
            self.assertTrue(download.value.suggested_filename.endswith('.zip'))
            page.set_viewport_size({'width': 390, 'height': 844})
            for url in (portal, social_url):
                self.assertEqual(page.goto(self.live_server_url + url).status, 200)
                self.assertTrue(page.evaluate('document.documentElement.scrollWidth <= innerWidth + 1'))
            self.assertFalse(errors, errors)
            browser.close()

    def test_native_adjustments_closing_and_abc(self):
        self.profile('ABC')
        origin = self.seed('2025-07-01', 'ACQ', [(self.asset, 'D', '1200'), (self.income, 'A', '1200')])
        adjustments = self.root + 'chiusura/assestamenti/?date=2025-12-31'
        reg = dict(action='asset', title='Attrezzatura museo', in_service='2025-07-01', cost='1200', residual_value='0',
                   life_months='24', imported_fund='0', documentary_reference='Acquisto 2025', origin_entry=origin,
                   asset_account=self.asset, cost_account=self.cost, fund_account=self.fund, confirmed='on')
        response = self.client.post(adjustments, reg)
        self.assertEqual(response.status_code, 302, response.context and response.context.get('error'))
        asset = ClosingAsset.objects.get(organization=self.org)
        data = dict(action='depreciation', key=str(uuid.uuid4()), asset=asset.pk, quota='300.00')
        for _ in range(2):
            response = self.client.post(adjustments, data)
            self.assertEqual(response.status_code, 302, response.context and response.context.get('error'))
        self.assertEqual(ClosingEntry.objects.filter(kind='depreciation', asset=asset, status='done').count(), 1)
        rateo = dict(action='deferral', kind='rateo_attivo', starts='2025-12-20', ends='2026-01-19',
                     debit=self.deferral, credit=self.income, amount='310.00', reference='Provento maturato', release='on')
        response = self.client.post(adjustments, rateo)
        self.assertContains(response, '120,00')
        response = self.client.post(adjustments, dict(**rateo, confirm='on', key=str(uuid.uuid4())))
        self.assertEqual(response.status_code, 302, response.context and response.context.get('error'))
        self.assertTrue(ClosingEntry.objects.get(kind='rateo_attivo').result['release'])
        closing = self.root + 'chiusura/?date=2025-12-31'
        preview = self.state(closing)
        response = self.client.post(closing, dict(date='2025-12-31', preview=preview['preview'], key=str(uuid.uuid4())))
        self.assertEqual(response.status_code, 302, response.context and response.context.get('error'))
        self.assertTrue(self.read('closing_history'))
        self.seed('2026-03-01', 'QAS', [(self.bank, 'D', '350000'), (self.income, 'A', '350000')])
        # The native adapter sees both years. The 2026 quota is shown as a blocking control until booked.
        url = self.root + 'rendiconto/pratica/?year=2026&schema=ABC'
        context = self.state(url)
        self.assertIn('Completa le quote previste nel registro cespiti.', context['issues'])
        asset.imported_fund, asset.imported_through = Decimal('900'), date(2026, 12, 31)
        # Historical QA fixture already has a 2026 charge posted before the clock of this Windows host.
        self.seed('2026-10-01', 'ZAM', [(self.cost, 'D', '600'), (self.fund, 'A', '600')])
        asset.save(update_fields=['imported_fund', 'imported_through'])
        for key in list(context['mappings']):
            if key.startswith('B:'):
                target = 'A.U.5' if key.startswith(f'B:{self.cost}:') else 'A.I.1' if key.endswith(':QAS') else 'A.I.10'
            elif key.startswith(f'A:{self.asset}:') or key.startswith(f'A:{self.fund}:'):
                target = 'AT.BII.3'
            elif key.startswith(f'A:{self.deferral}:'):
                target = 'AT.D.1'
            elif not context['mappings'][key]['target']:
                target = 'PA.AIII.1'
            else:
                continue
            self.annual_post(url, 'map', key=key, target=target)
        self.annual_post(url, 'mission', **{f'mission_{i}': f'Riscontro documentato per la voce {i}.' for i in range(1, 25)})
        context = self.state(url)
        self.assertTrue(context['ready'], context['issues'])
        self.assertEqual(context['balances'][0]['total'], context['balances'][1]['total'])
        self.annual_post(url, 'prepare', basis='350000', eligible='on', complete='on')
        self.approve(url)
        report = bytes(AnnualFiling.objects.get(organization=self.org).report_pdf)
        text = ' '.join(page.extract_text() for page in PdfReader(io.BytesIO(report)).pages)
        for section in ('Stato patrimoniale', 'Rendiconto gestionale', 'Relazione di missione', 'Differenze retributive'):
            self.assertIn(section, text)
        (self.book.parent / 'annual-collaudo-ABC.pdf').write_bytes(report)
