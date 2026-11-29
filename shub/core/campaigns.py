from decimal import Decimal

from django import forms
from django.db import IntegrityError, transaction
from django.http import Http404, HttpResponse, HttpResponseBadRequest, HttpResponseForbidden
from django.shortcuts import get_object_or_404, redirect, render
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods

from .access import membership_for, session_required
from .annual_filing import pdf
from .campaign_reports import campaign_reports, EXPENSE, INCOME
from .cash_report import cash_statement
from .finance import binding, execute
from .models import AuditEvent, CampaignGiftInKind, CampaignMovement, FundraisingCampaign, Organization


class CampaignForm(forms.ModelForm):
    class Meta:
        model = FundraisingCampaign
        fields = ["title","starts","ends","objective","narrative","deficit_reason"]
        labels = {"title":"Nome della raccolta", "starts":"Inizio", "ends":"Fine",
                  "objective":"Attività di interesse generale e destinazione dei fondi",
                  "narrative":"Relazione illustrativa · modalità, partecipazione e impiego dei fondi",
                  "deficit_reason":"Motivo dell’eventuale disavanzo"}
        widgets = {"starts":forms.DateInput(format="%Y-%m-%d",attrs={"type":"date"}),
                   "ends":forms.DateInput(format="%Y-%m-%d",attrs={"type":"date"}),
                   "narrative":forms.Textarea(attrs={"rows":3})}

    def clean(self):
        values = super().clean()
        if values.get("starts") and values.get("ends") and values["starts"] > values["ends"]:
            self.add_error("ends","La fine precede l’inizio della raccolta.")
        return values


class GiftForm(forms.ModelForm):
    class Meta:
        model = CampaignGiftInKind
        fields = ["received","description","market_value","valuation"]
        labels = {"received":"Data di ricezione","description":"Beni ricevuti e quantità",
                  "market_value":"Valore di mercato complessivo (€)","valuation":"Criterio o riferimento della valutazione"}
        widgets = {"received":forms.DateInput(format="%Y-%m-%d",attrs={"type":"date"})}

    def clean_market_value(self):
        value = self.cleaned_data["market_value"]
        if value <= 0:
            raise forms.ValidationError("Inserisci un valore positivo.")
        return value


@never_cache
@session_required
@require_http_methods(["GET","POST"])
def campaigns(request, organization_id, campaign_id=None):
    member = membership_for(request, organization_id)
    owner = member.role == "owner"
    if request.method == "POST" and not owner:
        return HttpResponseForbidden()
    year_text = request.GET.get("year", str(timezone.localdate().year))
    if not year_text.isascii() or not year_text.isdigit() or len(year_text)!=4 or not 1901<=int(year_text)<=9998:
        return HttpResponseBadRequest("Esercizio non valido.")
    year = int(year_text)
    actor = member.user.get_username()[:20]
    book = binding(organization_id)
    campaign = get_object_or_404(FundraisingCampaign,pk=campaign_id,organization_id=organization_id) if campaign_id else None
    _, data, _, _ = cash_statement(organization_id,year,actor)
    reports = campaign_reports(organization_id, year, data["lines"])
    report = reports.get(campaign_id)
    context = {"org":member.organization, "year":year,"owner":owner,"campaign":campaign,"report":report,
               "issuer":data.get("issuer") or member.organization.name,"tax_code":data.get("tax_code")}
    if request.method == "GET" and request.GET.get("pdf"):
        if not report:
            raise Http404
        content = pdf("campaign_pdf.html",context)
        return HttpResponse(content,content_type="application/pdf",headers={
            "Content-Disposition":f'attachment; filename="raccolta-{campaign_id}-{year}.pdf"'})
    purposes = execute(book,{"action":"report_sources","actor":actor})["gift"]
    choices = [("","Nessuna destinazione automatica"), *((str(p["id"]),p["label"]) for p in purposes)]
    action = request.POST.get("action") if request.method == "POST" else ""
    form = CampaignForm(request.POST if action=="save" else None,instance=campaign)
    form.fields["purpose"] = forms.ChoiceField(label="Destinazione dedicata delle donazioni",required=False,
            choices=choices, initial=campaign.purpose_id if campaign else "")
    goods_form = GiftForm(request.POST if action=="goods" else None)
    available = {str(r["id_rig"]):r for r in data["lines"] if r["datreg"][:4]==year_text}
    for row in available.values():
        row["incoming"] = Decimal(row["flow"]) > 0
    used = {entry["line"] for rep in reports.values() for entry in rep["entries"]}
    error = ""
    if request.method == "POST":
        try:
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=organization_id)
                if action=="save" and form.is_valid():
                    saved = form.save(commit=False)
                    saved.organization = member.organization
                    saved.purpose_id = int(form.cleaned_data["purpose"]) if form.cleaned_data["purpose"] else None
                    if saved.purpose_id:
                        # An existing individual assignment must remain attributable to its own campaign.
                        collision = CampaignMovement.objects.filter(organization_id=organization_id).exclude(campaign=saved.pk)
                        if collision.filter(source_purpose=saved.purpose_id).exists():
                            raise ValueError("Questa destinazione ha movimenti collegati a un’altra raccolta.")
                    saved.save()
                    campaign_id = saved.pk
                elif action=="save":
                    raise ValueError("Verifica i dati della raccolta.")
                elif not campaign:
                    raise ValueError("Apri una raccolta.")
                elif action=="add":
                    row = available.get(request.POST.get("line"))
                    category = request.POST.get("category")
                    if not row or row["id_rig"] in used or Decimal(row["flow"]) == 0:
                        raise ValueError("Movimento non disponibile per questa raccolta.")
                    if row.get("gift") and FundraisingCampaign.objects.filter(organization_id=organization_id,purpose_id=row["gift"]).exists():
                        raise ValueError("La donazione è già collegata attraverso la destinazione.")
                    allowed = ("gifts","other_in") if Decimal(row["flow"]) > 0 else EXPENSE
                    if category not in allowed:
                        raise ValueError("La voce scelta deve corrispondere al segno del movimento.")
                    CampaignMovement.objects.create(organization_id=organization_id,campaign=campaign,
                        journal_line=row["id_rig"],category=category,source_purpose=row.get("gift"))
                elif action=="remove":
                    line = str(request.POST.get("line",""))
                    if line not in available or not campaign.movements.filter(journal_line=int(line)).delete()[0]:
                        raise ValueError("Collegamento non disponibile.")
                elif action=="goods" and goods_form.is_valid():
                    gift = goods_form.save(commit=False)
                    if gift.received.year != year:
                        raise ValueError("Apri l’esercizio corrispondente alla ricezione del bene.")
                    gift.campaign = campaign
                    gift.save()
                elif action=="remove_goods":
                    item = get_object_or_404(campaign.goods,pk=request.POST.get("item") if str(request.POST.get("item","")).isdigit() else 0,received__year=year)
                    item.delete()
                else:
                    raise ValueError("Verifica i campi dell’operazione.")
                AuditEvent.objects.create(organization=member.organization,actor=member.user,
                                          action="campaign."+action,target=str(campaign_id))
        except IntegrityError:
            error = "Destinazione o movimento già associato. Riapri la raccolta."
        except ValueError as exc:
            error = str(exc)
        else:
            return redirect(f"/organizations/{organization_id}/raccolte/{campaign_id}/?year={year}")
    context.update(form=form,goods_form=goods_form,error=error,reports=reports.values(),
        available=[r for r in available.values() if r["id_rig"] not in used],
        categories={"gifts":INCOME["gifts"],"other_in":INCOME["other_in"],**EXPENSE})
    return render(request,"core/campaigns.html",context,status=400 if error else 200)
