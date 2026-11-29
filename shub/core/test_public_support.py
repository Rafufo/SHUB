from datetime import date,datetime,timezone
from decimal import Decimal
from unittest.mock import patch

from django.contrib.auth import get_user_model
from django.test import TestCase, Client

from .models import Membership, Organization, PublicBenefit, PublicDisclosure, FiveMilleGrant, AuditEvent
from .public_support import fingerprint, statement


class PublicSupportJourney(TestCase):
    def setUp(self):
        self.org = Organization.objects.create(name='Museo')
        self.user = get_user_model().objects.create_user('responsabile')
        self.member = Membership.objects.create(organization=self.org,user=self.user,role='owner')
        self.client.force_login(self.user)
        self.base = f'/organizations/{self.org.pk}/trasparenza/'
        self.url = self.base+'?year=2025'
        self.data = {'issuer':{'name':'Museo & Cultura','tax':'12345678901'}, 'rows':[
            self.receipt(1,'6000.00'), self.receipt(2,'3999.99'), self.receipt(3,'30000.00')]}
        fake = patch('core.public_support.native_ledger',side_effect=lambda member,year:dict(
            issuer=self.data['issuer'],rows=[r for r in self.data['rows'] if r['paid'].startswith(str(year))]))
        fake.start(); self.addCleanup(fake.stop)
        clock = patch('core.public_support.timezone.localdate',return_value=date(2026,11,14))
        clock.start(); self.addCleanup(clock.stop)
        # Keep auto_now_add on the same simulated day as publication validation.
        instant = patch('core.public_support.timezone.now',return_value=datetime(2026,11,14,10,tzinfo=timezone.utc))
        instant.start(); self.addCleanup(instant.stop)

    @staticmethod
    def receipt(i,amount):
        return dict(id=i,paid='2025-03-12',amount=amount,entry_id=100+i,reversal=None,reversed_on=None,reason=None,
                    award=i,project='Progetto culturale',funder=f'Comune {i}',act_ref=f'Delibera {i}',bank_line=200+i,ledger_ok=1)

    def report(self,year=2025):
        data = dict(issuer=self.data['issuer'], rows=[r for r in self.data['rows'] if r['paid'].startswith(str(year))])
        return statement(self.org,year,data)

    def decide(self,i,scope='public',**extra):
        row = next(r for r in self.data['rows'] if r['id']==i)
        data = dict(action='save',key=f'n:{i}',source_hash=fingerprint(row),digest=self.report()['digest'],
                    scope=scope,payer=row['funder'],payer_tax='98765432101',purpose=row['project'],
                    evidence='Riferimento interno riservato',checked='on')
        data.update(extra)
        return self.client.post(self.url,data)

    def classify(self):
        for i,scope in ((1,'public'),(2,'public'),(3,'private')):
            response=self.decide(i,scope)
            self.assertEqual(response.status_code,302,response.content[:250])

    def snapshot(self):
        return self.client.post(self.url,dict(action='snapshot',digest=self.report()['digest'],complete='on'))

    def supplement(self,**extra):
        fields = dict(action='add',origin='in_kind',received='2025-04-01',amount='0.01',scope='public',
            payer='Comune 4',payer_tax='98765432101',purpose='Uso gratuito sala',evidence='Valutazione ente concedente atto 14',
            checked='on',digest=self.report()['digest'])
        fields.update(extra)
        return self.client.post(self.url,fields)

    def test_receipts_to_threshold_snapshot_and_public_files(self):
        self.assertEqual(self.report()['pending'],3)
        self.assertEqual(self.snapshot().status_code,400)
        self.classify()
        self.assertFalse(self.report()['required'])
        self.assertEqual(self.report()['total'],Decimal('9999.99'))
        self.assertEqual(self.supplement().status_code,302)
        report=self.report()
        self.assertTrue(report['required']); self.assertEqual(report['total'],Decimal('10000.00'))
        self.assertEqual(report['deadline'],date(2026,6,30))
        self.assertEqual(report['excluded'],Decimal('30000.00'))
        self.assertEqual(self.snapshot().status_code,302)
        self.assertEqual(self.snapshot().status_code,302)
        self.assertEqual(PublicDisclosure.objects.count(),1)
        snapshot=PublicDisclosure.objects.get()
        html=self.client.get(self.url+f'&download={snapshot.pk}')
        self.assertContains(html,'Museo &amp; Cultura')
        self.assertContains(html,'10.000,00')
        self.assertNotContains(html,'Comune 3')
        self.assertNotContains(html,'Riferimento interno riservato')
        self.assertNotContains(html,'BOZZA')
        csv=self.client.get(self.url+f'&download={snapshot.pk}&format=csv')
        self.assertEqual(csv['Content-Type'],'text/csv; charset=utf-8')
        self.assertIn('3999,99',csv.content.decode('utf-8-sig'))
        self.assertIn('no-store',html['Cache-Control'])

    def test_five_mille_is_excluded_only_for_matching_live_credit(self):
        FiveMilleGrant.objects.create(organization=self.org,fiscal_year=2024,credit_line=203,
                                     received=date(2025,3,12),amount='30000.00')
        report=self.report()
        self.assertEqual(report['pending'],2)
        self.assertEqual(report['excluded'],Decimal('30000.00'))
        self.assertEqual(self.decide(3).status_code,400)
        self.data['rows'][2]['amount']='29999.00'
        self.assertEqual(self.report()['pending'],3)
        self.assertEqual(self.report()['excluded'],0)

    def test_changed_receipt_invalidates_review_and_preserves_snapshot(self):
        self.classify(); self.assertEqual(self.snapshot().status_code,302)
        snapshot=PublicDisclosure.objects.get(); original=snapshot.html
        self.data['rows'][0]['amount']='6500.00'
        self.assertEqual(self.report()['pending'],1)
        self.assertEqual(self.snapshot().status_code,400)
        self.assertNotEqual(self.report()['digest'],snapshot.digest)
        self.assertEqual(self.client.get(self.url+f'&download={snapshot.pk}').content.decode(),original)
        self.assertEqual(self.decide(1).status_code,302)
        self.assertEqual(self.snapshot().status_code,302)
        self.assertEqual(PublicDisclosure.objects.count(),2)

    def test_missing_or_wrong_year_receipt_is_not_silently_dropped(self):
        self.classify()
        self.data['rows'].pop(0)
        self.assertEqual(self.report()['pending'],1)
        self.assertEqual(self.snapshot().status_code,400)
        self.assertContains(self.client.get(self.url),'Incasso non più presente')

    def test_reversal_needs_reason_and_explicit_decision(self):
        self.classify()
        self.data['rows'][0].update(reversal=888,reversed_on='2026-01-05',reason='Errore')
        self.assertEqual(self.report()['pending'],1)
        self.assertEqual(self.decide(1,'void',evidence='').status_code,400)
        self.assertEqual(self.decide(1,'void',evidence='Errore di registrazione, accredito mai ricevuto').status_code,302)
        self.assertEqual(self.report()['pending'],0)
        self.assertEqual(self.report()['total'],Decimal('3999.99'))
        self.assertEqual(self.decide(2,'void').status_code,400)
        self.assertEqual(self.decide(1,'public',evidence='Rimborso successivo: si mantiene il beneficio originariamente ricevuto').status_code,302)
        self.assertEqual(self.report()['total'],Decimal('9999.99'))

    def test_stale_form_and_inconsistent_accounting_are_rejected(self):
        old=self.report()['digest']; self.decide(2)
        self.assertEqual(self.decide(1,digest=old).status_code,400)
        self.assertEqual(self.decide(1,source_hash='wrong').status_code,400)
        self.data['rows'][0]['ledger_ok']=0
        self.assertEqual(self.decide(1).status_code,400)
        self.assertFalse(PublicBenefit.objects.filter(source_id=1).exists())

    def test_manual_benefits_validate_dates_positive_amounts_and_evidence(self):
        for fields in [dict(amount='-1'),dict(amount='0'),dict(received='2024-12-31'),dict(evidence=''),
                       dict(payer_tax='bad'),dict(payer_tax=''),dict(checked=''),dict(origin='native'),dict(scope='void')]:
            self.assertEqual(self.supplement(**fields).status_code,400,fields)
        self.assertEqual(PublicBenefit.objects.count(),0)
        self.assertEqual(self.supplement().status_code,302)
        benefit=PublicBenefit.objects.get()
        self.assertIsNone(benefit.source_id)
        self.assertEqual(self.client.post(self.url,dict(action='remove',key=f'm:{benefit.pk}',
            digest=self.report()['digest'])).status_code,302)
        self.assertFalse(PublicBenefit.objects.exists())
        self.assertTrue(AuditEvent.objects.filter(action='public_support.remove').exists())

    def test_public_export_escapes_markup_and_csv_formulas(self):
        self.classify()
        self.assertEqual(self.decide(1,payer='=1+1',purpose='<script>alert(1)</script>').status_code,302)
        self.assertEqual(self.snapshot().status_code,302)
        snapshot=PublicDisclosure.objects.get()
        html=self.client.get(self.url+f'&download={snapshot.pk}').content.decode()
        self.assertIn('&lt;script&gt;',html); self.assertNotIn('<script>',html)
        csv=self.client.get(self.url+f'&download={snapshot.pk}&format=csv').content.decode('utf-8-sig')
        self.assertIn("'=1+1",csv)

    def test_publication_records_exact_version_and_cannot_be_overwritten(self):
        self.classify(); self.snapshot(); version=PublicDisclosure.objects.get()
        fields=dict(action='publish',version=version.pk,public_url='https://museo.example/trasparenza/',
                    published_on='2026-11-14',checked='on')
        self.assertEqual(self.client.post(self.url,dict(fields,published_on='2026-11-15')).status_code,400)
        self.assertEqual(self.client.post(self.url,dict(fields,public_url='ftp://museo.example/test')).status_code,400)
        self.assertEqual(self.client.post(self.url,dict(fields,checked='')).status_code,400)
        self.assertEqual(self.client.post(self.url,fields).status_code,302)
        version.refresh_from_db(); self.assertEqual(version.published_on,date(2026,11,14))
        self.assertEqual(self.client.post(self.url,dict(fields,public_url='https://other.example')).status_code,400)
        self.assertTrue(AuditEvent.objects.filter(action='public_support.publish').exists())

    def test_stale_version_cannot_be_marked_as_current_publication(self):
        self.classify(); self.snapshot(); version=PublicDisclosure.objects.get()
        self.supplement()
        response=self.client.post(self.url,dict(action='publish',version=version.pk,
            public_url='https://museo.example/trasparenza',published_on='2026-11-14',checked='on'))
        self.assertEqual(response.status_code,400)
        version.refresh_from_db(); self.assertIsNone(version.published_on)

    def test_current_year_only_draft_and_issuer_required(self):
        self.data['rows']=[]
        report=self.report(2026)
        response=self.client.post(self.base+'?year=2026',dict(action='snapshot',digest=report['digest'],complete='on'))
        self.assertEqual(response.status_code,400)
        self.assertContains(self.client.get(self.base+'?year=2026&preview=1'),'BOZZA')
        self.data['issuer']['tax']=''
        self.assertEqual(self.snapshot().status_code,400)

    def test_access_is_scoped_before_reading_engine_and_downloads(self):
        self.classify(); self.snapshot(); version=PublicDisclosure.objects.get()
        self.member.role='viewer'; self.member.save()
        self.assertEqual(self.client.get(self.url).status_code,200)
        self.assertEqual(self.snapshot().status_code,403)
        self.assertEqual(self.client.get(self.url+f'&download={version.pk}').status_code,200)
        other=Organization.objects.create(name='Altro ente')
        Membership.objects.create(organization=other,user=self.user,role='owner')
        with patch('core.public_support.native_ledger') as ledger:
            self.assertEqual(self.client.get(f'/organizations/{other.pk}/trasparenza/?year=2025&download={version.pk}').status_code,404)
            outsider=get_user_model().objects.create_user('estraneo')
            self.client.force_login(outsider)
            self.assertEqual(self.client.get(self.url).status_code,404)
            ledger.assert_not_called()
        self.client.logout()
        self.assertEqual(self.client.get(self.url).status_code,401)

    def test_csrf_and_bad_parameters(self):
        client=Client(enforce_csrf_checks=True); client.force_login(self.user)
        self.assertEqual(client.post(self.url,{'action':'snapshot'}).status_code,403)
        for query in ('year=no','year=2017','year=9999','year=2025&edit=n:999','year=2025&download=no'):
            self.assertEqual(self.client.get(self.base+'?'+query).status_code,400)

    def test_archived_files_available_without_engine(self):
        self.classify(); self.snapshot(); version=PublicDisclosure.objects.get()
        with patch('core.public_support.native_ledger',side_effect=ValueError('Collegamento non disponibile')):
            self.assertEqual(self.client.get(self.url).status_code,503)
            self.assertEqual(self.client.get(self.url+f'&download={version.pk}').status_code,200)

    def test_same_grant_association_keeps_receipt_dates_and_existing_reviews(self):
        self.data['rows'][1]['award']=1
        self.data['rows'][1]['paid']='2025-10-10'
        self.data['rows'][2]['award']=1
        self.assertEqual(self.decide(3,'general').status_code,302)
        self.assertEqual(self.decide(1,same_award='on').status_code,302)
        sibling=PublicBenefit.objects.get(source_id=2)
        self.assertEqual(sibling.amount,Decimal('3999.99'))
        self.assertEqual(sibling.received,date(2025,10,10))
        self.assertEqual(PublicBenefit.objects.get(source_id=3).scope,'general')
        self.assertEqual(self.report()['pending'],0)
        self.assertEqual(self.report()['total'],Decimal('9999.99'))
