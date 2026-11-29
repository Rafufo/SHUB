from django.contrib.auth import get_user_model
from django.test import Client, TestCase, override_settings
from .models import AuditEvent, Membership, Organization
from .team import team_digest, members_of

User = get_user_model()


@override_settings(ROOT_URLCONF='core.team_urls')
class TeamManagement(TestCase):
    def setUp(self):
        self.org = Organization.objects.create(name='Ente team')
        self.other = Organization.objects.create(name='Altro ente')
        self.owner = User.objects.create_user('responsabile', password='Team-test-only-42', email='resp@example.org')
        self.editor = User.objects.create_user('operatore', password='Team-test-only-42', email='op@example.org')
        self.viewer = User.objects.create_user('lettore', password='Team-test-only-42')
        self.candidate = User.objects.create_user('nuovo.collaboratore', password='Team-test-only-42', email='segreto@example.org')
        self.m_owner = Membership.objects.create(organization=self.org, user=self.owner, role='owner')
        self.m_editor = Membership.objects.create(organization=self.org, user=self.editor, role='editor')
        self.m_viewer = Membership.objects.create(organization=self.org, user=self.viewer, role='viewer')
        self.url = f'/organizations/{self.org.pk}/collaboratori/'
        self.client.force_login(self.owner)

    def revision(self):
        return team_digest(members_of(self.org))

    def post(self, action, client=None, **data):
        data.setdefault('revision', self.revision())
        return (client or self.client).post(self.url, dict(action=action, **data))

    def login(self, user):
        client = Client()
        client.force_login(user)
        return client

    def test_anonymous_and_non_members_are_rejected(self):
        self.assertEqual(Client().get(self.url).status_code, 401)
        self.assertEqual(Client().post(self.url, {'action': 'add'}).status_code, 401)
        outsider = User.objects.create_user('esterno', password='Team-test-only-42')
        Membership.objects.create(organization=self.other, user=outsider, role='owner')
        self.assertEqual(self.login(outsider).get(self.url).status_code, 404)
        self.assertEqual(self.post('add', client=self.login(outsider), username='nuovo.collaboratore', role='viewer').status_code, 404)
        self.assertFalse(Membership.objects.filter(organization=self.org, user=self.candidate).exists())

    def test_owner_page_is_private_and_limited(self):
        response = self.client.get(self.url)
        self.assertEqual(response.status_code, 200)
        self.assertIn('no-store', response['Cache-Control'])
        html = response.content.decode()
        for name in ('responsabile', 'operatore', 'lettore'):
            self.assertIn(name, html)
        for hidden in ('nuovo.collaboratore', '@example.org', 'Altro ente'):
            self.assertNotIn(hidden, html)
        self.assertIn('csrfmiddlewaretoken', html)

    def test_editor_and_viewer_read_without_changes(self):
        Membership.objects.filter(pk=self.m_viewer.pk).update(active=False)
        for user in (self.editor,):
            client = self.login(user)
            html = client.get(self.url).content.decode()
            self.assertIn('responsabile', html)
            self.assertNotIn('lettore', html)          # sospesi non visibili a chi non gestisce
            self.assertNotIn('team-add-form', html)
            self.assertNotIn('Storico delle modifiche', html)
            for action, data in (('add', dict(username='nuovo.collaboratore', role='viewer')),
                                 ('role', dict(membership=self.m_owner.pk, role='viewer')),
                                 ('deactivate', dict(membership=self.m_owner.pk, confirmed='on'))):
                self.assertEqual(self.post(action, client=client, **data).status_code, 403)
        self.assertEqual(self.login(self.viewer).get(self.url).status_code, 404)  # appartenenza sospesa
        Membership.objects.filter(pk=self.m_viewer.pk).update(active=True)
        self.assertEqual(self.post('role', client=self.login(self.viewer), membership=self.m_editor.pk, role='owner').status_code, 403)
        self.assertEqual(Membership.objects.get(pk=self.m_editor.pk).role, 'editor')
        self.assertFalse(AuditEvent.objects.exists())

    def test_csrf_is_enforced(self):
        client = Client(enforce_csrf_checks=True)
        client.force_login(self.owner)
        response = client.post(self.url, dict(action='add', username='nuovo.collaboratore', role='viewer', revision=self.revision()))
        self.assertEqual(response.status_code, 403)
        self.assertFalse(Membership.objects.filter(user=self.candidate).exists())

    def test_add_existing_account_by_exact_username(self):
        response = self.post('add', username='nuovo.collaboratore', role='editor')
        self.assertRedirects(response, self.url + '?esito=add', fetch_redirect_response=False)
        member = Membership.objects.get(organization=self.org, user=self.candidate)
        self.assertEqual((member.role, member.active), ('editor', True))
        event = AuditEvent.objects.get(action='team.add')
        self.assertEqual((event.actor, event.target), (self.owner, f'member:{member.pk} user:{self.candidate.pk} ->editor'))
        page = self.client.get(self.url + '?esito=add').content.decode()
        self.assertIn('Account aggiunto al team.', page)
        self.assertIn('Prima', page)
        self.assertEqual(self.post('add', username='nuovo.collaboratore', role='viewer').status_code, 400)
        self.assertEqual(Membership.objects.filter(organization=self.org, user=self.candidate).count(), 1)

    def test_add_never_reveals_or_accepts_unavailable_accounts(self):
        User.objects.create_user('disattivato', password='Team-test-only-42', is_active=False)
        User.objects.create_user('servizio')  # password inutilizzabile
        User.objects.create_user('staff', password='Team-test-only-42', is_staff=True)
        User.objects.create_superuser('admin', password='Team-test-only-42')
        for name in ('inesistente', 'disattivato', 'servizio', 'staff', 'admin', 'NUOVO.COLLABORATORE', 'nuovo'):
            response = self.post('add', username=name, role='viewer')
            self.assertEqual(response.status_code, 400, name)
            self.assertContains(response, 'Nessun account attivo disponibile con questo nome utente.', status_code=400)
        self.assertEqual(Membership.objects.filter(organization=self.org).count(), 3)
        self.assertEqual(self.post('add', username='nuovo.collaboratore', role='padrone').status_code, 400)

    def test_role_change_and_last_owner_protection(self):
        self.assertEqual(self.post('role', membership=self.m_owner.pk, role='editor').status_code, 400)
        self.assertEqual(self.post('deactivate', membership=self.m_owner.pk, confirmed='on').status_code, 400)
        self.assertEqual(Membership.objects.get(pk=self.m_owner.pk).role, 'owner')
        self.assertEqual(self.post('role', membership=self.m_editor.pk, role='owner').status_code, 302)
        # con un secondo responsabile attivo l'autodeclassamento è ammesso
        self.assertEqual(self.post('role', membership=self.m_owner.pk, role='viewer').status_code, 302)
        self.assertEqual(Membership.objects.get(pk=self.m_owner.pk).role, 'viewer')
        self.assertEqual(self.client.post(self.url, dict(action='role', membership=self.m_editor.pk, role='viewer', revision=self.revision())).status_code, 403)
        new_owner = self.login(self.editor)
        self.assertEqual(self.post('role', client=new_owner, membership=self.m_editor.pk, role='editor').status_code, 400)
        self.assertEqual(self.post('role', client=new_owner, membership=self.m_owner.pk, role='viewer').status_code, 400)
        actions = list(AuditEvent.objects.order_by('pk').values_list('action', 'target'))
        self.assertEqual(actions, [('team.role', f'member:{self.m_editor.pk} user:{self.editor.pk} editor>owner'),
                                   ('team.role', f'member:{self.m_owner.pk} user:{self.owner.pk} owner>viewer')])

    def test_inactive_user_cannot_count_or_become_owner(self):
        Membership.objects.filter(pk=self.m_editor.pk).update(role='owner')
        User.objects.filter(pk=self.editor.pk).update(is_active=False)
        # l'altro "responsabile" ha l'account disattivato: non conta
        self.assertEqual(self.post('deactivate', membership=self.m_owner.pk, confirmed='on').status_code, 400)
        self.assertEqual(self.post('role', membership=self.m_owner.pk, role='editor').status_code, 400)
        Membership.objects.filter(pk=self.m_editor.pk).update(role='editor')
        response = self.post('role', membership=self.m_editor.pk, role='owner')
        self.assertContains(response, 'Un account disattivato non può diventare responsabile.', status_code=400)

    def test_deactivate_and_reactivate_keep_history(self):
        self.assertEqual(self.post('deactivate', membership=self.m_viewer.pk).status_code, 400)  # conferma richiesta
        self.assertEqual(self.post('deactivate', membership=self.m_viewer.pk, confirmed='on').status_code, 302)
        self.assertFalse(Membership.objects.get(pk=self.m_viewer.pk).active)
        self.assertEqual(self.post('role', membership=self.m_viewer.pk, role='editor').status_code, 400)
        self.assertEqual(self.post('add', username='lettore', role='viewer').status_code, 400)
        self.assertEqual(self.post('deactivate', membership=self.m_viewer.pk, confirmed='on').status_code, 400)
        self.assertEqual(self.post('reactivate', membership=self.m_viewer.pk, confirmed='on').status_code, 302)
        member = Membership.objects.get(pk=self.m_viewer.pk)
        self.assertEqual((member.active, member.role), (True, 'viewer'))
        User.objects.filter(pk=self.viewer.pk).update(is_active=False)
        Membership.objects.filter(pk=self.m_viewer.pk).update(active=False)
        self.assertEqual(self.post('reactivate', membership=self.m_viewer.pk, confirmed='on').status_code, 400)
        self.assertEqual(list(AuditEvent.objects.order_by('pk').values_list('action', flat=True)), ['team.deactivate', 'team.reactivate'])
        self.assertTrue(User.objects.filter(pk=self.viewer.pk).exists())
        history = self.client.get(self.url).content.decode()
        self.assertIn('Appartenenza riattivata', history)
        self.assertIn('Lo storico non registra motivazioni', history)

    def test_stale_revision_and_cross_organization_targets(self):
        old = self.revision()
        User.objects.filter(pk=self.viewer.pk).update(is_active=False)  # cambia lo stato del team
        response = self.post('role', membership=self.m_editor.pk, role='viewer', revision=old)
        self.assertContains(response, 'Il team è cambiato', status_code=409)
        self.assertEqual(self.post('add', username='nuovo.collaboratore', role='viewer', revision='').status_code, 409)
        foreign = Membership.objects.create(organization=self.other, user=self.candidate, role='owner')
        self.assertEqual(self.post('deactivate', membership=foreign.pk, confirmed='on').status_code, 404)
        self.assertEqual(self.post('role', membership=foreign.pk, role='viewer').status_code, 404)
        self.assertTrue(Membership.objects.get(pk=foreign.pk).active)
        self.assertEqual(self.post('remove', membership=self.m_viewer.pk).status_code, 400)
        self.assertFalse(AuditEvent.objects.exists())

    def test_digest_is_deterministic_and_tracks_state(self):
        first = self.revision()
        self.assertEqual(first, self.revision())
        for change in (dict(role='owner'), dict(active=False)):
            Membership.objects.filter(pk=self.m_viewer.pk).update(**change)
            self.assertNotEqual(first, self.revision())
            Membership.objects.filter(pk=self.m_viewer.pk).update(role='viewer', active=True)
            self.assertEqual(first, self.revision())
