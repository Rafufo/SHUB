"""Browser: gestione team su dati Django temporanei (nessun GAzie)."""
import os
from django.conf import settings
from django.contrib.auth import get_user_model
from django.contrib.staticfiles.testing import StaticLiveServerTestCase
from django.test import Client, override_settings
from playwright.sync_api import sync_playwright, expect
from core.models import AuditEvent, Membership, Organization

SHOTS = os.environ.get('TEAM_SHOTS')


@override_settings(DEBUG=True, ROOT_URLCONF='core.team_urls')
class TeamBrowserJourney(StaticLiveServerTestCase):
    @classmethod
    def setUpClass(cls):
        # Playwright sync gira in un event loop: le verifiche ORM del test restano sincrone e locali al DB di test.
        cls._async_flag = os.environ.get('DJANGO_ALLOW_ASYNC_UNSAFE')
        os.environ['DJANGO_ALLOW_ASYNC_UNSAFE'] = 'true'
        super().setUpClass()

    @classmethod
    def tearDownClass(cls):
        super().tearDownClass()
        if cls._async_flag is None:
            os.environ.pop('DJANGO_ALLOW_ASYNC_UNSAFE', None)
        else:
            os.environ['DJANGO_ALLOW_ASYNC_UNSAFE'] = cls._async_flag

    def setUp(self):
        self.User = get_user_model()

    def scenario(self, tag):
        self.org = Organization.objects.create(name=f'Ente collaboratori {tag}')
        self.owner = self.User.objects.create_user(f'resp.{tag}', password='Team-browser-only-42')
        self.colleague = self.User.objects.create_user(f'collega.{tag}', password='Team-browser-only-42')
        Membership.objects.create(organization=self.org, user=self.owner, role='owner')
        self.url = f'{self.live_server_url}/organizations/{self.org.pk}/collaboratori/'

    def open(self, browser, user, **options):
        client = Client()
        client.force_login(user)
        context = browser.new_context(**options)
        context.add_cookies([{'name': settings.SESSION_COOKIE_NAME, 'value': client.cookies[settings.SESSION_COOKIE_NAME].value,
                              'url': self.live_server_url}])
        page = context.new_page()
        page.goto(self.url)
        return context, page

    def row(self, page, username):
        return page.locator(f'#team-members tr[data-username="{username}"]')

    def journey(self, page, tag):
        expect(page.locator('h1')).to_have_text('Collaboratori e ruoli')
        # ultimo responsabile: il blocco viene mostrato e nulla cambia
        own = self.row(page, self.owner.username)
        own.locator('select[name=role]').select_option('editor')
        own.get_by_role('button', name='Cambia ruolo').click()
        expect(page.locator('#team-error')).to_contain_text('almeno un responsabile attivo')
        self.assertEqual(Membership.objects.get(user=self.owner).role, 'owner')
        # aggiunta dell'account precreato
        page.get_by_text('+ Aggiungi un account esistente', exact=True).click()
        page.locator('#team-add-form [name=username]').fill(self.colleague.username)
        page.locator('#team-add-form [name=role]').select_option('viewer')
        page.get_by_role('button', name='Aggiungi al team').click()
        expect(page.locator('#team-done')).to_have_text('Account aggiunto al team.')
        colleague = self.row(page, self.colleague.username)
        expect(colleague).to_contain_text('Lettore')
        # cambio ruolo
        colleague.locator('select[name=role]').select_option('editor')
        colleague.get_by_role('button', name='Cambia ruolo').click()
        expect(self.row(page, self.colleague.username)).to_contain_text('Operatore')
        if SHOTS:
            page.screenshot(path=f'{SHOTS}/claude-team-{tag}.png', full_page=True)
        # sospensione con conferma obbligatoria
        colleague = self.row(page, self.colleague.username)
        colleague.locator('[name=confirmed]').check()
        colleague.get_by_role('button', name='Sospendi accesso').click()
        expect(self.row(page, self.colleague.username)).to_contain_text('Sospeso')
        colleague = self.row(page, self.colleague.username)
        colleague.locator('[name=confirmed]').check()
        colleague.get_by_role('button', name='Riattiva').click()
        expect(self.row(page, self.colleague.username)).to_contain_text('Attivo')
        expect(page.locator('#team-history')).to_contain_text('Appartenenza riattivata')
        member = Membership.objects.get(organization=self.org, user=self.colleague)
        self.assertEqual((member.role, member.active), ('editor', True))
        self.assertEqual(list(AuditEvent.objects.filter(organization=self.org).order_by('pk').values_list('action', flat=True)),
                         ['team.add', 'team.role', 'team.deactivate', 'team.reactivate'])

    def test_owner_manages_team_desktop_and_mobile(self):
        with sync_playwright() as p:
            browser = p.chromium.launch(channel='chromium')
            try:
                for tag, viewport in (('desktop', {'width': 1440, 'height': 900}), ('mobile', {'width': 390, 'height': 844})):
                    self.scenario(tag)
                    context, page = self.open(browser, self.owner, viewport=viewport)
                    try:
                        self.journey(page, tag)
                    finally:
                        context.close()
                # il collaboratore operatore consulta senza comandi di gestione
                context, page = self.open(browser, self.colleague, viewport={'width': 1440, 'height': 900})
                try:
                    expect(page.locator('#team-members')).to_contain_text(self.owner.username)
                    expect(page.locator('#team-add-form')).to_have_count(0)
                    expect(page.locator('#team-members button')).to_have_count(0)
                    if SHOTS:
                        page.screenshot(path=f'{SHOTS}/claude-team-editor-view.png', full_page=True)
                finally:
                    context.close()
            finally:
                browser.close()
