"""Real browser journey on an isolated Django test database; no operational ledger."""
import os
from datetime import date
from unittest.mock import patch
from django.conf import settings
from django.contrib.auth import get_user_model
from django.contrib.staticfiles.testing import StaticLiveServerTestCase
from django.test import Client, override_settings
from playwright.sync_api import sync_playwright, expect
from core.models import Organization, Membership, ETSProfileVersion, ETSComplianceEvent
from core.test_ets_profile import profile_data


@override_settings(DEBUG=True)
class ETSProfileBrowser(StaticLiveServerTestCase):
    def setUp(self):
        self.org = Organization.objects.create(name='Associazione Museo Aperto')
        self.owner = get_user_model().objects.create_user('ets-browser-owner')
        self.viewer = get_user_model().objects.create_user('ets-browser-viewer')
        Membership.objects.create(organization=self.org, user=self.owner, role='owner')
        Membership.objects.create(organization=self.org, user=self.viewer, role='viewer')
        self.url = self.live_server_url + f'/organizations/{self.org.pk}/profilo-ets/?year=2026'
        self.day = patch('django.utils.timezone.localdate', return_value=date(2027, 2, 15))
        self.day.start(); self.addCleanup(self.day.stop)

    def test_owner_profile_evidence_correction_and_reader_desktop_mobile(self):
        with patch.dict(os.environ, {'DJANGO_ALLOW_ASYNC_UNSAFE': 'true'}), sync_playwright() as pw:
            browser = pw.chromium.launch(channel='chromium')
            try:
                client = Client(); client.force_login(self.owner)
                ctx = browser.new_context(viewport={'width': 1440, 'height': 1000})
                ctx.add_cookies([{'name': settings.SESSION_COOKIE_NAME, 'value': client.cookies[settings.SESSION_COOKIE_NAME].value, 'url': self.live_server_url}])
                page = ctx.new_page(); errors = []; page.on('pageerror', lambda e: errors.append(str(e)))
                page.goto(self.url)
                expect(page.locator('h1')).to_have_text('Profilo ETS e adempimenti')
                data = profile_data()
                selects = ['entity_form', 'legal_personality', 'runts_status', 'section', 'business', 'tax_status', 'tax_regime', 'emoluments']
                for key, value in data.items():
                    field = page.locator(f'#ets-profile-form [name="{key}"]')
                    if key == 'confirmed': field.check()
                    elif key in selects: field.select_option(value)
                    else: field.fill(value)
                page.get_by_role('button', name='Conferma e salva la versione').click()
                expect(page.locator('#deposit')).to_contain_text('29/06/2027')
                expect(page.locator('#schema')).to_contain_text('Modello E')
                self.assertEqual(ETSProfileVersion.objects.count(), 1)
                for name, viewport in [('desktop', {'width': 1440, 'height': 1000}), ('mobile', {'width': 390, 'height': 844})]:
                    page.set_viewport_size(viewport); page.evaluate('scrollTo(0,0)')
                    self.assertTrue(page.evaluate('document.documentElement.scrollWidth <= innerWidth + 1'))
                    page.screenshot(path=str(settings.BASE_DIR.parent / '.dev' / f'ets-profile-{name}.png'), full_page=True)
                page.locator('#external-evidence > summary').click()
                page.locator('[name=evidence-performed_on]').fill('2027-02-01')
                page.locator('[name=evidence-reference]').fill('RUNTS Protocollo 100/2027')
                page.locator('[name=evidence-confirmed]').check()
                page.get_by_role('button', name='Registra il riscontro').click()
                expect(page.locator('#deposit')).to_contain_text('Adempimento esterno attestato')
                self.assertEqual(ETSComplianceEvent.objects.count(), 1)
                page.locator('#deposit .ets-withdraw > summary').click()
                page.locator('#reason-deposit').fill('Riferimento da correggere')
                page.get_by_role('button', name='Ritira l’attestazione e riapri').click()
                expect(page.locator('#deposit .eyebrow')).to_have_text('Da adempiere')
                self.assertEqual(ETSComplianceEvent.objects.count(), 2)
                client.force_login(self.viewer)
                ctx.add_cookies([{'name': settings.SESSION_COOKIE_NAME, 'value': client.cookies[settings.SESSION_COOKIE_NAME].value, 'url': self.live_server_url}])
                page.goto(self.url)
                expect(page.locator('#deposit')).to_be_visible()
                self.assertEqual(page.locator('form[method=post]').count(), 0)
                self.assertFalse(errors)
                ctx.close()
            finally:
                browser.close()
