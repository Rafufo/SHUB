"""Read-only verification against the dedicated GAzie training company."""
import json
from decimal import Decimal

from django.contrib.staticfiles.testing import StaticLiveServerTestCase
from playwright.sync_api import expect, sync_playwright
from django.conf import settings
from django.contrib.auth import get_user_model
from django.test import TestCase, override_settings

from core.finance_setup import local_admin
from core.models import Membership, Organization


@override_settings(DEBUG=True)
class LedgerReport(TestCase):
    def setUp(self):
        self.root = settings.BASE_DIR.parent / '.dev/fiscal-lab'
        cfg = json.loads((self.root / 'connection.json').read_text())
        self.org = Organization.objects.create(id=cfg['organization'], name='ETS collaudo')
        self.user = get_user_model().objects.create_user('lettore')
        self.member = Membership.objects.create(user=self.user, organization=self.org, role='viewer')
        self.path = f'/organizations/{self.org.id}/contabilita/'
        self.client.force_login(self.user)

    def test_accounting_reports_and_exports(self):
        period = dict(start='2000-01-01',end='2099-12-31')
        root = self.path+'prospetti/'
        journal = self.client.get(root+'journal/',period)
        self.assertEqual(journal.context['totals']['Dare'], journal.context['totals']['Avere'])
        self.assertGreater(journal.context['totals']['Dare'],0)
        balance = self.client.get(root+'balance/',period)
        totals = balance.context['totals']
        self.assertEqual(totals['Attività']-totals['Passività e patrimonio netto'],totals['Risultato economico del periodo'])
        vat = self.client.get(root+'vat/',period)
        self.assertTrue(vat.context['rows'])
        with local_admin(self.root) as db, db.cursor() as cursor:
            cursor.execute("""SELECT SUM(CASE t.operat WHEN 1 THEN v.impost WHEN 2 THEN -v.impost ELSE 0 END)
                FROM gaz_001rigmoi v JOIN gaz_001tesmov t ON t.id_tes=v.id_tes WHERE t.datreg BETWEEN %s AND %s""",
                [period['start'],period['end']])
            self.assertEqual(sum(Decimal(r[-1]) for r in vat.context['rows']),cursor.fetchone()[0])
        for kind in ('balance','journal','vat'):
            response=self.client.get(root+kind+'/',{**period,'format':'csv'})
            self.assertTrue(response.content.startswith(bytes.fromhex('efbbbf')))
            self.assertIn('attachment',response['Content-Disposition'])
        self.member.delete()
        self.assertEqual(self.client.get(root+'balance/',period).status_code,404)

    def test_report_becomes_versioned_case_document(self):
        import tempfile
        from core.models import Case, DocumentVersion
        from core.documents import storage
        case=Case.objects.create(organization=self.org,title="Esercizio")
        url=self.path+"prospetti/balance/?start=2000-01-01&end=2099-12-31"
        self.assertEqual(self.client.post(url,{"case":case.pk}).status_code,403)
        self.member.role="editor"
        self.member.save()
        with tempfile.TemporaryDirectory() as directory, override_settings(PRIVATE_DOCUMENT_ROOT=directory):
            response=self.client.post(url,{"case":case.pk})
            self.assertContains(response,"Scarica la versione archiviata")
            version=response.context["saved_version"]
            with storage().open(version.storage_key,"rb") as f:
                self.assertEqual(f.read(),self.client.get(url+"&format=csv").content)
            self.assertEqual(self.client.post(url,{"case":case.pk}).context["saved_version"].pk,version.pk)
            self.assertEqual(case.items.count(),1)
            self.assertFalse(case.items.get().checked)
            case.status="approved"
            case.save()
            self.assertEqual(self.client.post(url,{"case":case.pk}).status_code,409)
            foreign=Case.objects.create(organization=Organization.objects.create(name="Altro ente"),title="Riservato")
            self.assertEqual(self.client.post(url,{"case":foreign.pk}).status_code,404)
            self.assertEqual(DocumentVersion.objects.count(),1)

    def test_cash_report_from_books_to_case(self):
        from datetime import date
        import tempfile
        from core.models import Case
        path=self.path+"rendiconto/"
        year=date.today().year
        page=self.client.get(path,{"year":year})
        self.assertContains(page,"Da classificare")
        groups=list(page.context["groups"])
        group=next(g for g in groups if g["year"]==year)
        self.assertFalse(any(g["cause"] in ("GIR","APE","CHI") for g in groups))
        command=dict(year=year,rule_year=year,cause=group["cause"],account=group["code"],category="A")
        self.assertEqual(self.client.post(path,command).status_code,403)
        self.member.role="owner"
        self.member.save()
        self.assertEqual(self.client.post(path,command).status_code,302)
        first=group["items"][0]
        self.assertEqual(self.client.post(path,dict(year=year,action="override",journal_line=first["id_rig"],category="C")).status_code,302)
        changed=self.client.get(path,{"year":year})
        table=dict(changed.context["table"])
        self.assertEqual(table["Raccolta fondi"][2],Decimal(first["flow"]))
        summary=dict(changed.context["summary"])
        cash_before=sum(r[2] for r in changed.context["cash"])
        cash_end=sum(r[1] for r in changed.context["cash"])
        self.assertEqual(summary["Variazione complessiva inclusi movimenti da classificare"][2],cash_end-cash_before)
        case=Case.objects.create(organization=self.org,title="Rendiconto")
        with tempfile.TemporaryDirectory() as directory,override_settings(PRIVATE_DOCUMENT_ROOT=directory):
            saved=self.client.post(path,dict(year=year,action="archive",case=case.pk))
            self.assertContains(saved,"Scarica prospetto")
            self.assertEqual(case.items.get().version_id,saved.context["saved_version"].pk)

    def test_report_sources_follow_payments_and_reversals(self):
        from core.models import CashReportOverride, CashSourceRule
        from core.cash_report import cash_statement
        path = self.path + "rendiconto/origini/"
        statement, data, _, _ = cash_statement(self.org.pk, 2026, "verifica")
        self.assertFalse(any(check["difference"] for check in statement["checks"]))
        self.assertEqual(len(data["lines"]), len({r["id_rig"] for r in data["lines"]}))
        self.assertEqual(self.client.post(path + "?tipo=gift", {"source": "1", "category": "A"}).status_code, 403)
        self.member.role = "owner"
        self.member.save()
        picks = {}
        for kind, area in [("gift", "C"), ("award", "B"), ("activity", "A"), ("invoice", "E")]:
            candidates = [r for r in data["lines"] if r.get(kind)]
            chosen = next((r for r in candidates if r.get("activity")), candidates[0])
            key = str(chosen[kind])
            picks[kind] = int(key)
            query = f"?tipo={kind}&" + ("fattura=" if kind == "invoice" else "origine=") + key
            self.assertContains(self.client.get(path + query), "Salva associazione")
            for _ in range(2):
                self.assertEqual(self.client.post(path + query, {"source": key, "category": area}).status_code, 302)
        self.assertEqual(CashSourceRule.objects.count(), 4)
        self.assertEqual(self.client.post(path + "?tipo=award", {"source": "99999999", "category":"A"}).status_code, 400)
        self.assertEqual(self.client.get(path + "?tipo=invoice&fattura=99999999").status_code, 404)
        org = Organization.objects.create(name="Ente separato")
        self.assertEqual(self.client.get(path.replace(str(self.org.pk), str(org.pk))).status_code, 404)
        _, updated, _, _ = cash_statement(self.org.pk, 2026, "verifica")
        for row in updated["lines"]:
            if row.get("invoice") == picks["invoice"]:
                self.assertEqual(row["effective_category"], "E")
            elif row.get("activity") == picks["activity"]:
                self.assertEqual(row["effective_category"], "A")
            elif row.get("gift") == picks["gift"]:
                self.assertEqual(row["effective_category"], "C")
            elif row.get("award") == picks["award"]:
                self.assertEqual(row["effective_category"], "B")
        detail = next(r for r in updated["lines"] if r.get("invoice") == picks["invoice"])
        CashReportOverride.objects.create(organization=self.org,journal_line=detail["id_rig"],category="T")
        _, final, _, _ = cash_statement(self.org.pk, 2026, "verifica")
        self.assertEqual(next(r for r in final["lines"] if r["id_rig"] == detail["id_rig"])["effective_category"], "T")
        invoice = str(picks["invoice"])
        self.client.post(path + "?tipo=invoice&fattura=" + invoice, {"source": invoice, "category": "inherit"})
        self.assertFalse(CashSourceRule.objects.filter(kind="invoice").exists())

    def test_annual_review_reuses_confirmed_rules_and_checks_cash(self):
        from unittest.mock import patch
        from core.models import CashReportRule, Case
        from tempfile import TemporaryDirectory
        from core.documents import storage
        self.member.role="owner"
        self.member.save()
        year=2026
        path=self.path+"rendiconto/"
        def row(id,year,code,area,amount):
            return dict(datreg=f"{year}-03-01",id_tes=id,id_rig=id,caucon="QAS" if area else "BON",
                        codcon=code,account="Conto",descri="Registrazione",automatic_area=area,flow=amount)
        data=dict(lines=[row(1,2025,11,None,"10"),row(2,2026,11,None,"20"),row(3,2026,12,"A","5")],
                  liquidity={str(y):[dict(label="Cassa",amount=v)] for y,v in [(2024,"0"),(2025,"10"),(2026,"35")]})
        CashReportRule.objects.create(organization=self.org,year=2025,cause="BON",counterpart=11,category="B")
        case=Case.objects.create(organization=self.org,title="Bilancio")
        cmd=dict(year=year,case=case.pk,action="archive_checked")
        with patch("core.cash_report.execute",return_value=data),TemporaryDirectory() as directory,override_settings(PRIVATE_DOCUMENT_ROOT=directory):
            page=self.client.get(path,{"year":year})
            self.assertEqual(page.context["unresolved"],1)
            self.assertEqual(page.context["reusable"],1)
            self.assertEqual(self.client.post(path,cmd).status_code,409)
            self.assertEqual(self.client.post(path,dict(year=year,action="reuse")).status_code,302)
            result=self.client.post(path,cmd)
            self.assertTrue(result.context["ready"])
            version=result.context["saved_version"]
            with storage().open(version.storage_key,"rb") as f:
                self.assertIn(b"Contropartita;Area;Flusso",f.read())
            data["liquidity"]["2026"][0]["amount"]="36"
            self.assertEqual(self.client.post(path,cmd).status_code,409)

    def test_report_to_journal(self):
        with local_admin(self.root) as db, db.cursor() as cursor:
            cursor.execute('SELECT MAX(datreg) FROM gaz_001tesmov')
            day = cursor.fetchone()[0].isoformat()
            cursor.execute("""SELECT SUM(r.import) FROM gaz_001rigmoc r
                JOIN gaz_001tesmov t ON t.id_tes=r.id_tes WHERE t.datreg=%s AND r.darave='D'""", [day])
            expected = cursor.fetchone()[0]
        period = dict(start=day, end=day)
        response = self.client.get(self.path, period)
        self.assertContains(response, 'In quadratura')
        self.assertEqual(response.context['debit'], expected)
        self.assertEqual(response.context['credit'], expected)
        account = next(r['codcon'] for r in response.context['accounts'] if r['debit'] or r['credit'])
        response = self.client.get(self.path, {**period, 'account':account})
        selected = response.context['selected_account']
        self.assertEqual(response.context['lines'][-1]['running'], selected['closing'])
        with local_admin(self.root) as db, db.cursor() as cursor:
            cursor.execute("""SELECT COALESCE(SUM(IF(r.darave='D',r.import,-r.import)),0)
                FROM gaz_001rigmoc r JOIN gaz_001tesmov t ON t.id_tes=r.id_tes
                WHERE t.datreg < %s AND r.codcon=%s""", [day,account])
            self.assertEqual(selected['opening'], cursor.fetchone()[0])
        entry = response.context['lines'][0]['id_tes']
        response = self.client.get(self.path, {**period,'account':account,'entry':entry})
        self.assertContains(response, f'Prima nota {entry}')
        lines = response.context['entry']
        self.assertEqual(sum(Decimal(r['import']) * (1 if r['darave']=='D' else -1) for r in lines), 0)
        self.assertEqual(self.client.get(self.path, {**period,'account':1,'entry':entry}).status_code,400)

    def test_filters_and_access(self):
        self.assertContains(self.client.get(self.path, dict(start='2001-02-02',end='2001-02-01')), 'precede',status_code=400)
        self.assertContains(self.client.get(self.path, dict(start='1901-01-01',end='1901-01-01')), 'Nessuna registrazione')
        self.member.delete()
        self.assertEqual(self.client.get(self.path).status_code,404)
        self.client.logout()
        self.assertEqual(self.client.get(self.path).status_code,401)



@override_settings(DEBUG=True)
class LedgerBrowser(StaticLiveServerTestCase):
    def test_workspace_drilldown(self):
        root = settings.BASE_DIR.parent / '.dev/fiscal-lab'
        org = Organization.objects.create(id=json.loads((root/'connection.json').read_text())['organization'],name='ETS browser')
        user = get_user_model().objects.create_user('ledger-browser', password='Local-ledger-42')
        Membership.objects.create(user=user,organization=org,role='viewer')
        with sync_playwright() as pw:
            browser = pw.chromium.launch(channel='chromium')
            try:
                page = browser.new_page()
                page.goto(self.live_server_url)
                page.locator('#username').fill(user.username)
                page.locator('#password').fill('Local-ledger-42')
                page.locator('#loginForm button').click()
                page.locator('#entities button').first.click()
                page.locator('#ledgerLink').click()
                page.get_by_label('Dal', exact=True).fill('2000-01-01')
                page.get_by_label('Al', exact=True).fill('2099-12-31')
                page.get_by_role('button',name='Applica periodo').click()
                page.locator('tbody a').first.click()
                page.locator('#mastro tbody a').first.click()
                expect(page.locator('#scrittura tbody tr').first).to_be_visible()
            finally:
                browser.close()
