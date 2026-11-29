from datetime import date
from decimal import Decimal
from unittest.mock import patch
from django.contrib.auth import get_user_model
from django.test import TestCase, Client
from .models import (Organization, Membership, ETSProfileVersion, ETSComplianceEvent, AuditEvent,
                     Document, DocumentVersion, AnnualFiling, AgendaFollowup)
from .ets_profile import token, apply, ProfileError
from .ets_profile_forms import ProfileForm
from .ets_rules import current_profile, assess, schema_for, model_e_available
from .agenda_sources import enrich


def profile_data(**changes):
    return dict(starts='2026-01-01', ends='2026-12-31', entity_form='association', legal_personality='no',
        runts_status='registered', section='aps', registered_on='2023-05-01', registration='RUNTS 123',
        business='no', tax_status='unknown', tax_regime='unknown', regime_since='', previous_revenue='60000.00',
        current_revenue='100000.00', emoluments='yes', reference='Visura RUNTS e bilanci verificati',
        reason='Prima configurazione', confirmed='on') | changes


class ETSProfileJourney(TestCase):
    def setUp(self):
        self.org = Organization.objects.create(name='Ente ETS')
        self.user = get_user_model().objects.create_user('ets-owner', password='Test-only-ets-42')
        self.member = Membership.objects.create(organization=self.org, user=self.user, role='owner')
        self.client.force_login(self.user)
        self.url = f'/organizations/{self.org.pk}/profilo-ets/?year=2026'
        self.clock = patch('django.utils.timezone.localdate', return_value=date(2027, 2, 15))
        self.clock.start(); self.addCleanup(self.clock.stop)
        self.book = {k: [] for k in ('invoice', 'fee', 'grant', 'loan', 'staff', 'volunteer')}

    def save(self, **changes):
        data = profile_data(**changes)
        return self.client.post(self.url, dict(action='profile', revision=token(self.org.pk, 2026), **data))

    def check(self, code):
        return next(c for c in assess(current_profile(self.org.pk, 2026)) if c['code'] == code)

    def evidence(self, code='deposit', **changes):
        data = {'evidence-performed_on': '2027-02-01', 'evidence-reference': 'Protocollo 17',
                'evidence-public_url': '', 'evidence-confirmed': 'on'} | changes
        return self.client.post(self.url, dict(action='evidence', code=code, revision=token(self.org.pk, 2026), **data))

    def test_empty_profile_is_not_a_compliance_certificate_and_get_does_not_write(self):
        response = self.client.get(self.url)
        self.assertContains(response, 'Configura il profilo')
        self.assertEqual(response.context['checks'], [])
        self.assertEqual(ETSProfileVersion.objects.count(), 0)
        self.assertEqual(AuditEvent.objects.count(), 0)
        self.assertEqual(self.client.get(self.url.replace('2026', 'bad')).status_code, 400)

    def test_profile_versions_preserve_facts_and_reason(self):
        self.assertEqual(self.save().status_code, 302)
        first = ETSProfileVersion.objects.get()
        self.assertEqual(self.save(previous_revenue='50000', reason='Rettifica del bilancio precedente').status_code, 302)
        first.refresh_from_db()
        self.assertEqual(first.payload['previous_revenue'], '60000.00')
        self.assertEqual(current_profile(self.org.pk, 2026).revision, 2)
        self.assertContains(self.client.get(self.url), 'Rettifica del bilancio precedente')
        self.assertEqual(AuditEvent.objects.filter(action='ets.profile').count(), 2)

    def test_stale_post_cannot_overwrite_later_profile_even_after_error_render(self):
        old = token(self.org.pk, 2026)
        self.save()
        response = self.client.post(self.url, dict(profile_data(), action='profile', revision=old))
        self.assertEqual(response.status_code, 409)
        self.assertEqual(response.context['revision'], old)
        self.assertEqual(ETSProfileVersion.objects.count(), 1)

    def test_permissions_csrf_cross_organization(self):
        self.assertEqual(Client().get(self.url).status_code, 401)
        outsider = get_user_model().objects.create_user('outside')
        self.client.force_login(outsider)
        self.assertEqual(self.client.get(self.url).status_code, 404)
        for role in ('viewer', 'editor'):
            self.member.role = role; self.member.save()
            self.client.force_login(self.user)
            self.assertNotContains(self.client.get(self.url), 'method="post"')
            self.assertEqual(self.save().status_code, 403)
        self.member.role = 'owner'; self.member.save()
        secure = Client(enforce_csrf_checks=True); secure.force_login(self.user)
        self.assertEqual(secure.post(self.url, profile_data()).status_code, 403)

    def test_role_revocation_is_checked_under_lock(self):
        form = ProfileForm(profile_data(), year=2026); self.assertTrue(form.is_valid())
        Membership.objects.filter(pk=self.member.pk).update(active=False)
        with self.assertRaises(ProfileError) as caught:
            apply(self.member, 2026, 'profile', form, token(self.org.pk, 2026))
        self.assertEqual(caught.exception.status, 403)
        self.assertFalse(ETSProfileVersion.objects.exists())

    def test_invalid_registration_dates_regime_and_totals_are_rejected(self):
        for data in ({'registered_on': ''}, {'registered_on': '2027-01-01'}, {'ends': '2025-12-31'},
                     {'starts': '2024-12-31'}, {'tax_regime': 'art86', 'section': 'other', 'regime_since': '2026-01-01'},
                     {'tax_regime': 'ordinary'}, {'previous_revenue': '-1'}, {'reason': ''}, {'confirmed': ''},
                     {'entity_form': 'foundation', 'legal_personality': 'no'}):
            with self.subTest(data=data):
                self.assertEqual(self.save(**data).status_code, 400)
        self.assertFalse(ETSProfileVersion.objects.exists())

    def test_open_exercise_does_not_accept_definitive_revenue_or_external_completion(self):
        with patch('django.utils.timezone.localdate', return_value=date(2026, 11, 18)):
            self.assertEqual(self.save().status_code, 400)
            self.assertEqual(self.save(current_revenue='').status_code, 302)
            self.assertEqual(self.check('social')['status'], 'review')
            self.assertEqual(self.evidence().status_code, 400)
            self.assertFalse(self.check('deposit')['can_record'])

    def test_schema_thresholds_are_inclusive_and_personality_changes_result(self):
        for amount, person, expected in [('60000', 'yes', 'E'), ('60000.01', 'yes', 'ABC'),
                                         ('60000.01', 'no', 'D'), ('300000', 'no', 'D'),
                                         ('300000.01', 'no', 'ABC'), ('70000', 'unknown', 'review')]:
            with self.subTest(amount=amount, person=person):
                self.save(previous_revenue=amount, legal_personality=person)
                self.assertEqual(schema_for(current_profile(self.org.pk, 2026).payload)[0], expected)

    def test_social_and_compensation_thresholds_are_strict(self):
        for amount, social, comp in [('100000', 'not_required', 'not_required'), ('100000.01', 'not_required', 'required'),
                                     ('1000000', 'not_required', 'required'), ('1000000.01', 'required', 'required')]:
            self.save(current_revenue=amount)
            self.assertEqual(self.check('social')['status'], social)
            self.assertEqual(self.check('compensation')['status'], comp)
            self.assertIsNone(self.check('compensation')['due'])
        self.save(current_revenue='200000', emoluments='unknown')
        self.assertEqual(self.check('compensation')['status'], 'review')

    def test_unknown_facts_and_special_categories_remain_review(self):
        for changes in ({'business': 'unknown'}, {'business': 'yes'}, {'section': 'social'}, {'section': 'som'},
                        {'entity_form': 'religious'}, {'runts_status': 'removed'}, {'registered_on': '2026-02-01'}):
            self.save(**changes)
            self.assertTrue(all(c['status'] == 'review' for c in assess(current_profile(self.org.pk, 2026))))
        self.save(previous_revenue='', current_revenue='')
        self.assertEqual(self.check('schema')['status'], 'review')
        self.assertEqual(self.check('social')['status'], 'review')
        self.assertEqual(self.check('deposit')['status'], 'required')

    def test_non_calendar_deadline_uses_actual_close_and_has_no_wrong_filing_link(self):
        self.save(starts='2025-07-01', ends='2026-06-30')
        self.assertEqual(self.check('deposit')['due'], date(2026, 12, 27))
        self.assertEqual(self.check('schema')['action_url'], '')
        self.assertFalse(model_e_available(current_profile(self.org.pk, 2026).payload))

    def test_evidence_is_version_bound_reversible_and_requires_closed_exercise(self):
        self.save()
        self.assertEqual(self.evidence().status_code, 302)
        self.assertTrue(self.check('deposit')['completion'])
        self.assertEqual(self.evidence().status_code, 400)
        response = self.client.post(self.url, dict(action='withdraw', code='deposit', revision=token(self.org.pk, 2026), reason='Protocollo errato'))
        self.assertEqual(response.status_code, 302)
        self.assertFalse(self.check('deposit')['completion'])
        self.evidence(); self.save(reason='Rettifica dati')
        self.assertFalse(self.check('deposit')['completion'])
        self.assertEqual(ETSComplianceEvent.objects.count(), 3)
        self.assertContains(self.client.get(self.url), 'Protocollo errato')

    def test_evidence_publication_date_and_document_scope(self):
        self.save(current_revenue='1000000.01')
        response = self.evidence('social')
        self.assertEqual(response.status_code, 400)
        self.assertEqual(response.context['selected_code'], 'social')
        self.assertContains(response, 'value="social" selected', status_code=400)
        self.assertEqual(self.evidence('social', **{'evidence-public_url': 'javascript:alert(1)'}).status_code, 400)
        self.assertEqual(self.evidence(**{'evidence-performed_on': '2026-12-31'}).status_code, 400)
        self.assertEqual(self.evidence(**{'evidence-performed_on': '2027-03-01'}).status_code, 400)
        other = Organization.objects.create(name='Altro ente')
        doc = Document.objects.create(organization=other, title='Riservato')
        v = DocumentVersion.objects.create(document=doc, original_name='riservato.pdf', storage_key='private', sha256='a'*64, size=1, uploaded_by=self.user)
        self.assertEqual(self.evidence(**{'evidence-document': v.pk}).status_code, 400)
        self.assertNotContains(self.client.get(self.url), 'riservato.pdf')
        self.assertEqual(self.evidence('social', **{'evidence-public_url': 'https://example.org/bilancio-2026'}).status_code, 302)

    def test_native_filing_receipt_closes_deposit_but_draft_does_not(self):
        self.save()
        f = AnnualFiling.objects.create(organization=self.org, year=2026, basis=60000, statement_hash='x', report_pdf=b'pdf')
        self.assertFalse(self.check('deposit')['completion'])
        f.approval_date = date(2027, 1, 20); f.filing_date = date(2027, 2, 1)
        f.protocol = 'RUNTS-42'; f.receipt = b'receipt'; f.save()
        self.assertIn('RUNTS-42', self.check('deposit')['completion'])
        self.assertFalse(self.check('deposit')['can_withdraw'])
        self.assertEqual(self.evidence().status_code, 400)

    def test_agenda_reflects_evidence_and_uncertain_applicability_not_completion(self):
        self.save()
        row = next(r for r in enrich(self.org.pk, self.book) if r['kind'] == 'compliance')
        self.assertEqual(row['state'], 'open')
        AgendaFollowup.objects.create(organization=self.org, key=row['key'], snapshot={k: row[k] for k in ('key','kind','title','due','url','amount','direction','state','phase','reference')})
        self.evidence()
        row = next(r for r in enrich(self.org.pk, self.book) if r['kind'] == 'compliance')
        self.assertEqual(row['state'], 'done')
        self.save(business='unknown')
        row = next(r for r in enrich(self.org.pk, self.book) if r['kind'] == 'compliance')
        self.assertEqual(row['state'], 'unknown')
        self.assertIsNone(row['amount'])

    def test_known_profile_blocks_incompatible_model_e_before_any_pdf_or_ledger_write(self):
        from .annual_filing import transition
        self.save(previous_revenue='60000.01')
        with patch('core.annual_filing.pdf') as pdf:
            with self.assertRaisesMessage(ValueError, 'profilo ETS'):
                transition(self.member, 2026, 'prepare', {}, {}, '')
            pdf.assert_not_called()
        self.save()
        with self.assertRaisesMessage(ValueError, 'non coincidono'):
            transition(self.member, 2026, 'prepare', {'basis': Decimal('50000')}, {}, '')
        self.assertFalse(AnnualFiling.objects.exists())

    def test_periods_cannot_overlap_and_other_organizations_do_not_affect_rules(self):
        self.save()
        next_url = self.url.replace('2026', '2027')
        response = self.client.post(next_url, dict(profile_data(starts='2026-07-01', ends='2027-06-30', current_revenue=''),
            action='profile', revision=token(self.org.pk, 2027)))
        self.assertEqual(response.status_code, 400)
        other = Organization.objects.create(name='Senza profilo')
        self.assertEqual(enrich(other.pk, self.book), [])

    def test_markup_in_facts_and_evidence_is_escaped(self):
        self.save(reason='<script>alert(1)</script>')
        self.assertNotContains(self.client.get(self.url), '<script>alert(1)</script>')
        self.assertContains(self.client.get(self.url), '&lt;script&gt;')
