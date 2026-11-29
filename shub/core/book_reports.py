import csv
from datetime import date
from decimal import Decimal
from django.http import Http404, HttpResponse, HttpResponseForbidden
from django.shortcuts import render
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods
from .access import membership_for, session_required
from .finance import binding, execute
from .ledger import LedgerFilter


REPORTS = {
    "journal": ("Libro giornale", ("Data","Prima nota","Causale","Descrizione","Documento","Conto","Sottoconto","Dare €","Avere €"),
                ("datreg","id_tes","caucon","descri","numdoc","codcon","account","debit","credit")),
    "vat": ("Movimenti IVA per registro", ("Data registrazione","Registro","Sezione","Protocollo","Documento","Prima nota","Controparte","Codice IVA","Aliquota %","Imponibile €","Imposta €"),
            ("datreg","regiva","seziva","protoc","numdoc","id_tes","partner","codiva","periva","base","tax")),
    "balance": ("Situazione economica e patrimoniale", ("Sezione","Conto","Descrizione","Importo €"),
                ("section","codcon","descri","amount")),
}


def balance_rows(accounts):
    rows = []
    totals = {name:Decimal(0) for name in ("Attività","Passività e patrimonio netto","Costi","Ricavi")}
    for row in accounts:
        economic = str(row["codcon"]).startswith(("3","4"))
        amount = Decimal(row["debit"]) - Decimal(row["credit"])
        if not economic:
            amount += Decimal(row["opening"])
        if amount:
            if economic:
                section = "Costi" if amount>0 else "Ricavi"
            else:
                section = "Attività" if amount>0 else "Passività e patrimonio netto"
            rows.append(dict(row,section=section,amount=abs(amount)))
            totals[section] += abs(amount)
    totals["Risultato economico del periodo"] = totals["Ricavi"] - totals["Costi"]
    return sorted(rows,key=lambda r:(list(totals).index(r["section"]),r["codcon"])),totals


@never_cache
@require_http_methods(["GET","POST"])
@session_required
def report(request, organization_id, kind):
    member = membership_for(request,organization_id)
    writable = member.role in ("owner","editor")
    if request.method=="POST" and not writable:
        return HttpResponseForbidden()
    book = binding(organization_id)
    if kind not in REPORTS:
        raise Http404
    title,headers,fields = REPORTS[kind]
    today = date.today()
    form = LedgerFilter({"start":request.GET.get("start",today.replace(month=1,day=1)),
                         "end":request.GET.get("end",today)})
    context = dict(org=member.organization,form=form,title=title,headers=headers,kind=kind)
    from .models import Case
    context.update(writable=writable,cases=Case.objects.filter(organization_id=organization_id,status="draft").order_by("title") if writable else [])
    if form.is_valid():
        start,end = [form.cleaned_data[k].isoformat() for k in ("start","end")]
        cmd = {"actor":request.user.get_username()[:20],"from":start,"to":end}
        totals = {}
        if kind=="balance":
            data = execute(book,{**cmd,"action":"book_report","report":"balance"})
            records,totals = balance_rows(data)
        else:
            records = execute(book,{**cmd,"action":"book_report","report":kind})
            if kind=="journal":
                totals = {label:sum((Decimal(r[key]) for r in records),Decimal(0))
                          for label,key in (("Dare","debit"),("Avere","credit"))}
            else:
                for row in records:
                    label = f"Registro {row['regiva']} · sezione {row['seziva']}"
                    for field,name in (("base","imponibile"),("tax","imposta")):
                        key = f"{label} · {name}"
                        totals[key] = totals.get(key,Decimal(0)) + Decimal(row[field])
        rows = [[r[k] for k in fields] for r in records]
        if request.GET.get("format")=="csv" or request.method=="POST":
            response = HttpResponse(content_type="text/csv; charset=utf-8")
            response["Content-Disposition"] = f'attachment; filename="{kind}-{start}-{end}.csv"'
            response.write("\ufeff")
            writer = csv.writer(response,delimiter=";")
            writer.writerow(headers)
            for row in rows:
                writer.writerow(["'"+v if isinstance(v,str) and v.lstrip().startswith(("=","+","-","@"))
                                 and k in ("descri","account","partner","numdoc") else v for k,v in zip(fields,row)])
            if request.method=="GET":
                return response
            from .report_archive import archive_report
            try:
                case,version = archive_report(member,request.POST.get("case"),f"{kind}:{start}:{end}",
                    f"{title} · {start} – {end}",f"{kind}-{start}-{end}.csv",response.content)
            except ValueError as exc:
                context["archive_error"]=str(exc)
            else:
                context.update(saved_case=case,saved_version=version)
        context.update(rows=rows,totals=totals,period=f"start={start}&end={end}",start=start,end=end)
    return render(request,"core/book_report.html",context,status=400 if form.errors else 409 if context.get("archive_error") else 200)
