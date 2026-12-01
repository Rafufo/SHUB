from tempfile import TemporaryDirectory
from unittest.mock import patch

from django.test import SimpleTestCase, TestCase, Client
from django.contrib.auth import get_user_model
from .models import Organization, Membership, AuditEvent


class HealthTests(SimpleTestCase):
    def test_health_does_not_disclose_configuration(self):
        response = self.client.get('/health/')
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.json(), {'service': 'shub', 'status': 'ok'})

    def test_security_headers(self):
        response = self.client.get('/health/')
        self.assertEqual(response['X-Frame-Options'], 'DENY')
        self.assertEqual(response['X-Content-Type-Options'], 'nosniff')


class OrganizationAccessTests(TestCase):
    @classmethod
    def setUpTestData(cls):
        cls.owner = get_user_model().objects.create_user('owner', password='Test-only-Password-42')
        cls.outsider = get_user_model().objects.create_user('outsider', password='Test-only-Password-42')
        cls.org = Organization.objects.create(name='Ente privato')
        Membership.objects.create(user=cls.owner, organization=cls.org, role='owner')

    def setUp(self):
        self.url = f'/api/organizations/{self.org.pk}/'

    def test_anonymous_cannot_read_or_create(self):
        for url in ['/api/session/', '/api/organizations/', self.url]:
            self.assertEqual(self.client.get(url).status_code, 401)
        self.assertEqual(self.client.post('/api/organizations/', {'name': 'A'},
                                         content_type='application/json').status_code, 401)

    def test_outsider_cannot_discover_read_or_modify(self):
        self.client.force_login(self.outsider)
        self.assertEqual(self.client.get('/api/organizations/').json()['organizations'], [])
        self.assertEqual(self.client.get(self.url).status_code, 404)
        self.assertEqual(self.client.patch(self.url, {'name': 'Changed'},
                                          content_type='application/json').status_code, 404)
        self.org.refresh_from_db()
        self.assertEqual(self.org.name, 'Ente privato')

    def test_organization_guide_respects_membership_and_role(self):
        root = f'/organizations/{self.org.pk}/'
        self.assertRedirects(self.client.get(root + 'guida/'), f'/?ente={self.org.pk}')
        self.client.force_login(self.outsider)
        self.assertEqual(self.client.get(root + 'guida/').status_code, 404)
        self.client.force_login(self.owner)
        guide = self.client.get(root + 'guida/')
        self.assertContains(guide, 'Da dove partire')
        self.assertContains(guide, f'href="{root}fatture/#scadenzario"')
        self.assertContains(guide, f'href="{root}adempimenti/sdi/canale/"')
        Membership.objects.filter(user=self.owner, organization=self.org).update(role='viewer')
        self.assertNotContains(self.client.get(root + 'guida/'), f'href="{root}adempimenti/sdi/canale/"')

    def test_superuser_has_no_implicit_tenant_access(self):
        self.outsider.is_superuser = True
        self.outsider.save()
        self.client.force_login(self.outsider)
        self.assertEqual(self.client.get(self.url).status_code, 404)

    def test_unlinked_accounting_is_visible_only_to_active_members(self):
        root = f'/organizations/{self.org.pk}/'
        api = f'/api{root}fatture/'
        with TemporaryDirectory() as directory, patch.dict('os.environ', {'SHUB_ACCOUNTING_CONFIG_DIR': directory}):
            self.client.force_login(self.owner)
            for path in ('fatture/', 'tesoreria/', 'contabilita/', 'soci/'):
                with self.subTest(path=path):
                    page = self.client.get(root + path)
                    self.assertContains(page, 'Registro contabile da collegare')
                    self.assertIn('no-store', page['Cache-Control'])
            response = self.client.get(api)
            self.assertEqual(response.status_code, 409)
            self.assertEqual(response.json()['code'], 'accounting_unlinked')
            Membership.objects.filter(user=self.owner, organization=self.org).update(role='viewer')
            self.assertEqual(self.client.post(api, {}, content_type='application/json').status_code, 403)
            self.client.force_login(self.outsider)
            self.assertEqual(self.client.get(root + 'fatture/').status_code, 404)
            self.assertEqual(self.client.get(api).status_code, 404)

    def test_absent_governance_detail_is_not_a_server_error(self):
        self.client.force_login(self.owner)
        root = f'/organizations/{self.org.pk}/organi/'
        self.assertEqual(self.client.get(root + '0/variazioni/0/').status_code, 404)

    def test_creation_assigns_owner_atomically_and_ignores_supplied_user(self):
        self.client.force_login(self.outsider)
        response = self.client.post('/api/organizations/',
            {'name': ' Nuovo ente ', 'user': self.owner.pk, 'role': 'viewer'}, content_type='application/json')
        self.assertEqual(response.status_code, 201)
        member = Membership.objects.get(organization_id=response.json()['id'])
        self.assertEqual(member.user_id, self.outsider.pk)
        self.assertEqual(member.role, 'owner')
        self.assertEqual(member.organization.name, 'Nuovo ente')
        self.assertTrue(AuditEvent.objects.filter(organization=member.organization,
                                                 action='organization.created').exists())

    def test_revocation_applies_to_existing_session(self):
        self.client.force_login(self.owner)
        self.assertEqual(self.client.get(self.url).status_code, 200)
        Membership.objects.filter(user=self.owner).update(active=False)
        self.assertEqual(self.client.get(self.url).status_code, 404)
        self.assertEqual(self.client.get('/api/organizations/').json()['organizations'], [])

    def test_read_only_and_editor_cannot_rename(self):
        self.client.force_login(self.owner)
        for role in ['viewer', 'editor']:
            Membership.objects.filter(user=self.owner).update(role=role)
            self.assertEqual(self.client.get(self.url).status_code, 200)
            self.assertEqual(self.client.patch(self.url, {'name': 'Forbidden'},
                                              content_type='application/json').status_code, 403)

    def test_owner_can_rename_with_audit(self):
        self.client.force_login(self.owner)
        response = self.client.patch(self.url, {'name': 'Nome aggiornato'}, content_type='application/json')
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.json()['name'], 'Nome aggiornato')
        self.assertEqual(AuditEvent.objects.get().action, 'organization.renamed')

    def test_invalid_payloads_do_not_create_organizations(self):
        self.client.force_login(self.owner)
        for data in ['null', '[]', '{', '{"name": 42}', '{"name":"   "}']:
            self.assertEqual(self.client.post('/api/organizations/', data,
                                             content_type='application/json').status_code, 400)
        self.assertEqual(Organization.objects.count(), 1)


class SessionTests(TestCase):
    def setUp(self):
        self.user = get_user_model().objects.create_user('user', password='Test-only-Password-42')
        self.browser = Client(enforce_csrf_checks=True)
        self.browser.get('/')

    def post(self, path, payload):
        return self.browser.post(path, payload, content_type='application/json',
            HTTP_X_CSRFTOKEN=self.browser.cookies['csrftoken'].value)

    def test_csrf_login_rotation_and_logout(self):
        old_token = self.browser.cookies['csrftoken'].value
        credentials = {'username': 'user', 'password': 'Test-only-Password-42'}
        self.assertEqual(self.browser.post('/api/login/', credentials,
                                          content_type='application/json').status_code, 403)
        self.assertEqual(self.post('/api/login/', credentials).status_code, 200)
        self.assertNotEqual(old_token, self.browser.cookies['csrftoken'].value)
        self.assertEqual(self.browser.get('/api/session/').json()['username'], 'user')
        self.assertEqual(self.browser.post('/api/organizations/', {'name': 'A'},
                                          content_type='application/json').status_code, 403)
        self.assertEqual(self.post('/api/organizations/', {'name': 'A'}).status_code, 201)
        self.assertEqual(self.browser.get('/api/logout/').status_code, 405)
        self.assertEqual(self.post('/api/logout/', {}).status_code, 200)
        self.assertEqual(self.browser.get('/api/session/').status_code, 401)

    def test_bad_credentials_are_throttled(self):
        for _ in range(5):
            self.assertEqual(self.post('/api/login/', {'username': 'user', 'password': 'bad'}).status_code, 401)
        self.assertEqual(self.post('/api/login/', {'username': 'user', 'password': 'bad'}).status_code, 429)

    def test_browser_form_logs_in_and_redirects_to_the_requested_workspace(self):
        org = Organization.objects.create(name='Ente collaudo')
        Membership.objects.create(user=self.user, organization=org, role='owner')
        target = f'/?ente={org.pk}&vista=archive'
        wrong = {'username': 'user', 'password': 'Password-sbagliata',
                 'csrfmiddlewaretoken': self.browser.cookies['csrftoken'].value}
        self.assertEqual(self.browser.post(target, {'username': 'user', 'password': 'bad'}).status_code, 403)
        failed = self.browser.post(target, wrong)
        self.assertContains(failed, 'Credenziali non valide.', status_code=401)
        self.assertNotContains(failed, wrong['password'], status_code=401)
        current = self.browser.post(target, {**wrong, 'password': 'Test-only-Password-42'}, follow=True)
        self.assertRedirects(current, target)
        self.assertContains(current, 'Ente collaudo')
        self.assertNotContains(current, 'id="loginError"')
        self.assertIn('no-store', current['Cache-Control'])

    def test_inactive_user_cannot_login(self):
        self.user.is_active = False
        self.user.save()
        self.assertEqual(self.post('/api/login/',
            {'username': 'user', 'password': 'Test-only-Password-42'}).status_code, 401)
