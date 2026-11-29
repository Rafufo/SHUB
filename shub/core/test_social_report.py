import hashlib
from datetime import date
from decimal import Decimal

from django.contrib.auth import get_user_model
from django.db import connection
from django.test import Client, TestCase, override_settings
from django.urls import path

from .models import (AuditEvent, CulturalProject, Document, DocumentVersion, VolunteerClaim, VolunteerExpense, VolunteerPolicy, ETSProfileVersion, Membership, Organization,
                     PersonnelBatch, PersonnelLine, ProjectObservation, PublicBenefit, Volunteer)
from .social_models import SocialReport
from .social_report import ITEMS, social_report

urlpatterns = [path('organizations/<uuid:organization_id>/contabilita/rendiconto/sociale/', social_report)]
User = get_user_model()


@override_settings(ROOT_URLCONF='core.test_social_report')
class SocialReportJourney(TestCase):
    @classmethod
    def setUpClass(cls):
        # Fino all'integrazione della migrazione la tabella viene creata solo nel database di test.
        if SocialReport._meta.db_table not in connection.introspection.table_names():
            with connection.schema_editor() as editor:
                editor.create_model(SocialReport)
        super().setUpClass()

    def setUp(self):
        self.org = Organization.objects.create(name='Museo civico ETS')
        self.other = Organization.objects.create(name='Altro ente')
        self.owner = User.objects.create_user('resp-sociale')
        self.editor = User.objects.create_user('op-sociale')
        self.viewer = User.objects.create_user('lett-sociale')
        for user, role in ((self.owner, 'owner'), (self.editor, 'editor'), (self.viewer, 'viewer')):
            Membership.objects.create(organization=self.org, user=user, role=role)
        self.client.force_login(self.owner)
        self.url = f'/organizations/{self.org.pk}/contabilita/rendiconto/sociale/?year=2025'

    def as_user(self, user):
        client = Client()
        client.force_login(user)
        return client

    def content(self, **overrides):
        data = {key: f'Testo verificato per {key}.' for _, key in ITEMS}
        data.update(overrides)
        return data

    def revision(self):
        report = SocialReport.objects.filter(organization=self.org, year=2025).first()
        return report.revision if report else 0

    def post(self, action, client=None, **data):
        data.setdefault('revision', self.revision())
        return (client or self.client).post(self.url, dict(action=action, **data))

    def generate(self, **content):
        response = self.post('generate', **self.content(**content))
        self.assertEqual(response.status_code, 302, response.content[:500])
        return SocialReport.objects.get(organization=self.org, year=2025)

    def approve(self, report, **values):
        data = dict(meeting='2026-04-20', body='Assemblea degli associati', reference='Verbale n. 3 del 20/04/2026',
                    note='Esame dell’organo di controllo senza rilievi.', confirmed='on', pdf=report.pdf_sha256)
        data.update(values)
        return self.post('approve', **data)

    def test_access_roles_and_year(self):
        self.assertEqual(Client().get(self.url).status_code, 401)
        outsider = User.objects.create_user('esterno')
        Membership.objects.create(organization=self.other, user=outsider, role='owner')
        self.assertEqual(self.as_user(outsider).get(self.url).status_code, 404)
        page = self.client.get(self.url)
        self.assertEqual(page.status_code, 200)
        self.assertIn('no-store', page['Cache-Control'])
        self.assertContains(page, 'csrfmiddlewaretoken')
        self.assertContains(page, '8. Monitoraggio dell’organo di controllo')
        for user in (self.editor, self.viewer):
            client = self.as_user(user)
            html = client.get(self.url).content.decode()
            self.assertNotIn('id="sr-content"', html)
            self.assertEqual(self.post('save', client=client, **self.content()).status_code, 403)
        for year in ('2019', '2027', 'abcd', '20250'):
            self.assertEqual(self.client.get(self.url.replace('2025', year)).status_code, 400)
        self.assertFalse(SocialReport.objects.exists())
        self.assertEqual(self.client.get(self.url + '&file=pdf').status_code, 404)

    def test_csrf_enforced(self):
        client = Client(enforce_csrf_checks=True)
        client.force_login(self.owner)
        self.assertEqual(client.post(self.url, dict(action='save', revision=0, **self.content())).status_code, 403)
        self.assertFalse(SocialReport.objects.exists())

    def test_draft_requires_reason_for_omissions_and_generation_requires_every_item(self):
        bad = self.post('save', standards__na='on')
        self.assertContains(bad, 'Indica perché l’informazione non è esposta.', status_code=400)
        both = self.post('save', standards='Testo', standards__na='on', standards__reason='Non pertinente')
        self.assertContains(both, 'Scegli tra testo e motivazione', status_code=400)
        self.assertEqual(self.post('save', standards='GRI non adottato', grants__na='on', grants__reason='Ente non filantropico').status_code, 302)
        report = SocialReport.objects.get(organization=self.org, year=2025)
        self.assertEqual(report.payload['content']['grants'], {'text': '', 'na': True, 'reason': 'Ente non filantropico'})
        self.assertIsNone(report.report_pdf)
        incomplete = self.post('generate', standards='Solo una voce')
        self.assertContains(incomplete, 'ogni voce richiede un testo o la motivazione', status_code=409)
        self.assertIsNone(SocialReport.objects.get(pk=report.pk).report_pdf)
        self.assertEqual(list(AuditEvent.objects.values_list('action', flat=True)), ['social_report.save'])

    def test_generate_pdfa_with_sourced_platform_data(self):
        doc_user = self.owner
        ETSProfileVersion.objects.create(organization=self.org, year=2025, revision=2, author=doc_user, payload={
            'entity_form': 'association', 'section': 'aps', 'registration': 'Rep. 1234', 'registered_on': '2024-02-01', 'current_revenue': '1250000.00'})
        Volunteer.objects.create(organization=self.org, number=1, name='Anna', tax_code='A' * 16, birth_date=date(1980, 1, 1), birth_place='Roma', residence='Roma', started=date(2024, 1, 1))
        Volunteer.objects.create(organization=self.org, number=2, name='Bruno', tax_code='B' * 16, birth_date=date(1980, 1, 1), birth_place='Roma', residence='Roma', started=date(2023, 1, 1), ended=date(2024, 6, 30))
        Volunteer.objects.create(organization=self.other, number=1, name='Esterno', tax_code='C' * 16, birth_date=date(1980, 1, 1), birth_place='Roma', residence='Roma', started=date(2024, 1, 1))
        for period, ref, posted in ((date(2025, 1, 1), 'Gennaio', 'posted'), (date(2025, 2, 1), 'Febbraio', 'posted'), (date(2025, 3, 1), 'Bozza', 'draft')):
            batch = PersonnelBatch.objects.create(organization=self.org, period=period, reference=ref, status=posted, created_by=self.owner)
            PersonnelLine.objects.create(batch=batch, name='Alta', tax_code='H' * 16, kind='employee', area='A', gross=3000, employer=0, net=0, tax=0, social=0)
            PersonnelLine.objects.create(batch=batch, name='Bassa', tax_code='L' * 16, kind='employee', area='A', gross=1000, employer=0, net=0, tax=0, social=0)
        project = CulturalProject.objects.create(organization=self.org, title='Museo aperto', objective='Visite', lead='Anna', audience='Scuole',
            starts=date(2025, 1, 1), ends=date(2025, 12, 31), budget=1000, indicator='Partecipanti', unit='persone', target=30)
        ProjectObservation.objects.create(project=project, observed=date(2025, 6, 1), value=Decimal('12'), evidence='Registro', author=self.owner)
        ProjectObservation.objects.create(project=project, observed=date(2026, 2, 1), value=Decimal('99'), evidence='Fuori esercizio', author=self.owner)
        PublicBenefit.objects.create(organization=self.org, received=date(2025, 5, 5), amount=Decimal('8000'), scope='public', payer='Comune', purpose='Mostra')
        PublicBenefit.objects.create(organization=self.org, received=date(2024, 5, 5), amount=Decimal('500'), scope='public', payer='Comune', purpose='Altro anno')
        anna = Volunteer.objects.get(organization=self.org, number=1)
        doc = Document.objects.create(organization=self.org, title='Regolamento')
        version = DocumentVersion.objects.create(document=doc, storage_key='test-social-1', original_name='r.txt', sha256='0' * 64, size=1, uploaded_by=self.owner)
        policy = VolunteerPolicy.objects.create(organization=self.org, reference='Delibera', decided=date(2024, 1, 1), conditions='Spese', self_declaration=True, document=version)
        for status, amounts in (('approved', (('self', 20), ('documented', 30))), ('submitted', (('self', 500),))):
            claim = VolunteerClaim.objects.create(volunteer=anna, policy=policy, activity='Visite', performed=date(2025, 3, 1), due=date(2025, 3, 31), status=status, created_by=self.owner)
            for kind, amount in amounts:
                VolunteerExpense.objects.create(claim=claim, spent=date(2025, 3, 1), description='Treno', amount=amount, kind=kind, evidence=version)
        report = self.generate()
        pdf = bytes(report.report_pdf)
        self.assertTrue(pdf.startswith(b'%PDF-'))
        self.assertIn(b'pdfaid:part', pdf)
        self.assertEqual(report.pdf_sha256, hashlib.sha256(pdf).hexdigest())
        facts = report.payload['facts']
        values = {f['label']: f['value'] for rows in facts.values() for f in rows}
        self.assertEqual(values['Volontari nel registro con servizio nell’esercizio'], '1 (di cui occasionali 0)')
        self.assertEqual(values['Personale retribuito nei prospetti contabilizzati'], '2 dipendenti · lordo 8.000,00 €')
        self.assertEqual(values['Rapporto retribuzione annua lorda massima / minima dei dipendenti'], '3,00 : 1')
        self.assertEqual(values['Museo aperto'], 'Partecipanti: obiettivo 30 persone; ultima rilevazione 12 persone il 01/06/2025 (1 rilevazioni)')
        self.assertEqual(values['Contributi pubblici specifici incassati'], '1 · 8.000,00 €')
        self.assertEqual(values['Rimborsi ai volontari approvati'], '50,00 € · di cui con autocertificazione 20,00 € a 1 volontari')
        self.assertEqual(values['Forma e sezione RUNTS dichiarate'], 'Associazione · APS')
        self.assertIn('revisione 2', facts['general'][0]['source'])
        download = self.client.get(self.url + '&file=pdf')
        self.assertEqual(download['Content-Disposition'], 'attachment; filename="bozza-bilancio-sociale-2025.pdf"')
        self.assertEqual(b''.join(download.streaming_content), pdf)
        self.assertEqual(self.as_user(self.viewer).get(self.url + '&file=pdf').status_code, 200)
        # Modificare il testo invalida il PDF generato.
        self.assertEqual(self.post('save', **self.content(mission='Missione rivista.')).status_code, 302)
        self.assertIsNone(SocialReport.objects.get(pk=report.pk).report_pdf)

    def test_stale_form_is_rejected(self):
        self.assertEqual(self.post('save', **self.content()).status_code, 302)
        response = self.post('save', revision=0, **self.content(mission='Versione superata'))
        self.assertContains(response, 'è cambiato nel frattempo', status_code=409)
        self.assertNotEqual(SocialReport.objects.get().payload['content']['mission']['text'], 'Versione superata')

    def test_approval_on_closed_year_freezes_document(self):
        report = self.generate()
        self.assertContains(self.approve(report, pdf='0' * 64), 'non corrisponde', status_code=409)
        self.assertContains(self.approve(report, meeting='2025-12-31'), 'successiva alla chiusura', status_code=409)
        self.assertContains(self.approve(report, meeting='2099-01-01'), 'non futura', status_code=409)
        Volunteer.objects.create(organization=self.org, number=9, name='Nuovo', tax_code='N' * 16, birth_date=date(1980, 1, 1), birth_place='Roma', residence='Roma', started=date(2025, 3, 1))
        self.assertContains(self.approve(report), 'sono cambiati dopo la generazione', status_code=409)
        report = self.generate()
        self.assertEqual(self.approve(report, confirmed='').status_code, 400)
        self.assertEqual(self.approve(report).status_code, 302)
        approved = SocialReport.objects.get(pk=report.pk)
        self.assertEqual(approved.approval_date, date(2026, 4, 20))
        self.assertEqual(approved.payload['approval']['draft_sha256'], report.pdf_sha256)
        self.assertNotEqual(approved.pdf_sha256, report.pdf_sha256)
        self.assertEqual(approved.pdf_sha256, hashlib.sha256(bytes(approved.report_pdf)).hexdigest())
        frozen = bytes(approved.report_pdf)
        for action in ('save', 'generate'):
            self.assertContains(self.post(action, **self.content(mission='Dopo approvazione')), 'approvato è conservato', status_code=409)
        Volunteer.objects.create(organization=self.org, number=10, name='Ancora', tax_code='M' * 16, birth_date=date(1980, 1, 1), birth_place='Roma', residence='Roma', started=date(2025, 3, 1))
        download = self.client.get(self.url + '&file=pdf')
        self.assertEqual(download['Content-Disposition'], 'attachment; filename="bilancio-sociale-2025.pdf"')
        self.assertEqual(b''.join(download.streaming_content), frozen)
        page = self.client.get(self.url).content.decode()
        self.assertIn('Verbale n. 3 del 20/04/2026', page)
        self.assertNotIn('id="sr-content"', page)
        self.assertNotIn('id="sr-stale"', page)
        self.assertEqual(list(AuditEvent.objects.filter(organization=self.org).values_list('action', flat=True)),
                         ['social_report.generate', 'social_report.generate', 'social_report.approve'])

    def test_open_exercise_cannot_be_approved(self):
        url = self.url.replace('2025', '2026')
        self.assertEqual(self.client.post(url, dict(action='generate', revision=0, **self.content())).status_code, 302)
        report = SocialReport.objects.get(year=2026)
        response = self.client.post(url, dict(action='approve', revision=report.revision, pdf=report.pdf_sha256, meeting='2026-11-01',
                                              body='Assemblea', reference='Verbale', confirmed='on'))
        self.assertContains(response, 'dopo la chiusura dell’esercizio', status_code=409)
        self.assertIsNone(SocialReport.objects.get(pk=report.pk).approval_date)

    def test_publication_is_recorded_once_after_approval(self):
        report = self.generate()
        self.assertContains(self.post('publish', published_on='2026-05-01', public_url='https://ente.example/bilancio-sociale', confirmed='on'),
                            'dopo l’approvazione', status_code=409)
        self.assertEqual(self.approve(report).status_code, 302)
        self.assertEqual(self.post('publish', published_on='2026-05-01', public_url='http://ente.example/bs', confirmed='on').status_code, 400)
        self.assertContains(self.post('publish', published_on='2026-04-01', public_url='https://ente.example/bs', confirmed='on'),
                            'compresa tra l’approvazione e oggi', status_code=409)
        self.assertEqual(self.post('publish', published_on='2026-05-01', public_url='https://ente.example/bilancio-sociale', confirmed='on').status_code, 302)
        published = SocialReport.objects.get(pk=report.pk)
        self.assertEqual((published.published_on, published.public_url), (date(2026, 5, 1), 'https://ente.example/bilancio-sociale'))
        self.assertEqual(bytes(published.report_pdf), bytes(SocialReport.objects.get(pk=report.pk).report_pdf))
        self.assertContains(self.post('publish', published_on='2026-05-02', public_url='https://ente.example/altro', confirmed='on'),
                            'già registrata', status_code=409)
        self.assertEqual(self.post('publish', client=self.as_user(self.editor), published_on='2026-05-02', public_url='https://x.example', confirmed='on').status_code, 403)

    def test_reports_are_isolated_per_organization(self):
        intruder = User.objects.create_user('altro-resp')
        Membership.objects.create(organization=self.other, user=intruder, role='owner')
        foreign = self.as_user(intruder)
        other_url = f'/organizations/{self.other.pk}/contabilita/rendiconto/sociale/?year=2025'
        self.assertEqual(foreign.post(other_url, dict(action='generate', revision=0, **self.content(mission='Altro ente'))).status_code, 302)
        page = self.client.get(self.url).content.decode()
        self.assertNotIn('Altro ente', page.split('<main>')[1])
        self.assertEqual(self.client.get(self.url + '&file=pdf').status_code, 404)
        self.assertEqual(foreign.get(self.url).status_code, 404)
        self.assertEqual(self.post('save', **self.content()).status_code, 302)
        self.assertEqual(SocialReport.objects.get(organization=self.other).payload['content']['mission']['text'], 'Altro ente')
