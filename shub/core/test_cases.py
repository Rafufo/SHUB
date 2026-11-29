from django.contrib.auth import get_user_model
from django.test import TestCase
from .models import Organization, Membership, Document, DocumentVersion, Case, CaseItem


class CaseTests(TestCase):
    def setUp(self):
        self.user = get_user_model().objects.create_user('case-user')
        self.org = Organization.objects.create(name='A')
        self.other = Organization.objects.create(name='B')
        self.member = Membership.objects.create(user=self.user, organization=self.org, role='owner')
        self.case = Case.objects.create(organization=self.org, title='Fascicolo')
        self.item = CaseItem.objects.create(case=self.case, label='Bilancio')
        doc = Document.objects.create(organization=self.org, title='Bilancio')
        self.version = DocumentVersion.objects.create(document=doc, original_name='b.txt',
            storage_key='test-only', sha256='a'*64, size=5, uploaded_by=self.user)
        self.url = f'/api/organizations/{self.org.id}/cases/{self.case.id}/'
        self.client.force_login(self.user)

    def action(self, action, **kwargs):
        return self.client.post(self.url, {'action': action, **kwargs}, content_type='application/json')

    def attach(self):
        return self.action('update_item', item_id=self.item.id, version_id=str(self.version.id), checked=True)

    def test_review_approval_lock_and_reopen(self):
        self.assertEqual(self.action('review').status_code, 409)
        self.assertEqual(self.attach().status_code, 200)
        self.assertEqual(self.action('approve').status_code, 409)
        self.assertEqual(self.action('review').json()['status'], 'review')
        self.assertEqual(self.action('approve').json()['status'], 'approved')
        self.assertEqual(self.attach().status_code, 409)
        self.assertEqual(self.action('reopen').json()['status'], 'draft')

    def test_cross_tenant_version_rejected(self):
        self.version.document.organization = self.other
        self.version.document.save()
        self.assertEqual(self.attach().status_code, 404)

    def test_cross_tenant_case_rejected(self):
        Membership.objects.create(user=self.user, organization=self.other, role='owner')
        self.assertEqual(self.client.get(self.url.replace(str(self.org.id), str(self.other.id))).status_code, 404)
        self.member.active = False
        self.member.save()
        self.assertEqual(self.client.get(self.url).status_code, 404)

    def test_editor_cannot_approve_and_viewer_cannot_edit(self):
        self.attach()
        self.action('review')
        self.member.role = 'editor'
        self.member.save()
        self.assertEqual(self.action('approve').status_code, 403)
        self.member.role = 'viewer'
        self.member.save()
        self.assertEqual(self.attach().status_code, 403)

    def test_edit_resets_review_and_keeps_specific_version(self):
        self.attach()
        self.action('review')
        self.assertEqual(self.action('add_item', label='Verbale').json()['status'], 'draft')
        self.item.refresh_from_db()
        self.assertEqual(self.item.version_id, self.version.id)

    def test_invalid_ids_and_unchecked_document(self):
        self.assertEqual(self.action('update_item', item_id='invalid').status_code, 400)
        self.assertEqual(self.action('update_item', item_id=self.item.id, version_id='invalid').status_code, 400)
        self.action('update_item', item_id=self.item.id, version_id=str(self.version.id), checked=False)
        self.assertEqual(self.action('review').status_code, 409)

    def test_remove_preserves_archive_and_resets_review(self):
        self.attach()
        self.action('review')
        result = self.action('remove_item', item_id=self.item.id)
        self.assertEqual(result.json()['status'], 'draft')
        self.assertEqual(result.json()['items'], [])
        self.assertTrue(DocumentVersion.objects.filter(pk=self.version.id).exists())

    def test_rename_and_history(self):
        result = self.action('rename', title='Bilancio 2025')
        self.assertEqual(result.json()['title'], 'Bilancio 2025')
        self.assertEqual(result.json()['history'][0]['action'], 'case.rename')
        self.assertEqual(self.action('rename', title=' ').status_code, 400)
