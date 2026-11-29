"""Browser smoke through staff publishing and the anonymous cultural portal."""
from django.contrib.auth import get_user_model
from django.contrib.staticfiles.testing import StaticLiveServerTestCase
from django.test import override_settings
from playwright.sync_api import expect, sync_playwright

from core.models import Membership, Organization


@override_settings(DEBUG=True)
class VerticalBrowser(StaticLiveServerTestCase):
    def test_cultural_portal_and_separate_public_administration_space(self):
        user=get_user_model().objects.create_user('vertical-browser',password='Only-test-vertical-browser32')
        org=Organization.objects.create(name='Semi Antichi di collaudo')
        Membership.objects.create(organization=org,user=user,role='owner')
        with sync_playwright() as pw:
            browser=pw.chromium.launch(channel='chromium')
            try:
                page=browser.new_page(viewport={'width':1320,'height':900})
                errors=[];page.on('pageerror',lambda error:errors.append(str(error)))
                page.goto(self.live_server_url)
                page.locator('#username').fill(user.username)
                page.locator('#password').fill('Only-test-vertical-browser32')
                page.locator('#loginForm button').click();page.locator('#entities button').click()
                page.locator('#heritageLink').click()
                page.locator('#site_slug').fill('semi-antichi-test')
                page.locator('#site_title').fill('Semi Antichi di collaudo')
                page.locator('#site_introduction').fill('Bibliotheca e Antiquarium')
                page.locator('#site_online').check()
                page.get_by_role('button',name='Salva portale').click()
                page.get_by_text('Nuova scheda',exact=True).click()
                for key,value in [('inventory','B001'),('title','Erbario storico'),('description','Una scheda pubblicata dal laboratorio.'),
                                  ('rights','Licenza verificata'),('transcript','Testo della tappa accessibile')]:
                    page.locator(f'#record_{key}').fill(value)
                page.get_by_role('button',name='Salva scheda').click()
                page.locator('[name=confirmed]').check()
                page.get_by_role('button',name='Prepara edizione per la revisione').click()
                page.locator('[name=confirmed]').check()
                page.get_by_role('button',name='Pubblica l’edizione').click()
                url=page.get_by_role('link',name='Apri la scheda pubblica e l’audioguida').get_attribute('href')
                visitor=browser.new_page(viewport={'width':390,'height':844})
                self.assertEqual(visitor.goto(self.live_server_url+url).status,200)
                expect(visitor.get_by_role('heading',name='Erbario storico')).to_be_visible()
                expect(visitor.get_by_text('Testo della tappa accessibile')).to_be_visible()
                self.assertTrue(visitor.evaluate('document.documentElement.scrollWidth<=innerWidth+1'))
                path=f'/pa/{org.pk}/incarichi/'
                self.assertEqual(visitor.goto(self.live_server_url+path).status,401)
                self.assertEqual(page.goto(self.live_server_url+path).status,200)
                expect(page.get_by_role('heading',name='Incarichi e trasparenza PA')).to_be_visible()
                self.assertEqual(errors,[])
            finally:
                browser.close()
