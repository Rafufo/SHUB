import uuid
from datetime import date
from django.http import HttpResponseForbidden
from django.shortcuts import redirect, render
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods
from .access import membership_for, session_required
from .finance import binding, execute


@never_cache
@require_http_methods(["GET", "POST"])
@session_required
def treasury(request, organization_id):
    member = membership_for(request, organization_id)
    book = binding(organization_id)
    actor = request.user.get_username()[:20]
    writable = member.role in ("owner", "editor")
    values = {"date": date.today().isoformat(), "key": str(uuid.uuid4())}
    error = ""
    if request.method == "POST":
        if not writable:
            return HttpResponseForbidden()
        values = {k: request.POST.get(k, "") for k in ("date","source","destination","amount","description","key")}
        try:
            result = execute(book, {**values, "actor": actor, "action": "treasury_transfer"})
        except ValueError as exc:
            error = str(exc)
        else:
            return redirect(f"{request.path}?entry={result['entry']}#movimenti")
    data = execute(book, {"action": "treasury", "actor": actor})
    return render(request,"core/treasury.html",{**data,"org":member.organization,"writable":writable,
        "values":values,"error":error,"selected":request.GET.get("entry","")},status=422 if error else 200)

@never_cache
@require_http_methods(["GET"])
@session_required
def cashbook(request, organization_id):
    from decimal import Decimal
    from .ledger import LedgerFilter

    member = membership_for(request, organization_id)
    book = binding(organization_id)
    actor = request.user.get_username()[:20]
    accounts = execute(book, {"action":"treasury_accounts", "actor":actor})
    today = date.today()
    form = LedgerFilter(request.GET or {"start":today.replace(day=1), "end":today})
    context = {"org":member.organization, "accounts":accounts, "form":form}
    if form.is_valid():
        values = form.cleaned_data
        codes = {int(a["codice"]) for a in accounts}
        selected = values["account"]
        if selected is not None and selected not in codes:
            form.add_error("account", "Seleziona un conto di banca o cassa dell’ente.")
        else:
            start, end = values["start"].isoformat(), values["end"].isoformat()
            result = execute(book, {"action":"period_ledger", "actor":actor, "from":start,
                                    "to":end, "account":selected or "", "entry":""})
            balances = {int(row["codcon"]):row for row in result["accounts"]}
            running = Decimal(0)
            total = Decimal(0)
            for account in accounts:
                code = int(account["codice"])
                row = balances.get(code,{})
                opening, incoming, outgoing = (Decimal(row.get(k,0)) for k in ("opening","debit","credit"))
                closing = opening + incoming - outgoing
                account.update(opening=opening,incoming=incoming,outgoing=outgoing,closing=closing)
                total += closing
                if selected == code:
                    running = opening
                    context["current"] = account
            for line in result["lines"]:
                amount = Decimal(line["import"])
                incoming = line["darave"] == "D"
                running += amount if incoming else -amount
                line.update(incoming=amount if incoming else None,outgoing=None if incoming else amount,running=running)
            context.update(lines=result["lines"],total=total,period=f"start={start}&end={end}")
    return render(request,"core/cashbook.html",context,status=400 if form.errors else 200)
