import json
from datetime import datetime, timedelta, timezone as utc
from io import StringIO
from unittest.mock import patch

from django.contrib.auth import get_user_model
from django.core.management import call_command
from django.test import TestCase
from django.utils import timezone

from .annual_projection import fingerprint
from .audience_models import AudienceJob, Opportunity, SocialAccount, SocialPost
from .audience_research import FUNDING_FILTER_VERSION, candidate, discover, sedia_calls
from .connector_sources import ConnectorHTTPError
from .models import Contact, Membership, Organization


class AudienceFlows(TestCase):
    def setUp(self):
        self.org=Organization.objects.create(name='Fondazione prova')
        self.owner=get_user_model().objects.create_user('responsabile')
        self.member=Membership.objects.create(organization=self.org,user=self.owner,role='owner')
        self.client.force_login(self.owner)
        self.crm=f'/organizations/{self.org.pk}/crm/'

    def worker(self):
        call_command('culture_worker',stdout=StringIO())

    @patch('core.audience_research.exchange')
    @patch('core.audience_research.timezone.now',return_value=datetime(2030,4,15,12,tzinfo=utc.utc))
    def test_sedia_filters_closed_future_and_elapsed_cutoffs(self,now,exchange):
        def row(identifier,deadline,*,status='31094502',start='2030-04-01T08:00:00Z'):
            return {'metadata':{'type':[1],'status':[status],'identifier':[identifier],'title':['Musei'],
                'deadlineDate':[deadline],'startDate':[start]}}
        data=[row('accepted','2030-04-15T13:00:00Z'),row('elapsed','2030-04-15T07:00:00Z'),
            row('old','2030-03-12'),row('closed','2030-05-15',status='31094503'),
            row('future','2030-05-15',start='2030-04-16T08:00:00Z')]
        exchange.return_value=json.dumps({'results':data}).encode(),{}
        rows=sedia_calls('musei')
        self.assertEqual(len(rows),1)
        self.assertEqual(rows[0]['deadline'],'2030-04-15')
        self.assertTrue(rows[0]['verified'])
        self.assertTrue(rows[0]['url'].endswith('/accepted'))
        self.assertEqual(exchange.call_args.args[0],'api.tech.ec.europa.eu')

    @patch.dict('os.environ', {'SHUB_BRAVE_SEARCH_KEY': ''})
    @patch('core.audience_research.agent_config', return_value=('local', 'model', ''))
    @patch('core.audience_research.model_chat')
    @patch('core.audience_research.sedia_calls')
    @patch('core.audience_research.exchange')
    @patch('core.audience_research.timezone.now', return_value=datetime(2030, 4, 15, 12, tzinfo=utc.utc))
    def test_funding_checks_topic_region_and_deadline_before_ai(self, now, exchange, sedia, model, config):
        sedia.return_value = [
            candidate('Biomarcatori digitali', 'https://ec.europa.eu/salute', 'Malattie croniche',
                      'UE', deadline=now.return_value.date(), verified=True),
            candidate('Digitalizzazione del patrimonio culturale in Puglia', 'https://ec.europa.eu/puglia',
                      'Progetti per le biblioteche pugliesi', 'UE', deadline=now.return_value.date(), verified=True),
        ]

        def card(path, title, summary, deadline, status='aperto'):
            return (f'<div class="bd-card"><span class="bd-badge {status}">{status}</span>'
                    f'<h3><a href="/{path}">{title}</a></h3><p class="bd-sintesi">{summary}</p>'
                    f'<div class="bd-scad urgent">Scade il {deadline}</div></div>')

        title = 'Contributi per digitalizzare il patrimonio culturale'
        exchange.return_value = (''.join([
            card('giusto', title, 'Fondi per la digitalizzazione delle collezioni', '17/04/2030'),
            card('scaduto', title, 'Fondi per le biblioteche', '15/04/2030 (ore 10:00)'),
            card('futuro', title, 'Fondi per le biblioteche', '25/04/2030', status='in-arrivo'),
            card('mostre', 'Contributi per il patrimonio culturale', 'Mostre in presenza', '17/04/2030'),
        ]).encode(), {})
        params = {'topic': 'digitalizzazione patrimonio culturale', 'territory': 'Regione Campania'}

        model.side_effect = ValueError('Servizio IA non disponibile')
        fallback = discover('funding', params)
        self.assertEqual([row['title'] for row in fallback['rows']], [title])
        self.assertFalse(fallback['rows'][0]['verified'])
        self.assertEqual(fallback['rows'][0]['deadline'], '2030-04-17')
        self.assertEqual([row['titolo'] for row in model.call_args.args[2]['fonti']], [title])
        self.assertEqual(fallback['funding_filter'], FUNDING_FILTER_VERSION)

        model.side_effect = None
        model.return_value = {'matches': []}
        self.assertEqual(discover('funding', params)['rows'], [])

    def test_legacy_funding_rows_cannot_be_saved_and_search_can_rerun(self):
        stale = candidate('Bando obsoleto', 'https://ec.europa.eu/old', 'Vecchia ricerca', 'UE')
        job = AudienceJob.objects.create(organization=self.org, author=self.owner, kind='funding',
            status='done', result={'rows': [stale]}, parameters={'topic': 'Musei', 'territory': 'Campania'})
        url = self.crm + f'ricerca/{job.pk}/'
        self.assertNotContains(self.client.get(url), stale['title'])
        self.assertEqual(self.client.post(url, {'action': 'save', 'key': stale['key']}).status_code, 400)
        self.assertRedirects(self.client.post(url, {'action': 'rerun'}), url)
        job.refresh_from_db()
        self.assertEqual((job.status, job.result, job.parameters['territory']), ('queued', {}, 'Campania'))

    @patch('core.audience_jobs.discover')
    def test_research_to_agenda_and_crm_contact_with_tenant_isolation(self,discover):
        due=timezone.localdate()+timedelta(days=10)
        funding=candidate('Musei 2030','https://ec.europa.eu/test','Sostegno','UE',deadline=due,verified=True)
        lead=candidate('Fondazione del Museo','https://example.org/fondazione','Ente','Fonte')
        discover.side_effect=[{'rows':[funding],'notes':[],'funding_filter':FUNDING_FILTER_VERSION},
                              {'rows':[lead],'notes':[]}]

        def save(kind,hit):
            root=self.crm+'ricerca/'
            response=self.client.post(root,{'action':'search','kind':kind,'topic':'Musei','confirmed':'on'})
            self.assertEqual(response.status_code,302)
            self.worker()
            self.assertContains(self.client.get(response.url),hit['title'])
            invalid=self.client.post(response.url,{'action':'save','key':'provenienza-errata'})
            self.assertEqual(invalid.status_code,400)
            saved=self.client.post(response.url,{'action':'save','key':hit['key']})
            self.assertEqual(saved.status_code,302)
            repeat=self.client.post(response.url,{'action':'save','key':hit['key']})
            self.assertEqual(repeat.url,saved.url)
            return saved.url

        save('funding',funding)
        item=Opportunity.objects.get(kind='funding')
        self.assertEqual(item.deadline,due)
        self.assertIsNotNone(item.verified_at)
        self.assertContains(self.client.get(self.crm.replace('crm/','agenda/')),'Musei 2030')
        url=save('leads',lead)
        other=Organization.objects.create(name='Altro ente')
        Membership.objects.create(organization=other,user=self.owner,role='owner')
        self.assertEqual(self.client.get(url.replace(str(self.org.pk),str(other.pk))).status_code,404)
        self.assertEqual(self.client.post(url,{'action':'adopt','stage':'review','due':due.isoformat()}).status_code,302)
        contact=Contact.objects.get(organization=self.org)
        self.assertEqual((contact.kind,contact.name),('entity',lead['title']))
        self.assertEqual(Opportunity.objects.get(kind='leads').contact,contact)

    def make_post(self,network):
        root=self.crm+'social/'
        response=self.client.post(root,{'action':'account','network':network,'remote_id':'123',
            'title':'Museo','confirmed':'on'})
        self.assertEqual(response.status_code,302)
        account=SocialAccount.objects.get(network=network)
        values={'image':'https://example.org/museo.jpg','alternative':'Foto della sede'} if network=='instagram' else {
            'link':'https://example.org/eventi'}
        response=self.client.post(root,{'action':'draft','account':account.pk,'message':'Visita al museo',**values})
        self.assertEqual(response.status_code,302)
        return SocialPost.objects.get(account=account),response.url

    @patch('core.audience_views.token_config')
    @patch('core.audience_social.token_config')
    @patch('core.audience_social.graph')
    def test_instagram_preserves_the_container_until_ready(self,graph,*_):
        post,url=self.make_post('instagram')
        self.assertEqual(self.client.post(url,{'action':'publish','revision':fingerprint(post.updated),
            'confirmed':'on'}).status_code,302)
        graph.side_effect=[{'id':'104'},{'status_code':'IN_PROGRESS'},{'status_code':'FINISHED'},{'id':'105'}]
        self.worker()
        post.refresh_from_db()
        self.assertEqual((post.state,post.container),('queued','104'))
        SocialPost.objects.filter(pk=post.pk).update(due=timezone.now())
        self.worker()
        self.worker()
        post.refresh_from_db()
        self.assertEqual((post.state,post.remote_id),('published','105'))
        self.assertEqual([call.args[1] for call in graph.call_args_list],['123/media','104','104','123/media_publish'])
        self.assertEqual(graph.call_args.kwargs['data']['creation_id'],'104')

    @patch('core.audience_views.token_config')
    @patch('core.audience_views.published_posts')
    @patch('core.audience_social.token_config')
    @patch('core.audience_social.graph')
    def test_facebook_rejection_can_retry_but_uncertain_send_requires_reconciliation(self,graph,_,history,view_config):
        post,url=self.make_post('facebook')
        self.member.role='editor'
        self.member.save(update_fields=['role'])
        confirm={'action':'publish','revision':fingerprint(post.updated),'confirmed':'on'}
        self.assertEqual(self.client.post(url,confirm).status_code,403)
        self.member.role='owner'
        self.member.save(update_fields=['role'])
        self.assertEqual(self.client.post(url,confirm).status_code,302)
        graph.side_effect=[ConnectorHTTPError(403,'Accesso rifiutato'),ValueError('Risposta interrotta')]
        self.worker()
        post.refresh_from_db()
        self.assertEqual(post.state,'failed')
        self.assertEqual(self.client.post(url,{**confirm,'revision':fingerprint(post.updated)}).status_code,302)
        self.worker()
        self.worker()
        post.refresh_from_db()
        self.assertEqual(post.state,'unknown')
        self.assertEqual(self.client.post(url,{**confirm,'revision':fingerprint(post.updated)}).status_code,400)
        history.return_value=[{'id':'123_250','message':post.message}]
        self.assertEqual(self.client.post(url,{'action':'reconcile','revision':fingerprint(post.updated),
            'remote':'123_250'}).status_code,302)
        post.refresh_from_db()
        self.assertEqual((post.state,post.remote_id),('published','123_250'))
        self.assertEqual(graph.call_count,2)

    @patch('core.audience_social.token_config')
    @patch('core.audience_social.graph')
    @patch('core.audience_social.agent_config',return_value=('local','model',''))
    @patch('core.audience_social.model_chat')
    def test_metrics_compare_same_post_and_model_uses_only_measured_baselines(self,model,config,graph,token):
        account=SocialAccount.objects.create(organization=self.org,network='instagram',title='Museo',remote_id='123')
        root=self.crm+'social/'
        data={'action':'metrics','account':account.pk,'goal':'Più commenti','limit':4,'analyze':'on','confirmed':'on'}

        def media(likes):
            return {'data':[{'id':'104','caption':'Mostra','permalink':'https://example.org/post','like_count':likes,'comments_count':2}]}

        comments={'data':[{'text':'La mostra è ottima. Contatto: test@example.org'}, {'text':'Indicazioni incomplete'}]}
        graph.side_effect=[media(7),comments,media(9),comments]
        model.return_value={'classifications':{'C1':{'tone':'positive','theme':'Mostra'},
            'C9':{'tone':'neutral','theme':'Estraneo'},'C2':{'tone':'negative','theme':'Informazioni'}},
            'experiments':[{'source':'P1','action':'Aggiungi indicazioni','hypothesis':'Più commenti','metric':'comments','days':7},
                {'source':'P1','action':'Aggiungi orari','hypothesis':'Più condivisioni','metric':'shares','days':7}]}
        with patch('core.audience_views.token_config'):
            for _ in range(2):
                response=self.client.post(root,data)
                self.assertEqual(response.status_code,302)
                self.worker()
        result=AudienceJob.objects.latest('created').result
        self.assertEqual(result['sample'],2)
        self.assertEqual(result['analyzed'],2)
        self.assertEqual(result['comparison'][0]['delta'],2)
        self.assertEqual(result['totals']['shares']['observed'],0)
        self.assertEqual([item['baseline'] for item in result['experiments']],[2])
        self.assertNotIn('test@example.org',str(model.call_args.args[2]))
        self.assertNotIn('Indicazioni incomplete',str(result))
        self.assertContains(self.client.get(response.url),'Aggiungi indicazioni')
