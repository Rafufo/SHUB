"""Run explicitly: python manage.py test browser_tests (requires Playwright Chromium)."""
import tempfile
from pathlib import Path
from django.contrib.auth import get_user_model
from django.test import override_settings
from django.contrib.staticfiles.testing import StaticLiveServerTestCase
from playwright.sync_api import sync_playwright


class ArchiveBrowserTest(StaticLiveServerTestCase):
    def test_login_create_upload_version_and_download(self):
        get_user_model().objects.create_user('browser-test', password='Browser-test-only-42')
        with tempfile.TemporaryDirectory() as directory, override_settings(PRIVATE_DOCUMENT_ROOT=Path(directory)):
            with sync_playwright() as playwright:
                browser = playwright.chromium.launch(channel='chromium')
                page = browser.new_page()
                errors = []
                page.on('pageerror', lambda error: errors.append(str(error)))
                try:
                    page.goto(self.live_server_url)
                    self.assertEqual(page.locator('.access-title').evaluate(
                        'node => getComputedStyle(node).backgroundColor'), 'rgb(34, 38, 43)')
                    self.assertIn('?v=', page.locator('link[rel="stylesheet"]').get_attribute('href'))
                    page.locator('#username').fill('browser-test')
                    page.locator('#password').fill('Browser-test-only-42')
                    with page.expect_response(lambda response: response.request.method == 'POST' and response.url == self.live_server_url + '/') as sign_in:
                        page.locator('#loginForm button').click()
                    self.assertEqual(sign_in.value.status, 302)
                    page.locator('#name').fill('Ente di collaudo')
                    page.locator('#createForm button').click()
                    page.locator('#openArchive').click()
                    page.locator('#uploadBox summary').click()
                    page.locator('#docTitle').fill('Bilancio di prova')
                    page.locator('#docFile').set_input_files({'name': 'originale.txt', 'mimeType': 'text/plain', 'buffer': b'originale'})
                    page.locator('#uploadForm button').click()
                    page.locator('#versions a').first.wait_for()
                    page.locator('#versionFile').set_input_files({'name': 'revisione.txt', 'mimeType': 'text/plain', 'buffer': b'revisione'})
                    page.locator('#versionForm button').click()
                    page.get_by_role('link', name='revisione.txt').wait_for()
                    self.assertEqual(page.locator('#versions a[href$="/download/"]').count(), 2)
                    self.assertEqual(page.get_by_role('link', name='Analizza versione con IA').count(), 2)
                    with page.expect_download() as pending:
                        page.get_by_role('link', name='originale.txt').click()
                    self.assertEqual(Path(pending.value.path()).read_bytes(), b'originale')
                    page.locator('#newCase').click()
                    page.locator('#caseTitle').fill('Fascicolo di prova')
                    page.locator('#caseForm button').click()
                    page.locator('#itemLabel').fill('Documento contabile')
                    page.locator('#itemForm button').click()
                    page.locator('#caseItems select').select_option(index=1)
                    page.locator('#caseItems input[type=checkbox]').check()
                    page.get_by_role('button', name='Salva collegamento e verifica').click()
                    page.get_by_role('button', name='Invia alla revisione').click()
                    page.get_by_role('button', name='Conferma verifica interna').click()
                    page.get_by_role('button', name='Riapri pratica').wait_for()
                    self.assertEqual(page.locator('#caseStatus').inner_text(), 'Verificata internamente')
                    page.wait_for_function("!document.getElementById('casePanel').inert")
                    with page.expect_download() as exported:
                        page.locator('#exportCase').click()
                    import zipfile, json
                    with zipfile.ZipFile(exported.value.path()) as archive:
                        manifest = json.loads(archive.read('indice.json'))
                        self.assertEqual(manifest['title'], 'Fascicolo di prova')
                        self.assertEqual(len(manifest['documents']), 1)
                    page.locator('[data-view=overview]').click()
                    page.screenshot(path=str(Path(__file__).resolve().parent.parent / '.dev' / 'shub-workspace.png'), full_page=True)
                    page.set_viewport_size({'width': 390, 'height': 844})
                    self.assertTrue(page.evaluate('document.documentElement.scrollWidth <= window.innerWidth'))
                    self.assertFalse(page.locator('#sidebar').is_visible())
                    page.get_by_role('button', name='Apri menu').click()
                    group = page.locator('#sidebar details').filter(has_text='CRM e comunicazione')
                    group.locator('summary').click()
                    self.assertTrue(group.get_by_role('link', name='Social', exact=True).is_visible())
                    self.assertEqual(page.locator('main nav, .shell > header').count(), 0)
                    page.locator('#logout').click()
                    page.locator('#loginForm').wait_for(state='visible')
                    self.assertEqual(errors, [])
                finally:
                    browser.close()
