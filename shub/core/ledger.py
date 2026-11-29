import csv
from datetime import date
from decimal import Decimal

from django import forms
from django.http import HttpResponse
from django.shortcuts import render
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_GET

from .access import membership_for, session_required
from .finance import binding, execute


class LedgerFilter(forms.Form):
    start = forms.DateField(label="Dal", widget=forms.DateInput(attrs={"type": "date"}))
    end = forms.DateField(label="Al", widget=forms.DateInput(attrs={"type": "date"}))
    account = forms.IntegerField(required=False, min_value=1)
    entry = forms.IntegerField(required=False, min_value=1)

    def clean(self):
        values = super().clean()
        if values.get("start") and values.get("end") and values["end"] < values["start"]:
            self.add_error("end", "La data finale precede quella iniziale.")
        return values


@never_cache
@require_GET
@session_required
def ledger(request, organization_id):
    member = membership_for(request, organization_id)
    config = binding(organization_id)
    today = date.today()
    form = LedgerFilter(request.GET or {"start": today.replace(month=1, day=1), "end": today})
    context = {"org": member.organization, "form": form}
    status = 400
    if form.is_valid():
        values = form.cleaned_data
        start, end = (values[key].isoformat() for key in ("start", "end"))
        try:
            report = execute(config, {"action": "period_ledger", "actor": request.user.username,
                "from": start, "to": end, "account": values["account"] or "", "entry": values["entry"] or ""})
        except ValueError as exc:
            form.add_error(None, str(exc))
        else:
            debit = credit = Decimal(0)
            opening_total = closing_total = running = Decimal(0)
            for row in report["accounts"]:
                row["debit"], row["credit"] = Decimal(row["debit"]), Decimal(row["credit"])
                row["delta"] = row["debit"] - row["credit"]
                row["opening"] = Decimal(row["opening"])
                row["closing"] = row["opening"] + row["delta"]
                opening_total += row["opening"]
                closing_total += row["closing"]
                if int(row["codcon"]) == values["account"]:
                    running = row["opening"]
                    context["selected_account"] = row
                debit += row["debit"]
                credit += row["credit"]
            for line in report["lines"]:
                amount = Decimal(line["import"])
                running += amount if line["darave"] == "D" else -amount
                line["running"] = running
            context.update(report, debit=debit, credit=credit, opening_total=opening_total, closing_total=closing_total,
                           balanced=opening_total == closing_total == 0 and debit == credit,
                           account=values["account"], selected_entry=values["entry"],
                           period=f"start={start}&end={end}")
            if request.GET.get("format") == "csv":
                response = HttpResponse(content_type="text/csv; charset=utf-8")
                account = values["account"]
                filename = f"mastro-{account}" if account else "bilancino"
                response["Content-Disposition"] = f'attachment; filename="{filename}-{start}-{end}.csv"'
                response.write("\ufeff")
                writer = csv.writer(response,delimiter=";")
                def safe(value):
                    return "'"+value if isinstance(value,str) and value.lstrip().startswith(("=","+","-","@")) else value
                if account:
                    writer.writerow(["Conto","Data","Prima nota","Descrizione","Documento","Dare","Avere","Saldo"])
                    selected = context.get("selected_account",{})
                    writer.writerow([account,start,"","Saldo iniziale","","","",selected.get("opening",0)])
                    for r in report["lines"]:
                        writer.writerow([account,r["datreg"],r["id_tes"],safe(r["descri"]),safe(r["numdoc"]),
                                         r["import"] if r["darave"]=="D" else "",
                                         r["import"] if r["darave"]=="A" else "",r["running"]])
                    writer.writerow([account,end,"","Saldo finale","","","",selected.get("closing",0)])
                else:
                    writer.writerow(["Conto","Descrizione","Saldo iniziale","Dare","Avere","Saldo finale"])
                    for r in report["accounts"]:
                        writer.writerow([r["codcon"],safe(r["descri"]),r["opening"],r["debit"],r["credit"],r["closing"]])
                return response
            status = 200
    return render(request, "core/ledger.html", context, status=status)
