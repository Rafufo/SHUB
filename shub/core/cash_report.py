from datetime import date
from decimal import Decimal
from django.db import transaction
from django.http import HttpResponseForbidden
from django.shortcuts import render,redirect
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods
from .access import membership_for,session_required
from .finance import binding,execute
from .models import CashReportRule, CashReportOverride, CashSourceRule, Case, AuditEvent, FundraisingCampaign, CampaignMovement
from .report_archive import archive_report
from .invoice_allocation import invoice_allocation, invoice_gross_lines, declared_shares
import json
import csv
import io

CATEGORIES = {
    "A":"Attività di interesse generale", "B":"Attività diverse","C":"Raccolta fondi",
    "D":"Attività finanziarie e patrimoniali","E":"Supporto generale","T":"Imposte della gestione",
    "F":"Investimenti, disinvestimenti e finanziamenti","TF":"Imposte su investimenti e finanziamenti",
}


SOURCE_LABELS = {
    "invoice": "Fattura", "activity": "Corso", "award": "Contributo",
    "gift": "Destinazione della donazione", "account": "Conto delle righe fattura",
}


def source_classification(row, rules):
    for kind in ("invoice", "activity", "award", "gift"):
        source_id = row.get(kind)
        if source_id and (kind, int(source_id)) in rules:
            return rules[kind, int(source_id)], SOURCE_LABELS[kind]
    if row.get("accounts"):
        accounts = set(json.loads(row["accounts"]))
        areas = {rules.get(("account", int(account))) for account in accounts}
        if len(areas) == 1 and None not in areas:
            return areas.pop(), SOURCE_LABELS["account"]
    return None, None


def pending_source(row):
    for kind in ("activity", "award", "gift"):
        if row.get(kind):
            return kind, int(row[kind])
    if row.get("accounts"):
        accounts = set(json.loads(row["accounts"]))
        if len(accounts) == 1:
            return "account", int(accounts.pop())
    if row.get("invoice"):
        return "invoice", int(row["invoice"])
    return None


def cash_statement(organization_id, year, actor):
    data=execute(binding(organization_id),dict(action="cash_report",year=year,actor=actor))
    rules=CashReportRule.objects.filter(organization_id=organization_id,year__in=[year-1,year])
    mapping={(r.year,r.cause,r.counterpart):r.category for r in rules}
    amounts={key:{y:[Decimal(0),Decimal(0)] for y in [year,year-1]} for key in [*CATEGORIES,"?"]}
    overrides = {entry.journal_line: entry for entry in CashReportOverride.objects.filter(organization_id=organization_id)}
    source_rules = {(kind, source_id): area for kind, source_id, area in
                    CashSourceRule.objects.filter(organization_id=organization_id).values_list("kind", "source_id", "category")}
    invoices = data.get("invoices") or {}
    gross = {key: invoice_gross_lines(detail) for key, detail in invoices.items()}
    line_rules = {key for (kind, key) in source_rules if kind == "line"}
    campaign_purposes = set(FundraisingCampaign.objects.filter(organization_id=organization_id,
        purpose_id__isnull=False).values_list("purpose_id",flat=True))
    campaign_lines = set(CampaignMovement.objects.filter(organization_id=organization_id).values_list("journal_line",flat=True))
    groups={}
    candidates = {}
    unresolved=0
    for row in data["lines"]:
        y=int(row["datreg"][:4])
        key=(y,row["caucon"],int(row["codcon"]))
        group_category = mapping.get(key)
        source_category, reason = source_classification(row, source_rules)
        line_override = overrides.get(int(row["id_rig"]))
        cat = source_category or group_category or row.get("automatic_area") or "?"
        parts = {}
        detail = invoices.get(str(row.get("invoice")), {})
        has_line_rule = any(line["id"] in line_rules for line in detail.get("lines", []))
        if line_override:
            cat, reason = line_override.category, "Eccezione sulla riga"
            if cat == "M":
                try:
                    values = declared_shares(line_override.shares, Decimal(row["flow"]))
                except ValueError:
                    cat, reason = "?", "Ripartizione da verificare dopo una modifica del movimento"
                else:
                    sign = 1 if Decimal(row["flow"]) > 0 else -1
                    parts = {key: value * sign for key, value in values.items()}
                    reason = "Ripartizione confermata sul movimento"
        elif row.get("gift") in campaign_purposes or int(row["id_rig"]) in campaign_lines:
            cat, reason = "C", "Raccolta fondi occasionale"
        elif detail and (source_category is None or has_line_rule and reason in (SOURCE_LABELS["account"], SOURCE_LABELS["activity"])):
            parts = invoice_allocation(row, detail, source_rules, gross[str(row["invoice"])])
            if parts:
                reason = "Righe della fattura e IVA contabilizzata"
            elif has_line_rule:
                cat, reason = "?", "Verifica le quote delle aree su questo movimento"
        if parts:
            cat = next(iter(parts)) if len(parts) == 1 else "Ripartito"
        if not reason:
            reason = "Causale e contropartita" if group_category else "Operazione contabile" if cat != "?" else ""
        row["parts"] = parts
        row["classification_reason"] = reason
        row["effective_category"] = cat
        unresolved += cat=="?"
        if cat == "?":
            candidate = ("invoice", int(row["invoice"])) if has_line_rule else pending_source(row)
            if candidate:
                kind, source_id = candidate
                item = candidates.setdefault(candidate, {"kind": kind, "id": source_id, "label": SOURCE_LABELS[kind],
                                                        "count": 0, "description": row.get("descri", "")})
                item["count"] += 1
        for area, amount in (parts or {cat: Decimal(row["flow"])}).items():
            amounts[area][y][0 if amount>0 else 1]+=abs(amount)
        if key not in groups:
            groups[key]=dict(year=y,cause=row["caucon"],code=row["codcon"],account=row["account"],
                             category=group_category or "?",pending=0,items=[])
        groups[key]["pending"] += cat=="?"
        groups[key]["items"].append(row)
    labels={**CATEGORIES,"?":"Da classificare"}
    table=[]
    for key,label in labels.items():
        cells=[]
        for y in (year,year-1):
            inc,out=amounts[key][y]
            cells.extend([inc,out,inc-out])
        table.append((label,cells))
    summary=[]
    for label,keys in [("Totale gestione","ABCDE"),("Gestione dopo le imposte","ABCDET"),
                       ("Investimenti e finanziamenti dopo le imposte",["F","TF"]),
                       ("Variazione complessiva inclusi movimenti da classificare",list(labels))]:
        cells=[]
        for y in (year,year-1):
            inc=sum(amounts[k][y][0] for k in keys)
            out=sum(amounts[k][y][1] for k in keys)
            cells.extend([inc,out,inc-out])
        summary.append((label,cells))
    liquidity={int(y):{r["label"]:Decimal(r["amount"]) for r in rows} for y,rows in data["liquidity"].items()}
    cash=[(name,liquidity[year].get(name,0),liquidity[year-1].get(name,0)) for name in ("Cassa","Depositi bancari e postali")]
    checks=[]
    for y in (year,year-1):
        opening=sum(liquidity.get(y-1,{}).values(),Decimal(0))
        closing=sum(liquidity[y].values(),Decimal(0))
        flow=sum((by_year[y][0]-by_year[y][1] for by_year in amounts.values()),Decimal(0))
        checks.append(dict(year=y,opening=opening,flow=flow,closing=closing,difference=closing-opening-flow))
    ready=bool(data["lines"]) and unresolved==0 and not any(c["difference"] for c in checks)
    reusable=sum(1 for (y,cause,code),g in groups.items() if y==year and g["pending"] and
                 (y,cause,code) not in mapping and (y-1,cause,code) in mapping)
    context=dict(checks=checks,ready=ready,reusable=reusable,year=year,previous=year-1,
        candidates=sorted(candidates.values(),key=lambda item: -item["count"]),
        table=table,summary=summary,cash=cash,groups=groups.values(),categories=CATEGORIES,unresolved=unresolved)
    return context, data, mapping, groups


@never_cache
@session_required
@require_http_methods(["GET","POST"])
def cash_report(request,organization_id):
    member=membership_for(request,organization_id)
    source=request.POST if request.method=="POST" else request.GET
    year=source.get("year",str(date.today().year))
    if not year.isascii() or not year.isdigit() or len(year)!=4 or not 1901<=int(year)<=9998:
        return render(request,"core/cash_report.html",{"error":"Anno non valido."},status=400)
    year=int(year)
    context,data,mapping,groups=cash_statement(organization_id,year,request.user.get_username()[:20])
    context.update(org=member.organization,owner=member.role=="owner")
    if request.method=="POST" and source.get("action") not in ("archive","archive_checked"):
        if member.role!="owner":
            return HttpResponseForbidden()
        if source.get("action")=="reuse":
            for (y,cause,code),group in groups.items():
                prior=mapping.get((y-1,cause,code))
                if y==year and prior and group["pending"] and (y,cause,code) not in mapping:
                    CashReportRule.objects.get_or_create(organization_id=organization_id,year=y,cause=cause,
                        counterpart=code,defaults={"category":prior})
            return redirect(request.path+f"?year={year}#associazioni")
        if source.get("action") in ("override", "split"):
            row = next((r for r in data["lines"] if str(r["id_rig"]) == source.get("journal_line")), None)
            if row is None:
                return render(request,"core/cash_report.html",{"error":"Riga non valida."},status=400)
            category = source.get("category")
            shares = {}
            if source["action"] == "split":
                try:
                    shares = declared_shares({k: source.get("part_"+k, "") for k in CATEGORIES}, Decimal(row["flow"]))
                except ValueError as exc:
                    context["archive_error"] = str(exc)
                    return render(request,"core/cash_report.html",context,status=400)
                category = "M"
            elif category not in [*CATEGORIES, "inherit"]:
                return render(request,"core/cash_report.html",{"error":"Area non valida."},status=400)
            with transaction.atomic():
                key = dict(organization_id=organization_id,journal_line=row["id_rig"])
                if category == "inherit":
                    CashReportOverride.objects.filter(**key).delete()
                else:
                    CashReportOverride.objects.update_or_create(**key, defaults={
                        "category":category,"shares":{k: str(v) for k,v in shares.items()}})
                AuditEvent.objects.create(organization_id=organization_id,actor=request.user,
                                          action="cash_report.line_rule",target=f"{row['id_rig']}/{category}")
            return redirect(request.path+f"?year={year}#associazioni")
        key=(source.get("rule_year"),source.get("cause"),source.get("account"))
        allowed={(str(y),cause,str(code)) for y,cause,code in groups}
        if key not in allowed or source.get("category") not in CATEGORIES:
            return render(request,"core/cash_report.html",{"error":"Associazione non valida."},status=400)
        CashReportRule.objects.update_or_create(organization_id=organization_id,year=int(key[0]),
            cause=key[1],counterpart=int(key[2]),defaults={"category":source["category"]})
        return redirect(request.path+f"?year={year}#associazioni")
    if member.role in ("owner","editor"):
        context["cases"]=Case.objects.filter(organization=member.organization,status="draft").order_by("title")
    if request.method=="POST":
        if member.role not in ("owner","editor"):
            return HttpResponseForbidden()
        checked=source.get("action")=="archive_checked"
        if checked and (not context["ready"] or member.role!="owner"):
            context["archive_error"]="Servono tutte le classificazioni, quadrature a zero e conferma del responsabile."
            return render(request,"core/cash_report.html",context,status=409)
        buf=io.StringIO()
        writer=csv.writer(buf,delimiter=";")
        writer.writerow(["Rendiconto per cassa - controlli contabili superati" if checked else "Rendiconto per cassa - prospetto di lavoro",year,year-1])
        writer.writerow(["Righe da classificare",context["unresolved"]])
        writer.writerow(["Area",f"Entrate {year}",f"Uscite {year}",f"Saldo {year}",
                         f"Entrate {year-1}",f"Uscite {year-1}",f"Saldo {year-1}"])
        writer.writerows([label,*values] for label,values in context["table"]+context["summary"])
        writer.writerow(["Esercizio","Saldo iniziale","Flusso netto","Saldo finale","Differenza di quadratura"])
        writer.writerows([r["year"],r["opening"],r["flow"],r["closing"],r["difference"]] for r in context["checks"])
        writer.writerow(["Liquidità finale",year,year-1])
        writer.writerows(context["cash"])
        if checked:
            writer.writerow(["Esercizio","Data","Prima nota","Riga","Contropartita","Area","Flusso","Origine associazione","ID fattura"])
            for row in data["lines"]:
                for area, value in (row["parts"] or {row["effective_category"]: row["flow"]}).items():
                    writer.writerow([row["datreg"][:4],row["datreg"],row["id_tes"],row["id_rig"],
                                     row["codcon"],area,value,row["classification_reason"],row.get("invoice") or ""])
        suffix="-controllato" if checked else ""
        try:
            case,version=archive_report(member,source.get("case"),f"cash-E:{year}{suffix}",
                f"Rendiconto per cassa · {year}{suffix}",f"rendiconto-cassa-{year}{suffix}.csv",buf.getvalue().encode("utf-8-sig"))
        except ValueError as exc:
            context["archive_error"]=str(exc)
            return render(request,"core/cash_report.html",context,status=409)
        context.update(saved_version=version,saved_case=case)
    return render(request,"core/cash_report.html",context)
