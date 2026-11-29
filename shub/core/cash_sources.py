from django.db import transaction
from django.http import Http404, HttpResponseBadRequest, HttpResponseForbidden
from django.shortcuts import render, redirect
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods

from .access import membership_for, session_required
from .cash_report import CATEGORIES, SOURCE_LABELS
from .finance import binding, execute
from .invoice_allocation import invoice_gross_lines
from decimal import Decimal
from .models import AuditEvent, CashSourceRule


@never_cache
@session_required
@require_http_methods(["GET", "POST"])
def cash_sources(request, organization_id):
    member = membership_for(request, organization_id)
    owner = member.role == "owner"
    if request.method == "POST" and not owner:
        return HttpResponseForbidden()
    book = binding(organization_id)
    kind = request.GET.get("tipo", "account")
    if kind not in SOURCE_LABELS:
        raise Http404
    command = {"actor": request.user.get_username()[:20]}
    if kind == "invoice":
        doc = request.GET.get("fattura", "")
        if not doc.isascii() or not doc.isdigit() or len(doc) > 10:
            raise Http404
        try:
            sources = [execute(book, {**command, "action": "report_invoice", "id": int(doc)})]
        except ValueError:
            raise Http404
    else:
        sources = execute(book, {**command, "action": "report_sources"})[kind]
    selected = request.GET.get("origine")
    if selected is not None:
        sources = [source for source in sources if str(source["id"]) == selected]
        if not sources:
            raise Http404
    year = request.GET.get("year", "")
    if not (len(year) == 4 and year.isascii() and year.isdigit() and 1901 <= int(year) <= 9998):
        year = ""
    scope = CashSourceRule.objects.filter(organization_id=organization_id, kind=kind)
    detail = sources[0].get("detail", {}) if kind == "invoice" else {}
    gross = invoice_gross_lines(detail)
    lines = detail.get("lines", [])
    if request.method == "POST" and request.POST.get("action") == "lines":
        if kind != "invoice" or not gross:
            return HttpResponseBadRequest("Le righe della fattura non sono ripartibili.")
        allowed = {f"line_{line['id']}" for line in lines}
        submitted = {key for key in request.POST if key.startswith("line_")}
        if submitted != allowed or any(len(request.POST.getlist(k)) != 1 or request.POST[k] not in [*CATEGORIES, "inherit"] for k in allowed):
            return HttpResponseBadRequest("Verifica le aree di tutte le righe della fattura.")
        line_scope = CashSourceRule.objects.filter(organization_id=organization_id, kind="line")
        with transaction.atomic():
            scope.filter(source_id=sources[0]["id"]).delete()
            for line in lines:
                value = request.POST[f"line_{line['id']}"]
                if value == "inherit":
                    line_scope.filter(source_id=line["id"]).delete()
                else:
                    line_scope.update_or_create(organization_id=organization_id, kind="line",
                        source_id=line["id"], defaults={"category":value})
            AuditEvent.objects.create(organization_id=organization_id, actor=request.user,
                                      action="cash_report.invoice_lines", target=str(sources[0]["id"]))
        return redirect(f"../?year={year}#associazioni" if year else request.get_full_path())
    if request.method == "POST":
        key, category = request.POST.get("source"), request.POST.get("category")
        if key not in {str(s["id"]) for s in sources} or category not in [*CATEGORIES, "inherit"]:
            return HttpResponseBadRequest("Origine o area non valida.")
        with transaction.atomic():
            if category == "inherit":
                scope.filter(source_id=int(key)).delete()
            else:
                CashSourceRule.objects.update_or_create(organization_id=organization_id, kind=kind, source_id=int(key),
                                                        defaults={"category": category})
            AuditEvent.objects.create(organization_id=organization_id, actor=request.user,
                action="cash_report.source_rule", target=f"{kind}/{key}/{category}")
        if year:
            return redirect(f"../?year={year}#associazioni")
        return redirect(request.get_full_path())
    saved = dict(scope.values_list("source_id", "category"))
    for source in sources:
        area = saved.get(int(source["id"]))
        source["category"] = area
        source["area_name"] = CATEGORIES.get(area)
    if gross:
        ids = [line["id"] for line in lines]
        areas = dict(CashSourceRule.objects.filter(organization_id=organization_id, kind="line",
                     source_id__in=ids).values_list("source_id","category"))
        accounts = dict(CashSourceRule.objects.filter(organization_id=organization_id, kind="account",
                        source_id__in={line["account"] for line in lines}).values_list("source_id","category"))
        for line in lines:
            line["amount"] = Decimal(gross[line["id"]]).scaleb(-2)
            line["area"] = areas.get(line["id"])
            line["account_area"] = accounts.get(line["account"])
    return render(request, "core/cash_sources.html", {"org": member.organization, "kind": kind,
        "year": year, "sources": sources, "invoice_lines": lines if gross else [], "categories": CATEGORIES, "owner": owner, "label": SOURCE_LABELS[kind]})
