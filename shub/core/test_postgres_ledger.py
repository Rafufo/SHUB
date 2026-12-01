from unittest import skipUnless
from unittest.mock import patch

from django.contrib.auth import get_user_model
from django.db import connection
from django.test import TestCase
from django.urls import reverse

from .models import AccountingBook, Membership, Organization


@skipUnless(connection.vendor == 'postgresql', 'Il registro condiviso usa PostgreSQL.')
class SharedLedgerTests(TestCase):
    def test_owner_activates_once_in_the_same_database(self):
        owner = get_user_model().objects.create_user('titolare-registro')
        outsider = get_user_model().objects.create_user('esterno-registro')
        org = Organization.objects.create(name='Ente collaudo')
        Membership.objects.create(organization=org, user=owner, role='owner')
        activate = reverse('finance-activate', args=[org.pk])
        ledger = reverse('ledger', args=[org.pk])
        identity = {'name': org.name, 'tax': '00000000000', 'vat': ''}

        with patch.dict('os.environ', {'SHUB_LEDGER_USER':'restricted', 'SHUB_LEDGER_PASSWORD':'unused'}):
            self.client.force_login(outsider)
            self.assertEqual(self.client.post(activate, identity).status_code, 404)
            self.client.force_login(owner)
            self.assertContains(self.client.get(reverse('finance-workspace', args=[org.pk])), 'Attiva contabilità')
            self.assertEqual(self.client.post(activate, {**identity, 'tax':'errato'}).status_code, 400)
            self.assertFalse(AccountingBook.objects.filter(pk=org.pk).exists())
            self.assertEqual(self.client.post(activate, identity).url, ledger)
            self.assertEqual(self.client.post(activate, {**identity, 'name':'Sostituzione'}).status_code, 302)
        self.assertEqual(AccountingBook.objects.get(pk=org.pk).name, org.name)
        with connection.cursor() as cursor:
            cursor.execute("SELECT set_config('shub.organization', %s, true)", [str(org.pk)])
            cursor.execute('SELECT ragso1, codfis, pariva FROM shub_ledger.gaz_aziend WHERE organization_id=%s', [org.pk])
            self.assertEqual(cursor.fetchall(), [(org.name, '00000000000', '')])
            cursor.execute('SELECT count(*) FROM shub_ledger.gaz_001clfoco WHERE organization_id=%s', [org.pk])
            self.assertGreater(cursor.fetchone()[0], 100)
