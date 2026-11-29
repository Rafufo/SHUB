from datetime import date
from decimal import Decimal
from io import BytesIO
from unittest.mock import patch

from django.contrib.auth import get_user_model
from django.core.files.uploadedfile import SimpleUploadedFile
from django.test import Client, TestCase
from pypdf import PdfReader

from .five_mille import anniversary
from .five_mille_models import FiveMilleReport
from .five_mille_rules import channel, deadlines
from .models import AuditEvent, FiveMilleExpense, FiveMilleGrant, Membership, Organization


class FiveMilleJourney(TestCase):
    def setUp(self):
        self.org = Organization.objects.create(name="Museo")
        self.member = Membership.objects.create(organization=self.org,role="owner",user=get_user_model().objects.create_user("tesoriere"))
        self.client.force_login(self.member.user)
        self.base=f"/organizations/{self.org.pk}/cinque-per-mille/"
        def row(i,amount,day,bank=1):
            return dict(line_id=i,entry=i+10,day=day,label="Registrazione",amount=amount,bank_payment=bank)
        self.credits=[row(1,"19999.99","2025-10-01"),row(2,"20000","2026-01-02")]
        self.expenses=[row(3,"12000","2026-01-30"),row(4,"500","2026-10-02"),row(5,"300","2026-03-01",0)]
        def ledger(member,start,end,kind):
            source=self.credits if kind=="credits" else self.expenses
            return {"issuer":{"name":"Museo","tax":"12345678901"},"rows":[r for r in source if start<=date.fromisoformat(r["day"])<=end]}
        fake=patch("core.five_mille.ledger",side_effect=ledger);fake.start();self.addCleanup(fake.stop)
        clock=patch("core.five_mille.timezone.localdate",return_value=date(2026,11,13));clock.start();self.addCleanup(clock.stop)

    def open_grant(self,credit=1,year=2024):
        r=self.client.post(self.base+"?year="+self.credits[credit-1]["day"][:4],
                           dict(action="open",credit=credit,fiscal_year=year,confirm="on"))
        self.assertEqual(r.status_code,302,r.content[:180])
        return r.url

    def spend(self,url,amount,phase="A",line=3,category="2"):
        return self.client.post(url,dict(action="expense",line=line,amount=amount,phase=phase,
            category=category,reference="Ricevuta museo",eligible="on"))

    def test_native_accredit_to_official_forms_and_annex(self):
        url=self.open_grant()
        r=self.client.post(url,dict(action="settings",narrative="Laboratori culturali",reserve="1000",
            resolution_date="2025-12-03",resolution="Verbale 3. Progetto triennale"))
        self.assertEqual(r.status_code,302)
        self.assertEqual(self.spend(url,"11900").status_code,302)
        self.assertEqual(self.spend(url,"101","B").status_code,400)
        self.assertEqual(self.spend(url,"100","B").status_code,302)
        self.assertEqual(self.spend(url,"10","A",line=4).status_code,400)
        self.assertEqual(self.spend(url,"10","B",line=5,category="4.3").status_code,400)
        self.assertEqual(self.spend(url,"500","B",line=4).status_code,302)
        for phase,expected in [("A",{"Costi di funzionamento":"11.900,00","Accantonamento":"1.000,00",
                                     "Totale spese":"12.900,00","Data percepimento contributo 2015":"01/10/2025","denom":"Museo"}),
                               ("B",{"Spese di funzionamento":"600,00","Importo percepito":"1.000,00","Totale":"600,00"})]:
            response=self.client.get(url,{"file":"model","phase":phase})
            self.assertEqual(response.status_code,200)
            reader=PdfReader(BytesIO(response.content))
            fields=reader.get_fields()
            widgets={}
            for page in reader.pages:
                for annotation in page.get("/Annots",[]):
                    w=annotation.get_object()
                    if w.get("/Subtype")=="/Widget":
                        widgets[w.get("/T")]=w
            for name,value in {**expected,"Data percepimento contributo 2016":"2024"}.items():
                self.assertEqual(fields[name]["/V"],value)
                self.assertEqual(widgets[name]["/V"],value)
                self.assertTrue(widgets[name]["/AP"]["/N"].get_data())
            for kind in ["evidence","report"]:
                r=self.client.get(url,{"file":kind,"phase":phase})
                self.assertEqual(r.status_code,200)
                self.assertIn("2024",PdfReader(BytesIO(r.content)).pages[0].extract_text())
        self.expenses[0]["amount"]="100"
        self.assertEqual(self.client.get(url,{"file":"model"}).status_code,409)

    def test_budget_roles_and_threshold(self):
        url=self.open_grant(2,2025)
        self.assertContains(self.client.get(url),"Apri la piattaforma del Ministero")
        self.assertEqual(self.client.get(url,{"file":"model"}).status_code,404)
        self.assertEqual(self.spend(url,"10000").status_code,302)
        small=self.open_grant()
        self.assertEqual(self.spend(small,"2000.01").status_code,400)
        self.assertEqual(self.spend(small,"2000").status_code,302)
        self.assertEqual(self.client.post(url,dict(action="settings",reserve="10001",resolution_date="2026-01-03",
                                                  resolution="Assemblea")).status_code,400)
        self.assertEqual(self.client.post(url,dict(action="settings",reserve="0",published="2026-09-03",
                                                  public_url="https://museo.example/rendiconto")).status_code,302)
        self.assertEqual(self.client.get(url).context["communicate"],date(2026,9,10))
        self.member.role="viewer";self.member.save()
        self.assertEqual(self.spend(url,"1").status_code,403)
        self.assertEqual(anniversary(date(2024,2,29),1),date(2025,2,28))
        self.assertEqual(FiveMilleExpense.objects.count(),2)

    # --- D.D. 257/2026: percorsi, versioni conservate, invio assistito e ricevute ---
    def finalize(self,url,phase="A",**extra):
        data=dict(action="finalize",phase=phase,drafted_on="2026-09-30",place="Roma",representative="Anna Bianchi",
                  representative_tax="BNCNNA80A41H501U",confirm="on")
        data.update(extra)
        return self.client.post(url,data)

    def version(self,phase="A"):
        return FiveMilleReport.objects.filter(phase=phase,withdrawn_at__isnull=True).latest("number")

    def upload(self,name,content):
        return SimpleUploadedFile(name,content)

    def test_route_by_financial_year_and_threshold(self):
        def grant(year,amount):
            return FiveMilleGrant(organization=self.org,fiscal_year=year,credit_line=1,received=date(2026,1,2),amount=Decimal(amount))
        self.assertEqual(channel(grant(2020,"25000")),"pec")
        self.assertEqual(channel(grant(2020,"100")),"archive")
        self.assertEqual(channel(grant(2021,"19999.99")),"archive")
        self.assertEqual(channel(grant(2021,"20000")),"platform")
        due=deadlines(grant(2025,"20000"))
        self.assertEqual((due["draft"],due["transmit"],due["publish"],due["reserve"]),
                         (date(2027,1,2),date(2027,2,1),date(2027,3,3),date(2029,1,2)))
        self.assertNotIn("transmit",deadlines(grant(2025,"19999.99")))
        small=self.open_grant()
        self.assertContains(self.client.get(small),"nessuna trasmissione né comunicazione al Ministero")
        self.assertEqual(self.client.post(self.base+"?year=2026",dict(action="open",credit=2,fiscal_year=2019,confirm="on")).status_code,400)

    def test_archive_version_freezes_documents_and_locks_imputations(self):
        url=self.open_grant()
        self.assertEqual(self.client.post(url,dict(action="settings",narrative="Laboratori culturali",reserve="0")).status_code,302)
        self.assertEqual(self.spend(url,"1500").status_code,302)
        self.assertEqual(self.finalize(url,representative_tax="NONVALIDO").status_code,400)
        self.assertEqual(self.finalize(url,drafted_on="2025-09-30").status_code,400)
        self.assertEqual(self.finalize(url).status_code,302)
        v=self.version()
        self.assertEqual((v.channel,v.number,v.rules,v.snapshot["spent"]),("archive",1,"D.D. 257/2026","1500.00"))
        fields=PdfReader(BytesIO(bytes(v.model_pdf))).get_fields()
        self.assertEqual((fields["rapp legale"]["/V"],fields["cf"]["/V"],fields["Luogo 3"]["/V"],fields["Data 3"]["/V"]),
                         ("Anna Bianchi","BNCNNA80A41H501U","Roma","30/09/2026"))
        self.assertEqual(fields["Costi di funzionamento"]["/V"],"1.500,00")
        # Imputazioni e relazione del prospetto conservato restano bloccate.
        self.assertContains(self.spend(url,"10"),"versione conservata",status_code=400)
        item=FiveMilleExpense.objects.get()
        self.assertContains(self.client.post(url,dict(action="remove",item=item.pk)),"versione conservata",status_code=400)
        self.assertContains(self.client.post(url,dict(action="settings",narrative="Testo cambiato",reserve="0")),"versione conservata",status_code=400)
        self.assertEqual(self.client.post(url,dict(action="settings",narrative="Laboratori culturali",reserve="0",published="2026-10-01",
                                                   public_url="https://museo.example/5x1000")).status_code,302)
        self.assertContains(self.finalize(url),"Esiste già una versione",status_code=400)
        for kind in ("model","report","evidence"):
            r=self.client.get(url,{"version":v.pk,"file":kind})
            self.assertEqual(r.status_code,200)
            self.assertTrue(r.content.startswith(b"%PDF-"))
        self.assertEqual(self.client.get(url,{"version":v.pk,"file":"receipt"}).status_code,404)
        FiveMilleReport.objects.filter(pk=v.pk).update(report_pdf=b"%PDF-alterato")
        self.assertEqual(self.client.get(url,{"version":v.pk,"file":"report"}).status_code,409)
        # Nessun invio previsto sotto soglia.
        self.assertEqual(self.client.post(url,dict(action="send",version=v.pk,sent_on="2026-10-01",reference="X",
                                                   receipt=self.upload("r.pdf",b"%PDF-1.4 ricevuta"),confirm="on")).status_code,400)
        # Il ritiro conserva lo storico e sblocca le imputazioni.
        self.assertEqual(self.client.post(url,dict(action="withdraw",version=v.pk,reason="Errore di voce",confirm="on")).status_code,302)
        self.assertEqual(self.client.post(url,dict(action="remove",item=item.pk)).status_code,302)
        self.assertEqual(self.spend(url,"1000",category="3").status_code,302)
        self.assertEqual(self.finalize(url).status_code,302)
        self.assertEqual([(r.number,bool(r.withdrawn_at)) for r in FiveMilleReport.objects.order_by("number")],[(1,True),(2,False)])
        self.assertEqual(self.version().snapshot["totals"]["3"],"1000.00")
        self.assertIn("five_mille.finalize",AuditEvent.objects.values_list("action",flat=True))

    def test_platform_requires_balanced_total_and_records_receipts(self):
        url=self.open_grant(2,2025)
        self.assertEqual(self.spend(url,"12000").status_code,302)
        self.assertContains(self.finalize(url),"totale generale deve coincidere",status_code=400)
        self.assertEqual(self.finalize(url,refund="8000").status_code,400)
        self.assertContains(self.finalize(url,refund="9000",refund_date="2026-06-01",refund_trn="TRN1"),"superano",status_code=400)
        self.assertEqual(self.finalize(url,refund="8000",refund_date="2026-06-01",refund_trn="TRN1").status_code,302)
        v=self.version()
        self.assertEqual((v.channel,v.model_pdf,v.snapshot["refund"]["amount"],v.snapshot["residual"]),("platform",None,"8000","0.00"))
        page=self.client.get(url)
        self.assertContains(page,"Nuovo Rendiconto")
        self.assertContains(page,"Restituzione = 8000")
        send=lambda **kw:self.client.post(url,dict(action="send",version=v.pk,confirm="on",**kw))
        self.assertContains(send(sent_on="2026-11-13",reference="RND-1",receipt=self.upload("ricevuta.txt",b"non un pdf")),
                            "PDF del rendiconto scaricato",status_code=400)
        self.assertEqual(send(sent_on="2025-01-01",reference="RND-1",receipt=self.upload("r.pdf",b"%PDF-1.4 piattaforma")).status_code,400)
        self.assertEqual(send(sent_on="2026-11-13",reference="RND-1",receipt=self.upload("rendiconto.pdf",b"%PDF-1.4 piattaforma")).status_code,302)
        v.refresh_from_db()
        self.assertEqual((v.sent_on,v.reference,bytes(v.receipt)),(date(2026,11,13),"RND-1",b"%PDF-1.4 piattaforma"))
        self.assertContains(send(sent_on="2026-11-13",reference="RND-2",receipt=self.upload("r.pdf",b"%PDF-1.4 altro")),"già registrato",status_code=400)
        self.assertEqual(self.client.get(url,{"version":v.pk,"file":"receipt"}).content,b"%PDF-1.4 piattaforma")
        link=lambda day:self.client.post(url,dict(action="link",version=v.pk,link_on=day,confirm="on"))
        self.assertContains(link("2026-11-13"),"pubblicazione",status_code=400)
        self.client.post(url,dict(action="settings",reserve="0",published="2026-11-12",public_url="https://museo.example/5x1000"))
        self.assertEqual(link("2026-11-11").status_code,400)
        self.assertEqual(link("2026-11-13").status_code,302)
        self.assertEqual(FiveMilleReport.objects.get(pk=v.pk).link_on,date(2026,11,13))

    def test_2020_pec_route_reserve_and_reversals(self):
        url=self.open_grant(2,2020)
        self.assertEqual(self.client.post(url,dict(action="settings",narrative="Progetto",reserve="5000",resolution_date="2026-01-10",
                                                  resolution="Delibera 1 · progetto triennale")).status_code,302)
        self.assertEqual(self.spend(url,"12000").status_code,302)
        self.assertContains(self.finalize(url,phase="B"),"segue il rendiconto principale",status_code=400)
        self.assertContains(self.finalize(url,refund="10",refund_date="2026-06-01",refund_trn="T"),"solo nel rendiconto principale",status_code=400)
        self.assertEqual(self.finalize(url).status_code,302)
        a=self.version()
        self.assertEqual((a.channel,a.snapshot["residual"]),("pec","3000.00"))
        page=self.client.get(url)
        self.assertContains(page,"rendicontazione5xmille@pec.lavoro.gov.it")
        self.assertContains(page,"12345678901 - Museo - rendiconto - anno finanziario 2020")
        self.assertEqual(self.spend(url,"500","B",line=4).status_code,302)
        self.assertEqual(self.finalize(url,phase="B").status_code,302)
        self.assertContains(self.client.post(url,dict(action="withdraw",version=a.pk,reason="x",confirm="on")),"accantonamento collegato",status_code=400)
        self.assertEqual(self.client.post(url,dict(action="send",version=a.pk,sent_on="2026-11-13",reference="PEC-1",
                                                   receipt=self.upload("consegna.eml",b"From: posta-certificata"),confirm="on")).status_code,302)
        # Storno in GAzie di un pagamento di una versione conservata: avviso e nessuna nuova redazione.
        self.expenses[0]["amount"]="100"
        self.assertContains(self.client.get(url),"movimenti ora stornati o modificati")
        b=self.version("B")
        self.client.post(url,dict(action="withdraw",version=b.pk,reason="Storno",confirm="on"))
        self.assertContains(self.finalize(url,phase="B"),"stornati o modificati",status_code=400)

    def test_versions_are_isolated_and_owner_only(self):
        url=self.open_grant()
        self.spend(url,"100")
        self.finalize(url)
        v=self.version()
        viewer=get_user_model().objects.create_user("lettore")
        Membership.objects.create(organization=self.org,role="viewer",user=viewer)
        reader=Client();reader.force_login(viewer)
        self.assertEqual(reader.get(url,{"version":v.pk,"file":"report"}).status_code,200)
        self.assertEqual(reader.post(url,dict(action="withdraw",version=v.pk,reason="x",confirm="on")).status_code,403)
        other=Organization.objects.create(name="Altro")
        outsider=get_user_model().objects.create_user("esterno")
        Membership.objects.create(organization=other,role="owner",user=outsider)
        foreign=Client();foreign.force_login(outsider)
        self.assertEqual(foreign.get(url,{"version":v.pk,"file":"report"}).status_code,404)
        other_grant=FiveMilleGrant.objects.create(organization=other,fiscal_year=2024,credit_line=99,received=date(2026,1,2),amount=100)
        self.assertEqual(self.client.get(f"/organizations/{other.pk}/cinque-per-mille/{other_grant.pk}/").status_code,404)
        self.assertEqual(self.client.post(url,dict(action="withdraw",version=999999,reason="x",confirm="on")).status_code,400)
        self.assertIsNone(FiveMilleReport.objects.get(pk=v.pk).withdrawn_at)
