import hashlib
import io
import json
import tempfile
import zipfile
from pathlib import Path
from django.test import TestCase, override_settings
from django.contrib.auth import get_user_model
from .models import Organization, Membership, Document, DocumentVersion, Case, CaseItem, AuditEvent


class ExportTests(TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        override = override_settings(PRIVATE_DOCUMENT_ROOT=Path(self.temp.name))
        override.enable()
        self.addCleanup(override.disable)
        self.user = get_user_model().objects.create_user('export-user')
        self.org = Organization.objects.create(name='Ente')
        self.member = Membership.objects.create(organization=self.org, user=self.user, role='owner')
        self.case = Case.objects.create(organization=self.org, title='Bilancio', status='approved')
        doc = Document.objects.create(organization=self.org, title='Originale')
        self.file = Path(self.temp.name)/'original'
        self.file.write_bytes(b'original-content')
        version = DocumentVersion.objects.create(document=doc, original_name='../../original.txt', storage_key='original',
            size=16, sha256=hashlib.sha256(b'original-content').hexdigest(), uploaded_by=self.user)
        CaseItem.objects.create(case=self.case, label='Bilancio', version=version, checked=True)
        self.url = f'/api/organizations/{self.org.id}/cases/{self.case.id}/export/'
        self.client.force_login(self.user)

    def test_package_contains_exact_bytes_and_safe_paths(self):
        response = self.client.post(self.url)
        self.assertEqual(response.status_code, 200)
        raw = b''.join(response.streaming_content)
        with zipfile.ZipFile(io.BytesIO(raw)) as archive:
            manifest = json.loads(archive.read('indice.json'))
            entry = manifest['documents'][0]
            self.assertNotIn('..', entry['path'])
            self.assertEqual(archive.read(entry['path']), b'original-content')
        self.assertTrue(AuditEvent.objects.filter(action='case.exported').exists())

    def test_missing_or_modified_original_blocks_export(self):
        self.file.write_bytes(b'tampered')
        self.assertEqual(self.client.post(self.url).status_code, 409)
        self.file.unlink()
        self.assertEqual(self.client.post(self.url).status_code, 409)
        self.assertFalse(AuditEvent.objects.filter(action='case.exported').exists())

    def test_draft_and_revoked_access_blocked(self):
        self.case.status = 'draft'
        self.case.save()
        self.assertEqual(self.client.post(self.url).status_code, 409)
        self.member.active = False
        self.member.save()
        self.assertEqual(self.client.post(self.url).status_code, 404)

    def test_export_is_not_a_get_side_effect(self):
        self.assertEqual(self.client.get(self.url).status_code, 405)
