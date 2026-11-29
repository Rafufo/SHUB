import hashlib
import tempfile
from pathlib import Path
from unittest.mock import patch
from django.contrib.auth import get_user_model
from django.core.files.uploadedfile import SimpleUploadedFile
from django.test import TestCase, override_settings
from .models import Organization, Membership, Document, DocumentVersion


class DocumentTests(TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.override = override_settings(PRIVATE_DOCUMENT_ROOT=Path(self.temp.name))
        self.override.enable()
        self.addCleanup(self.override.disable)
        self.user = get_user_model().objects.create_user('u')
        self.org = Organization.objects.create(name='A')
        self.other = Organization.objects.create(name='B')
        self.member = Membership.objects.create(user=self.user, organization=self.org, role='owner')
        self.client.force_login(self.user)
        self.url = f'/api/organizations/{self.org.pk}/documents/'

    def upload(self, content=b'original', url=None):
        return self.client.post(url or self.url, {'title': 'Bilancio',
            'file': SimpleUploadedFile('bilancio.txt', content)})

    def download_url(self, result):
        return self.url + result['document_id'] + '/versions/' + result['version']['id'] + '/download/'

    def test_round_trip_hash_and_attachment(self):
        response = self.upload()
        self.assertEqual(response.status_code, 201)
        data = response.json()
        self.assertEqual(data['version']['sha256'], hashlib.sha256(b'original').hexdigest())
        response = self.client.get(self.download_url(data))
        self.assertEqual(b''.join(response.streaming_content), b'original')
        self.assertIn('attachment;', response['Content-Disposition'])
        self.assertEqual(response['Cache-Control'], 'private, no-store')

    def test_new_version_preserves_original(self):
        first = self.upload().json()
        detail = self.url + first['document_id'] + '/'
        self.assertEqual(self.upload(b'revised', detail).status_code, 201)
        self.assertEqual(len(self.client.get(detail).json()['versions']), 2)
        response = self.client.get(self.download_url(first))
        self.assertEqual(b''.join(response.streaming_content), b'original')

    def test_cross_tenant_document_and_download_blocked(self):
        data = self.upload().json()
        Membership.objects.create(user=self.user, organization=self.other, role='owner')
        wrong = self.download_url(data).replace(str(self.org.pk), str(self.other.pk))
        self.assertEqual(self.client.get(wrong).status_code, 404)
        other_url = self.url.replace(str(self.org.pk), str(self.other.pk))
        self.assertEqual(self.client.get(other_url).json()['documents'], [])
        self.assertEqual(self.upload(url=other_url+data['document_id']+'/').status_code, 404)
        self.member.active = False
        self.member.save()
        self.assertEqual(self.client.get(self.download_url(data)).status_code, 404)
        self.assertEqual(self.client.get(self.url).status_code, 404)

    def test_viewer_can_download_but_cannot_upload(self):
        data = self.upload().json()
        self.member.role = 'viewer'
        self.member.save()
        self.assertEqual(self.upload().status_code, 403)
        self.assertEqual(self.upload(url=self.url+data['document_id']+'/').status_code, 403)
        response = self.client.get(self.download_url(data))
        self.assertEqual(response.status_code, 200)
        self.assertEqual(b''.join(response.streaming_content), b'original')

    def test_empty_and_oversized_files_rejected(self):
        self.assertEqual(self.upload(b'').status_code, 400)
        with override_settings(DOCUMENT_MAX_BYTES=3):
            self.assertEqual(self.upload(b'1234').status_code, 400)
        self.assertFalse(Document.objects.exists())

    def test_database_failure_removes_saved_file(self):
        with patch('core.documents.DocumentVersion.objects.create', side_effect=RuntimeError('failure')):
            with self.assertRaises(RuntimeError):
                self.upload()
        self.assertFalse(Document.objects.exists())
        self.assertEqual([p for p in Path(self.temp.name).rglob('*') if p.is_file()], [])

    def test_no_public_file_route_and_no_anonymous_download(self):
        data = self.upload().json()
        key = DocumentVersion.objects.get().storage_key
        self.assertEqual(self.client.get('/private/documents/'+key).status_code, 404)
        self.client.logout()
        self.assertEqual(self.client.get(self.download_url(data)).status_code, 401)

    def test_search_is_scoped(self):
        self.upload()
        self.assertEqual(len(self.client.get(self.url+'?q=Bilancio').json()['documents']), 1)
        self.assertEqual(self.client.get(self.url+'?q=unknown').json()['documents'], [])
