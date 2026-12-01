"""Run explicitly: python manage.py test browser_tests (requires Playwright Chromium)."""
import tempfile
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from urllib.parse import parse_qs
from django.contrib.auth import get_user_model
from django.test import override_settings
from django.contrib.staticfiles.testing import StaticLiveServerTestCase
from playwright.sync_api import expect, sync_playwright

from core.audience_models import AudienceJob
from core.audience_research import FUNDING_FILTER_VERSION
from core.models import Document, DocumentReading, DocumentVersion, Membership, Organization


class JobProgressBrowserTest(StaticLiveServerTestCase):
    def test_submit_wait_and_job_results_update_without_reloading(self):
        user = get_user_model().objects.create_user('attesa-test', password='Browser-test-only-42')
        org = Organization.objects.create(name='Ente di collaudo')
        Membership.objects.create(organization=org, user=user, role='owner')
        document = Document.objects.create(title='Documento di prova', organization=org)
        version = DocumentVersion.objects.create(
            document=document, original_name='prova.pdf', storage_key='prova.pdf',
            sha256='a' * 64, size=1, uploaded_by=user,
        )
        reading = DocumentReading.objects.create(version=version, author=user, profile='archive')
        research = f'{self.live_server_url}/organizations/{org.pk}/crm/ricerca/'
        reading_url = f'{self.live_server_url}/organizations/{org.pk}/lettura-pdf/{version.pk}/'

        with ThreadPoolExecutor(max_workers=1) as database, sync_playwright() as playwright:
            browser = playwright.chromium.launch(channel='chromium')
            try:
                page = browser.new_page(reduced_motion='reduce')
                errors = []
                submits = []
                page.on('pageerror', lambda error: errors.append(str(error)))
                page.on('console', lambda message: submits.append(message.text) if message.text.startswith('wait:') else None)
                page.goto(self.live_server_url)
                page.locator('#username').fill(user.username)
                page.locator('#password').fill('Browser-test-only-42')
                page.locator('#loginForm button').click()
                page.goto(research)
                page.locator('#id_topic').fill('Biblioteche')
                page.locator('#id_confirmed').check()

                page.evaluate("""() => document.addEventListener('submit', event => {
                    console.log('wait:' + event.target.getAttribute('aria-busy') + ':' +
                        event.target.nextElementSibling?.textContent);
                })""")
                with page.expect_response(lambda response: response.request.method == 'POST' and response.url == research) as post:
                    page.get_by_role('button', name='Avvia ricerca').click()
                self.assertEqual(post.value.status, 302)
                self.assertEqual(parse_qs(post.value.request.post_data)['action'], ['search'])
                job = database.submit(AudienceJob.objects.get, organization=org).result()
                update_job = AudienceJob.objects.filter(pk=job.pk).update
                region = page.locator(f'#research-{job.pk}')
                expect(region).to_have_attribute('data-job-state', 'queued')
                self.assertEqual(submits, ['wait:true:Avvio della ricerca…'])
                status = region.get_by_role('status').filter(has_text='Ricerca delle opportunità')
                expect(status).to_have_text('Ricerca delle opportunità · in coda…')
                self.assertEqual(status.evaluate("node => getComputedStyle(node, '::before').animationName"), 'none')
                page.evaluate('window.progressMarker = true')
                database.submit(update_job, status='running').result()
                expect(region).to_have_attribute('data-job-state', 'running', timeout=10000)
                database.submit(update_job, status='failed', error='Sorgente temporaneamente indisponibile.').result()
                expect(region.get_by_role('alert')).to_have_text('Sorgente temporaneamente indisponibile.', timeout=10000)
                expect(region.get_by_role('button', name='Riprova')).to_be_visible()
                self.assertTrue(page.evaluate('window.progressMarker'))
                region.get_by_role('button', name='Riprova').click()
                expect(region).to_have_attribute('data-job-state', 'queued')
                database.submit(update_job, status='done', result={
                    'funding_filter': FUNDING_FILTER_VERSION, 'rows': [], 'notes': [],
                }).result()
                expect(region.get_by_text('Nessun bando aperto corrispondente', exact=False)).to_be_visible(timeout=10000)
                expect(region.get_by_role('status').filter(has_text='Completata')).to_have_count(1)

                page.goto(reading_url)
                reading_region = page.locator(f'#reading-{reading.pk}')
                expect(reading_region).to_have_attribute('data-job-state', 'queued')
                database.submit(DocumentReading.objects.filter(pk=reading.pk).update,
                    status='failed', error='Scansione non leggibile.',
                ).result()
                expect(reading_region.get_by_role('alert')).to_have_text('Scansione non leggibile.', timeout=10000)
                expect(reading_region.get_by_role('button', name='Aggiorna lettura PDF')).to_be_visible()
                self.assertEqual(errors, [])
            finally:
                browser.close()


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
