from decimal import Decimal
from unittest.mock import patch

from django.contrib.auth import get_user_model
from django.test import TestCase
from django.template.loader import render_to_string

from .annual_filing import books
from .models import CampaignMovement, FundraisingCampaign, Membership, Organization


class CampaignJourney(TestCase):
    def setUp(self):
        self.org = Organization.objects.create(name="Associazione Museo")
        self.member = Membership.objects.create(organization=self.org, role="owner",
            user=get_user_model().objects.create_user("tesoriere"))
        self.client.force_login(self.member.user)
        self.base = f"/organizations/{self.org.pk}/raccolte/"
        self.annual = f"/organizations/{self.org.pk}/contabilita/rendiconto/pratica/?year=2026"
        rows = [dict(id_rig=k,id_tes=k,codcon=3001,gift=8 if k<3 else None,gift_channel="Banca",
                     datreg=day,caucon="DON" if k<3 else "PAG",account="Conto",descri="Movimento",
                     automatic_area=None,flow=value) for k,value,day in [
                     (1,"120.00","2026-03-01"),(2,"-20.00","2026-04-01"),(3,"-50.00","2026-04-02")]]
        data = {"issuer":"Associazione Museo","tax_code":"12345678901","lines":rows,
                "liquidity":{"2024":[],"2025":[],"2026":[{"label":"Cassa","amount":"50.00"}]}}
        for name,result in [("core.cash_report.binding",{}),("core.cash_report.execute",data),
                            ("core.campaigns.binding",{}),("core.campaigns.execute",{"gift":[{"id":8,"label":"Museo"}]})]:
            mock = patch(name,return_value=result);mock.start();self.addCleanup(mock.stop)
        self.form={"action":"save","title":"Biblioteca aperta","purpose":"8","objective":"Attività culturali gratuite",
                   "starts":"2026-03-01","ends":"2026-03-31","narrative":"I volontari hanno presentato le attività in piazza."}
        self.assertEqual(self.client.post(self.base+"?year=2026",self.form).status_code,302)
        self.campaign=FundraisingCampaign.objects.get()
        self.url=self.base+f"{self.campaign.pk}/?year=2026"

    def test_collection_to_annual_balance(self):
        response=self.client.get(self.url)
        self.assertEqual(response.context["report"]["income"],Decimal("100"))
        self.assertEqual(response.context["report"]["channels"],[("Banca",Decimal("100"))])
        self.assertEqual(self.client.post(self.url,{"action":"add","line":"3","category":"gifts"}).status_code,400)
        self.assertEqual(self.client.post(self.url,{"action":"add","line":"3","category":"services"}).status_code,302)
        self.assertEqual(self.client.post(self.url,{"action":"add","line":"3","category":"services"}).status_code,400)
        self.assertEqual(self.client.post(self.url,{"action":"goods","received":"2026-03-03","description":"Tre libri",
            "market_value":"60.00","valuation":"Prezzo di mercato documentato"}).status_code,302)
        report=self.client.get(self.url).context["report"]
        self.assertEqual((report["income"],report["expense"],report["net"]),(160,50,110))
        live=books(self.member,2026)
        self.assertEqual(dict(live["statement"]["table"])["Raccolta fondi"][:3],[120,70,50])
        self.assertTrue(live["statement"]["ready"])
        page=render_to_string("core/annual_statement_pdf.html",live)
        self.assertIn("Biblioteca aperta",page)
        self.assertIn("Tre libri",page)
        self.assertIn("Prezzo di mercato documentato",page)
        self.assertTrue(self.client.get(self.url+"&pdf=1").content.startswith(b"%PDF-"))
        self.assertEqual(self.client.post(self.annual,{"action":"prepare","eligible":"on","complete":"on",
            "basis":"0","revision":live["digest"]}).status_code,302)
        self.assertEqual(self.client.post(self.url,{**self.form,"narrative":"Relazione aggiornata"}).status_code,302)
        self.assertTrue(self.client.get(self.annual).context["stale"])
        self.assertEqual(self.client.post(self.url,{"action":"remove","line":"3"}).status_code,302)
        self.assertFalse(CampaignMovement.objects.exists())

    def test_exclusivity_roles_and_year(self):
        self.assertEqual(self.client.post(self.base+"?year=2026",{**self.form,"title":"Altra campagna"}).status_code,400)
        from .campaign_reports import annual_campaigns
        self.assertFalse(annual_campaigns(self.org.pk,2025,[]))
        self.assertEqual(self.client.get(self.url.replace("year=2026","year=xyz")).status_code,400)
        self.assertEqual(self.client.post(self.url,{"action":"goods","received":"2025-01-01","description":"Bene",
              "market_value":"10","valuation":"Listino"}).status_code,400)
        self.member.role="viewer";self.member.save()
        self.assertContains(self.client.get(self.url),"Rendiconto 2026")
        self.assertEqual(self.client.post(self.url,self.form).status_code,403)
        other = Organization.objects.create(name="Altro")
        self.assertEqual(self.client.get(self.url.replace(str(self.org.pk),str(other.pk))).status_code,404)
