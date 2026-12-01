import json
from urllib.parse import parse_qs, urlsplit
from unittest.mock import patch

from django.contrib.auth import get_user_model
from django.test import TestCase
from django.urls import reverse

from .audience_models import AudienceJob, SocialAccount
from .audience_social import token_config
from .meta_connection import meta_catalog
from .models import Membership, Organization


class MetaConnectionTests(TestCase):
    def setUp(self):
        self.org=Organization.objects.create(name='Ente di prova')
        self.other=Organization.objects.create(name='Altro ente')
        self.user=get_user_model().objects.create_user('responsabile-meta')
        self.membership=Membership.objects.create(organization=self.org,user=self.user,role='owner')
        Membership.objects.create(organization=self.other,user=self.user,role='owner')
        self.client.force_login(self.user)
        self.root=reverse('audience-social',args=[self.org.pk])

    @patch.dict('os.environ',{'SHUB_META_APP_ID':'123456789','SHUB_META_APP_SECRET':'a'*32,
                              'SHUB_META_REDIRECT_URI':'https://testserver/connettori/meta/ritorno/'})
    def test_owner_authorizes_and_selects_profiles_without_exposing_credentials(self):
        response=self.client.post(reverse('meta-start',args=[self.org.pk]),secure=True)
        target=urlsplit(response.url)
        self.assertEqual(target.hostname,'www.facebook.com')
        state=parse_qs(target.query)['state'][0]
        callback=reverse('meta-callback')
        self.assertEqual(self.client.get(callback,{'state':'diverso','code':'codice'},secure=True).status_code,403)
        token='demo-page-token-123456'
        replies=[{'access_token':'demo-short-token-123456'},{'access_token':'demo-long-token-123456'},
            {'data':[{'id':'120','name':'Pagina Museo','access_token':token,
                      'instagram_business_account':{'id':'450','username':'museo_ig'}}]},
            {'data': {'app_id': '123456789', 'is_valid': True, 'granular_scopes': [
                {'scope': 'pages_show_list', 'target_ids': ['120']},
            ]}}]
        with patch('core.meta_connection.exchange',side_effect=[(json.dumps(x).encode(),{}) for x in replies]) as exchange:
            response=self.client.get(callback,{'state':state,'code':'codice'},secure=True)
        self.assertRedirects(response,reverse('meta-select',args=[self.org.pk]),fetch_redirect_response=False)
        self.assertEqual(exchange.call_count,4)
        self.assertEqual(exchange.call_args_list[2].args[3],'Bearer demo-long-token-123456')
        self.assertEqual(self.client.get(callback,{'state':state,'code':'codice'},secure=True).status_code,403)
        page=self.client.get(response.url,secure=True)
        self.assertContains(page,'Pagina Museo')
        self.assertContains(page,'museo_ig')
        self.assertNotContains(page,token)
        self.assertEqual(self.client.post(reverse('meta-connect',args=[self.other.pk]),
            {'profile':'facebook:120'},secure=True).status_code,302)
        self.assertEqual(self.client.post(reverse('meta-connect',args=[self.org.pk]),
            {'profile':'facebook:123'},secure=True).status_code,400)
        current=SocialAccount.objects.create(organization=self.org,network='facebook',remote_id='120',title='Prima')
        self.assertEqual(self.client.post(reverse('meta-connect',args=[self.org.pk]),
            {'profile':['facebook:120','instagram:450']},secure=True).status_code,302)
        current.refresh_from_db()
        self.assertNotIn(token,current.meta_access)
        self.assertEqual(token_config(current)[:3],('graph.facebook.com','v27.0',token))
        linked=SocialAccount.objects.get(network='instagram')
        self.assertEqual(token_config(linked)[0],'graph.facebook.com')
        self.assertEqual(SocialAccount.objects.count(),2)

    @patch('core.meta_connection.exchange')
    def test_page_listing_includes_missing_pages_from_explicit_grants(self, exchange):
        app = ('123456789', 'a' * 32, 'v27.0', 'https://testserver/connettori/meta/ritorno/')
        replies = [
            {'access_token': 'demo-short-token-123456'},
            {'access_token': 'demo-long-token-123456'},
            {'data': [{'id': '130', 'name': 'Pagina già elencata', 'access_token': 'demo-page-token-130'}]},
            {'data': {'app_id': app[0], 'is_valid': True, 'granular_scopes': [
                {'scope': 'pages_show_list', 'target_ids': [120, '120', '130', 'not-an-id']},
                {'scope': 'instagram_basic', 'target_ids': ['450']},
            ]}},
            {'id': '120', 'name': 'Pagina Museo', 'access_token': 'demo-page-token-123456',
             'instagram_business_account': {'id': '450', 'username': 'museo_ig'}},
        ]
        exchange.side_effect = [(json.dumps(reply).encode(), {}) for reply in replies]

        profiles = meta_catalog(app, 'codice', self.org)

        self.assertEqual(set(profiles), {'facebook:120', 'facebook:130', 'instagram:450'})
        paths = [call.args[1] for call in exchange.call_args_list]
        self.assertEqual(paths[3:], ['/v27.0/debug_token', '/v27.0/120'])
        self.assertNotIn('demo-page-token-123456', profiles['facebook:120']['access'])

    @patch.dict('os.environ',{'SHUB_META_APP_ID':'','SHUB_META_GRAPH_VERSION':'v27.0'})
    def test_reports_guide_existing_accounts_to_connect_without_exposing_token_settings(self):
        account=SocialAccount.objects.create(organization=self.org,network='facebook',remote_id='120',title='Museo')
        report=AudienceJob.objects.create(organization=self.org,author=self.user,kind='metrics',account=account,
            status='failed',error='Configura un token Meta valido e la versione Graph nel servizio SHUB.')
        page=self.client.get(self.root)
        self.assertContains(page,'richiede l’attivazione di Meta')
        self.assertNotContains(page,'SHUB_SOCIAL_')
        page=self.client.get(reverse('audience-social-job',args=[self.org.pk,report.pk]))
        self.assertContains(page,'Collega il profilo dalla sezione Social')
        self.assertNotContains(page,'Configura un token Meta')
        self.membership.role='editor'
        self.membership.save(update_fields=['role'])
        self.assertEqual(self.client.post(reverse('meta-start',args=[self.org.pk])).status_code,403)
