import hashlib
from datetime import date, datetime, timezone
from decimal import Decimal
from unittest.mock import patch

from django.contrib.auth import get_user_model
from django.core.files.uploadedfile import SimpleUploadedFile
from django.http import Http404
from django.test import TestCase

from .models import AnnualFiling, AssemblyResolution, Membership, Organization


class AnnualFilingTests(TestCase):
    def setUp(self):
        self.org = Organization.objects.create(name="Associazione Cultura")
        self.member = Membership.objects.create(organization=self.org, role="owner",
                                               user=get_user_model().objects.create_user("tesoriere"))
        self.client.force_login(self.member.user)
        self.url = f"/organizations/{self.org.pk}/contabilita/rendiconto/pratica/?year=2026"
        self.rows = [dict(datreg=f"{year}-05-01", caucon="QUO", codcon=3001, id_rig=year, id_tes=year,
                          automatic_area="A", account="Quote", flow=amount) for year, amount in [(2025,"60000"),(2026,"30")]]
        self.data = dict(lines=self.rows, issuer="Associazione Cultura", tax_code="12345678901", liquidity={
            "2024": [], "2025": [dict(label="Cassa", amount="60000")], "2026": [dict(label="Cassa", amount="60030")]})
        for path, value in [("core.cash_report.binding", {}), ("core.cash_report.execute", self.data),
                            ("core.annual_filing.timezone.localdate", date(2027, 5, 5))]:
            patcher = patch(path, return_value=value)
            patcher.start()
            self.addCleanup(patcher.stop)

    def generate(self, **changes):
        page = self.client.get(self.url)
        return self.client.post(self.url, {**dict(action="prepare", basis="60000", eligible="on",
            complete="on", revision=page.context["digest"]), **changes})

    def approve(self, **changes):
        page = self.client.get(self.url)
        return self.client.post(self.url, {**dict(action="approve", meeting="2027-04-10", body="Assemblea",
            place="Roma", resolution="Presenti 10. Approvato all’unanimità.", confirm="on",
            revision=page.context["pdf_hash"]), **changes})

    def deposit(self, day="2027-04-12"):
        return self.client.post(self.url, dict(action="deposit", filed=day, protocol="RUNTS-123",
                                              receipt=SimpleUploadedFile("ricevuta.eml", b"test receipt")))

    def test_practice_opens_when_the_ledger_is_not_connected(self):
        with patch('core.cash_report.binding', side_effect=Http404):
            page = self.client.get(self.url)
            self.assertContains(page, 'Registro contabile da collegare')
            self.assertNotContains(page, 'Genera bilancio PDF')
            self.assertEqual(self.client.post(self.url, {'action':'prepare'}).status_code, 409)
            self.assertEqual(self.client.get(self.url + '&file=bilancio').status_code, 404)
            self.assertFalse(AnnualFiling.objects.filter(organization=self.org).exists())

    def test_runts_bundle_opens_before_approval_in_the_first_supported_year(self):
        url = self.url.replace('pratica/', 'deposito/').split('?')[0]
        with patch('core.annual_deposit.timezone.localdate', return_value=date(2026, 12, 1)):
            page = self.client.get(url)
            self.assertContains(page, 'Fascicolo RUNTS 2026')
            self.assertContains(page, 'Bilancio in attesa di approvazione')
            self.assertContains(page, f'href="{self.url}"')
            self.assertEqual(self.client.get(url + '?year=2026&zip=1').status_code, 404)

    def test_native_statement_minutes_and_receipt(self):
        self.assertEqual(self.generate().status_code, 302)
        report = AnnualFiling.objects.get()
        self.assertTrue(bytes(report.report_pdf).startswith(b"%PDF-"))
        self.assertIn(b"pdfaid:part", bytes(report.report_pdf))
        self.assertEqual(report.basis, Decimal("60000"))
        self.assertEqual(self.approve(meeting="2026-12-30").status_code, 409)
        self.assertEqual(self.approve().status_code, 302)
        self.assertEqual(self.deposit("2027-04-01").status_code, 409)
        self.assertEqual(self.deposit().status_code, 302)
        self.assertEqual(self.deposit().status_code, 409)
        self.assertEqual(self.client.post(self.url, dict(action="prepare", eligible="on", complete="on", basis="2")).status_code, 409)
        for name, prefix in [("bilancio", b"%PDF-"), ("verbale", b"%PDF-"), ("ricevuta", b"test receipt")]:
            result = self.client.get(self.url + "&file=" + name)
            self.assertTrue(b"".join(result.streaming_content).startswith(prefix))
        self.assertContains(self.client.get(self.url), "RUNTS-123")

    def test_eligibility_period_and_stale_data(self):
        self.assertEqual(self.generate(basis="60000.01").status_code, 409)
        self.assertEqual(self.generate(basis="100").status_code, 409)
        self.assertEqual(self.generate(eligible="").status_code, 400)
        self.assertEqual(self.client.get(self.url.replace("2026", "2025")).status_code, 200)
        self.assertEqual(self.client.post(self.url.replace("2026", "2025"), {"action": "prepare"}).status_code, 400)
        self.assertEqual(self.generate().status_code, 302)
        self.data["lines"][0]["flow"]="120"
        self.assertEqual(self.approve().status_code, 409)
        self.assertEqual(self.generate().status_code, 409)

    def test_permissions(self):
        self.member.role = "viewer"
        self.member.save()
        self.assertEqual(self.client.post(self.url, {"action":"prepare"}).status_code, 403)
        other = Organization.objects.create(name="Altro ente")
        self.assertEqual(self.client.get(self.url.replace(str(self.org.pk),str(other.pk))+"&file=bilancio").status_code,404)

    @patch('core.member_operations.register',return_value={'members':[
        {'id':2,'name':'Anna','terms':[{'starts':'2024-01-01','ends':None}]}
    ]})
    @patch('core.member_operations.timezone.now',return_value=datetime(2027,5,5,12,tzinfo=timezone.utc))
    def test_approval_reuses_exact_pdf_voted_in_the_book(self, _clock, _members):
        self.client.force_login(self.member.user)
        self.assertEqual(self.generate().status_code,302)
        original=AnnualFiling.objects.get()
        pdf_hash=hashlib.sha256(original.report_pdf).hexdigest()
        assemblies=f'/organizations/{self.org.pk}/assemblee/'
        response=self.client.post(assemblies,dict(action='create',title='Assemblea bilancio',starts='2027-04-10T17:00',
            place='Roma',notice='Ordine del giorno',statute='Art. 8',voting_months=3,proxy_limit=3,quorum=50,confirmed='on'))
        self.assertEqual(response.status_code,302)
        meeting=response.url
        def action(name,**values):
            revision=self.client.get(meeting).context['revision']
            return self.client.post(meeting,dict(action=name,revision=revision,**values))
        self.assertEqual(action('presence',person=2).status_code,302)
        ballot=dict(title='Bilancio 2026',text='Approvazione della versione esaminata',majority=50,base='cast',strict='on',yes=1,no=0,abstain=0)
        self.assertEqual(action('motion',**ballot,annual_filing=f'{original.pk}:{"0"*64}').status_code,400)
        self.assertEqual(action('motion',**ballot,annual_filing=f'{original.pk}:{pdf_hash}').status_code,302)
        self.assertEqual(action('finalize',chair='Anna',secretary='Anna',proceedings='Partecipazione accertata',confirmed='on').status_code,302)
        motion=AssemblyResolution.objects.get()
        self.assertContains(self.client.get(meeting+'?verbale=1'),pdf_hash)
        payload=dict(action='approve_book',motion=motion.pk,confirm='on',revision=pdf_hash)
        AnnualFiling.objects.filter(pk=original.pk).update(report_pdf=b'%PDF- versione differente')
        self.assertEqual(self.client.post(self.url,payload).status_code,400)
        AnnualFiling.objects.filter(pk=original.pk).update(report_pdf=original.report_pdf)
        self.assertContains(self.client.get(self.url),'Usa la delibera del libro sociale')
        self.assertEqual(self.client.post(self.url,payload).status_code,302)
        original.refresh_from_db()
        self.assertEqual((original.approval_date,original.book_resolution_id),(date(2027,4,10),motion.pk))
        self.assertTrue(bytes(original.minutes_pdf).startswith(b'%PDF-'))
