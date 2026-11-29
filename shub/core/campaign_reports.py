from collections import defaultdict
from decimal import Decimal
from datetime import date

from .models import FundraisingCampaign


INCOME = {"gifts": "Liberalità monetarie", "goods": "Valore di mercato delle liberalità in natura",
          "other_in": "Altre entrate"}
EXPENSE = {"purchases": "Acquisto di beni", "services": "Servizi", "rent": "Noleggi e affitti",
           "promotion": "Promozione", "staff": "Personale", "volunteers": "Rimborsi ai volontari",
           "other_out": "Altre spese"}


def campaign_reports(org_id, year, rows):
    campaigns = FundraisingCampaign.objects.filter(organization_id=org_id).prefetch_related(
        "movements", "goods").order_by("starts","pk")
    reports = {}
    purpose_links, line_links = {}, {}
    for campaign in campaigns:
        totals = dict.fromkeys([*INCOME,*EXPENSE], Decimal(0))
        goods = [g for g in campaign.goods.all() if g.received.year == year]
        totals["goods"] = sum((g.market_value for g in goods),Decimal(0))
        report = reports[campaign.pk] = dict(campaign=campaign, totals=totals, goods=goods, entries=[],
                                            channels=defaultdict(Decimal), inconsistent=0)
        if campaign.purpose_id:
            purpose_links[campaign.purpose_id] = report
        for link in campaign.movements.all():
            line_links[link.journal_line] = (report,link.category)
    for r in rows:
        if int(r["datreg"][:4]) != year:
            continue
        gift = purpose_links.get(r.get("gift"))
        if gift is not None:
            report, category = gift,"gifts"
        elif int(r["id_rig"]) in line_links:
            report, category = line_links[int(r["id_rig"])]
        else:
            continue
        flow = Decimal(r["flow"])
        amount = flow if category in INCOME else -flow
        report["totals"][category] += amount
        if category == "gifts":
            report["channels"][r.get("gift_channel") or "Altro"] += amount
        report["entries"].append(dict(date=r["datreg"],entry=r["id_tes"],line=r["id_rig"],account=r["codcon"],
                                      label=(INCOME | EXPENSE)[category], amount=amount, automatic=gift is not None))
        report["inconsistent"] += r["effective_category"] != "C"
    for report in reports.values():
        totals = report["totals"]
        report["income_rows"] = [(label,totals[key]) for key,label in INCOME.items()]
        report["expense_rows"] = [(label,totals[key]) for key,label in EXPENSE.items()]
        report["income"] = sum(totals[key] for key in INCOME)
        report["expense"] = sum(totals[key] for key in EXPENSE)
        report["net"] = report["income"] - report["expense"]
        report["cash_income"] = report["income"] - totals["goods"]
        report["channels"] = sorted(report["channels"].items())
        report["needs_reason"] = report["net"] < 0 and not report["campaign"].deficit_reason
        report["complete"] = bool(report["campaign"].narrative and not report["needs_reason"] and not report["inconsistent"])
    return reports


def annual_campaigns(org_id, year, rows):
    start, end = date(year,1,1), date(year,12,31)
    return [report for report in campaign_reports(org_id,year,rows).values()
            if report["entries"] or report["goods"] or
            (report["campaign"].starts <= end and report["campaign"].ends >= start)]
