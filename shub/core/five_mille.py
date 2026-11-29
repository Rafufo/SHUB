import hashlib
import json
from datetime import date
from decimal import Decimal

from django import forms
from django.conf import settings
from django.db import IntegrityError, transaction
from django.db.models import Max, Sum
from django.http import Http404, HttpResponse, HttpResponseBadRequest, HttpResponseForbidden
from django.shortcuts import get_object_or_404, redirect, render
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods

from .access import membership_for, session_required
from .annual_filing import pdf
from .finance import binding, execute
from .five_mille_models import FiveMilleReport
from .five_mille_pdf import official_form
from .five_mille_rules import (CATEGORIES, PEC, PLATFORM_ATTACHMENT_LIMIT, PORTAL, RULES, SOURCES, SUPPORT, THRESHOLD,
                               TRACEABLE, anniversary, channel, deadlines, pec_subject)
from .models import AuditEvent, FiveMilleGrant, FiveMilleExpense, Organization
from .project_finance import other_funding

DATE_INPUT = forms.DateInput(format="%Y-%m-%d",attrs={"type":"date"})
CHANNELS = {"platform":"Piattaforma ministeriale (Allegato 2)","pec":"Modelli A e B trasmessi via PEC (Allegato 1)",
            "archive":"Modelli A e B redatti e conservati, senza trasmissione (Allegato 1)"}
PHASES = {"A":"Rendiconto principale","B":"Rendiconto dell’accantonamento"}
LOCKED_SETTINGS = {"A":("list_date","narrative","reserve","resolution_date","resolution"),"B":("reserve","resolution_date","resolution")}


class CreditForm(forms.Form):
    fiscal_year = forms.IntegerField(label="Anno finanziario del riparto",min_value=2020,max_value=9990,
                                     help_text="Le annualità fino al 2019 seguono la modulistica precedente e non sono gestite qui.")
    credit = forms.ChoiceField(label="Accredito bancario contabilizzato")
    confirm = forms.BooleanField(label="Ho verificato che l’accredito corrisponde al cinque per mille erogato dal Ministero del Lavoro per questa annualità.")


class GrantForm(forms.ModelForm):
    class Meta:
        model = FiveMilleGrant
        fields = ["list_date","narrative","reserve","resolution_date","resolution","published","public_url"]
        labels = {"list_date":"Data dell’elenco definitivo (facoltativa, solo per anticipi ammissibili senza cause ostative)",
                  "narrative":"Relazione illustrativa: presentazione dell’ente (max una pagina) e attività svolte con il contributo, voce per voce",
                  "reserve":"Importo accantonato per il progetto pluriennale (€)",
                  "resolution_date":"Data della delibera di accantonamento","resolution":"Estremi della delibera e destinazione",
                  "published":"Data effettiva di pubblicazione sul sito","public_url":"Pagina web pubblicata"}
        widgets = {k:DATE_INPUT for k in ("list_date","resolution_date","published")}


class ExpenseForm(forms.Form):
    line = forms.ChoiceField(label="Uscita di cassa o banca")
    category = forms.ChoiceField(label="Voce ministeriale",choices=CATEGORIES.items())
    phase = forms.ChoiceField(label="Prospetto",choices=[("A","Rendiconto principale"),("B","Utilizzo dell’accantonamento")])
    amount = forms.DecimalField(label="Quota imputata (€)",max_digits=14,decimal_places=2,min_value=Decimal("0.01"))
    reference = forms.CharField(label="Giustificativo e descrizione della spesa",max_length=250)
    eligible = forms.BooleanField(label="Ho verificato l’ammissibilità: spesa pertinente e contabilizzata, IVA solo se non recuperabile, "
        "nessun doppio finanziamento né rimborso da terzi, nessuna pubblicità per campagne sul cinque per mille, "
        "investimento finanziario, multa o sanzione, compensazione di crediti.")


class FinalizeForm(forms.Form):
    drafted_on = forms.DateField(label="Data di redazione",widget=DATE_INPUT)
    place = forms.CharField(label="Luogo di sottoscrizione",max_length=60)
    representative = forms.CharField(label="Rappresentante legale",max_length=80)
    representative_tax = forms.RegexField(label="Codice fiscale del rappresentante legale",regex=r"^[A-Za-z0-9]{16}$",max_length=16)
    refund = forms.DecimalField(label="Restituzione spontanea (€, solo piattaforma)",required=False,min_value=Decimal("0.01"),max_digits=14,decimal_places=2)
    refund_date = forms.DateField(label="Data del bonifico di restituzione",required=False,widget=DATE_INPUT)
    refund_trn = forms.CharField(label="TRN/CRO del bonifico",required=False,max_length=40)
    confirm = forms.BooleanField(label="Confermo importi, voci e relazione: la versione resta conservata e le imputazioni del prospetto restano bloccate finché non la ritiro con motivazione.")

    def clean(self):
        data = super().clean()
        if data.get("refund") and not (data.get("refund_date") and data.get("refund_trn")):
            raise forms.ValidationError("Per la restituzione indica data e TRN/CRO del bonifico.")
        return data


class WithdrawForm(forms.Form):
    version = forms.IntegerField(min_value=1,widget=forms.HiddenInput)
    reason = forms.CharField(label="Motivo del ritiro",max_length=500)
    confirm = forms.BooleanField(label="Confermo il ritiro: la versione resta nello storico. Se già inviata, chiedo l’annullamento sul canale ministeriale.")


class SendForm(forms.Form):
    version = forms.IntegerField(min_value=1,widget=forms.HiddenInput)
    sent_on = forms.DateField(label="Data di invio",widget=DATE_INPUT)
    reference = forms.CharField(label="Identificativo del rendiconto o della PEC",max_length=120)
    receipt = forms.FileField(label="Ricevuta",widget=forms.FileInput(attrs={'data-document-profile':'five_mille'}))
    confirm = forms.BooleanField(label="Confermo che l’invio è avvenuto sul canale ministeriale con i dati di questa versione.")

    def clean_receipt(self):
        value = self.cleaned_data["receipt"]
        if value.size > settings.DOCUMENT_MAX_BYTES:
            raise forms.ValidationError("La ricevuta supera il limite di 20 MB.")
        return value


class LinkForm(forms.Form):
    version = forms.IntegerField(min_value=1,widget=forms.HiddenInput)
    link_on = forms.DateField(label="Data della comunicazione del link",widget=DATE_INPUT)
    confirm = forms.BooleanField(label="Confermo di aver comunicato il link della pagina pubblicata sul canale ministeriale.")


def ledger(member, start, end, kind):
    return execute(binding(member.organization_id), {"action":"five_mille_ledger","kind":kind,
        "from":start.isoformat(),"to":end.isoformat(),"actor":member.user.get_username()[:20]})


def menu(rows):
    return [("", "Seleziona il movimento")] + [(str(r["line_id"]),f"{r['day']} · {r['label']} · {r['amount']} € · prima nota {r['entry']}") for r in rows]


def total(scope):
    return scope.aggregate(value=Sum("amount"))["value"] or Decimal(0)


def sha(content):
    return hashlib.sha256(bytes(content)).hexdigest()


def active_reports(grant):
    return {r.phase:r for r in grant.reports.filter(withdrawn_at__isnull=True).order_by("number")}


def settings_check(grant,today):
    limit = anniversary(grant.received,1)
    if grant.list_date and (grant.list_date > grant.received or grant.list_date.year < grant.fiscal_year):
        raise ValueError("La data dell’elenco deve precedere o coincidere con l’accredito e riferirsi all’annualità.")
    if grant.reserve < 0 or grant.reserve + total(grant.expenses.filter(phase="A")) > grant.amount:
        raise ValueError("Spese principali e accantonamento superano il contributo, oppure l’accantonamento è negativo.")
    if grant.reserve < total(grant.expenses.filter(phase="B")):
        raise ValueError("L’accantonamento deve coprire le spese già imputate al prospetto B.")
    if grant.reserve and (not grant.resolution or not grant.resolution_date or grant.resolution_date > min(today,limit)):
        raise ValueError("Indica gli estremi e la data della delibera preventiva entro il termine del primo rendiconto.")
    if grant.expenses.filter(phase="A",paid__lt=grant.list_date or grant.received).exists():
        raise ValueError("Il periodo escluderebbe spese già imputate.")
    if grant.resolution_date and grant.expenses.filter(phase="B",paid__lt=grant.resolution_date).exists():
        raise ValueError("Una spesa dell’accantonamento precede la delibera indicata.")
    if bool(grant.published) != bool(grant.public_url) or (grant.published and not grant.received<=grant.published<=today):
        raise ValueError("Indica insieme un indirizzo pubblico e la data effettiva di pubblicazione.")


def allocate(grant, values, row, today):
    if other_funding(grant.organization_id,row,values['amount']):
        raise ValueError('Origine già imputata a un contributo o progetto. Risolvi prima l’attribuzione: le basi di questo rendiconto e del progetto sono diverse.')
    phase = values["phase"]
    amount = values["amount"]
    paid = date.fromisoformat(row["day"])
    start = grant.list_date or grant.received
    end = anniversary(grant.received,1)
    budget = grant.amount - grant.reserve
    if phase == "B":
        if not grant.reserve or not grant.resolution_date:
            raise ValueError("Registra prima l’accantonamento deliberato.")
        start = max(grant.received,grant.resolution_date)
        end = anniversary(grant.received,3)
        budget = grant.reserve
    if not start <= paid <= min(today,end):
        raise ValueError("Pagamento fuori dal periodo ammesso per il prospetto scelto.")
    if values["category"] in TRACEABLE and not int(row["bank_payment"]):
        raise ValueError("Questa voce richiede un pagamento tracciabile. Seleziona un’uscita bancaria.")
    if amount+total(grant.expenses.filter(phase=phase)) > budget:
        raise ValueError("La quota supera il residuo del prospetto.")
    used = total(FiveMilleExpense.objects.filter(grant__organization_id=grant.organization_id,journal_line=row["line_id"]))
    if used + amount > Decimal(row["amount"]):
        raise ValueError("Il pagamento è già imputato, interamente o in parte, a un rendiconto cinque per mille.")
    grant.expenses.create(journal_line=row["line_id"],entry=row["entry"],paid=paid,phase=phase,
                          category=values["category"],reference=values["reference"],amount=amount)


def context_for(grant,identity):
    expenses = list(grant.expenses.order_by("paid","pk"))
    totals = {phase:dict.fromkeys(CATEGORIES,Decimal(0)) for phase in ("A","B")}
    for expense in expenses:
        totals[expense.phase][expense.category] += expense.amount
    due = deadlines(grant)
    route = channel(grant)
    return dict(grant=grant,issuer=identity,expenses=expenses,totals=totals,categories=CATEGORIES,
                report_rows=[(k,v,totals["A"][k],totals["B"][k]) for k,v in CATEGORIES.items()],
                remaining=grant.amount-grant.reserve-sum(totals["A"].values()),
                reserve_remaining=grant.reserve-sum(totals["B"].values()),deadline=due["draft"],
                transmit=due.get("transmit"),publish=due.get("publish"),communicate=due.get("communicate"),
                reserve_deadline=due["reserve"],large=grant.amount>=THRESHOLD,portal=route=="platform",
                route=route,route_label=CHANNELS[route],rules=RULES,sources=SOURCES,pec=PEC,portal_url=PORTAL,support=SUPPORT)


def documents(grant, phase, context, extra=None):
    """Modello ministeriale (solo percorso Allegato 1), relazione e elenco giustificativi del prospetto."""
    items = [e for e in context["expenses"] if e.phase == phase]
    base = {**context, "phase":phase, "items":items, "phase_total":sum(context["totals"][phase].values()), "version":extra}
    model = None if context["portal"] else official_form(grant,phase,context["totals"][phase],context["issuer"],extra)
    return model, pdf("five_mille_pdf.html",{**base,"document":"report"}), pdf("five_mille_pdf.html",{**base,"document":"evidence"})


def finalize(member, grant, phase, values, context, today):
    reports = active_reports(grant)
    if phase in reports:
        raise ValueError("Esiste già una versione conservata di questo prospetto: ritirala con motivazione per redigerne una nuova.")
    if phase == "B" and ("A" not in reports or not grant.reserve):
        raise ValueError("Il rendiconto dell’accantonamento segue il rendiconto principale con accantonamento deliberato.")
    if not context["credit_ok"] or context["stale_lines"]:
        raise ValueError("Verifica in contabilità l’accredito e i pagamenti stornati o modificati prima di concludere la redazione.")
    if not grant.received <= values["drafted_on"] <= today:
        raise ValueError("La data di redazione deve essere compresa tra la percezione e oggi.")
    spent = sum(context["totals"][phase].values())
    if not spent and not (phase == "A" and grant.reserve):
        raise ValueError("Imputa almeno una spesa o un accantonamento prima di concludere la redazione.")
    refund = values.get("refund") or Decimal(0)
    if refund and (phase != "A" or not context["portal"]):
        raise ValueError("La restituzione spontanea si dichiara nella sezione dedicata della piattaforma, solo nel rendiconto principale.")
    if refund and not grant.received <= values["refund_date"] <= today:
        raise ValueError("La data della restituzione deve essere compresa tra la percezione e oggi.")
    declared = spent + (grant.reserve if phase == "A" else 0) + refund
    expected = grant.amount if phase == "A" else grant.reserve
    if declared > expected:
        raise ValueError("Spese, accantonamento e restituzione superano l’importo da rendicontare.")
    if context["portal"] and declared != expected:
        raise ValueError(f"Sulla piattaforma il totale generale deve coincidere con l’importo {'percepito' if phase == 'A' else 'accantonato'} "
                         f"({expected} €): mancano {expected - declared} € tra spese, accantonamento o restituzione.")
    extra = {"representative":values["representative"],"representative_tax":values["representative_tax"].upper(),
             "place":values["place"],"drafted_on":values["drafted_on"]}
    model, report, evidence = documents(grant,phase,context,extra)
    route = context["route"]
    snapshot = {
        "rules":RULES,"channel":route,"phase":phase,"fiscal_year":grant.fiscal_year,"received":grant.received.isoformat(),
        "amount":str(grant.amount),"reserve":str(grant.reserve),"resolution":grant.resolution,
        "resolution_date":grant.resolution_date.isoformat() if grant.resolution_date else None,
        "list_date":grant.list_date.isoformat() if grant.list_date else None,"narrative":grant.narrative,
        "issuer":{k:context["issuer"].get(k) for k in ("name","tax")},**{k:str(v) if k=="drafted_on" else v for k,v in extra.items()},
        "totals":{k:str(v) for k,v in context["totals"][phase].items()},"spent":str(spent),"residual":str(expected-declared),
        "refund":{"amount":str(refund),"date":values["refund_date"].isoformat(),"trn":values["refund_trn"]} if refund else None,
        "expenses":[{"line":e.journal_line,"entry":e.entry,"paid":e.paid.isoformat(),"category":e.category,
                     "amount":str(e.amount),"reference":e.reference} for e in context["expenses"] if e.phase == phase],
        "deadlines":{k:v.isoformat() for k,v in deadlines(grant).items() if v},
        "attachment_ok":len(evidence) <= PLATFORM_ATTACHMENT_LIMIT,
        "files":{"report":sha(report),"evidence":sha(evidence),**({"model":sha(model)} if model else {})},
    }
    digest = hashlib.sha256(json.dumps(snapshot,sort_keys=True,ensure_ascii=False).encode()).hexdigest()
    number = (grant.reports.filter(phase=phase).aggregate(n=Max("number"))["n"] or 0) + 1
    return grant.reports.create(phase=phase,number=number,rules=RULES,channel=route,snapshot=snapshot,model_pdf=model,
                                report_pdf=report,evidence_pdf=evidence,digest=digest,author=member.user)


def version_for(grant, values):
    report = grant.reports.filter(pk=values["version"]).first()
    if not report:
        raise ValueError("Versione non presente in questo rendiconto.")
    return report


def withdraw(grant, values):
    report = version_for(grant,values)
    if report.withdrawn_at:
        raise ValueError("La versione è già ritirata.")
    if report.phase == "A" and "B" in active_reports(grant):
        raise ValueError("Ritira prima il rendiconto dell’accantonamento collegato.")
    report.withdrawn_at, report.withdraw_reason = timezone.now(), values["reason"]
    report.save(update_fields=["withdrawn_at","withdraw_reason"])


def record_sending(grant, values, today):
    report = version_for(grant,values)
    if report.withdrawn_at or report.channel == "archive":
        raise ValueError("Per questa versione non è prevista una trasmissione.")
    if report.sent_on:
        raise ValueError("L’invio di questa versione è già registrato.")
    if not timezone.localdate(report.created_at) <= values["sent_on"] <= today:
        raise ValueError("La data di invio deve essere compresa tra la redazione conservata e oggi.")
    content = values["receipt"].read()
    if report.channel == "platform" and not content.startswith(b"%PDF-"):
        raise ValueError("Allega il PDF del rendiconto scaricato dalla piattaforma dopo l’invio (icona «PDF»).")
    report.sent_on, report.reference = values["sent_on"], values["reference"]
    report.receipt, report.receipt_name, report.receipt_sha256 = content, values["receipt"].name[:200], sha(content)
    report.save(update_fields=["sent_on","reference","receipt","receipt_name","receipt_sha256"])


def record_link(grant, values, today):
    report = version_for(grant,values)
    if report.withdrawn_at or report.phase != "A" or not report.sent_on or report.channel == "archive":
        raise ValueError("Registra prima l’invio del rendiconto principale.")
    if report.link_on:
        raise ValueError("La comunicazione del link è già registrata.")
    if not grant.published or not grant.published <= values["link_on"] <= today:
        raise ValueError("Registra la pubblicazione sul sito: la comunicazione segue la data di pubblicazione.")
    report.link_on = values["link_on"]
    report.save(update_fields=["link_on"])


def version_file(grant, key, kind):
    if not key.isascii() or not key.isdigit():
        raise Http404
    report = get_object_or_404(grant.reports,pk=int(key))
    fields = {"model":"model_pdf","report":"report_pdf","evidence":"evidence_pdf","receipt":"receipt"}
    if kind not in fields or not getattr(report,fields[kind]):
        raise Http404
    content = bytes(getattr(report,fields[kind]))
    expected = report.receipt_sha256 if kind == "receipt" else report.snapshot["files"].get(kind)
    if sha(content) != expected:
        return HttpResponse("Integrità del documento non verificata.",status=409)
    name = report.receipt_name if kind == "receipt" else f"5x1000-{grant.fiscal_year}-{report.phase}-v{report.number}-{kind}.pdf"
    return HttpResponse(content,content_type="application/pdf" if name.lower().endswith(".pdf") else "application/octet-stream",
                        headers={"Content-Disposition":f'attachment; filename="{name}"'})


@never_cache
@session_required
@require_http_methods(["GET","POST"])
def five_mille(request,organization_id,grant_id=None):
    member=membership_for(request,organization_id)
    owner=member.role=="owner"
    if request.method=="POST" and not owner:
        return HttpResponseForbidden()
    today=timezone.localdate()
    scope=FiveMilleGrant.objects.filter(organization_id=organization_id)
    action=request.POST.get("action","") if request.method=="POST" else None
    grant=get_object_or_404(scope,pk=grant_id) if grant_id else None
    context={"org":member.organization,"owner":owner,"grant":grant,"rules":RULES,"sources":SOURCES}
    form=None
    error=""
    rows={}
    forms_by_action={}
    if not grant:
        year=request.GET.get("year",str(today.year))
        if not year.isascii() or not year.isdigit() or len(year)!=4 or not 2020<=int(year)<=today.year:
            return HttpResponseBadRequest("Anno di accredito non valido.")
        credits=ledger(member,date(int(year),1,1),min(today,date(int(year),12,31)),"credits")
        used=set(scope.values_list("credit_line",flat=True))
        rows={str(r["line_id"]):r for r in credits["rows"] if r["line_id"] not in used}
        form=CreditForm(request.POST if action=="open" else None)
        form.fields["credit"].choices=menu(rows.values())
        context.update(credits=form,year=year,grants=scope.order_by("-fiscal_year"))
    else:
        if request.method=="GET" and request.GET.get("version"):
            return version_file(grant,request.GET["version"],request.GET.get("file",""))
        last=anniversary(grant.received,3 if grant.reserve else 1)
        data=ledger(member,grant.list_date or grant.received,min(today,last),"expenses")
        rows={str(r["line_id"]):r for r in data["rows"]}
        existing=ledger(member,grant.received,grant.received,"credits")["rows"]
        credit_ok=any(int(r["line_id"])==grant.credit_line and Decimal(r["amount"])==grant.amount for r in existing)
        context.update(context_for(grant,data["issuer"]),credit_ok=credit_ok)
        usage = FiveMilleExpense.objects.filter(grant__organization_id=organization_id,
            journal_line__in=[e.journal_line for e in context["expenses"]]).values("journal_line").annotate(used=Sum("amount"))
        stale_lines = {v["journal_line"] for v in usage if str(v["journal_line"]) not in rows
                       or Decimal(rows[str(v["journal_line"])]["amount"]) < v["used"]}
        for expense in context["expenses"]:
            original = rows.get(str(expense.journal_line))
            if original and other_funding(organization_id,original):stale_lines.add(expense.journal_line)
            if original and (original["day"] != expense.paid.isoformat() or int(original["entry"]) != expense.entry):
                stale_lines.add(expense.journal_line)
        context["stale_lines"] = sorted(stale_lines)
        reports = active_reports(grant)
        settings_form=GrantForm(request.POST if action=="settings" else None,instance=grant)
        expense_form=ExpenseForm(request.POST if action=="expense" else None)
        expense_form.fields["line"].choices=menu(rows.values())
        forms_by_action={"finalize":FinalizeForm(request.POST if action=="finalize" else None,initial={"drafted_on":today}),
                         "withdraw":WithdrawForm(request.POST if action=="withdraw" else None),
                         "send":SendForm(request.POST if action=="send" else None,request.FILES if action=="send" else None),
                         "link":LinkForm(request.POST if action=="link" else None,initial={"link_on":today})}
        context.update(settings_form=settings_form,expense_form=expense_form,active=reports,
                       versions=list(grant.reports.order_by("phase","-number")),
                       finalize_form=forms_by_action["finalize"],withdraw_form=forms_by_action["withdraw"],
                       send_form=forms_by_action["send"],link_form=forms_by_action["link"],
                       pec_subjects={"A":pec_subject(grant,data["issuer"],"rendiconto"),"B":pec_subject(grant,data["issuer"],"accantonamento"),
                                     "link":pec_subject(grant,data["issuer"],"Pubblicazione rendiconto cinque per mille")},
                       locked_stale=[r for r in reports.values() if {e["line"] for e in r.snapshot["expenses"]} & stale_lines or not credit_ok])
        kind=request.GET.get("file")
        if request.method=="GET" and kind:
            if kind not in ("model","evidence","report") or request.GET.get("phase","A") not in ("A","B"):
                raise Http404
            phase=request.GET.get("phase","A")
            if phase=="B" and not grant.reserve or kind=="model" and context["portal"]:
                raise Http404
            if not credit_ok or stale_lines:
                return HttpResponse("Verifica le registrazioni di accredito e pagamento in contabilità prima di esportare.",status=409)
            context.update(phase=phase,document=kind,items=[e for e in context["expenses"] if e.phase==phase],
                           phase_total=sum(context["totals"][phase].values()))
            content=(official_form(grant,phase,context["totals"][phase],data["issuer"]) if kind=="model"
                     else pdf("five_mille_pdf.html",context))
            return HttpResponse(content,content_type="application/pdf",headers={"Content-Disposition":
                f'attachment; filename="5x1000-{grant.fiscal_year}-{phase}-{kind}.pdf"'})
    if action is not None:
        try:
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=organization_id)
                if grant:
                    grant=scope.select_for_update().get(pk=grant.pk)
                    reports=active_reports(grant)
                if not grant and action=="open" and form.is_valid():
                    row=rows[form.cleaned_data["credit"]]
                    year=form.cleaned_data["fiscal_year"]
                    day=date.fromisoformat(row["day"])
                    if year>day.year:
                        raise ValueError("L’anno finanziario non può seguire la data di accredito.")
                    grant=scope.create(organization_id=organization_id,fiscal_year=year,credit_line=row["line_id"],
                                       received=day,amount=row["amount"])
                elif grant and action=="settings" and settings_form.is_valid():
                    candidate=settings_form.save(commit=False)
                    for phase in reports:
                        if any(getattr(candidate,f)!=getattr(grant,f) for f in LOCKED_SETTINGS[phase]):
                            raise ValueError(f"Relazione, periodo e accantonamento sono fissati nella versione conservata del {PHASES[phase].lower()}: ritirala per modificarli.")
                    settings_check(candidate,today)
                    candidate.save(update_fields=GrantForm.Meta.fields)
                elif grant and action=="expense" and expense_form.is_valid():
                    if not context["credit_ok"]:
                        raise ValueError("Verifica l’accredito originario in contabilità.")
                    if expense_form.cleaned_data["phase"] in reports:
                        raise ValueError("Il prospetto ha una versione conservata: ritirala con motivazione per modificare le imputazioni.")
                    fresh=ledger(member,grant.list_date or grant.received,min(today,last),'expenses')['rows']
                    selected=next((r for r in fresh if str(r['line_id'])==expense_form.cleaned_data['line']),None)
                    if not selected:raise ValueError('Pagamento non più disponibile. Ricarica il rendiconto.')
                    allocate(grant,expense_form.cleaned_data,selected,today)
                elif grant and action=="remove":
                    key=request.POST.get("item","")
                    item=grant.expenses.filter(pk=key).first() if key.isascii() and key.isdigit() else None
                    if not item:
                        raise ValueError("Voce non presente nel rendiconto.")
                    if item.phase in reports:
                        raise ValueError("Il prospetto ha una versione conservata: ritirala con motivazione per modificare le imputazioni.")
                    item.delete()
                elif grant and action=="finalize" and forms_by_action["finalize"].is_valid():
                    phase=request.POST.get("phase","")
                    if phase not in PHASES:
                        raise ValueError("Prospetto non valido.")
                    current={**context,**context_for(grant,context["issuer"])}
                    finalize(member,grant,phase,forms_by_action["finalize"].cleaned_data,current,today)
                elif grant and action=="withdraw" and forms_by_action["withdraw"].is_valid():
                    withdraw(grant,forms_by_action["withdraw"].cleaned_data)
                elif grant and action=="send" and forms_by_action["send"].is_valid():
                    record_sending(grant,forms_by_action["send"].cleaned_data,today)
                elif grant and action=="link" and forms_by_action["link"].is_valid():
                    record_link(grant,forms_by_action["link"].cleaned_data,today)
                else:
                    raise ValueError("Verifica i campi dell’operazione.")
                AuditEvent.objects.create(organization_id=organization_id,actor=member.user,action="five_mille."+action,target=str(grant.pk))
        except IntegrityError:
            error="L’annualità, l’accredito o la stessa imputazione sono già presenti."
        except ValueError as exc:
            error=str(exc)
        else:
            return redirect(f"/organizations/{organization_id}/cinque-per-mille/{grant.pk}/")
    return render(request,"core/five_mille.html",{**context,"error":error},status=400 if error else 200)
