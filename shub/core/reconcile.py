import csv
import io
import re
from datetime import date, timedelta
from decimal import Decimal

from django.db import IntegrityError, transaction
from django.core.files.uploadedfile import SimpleUploadedFile
from django.shortcuts import get_object_or_404, redirect, render
from django.http import HttpResponseForbidden
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods

from .access import membership_for, session_required
from .finance import binding, execute
from .document_reading import ready_table
from .models import BankStatementLine, BankMatchPart


def import_statement(upload, organization, account, source_pdf=None):
    if not upload or upload.size > 2_000_000:
        raise ValueError("Seleziona un CSV UTF-8 fino a 2 MB.")
    reader = csv.DictReader(io.StringIO(upload.read().decode("utf-8-sig")), delimiter=";", strict=True)
    if reader.fieldnames != ["riferimento","data","importo","descrizione"]:
        raise ValueError("Le intestazioni devono corrispondere al formato indicato.")
    added = seen = 0
    with transaction.atomic():
        for row in reader:
            seen += 1
            reference = (row["riferimento"] or "").strip()
            amount = (row["importo"] or "").strip().replace(",",".")
            description = (row["descrizione"] or "").strip()
            if (None in row or not reference or len(reference)>120 or len(description)>250
                    or not re.fullmatch(r"[+-]?\d{1,12}(?:\.\d{1,2})?",amount) or not Decimal(amount)):
                raise ValueError(f"Riga {reader.line_num}: riferimento, descrizione o importo non valido.")
            try:
                booked = date.fromisoformat(row["data"] or "")
                if not 1900 <= booked.year <= 9998:
                    raise ValueError()
            except ValueError:
                raise ValueError(f"Riga {reader.line_num}: data non valida.") from None
            values = dict(booked=booked,amount=Decimal(amount),description=description)
            item,created = BankStatementLine.objects.get_or_create(organization=organization,account=account,
                reference=reference,defaults={**values,'source_pdf':source_pdf})
            if any(getattr(item,k)!=v for k,v in values.items()):
                raise ValueError(f"Riga {reader.line_num}: riferimento già presente con dati diversi.")
            added += created
        if not seen:
            raise ValueError("Il file non contiene movimenti.")
    return added


def import_pdf_statement(organization, account, reading_id):
    job = ready_table(organization,reading_id,'statement')
    output = io.StringIO(newline='')
    writer = csv.writer(output,delimiter=';')
    writer.writerow(['riferimento','data','importo','descrizione'])
    writer.writerows((row['reference'],row['date'],row['bank_amount'],row['description']) for row in job.result['rows'])
    csv_upload = SimpleUploadedFile('movimenti.csv',output.getvalue().encode('utf-8'))
    return import_statement(csv_upload,organization,account,source_pdf=job.version)


def candidates(book, actor, item, net=False):
    report = execute(book,dict(action="period_ledger",actor=actor,account=item.account,entry="",
        **{"from":(item.booked-timedelta(days=7)).isoformat(),"to":(item.booked+timedelta(days=7)).isoformat()}))
    taken = set(BankMatchPart.objects.filter(organization=item.organization)
                .values_list("journal_line",flat=True))
    choices = []
    for row in report["lines"]:
        signed = Decimal(row["import"]) * (1 if row["darave"]=="D" else -1)
        if int(row["id_rig"]) in taken or not signed:
            continue
        if net or (signed * item.amount > 0 and abs(signed) <= abs(item.amount)):
            choices.append(dict(row,signed=signed))
    return choices


def match_statement(book, actor, item, ids, user, net=False):
    if not ids or len(set(ids)) != len(ids):
        raise ValueError("Seleziona una o più scritture distinte.")
    available = {str(r["id_rig"]):r for r in candidates(book,actor,item,net)}
    if any(key not in available for key in ids):
        raise ValueError("Una delle scritture selezionate non è disponibile.")
    rows = [available[key] for key in ids]
    if net and (item.amount <= 0 or not any(row["signed"] < 0 for row in rows)):
        raise ValueError("Per un accredito netto seleziona anche la scrittura di addebito della commissione.")
    if sum(row["signed"] for row in rows) != item.amount:
        raise ValueError("La somma delle scritture deve coincidere con il movimento bancario.")
    with transaction.atomic():
        first = rows[0]
        updated = BankStatementLine.objects.filter(pk=item.pk,journal_line__isnull=True).update(
            journal_line=first["id_rig"],journal_entry=first["id_tes"],matched_by=user,matched_at=timezone.now())
        if not updated:
            raise ValueError("Movimento già abbinato.")
        BankMatchPart.objects.bulk_create([BankMatchPart(statement=item,organization_id=item.organization_id,
            journal_line=row["id_rig"],journal_entry=row["id_tes"]) for row in rows])


@never_cache
@session_required
@require_http_methods(["GET","POST"])
def reconcile(request, organization_id):
    member = membership_for(request,organization_id)
    book = binding(organization_id)
    actor = request.user.get_username()[:20]
    accounts = execute(book,dict(action="treasury_accounts",actor=actor))
    source = request.POST if request.method=="POST" else request.GET
    code = source.get("account",str(accounts[0]["codice"]) if accounts else "")
    if not any(str(a["codice"])==code for a in accounts):
        return render(request,"core/reconcile.html",{"error":"Conto non disponibile.","accounts":accounts},status=400)
    items = BankStatementLine.objects.filter(organization=member.organization,account=code)
    writable = member.role in ("owner","editor")
    error = ""
    choices = []
    selected = None
    if source.get("line"):
        selected = get_object_or_404(items,pk=source["line"]) if source["line"].isdigit() else None
    net = bool(selected and selected.amount > 0 and source.get("mode")=="net")
    if request.method=="POST":
        if not writable:
            return HttpResponseForbidden()
        try:
            action=source.get("action")
            if action=="import":
                import_statement(request.FILES.get("file"),member.organization,code)
            elif action=="import_pdf":
                import_pdf_statement(member.organization,code,source.get('reading_id'))
            elif action=="match" and selected and selected.journal_line is None:
                match_statement(book,actor,selected,source.getlist("journal_line"),request.user,net)
            elif action=="undo" and selected and str(selected.journal_line)==source.get("journal_line"):
                with transaction.atomic():
                    if not items.filter(pk=selected.pk,journal_line=selected.journal_line,matched_at=selected.matched_at).update(
                            journal_line=None,journal_entry=None,matched_by=None,matched_at=None):
                        raise ValueError("Abbinamento modificato. Aggiorna la pagina.")
                    selected.parts.all().delete()
            else:
                raise ValueError("Operazione non disponibile.")
            return redirect(f"{request.path}?account={code}")
        except (ValueError,csv.Error) as exc:
            error=str(exc)
        except IntegrityError:
            error="Movimento già abbinato. Aggiorna la pagina."
    if selected and selected.journal_line is None:
        choices=candidates(book,actor,selected,net)
    return render(request,"core/reconcile.html",dict(org=member.organization,accounts=accounts,code=code,
        items=items.prefetch_related("parts").order_by("-booked","reference"),selected=selected,candidates=choices,
        writable=writable,net=net,error=error),status=422 if error else 200)


@never_cache
@session_required
@require_http_methods(["GET"])
def reconciliation_period(request, organization_id):
    from .ledger import LedgerFilter

    member = membership_for(request, organization_id)
    book = binding(organization_id)
    actor = request.user.get_username()[:20]
    accounts = execute(book, dict(action="treasury_accounts", actor=actor))
    today = date.today()
    params = {"start": today.replace(day=1), "end": today,
              "account": accounts[0]["codice"] if accounts else ""}
    params.update(request.GET.dict())
    form = LedgerFilter(params)
    context = dict(org=member.organization, accounts=accounts, form=form)
    if form.is_valid():
        values = form.cleaned_data
        account = values["account"]
        if account not in {int(a["codice"]) for a in accounts}:
            form.add_error("account","Seleziona un conto di tesoreria dell’ente.")
        else:
            start,end = values["start"],values["end"]
            report = execute(book,dict(action="period_ledger",actor=actor,account=account,entry="",
                                       **{"from":start.isoformat(),"to":end.isoformat()}))
            bank = list(BankStatementLine.objects.filter(organization=member.organization,
                account=account,booked__range=(start,end)).order_by("booked","pk"))
            matched = set(BankMatchPart.objects.filter(organization=member.organization,
                statement__account=account).values_list("journal_line",flat=True))
            unmatched = []
            ledger_total = Decimal(0)
            for row in report["lines"]:
                signed = Decimal(row["import"]) * (1 if row["darave"]=="D" else -1)
                ledger_total += signed
                if int(row["id_rig"]) not in matched:
                    unmatched.append(dict(row,signed=signed))
            bank_total = sum((row.amount for row in bank),Decimal(0))
            context.update(account=account,bank_open=[row for row in bank if row.journal_line is None],
                ledger_open=unmatched,bank_count=len(bank),ledger_count=len(report["lines"]),
                bank_total=bank_total,ledger_total=ledger_total,difference=bank_total-ledger_total)
    return render(request,"core/reconciliation_period.html",context,status=400 if form.errors else 200)
