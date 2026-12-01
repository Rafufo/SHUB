import hashlib
import json
import subprocess
from datetime import date, timedelta
from decimal import Decimal
from io import BytesIO
from urllib.parse import urlencode

from django import forms
from django.conf import settings
from django.db import transaction
from django.http import FileResponse, HttpResponseBadRequest, HttpResponseForbidden, Http404
from django.shortcuts import redirect, render
from django.template.loader import render_to_string
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods
from django.db.models import Q

from .access import membership_for, session_required
from .cash_report import cash_statement
from .campaign_reports import annual_campaigns
from .finance import php_binary
from .models import AnnualFiling, AnnualWorksheet, AssemblyResolution, AuditEvent, Membership, Organization
from .annual_schemas import MISSION
from .ets_rules import current_profile, filing_schemas


class Prepare(forms.Form):
    basis = forms.DecimalField(label="Entrate rilevanti dell’esercizio precedente (€)", min_value=0,
                              max_digits=14, decimal_places=2, widget=forms.NumberInput(attrs={"step": "0.01"}))
    basis_note = forms.CharField(label="Motivo di una rettifica rispetto alla contabilità", required=False, max_length=250)
    activities_note = forms.CharField(label="Attività diverse · carattere secondario e strumentale", required=False,
                                      max_length=5000, widget=forms.Textarea(attrs={"rows": 2}))
    campaigns_note = forms.CharField(label="Altre raccolte occasionali gestite fuori piattaforma · rendiconti e relazione",
                                     required=False, max_length=12000, widget=forms.Textarea(attrs={"rows": 3}))
    eligible = forms.BooleanField(label="Confermo l’esercizio solare, i dati dell’anno precedente e la scelta del Modello E. L’ente non è un’impresa sociale e non opera principalmente o esclusivamente in forma di impresa commerciale.")
    complete = forms.BooleanField(label="Ho verificato le annotazioni sulle attività diverse e le eventuali raccolte occasionali.")


class Approval(forms.Form):
    meeting = forms.DateField(label="Data della delibera", widget=forms.DateInput(attrs={"type": "date"}))
    body = forms.CharField(label="Organo deliberante", max_length=140)
    place = forms.CharField(label="Luogo o modalità di riunione", max_length=200)
    resolution = forms.CharField(label="Estremi, partecipanti ed esito della deliberazione", max_length=6000,
                                 widget=forms.Textarea(attrs={"rows": 3}))
    confirm = forms.BooleanField(label="Confermo che l’organo competente ha approvato questo rendiconto.")


class BookApproval(forms.Form):
    motion = forms.ModelChoiceField(queryset=AssemblyResolution.objects.none(),label='Delibera sul PDF da approvare')
    confirm = forms.BooleanField(label='Confermo che l’organo era competente per l’approvazione di questo bilancio.')

    def __init__(self,*args,filing,**kwargs):
        super().__init__(*args,**kwargs)
        from .governance import checked_minutes
        field=self.fields['motion']
        if filing and not filing.approval_date:
            rows=filing.assemblyresolution_set.filter(assembly__organization_id=filing.organization_id,
                assembly__serial__isnull=False,approved_pdf_digest=hashlib.sha256(filing.report_pdf).hexdigest()
            ).filter(Q(assembly__body__isnull=True)|Q(assembly__body__kind='board')).select_related('assembly','assembly__body')
            field.queryset=rows.filter(pk__in=[row.pk for row in rows if checked_minutes(row)]).select_related('assembly')
        field.label_from_instance=lambda row: f'Verbale n. {row.assembly.serial} · {row.assembly.title} · {row.title}'


class Deposit(forms.Form):
    filed = forms.DateField(label="Data della ricevuta", widget=forms.DateInput(attrs={"type": "date"}))
    protocol = forms.CharField(label="Protocollo o identificativo della pratica RUNTS", max_length=120)
    receipt = forms.FileField(label="Ricevuta rilasciata dal portale",widget=forms.FileInput(attrs={'data-document-profile':'runts'}))

    def clean_receipt(self):
        value = self.cleaned_data["receipt"]
        if value.size > settings.DOCUMENT_MAX_BYTES:
            raise forms.ValidationError("La ricevuta supera il limite di 20 MB.")
        return value


def euro(amount):
    return f"{amount:,.2f}".translate(str.maketrans(".,", ",."))


def report_rows(statement):
    areas = dict(statement["table"])
    totals = dict(statement["summary"])
    rows = []

    def add(left="", right="", out=(), inc=()):
        rows.append([left, *([euro(v) for v in out] or ["", ""]),
                     right, *([euro(v) for v in inc] or ["", ""])])

    def split(left, right, cells):
        add(left, right, (cells[1], cells[4]), (cells[0], cells[3]))

    def balance(label, cells):
        add(right=label, inc=(cells[2], cells[5]))

    for key in "ABCDE":
        label = statement["categories"][key]
        cells = areas[label]
        split(f"{key}) Uscite · {label}", f"{key}) Entrate · {label}", cells)
        if key != "E":
            balance("Avanzo/disavanzo · " + label, cells)
    split("Totale uscite della gestione", "Totale entrate della gestione", totals["Totale gestione"])
    balance("Avanzo/disavanzo d’esercizio prima delle imposte", totals["Totale gestione"])
    balance("Imposte", areas[statement["categories"]["T"]])
    management = totals["Gestione dopo le imposte"]
    investments = totals["Investimenti e finanziamenti dopo le imposte"]
    balance("Avanzo/disavanzo prima di investimenti, disinvestimenti e finanziamenti", management)
    split("Investimenti in immobilizzazioni o deflussi di capitale di terzi",
          "Disinvestimenti in immobilizzazioni o flussi di capitale di terzi", areas[statement["categories"]["F"]])
    balance("Imposte", areas[statement["categories"]["TF"]])
    balance("Avanzo/disavanzo da investimenti, disinvestimenti e finanziamenti", investments)
    balance("Avanzo/disavanzo complessivo", totals["Variazione complessiva inclusi movimenti da classificare"])
    return rows


def pdf(template, context):
    html = render_to_string("core/" + template, context)
    try:
        result = subprocess.run([php_binary(), "-d", "display_errors=0", str(settings.BASE_DIR / "finance/annual_pdf.php")],
                                input=html.encode(), capture_output=True, timeout=45)
    except (OSError, subprocess.TimeoutExpired) as exc:
        raise ValueError("Generazione PDF non riuscita. La pratica può essere ripresa.") from exc
    if result.returncode or not result.stdout.startswith(b"%PDF-") or not result.stdout.rstrip().endswith(b"%%EOF"):
        raise ValueError("Generazione PDF non riuscita. La pratica può essere ripresa.")
    return result.stdout


def books(member, year, include_cash_data=False):
    statement, data, _, _ = cash_statement(member.organization_id, year, member.user.get_username()[:20])
    # Keep the signature compatible with pre-existing PDFs. Source labels and joins are explanatory.
    line_keys = ("id_tes", "datreg", "caucon", "descri", "id_rig", "codcon", "account",
                 "automatic_area", "flow", "effective_category")
    accounting_data = {**{key: value for key, value in data.items() if key != "invoices"}, "lines": [{key: row[key] for key in line_keys if key in row} for row in data["lines"]]}
    for line, raw in zip(accounting_data["lines"], data["lines"]):
        if len(raw.get("parts", {})) > 1:
            line["parts"] = raw["parts"]
    campaigns = annual_campaigns(member.organization_id,year,data["lines"])
    signature = [statement["table"], statement["checks"], statement["cash"], accounting_data]
    for report in campaigns:
        campaign = report["campaign"]
        signature.append([campaign.pk,campaign.title,campaign.starts,campaign.ends,campaign.objective,campaign.narrative,
                          campaign.deficit_reason,report["totals"],report["channels"],report["entries"],
                          [(g.received,g.description,g.market_value,g.valuation) for g in report["goods"]]])
    digest = hashlib.sha256(json.dumps(signature,sort_keys=True,default=str,ensure_ascii=False).encode()).hexdigest()
    result = dict(statement=statement, campaigns=campaigns, digest=digest, issuer=data.get("issuer") or member.organization.name,
                tax_code=data.get("tax_code"), year=year, previous=year-1,
                suggested=dict(statement["summary"])["Totale gestione"][3])
    if include_cash_data:
        result['cash_data'] = data
    return result


def download(filing, kind):
    if not filing:
        raise Http404
    files = {"bilancio": ("report_pdf", f"modello-{filing.schema}-{filing.year}.pdf"), "verbale": ("minutes_pdf", f"verbale-{filing.year}.pdf"),
             "ricevuta": ("receipt", filing.receipt_name)}
    if kind not in files:
        raise Http404
    field, name = files[kind]
    content = getattr(filing, field)
    if not content:
        raise Http404
    return FileResponse(BytesIO(bytes(content)), as_attachment=True, filename=name)


def transition(member, year, action, values, live, revision, schema='E'):
    with transaction.atomic():
        # Same lock as profile updates: a confirmed classification cannot change mid-approval.
        Organization.objects.select_for_update().get(pk=member.organization_id)
        if not Membership.objects.filter(pk=member.pk, role='owner', active=True, user__is_active=True).exists():
            raise ValueError('L’operazione richiede un responsabile attivo.')
        scope = AnnualFiling.objects.select_for_update().filter(organization=member.organization, year=year)
        filing = scope.first()
        if action in ('prepare', 'approve','approve_book'):
            profile = current_profile(member.organization_id, year)
            allowed = filing_schemas(profile.payload) if profile else ('E',)
            if schema not in allowed:
                raise ValueError('Il profilo ETS non consente questo schema per l’esercizio. Verifica il profilo e lo schema applicabile.')
            basis = values.get('basis') if action == 'prepare' else filing.basis if filing else None
            if profile and basis != Decimal(profile.payload['previous_revenue']):
                raise ValueError('Le entrate dell’esercizio precedente non coincidono con il profilo ETS. Rettifica il profilo o rigenera il bilancio con dati coerenti.')
            if schema != 'E':
                from .annual_projection import project_annual
                live = project_annual(member, year, schema)
            else:
                live = books(member, year) if live.get('digest') else live
        if action == "prepare":
            if filing and filing.approval_date:
                raise ValueError("Il rendiconto approvato è già conservato.")
            if live["digest"] != revision or not (live['ready'] if schema != 'E' else live['statement']['ready']):
                raise ValueError("Controlla le scritture e le quadrature aggiornate prima di generare il bilancio.")
            if schema == 'E' and values["basis"] > 60000:
                raise ValueError("Con entrate superiori a 60.000 euro occorre scegliere un altro schema di bilancio.")
            if schema == 'E' and values["basis"] != live["suggested"] and not values["basis_note"]:
                raise ValueError("Indica l’origine della rettifica alle entrate dell’anno precedente.")
            diverse = dict(live["statement"]["table"])[live["statement"]["categories"]["B"]]
            if schema != 'ABC' and any(diverse[:2]) and not values["activities_note"]:
                raise ValueError("Completa l’annotazione relativa alle attività diverse registrate.")
            if any(not r["complete"] for r in live.get("campaigns", [])):
                raise ValueError("Completa la relazione e verifica le classificazioni nelle raccolte fondi dell’esercizio.")
            if schema == 'E':
                content = pdf('annual_statement_pdf.html', {**live, **values, 'rows': report_rows(live['statement'])})
            else:
                fact_rows = live.get('facts', {})
                mission = [(title, live['disclosures'].get('mission', {}).get(str(index), ''), fact_rows.get(index, []))
                           for index, (title, _) in enumerate(MISSION, 1)] if schema == 'ABC' else []
                if mission and any(not body for _, body, _ in mission):
                    raise ValueError('Completa le informazioni del Modello C, indicando le voci non pertinenti e il motivo.')
                content = pdf('annual_extended_pdf.html', {**live, **values, 'mission': mission, 'figures': figure_rows(live['disclosures'])})
            AnnualFiling.objects.update_or_create(organization=member.organization, year=year, defaults={
                **{key: values[key] for key in ("basis", "basis_note", "activities_note", "campaigns_note")},
                "statement_hash": live["digest"], "report_pdf": content, 'schema': schema,
                'manifest': {'report_hash': hashlib.sha256(content).hexdigest()}})
        elif not filing:
            raise ValueError("Genera il bilancio prima di proseguire.")
        elif action in ('approve','approve_book'):
            if schema != 'E' and not live['ready']:
                raise ValueError('Completa le quadrature prima di approvare il bilancio.')
            changes={}
            if action=='approve_book':
                from .governance import checked_minutes
                resolution=values['motion']
                event=resolution.assembly
                motion=checked_minutes(resolution)
                if (event.organization_id!=member.organization_id or (event.body and event.body.kind!='board') or
                        not motion or motion.get('annual',{}).get('id')!=filing.pk
                        or motion['annual']['sha256']!=revision):
                    raise ValueError('Serve una delibera repertoriata e approvata su questa versione del PDF.')
                values={'meeting':timezone.localtime(event.starts).date(),
                        'body':event.snapshot.get('body','Assemblea degli associati'),
                        'place':event.snapshot['place'],'book':event,'motion':motion}
                changes['book_resolution']=resolution
            if filing.approval_date or not date(year, 12, 31) < values["meeting"] <= timezone.localdate():
                raise ValueError("Verifica lo stato della pratica e la data della riunione, successiva alla chiusura.")
            if filing.schema != schema or filing.statement_hash != live["digest"] or hashlib.sha256(filing.report_pdf).hexdigest() != revision:
                raise ValueError("I dati sono cambiati. Rigenera il bilancio e verifica la versione approvata.")
            content = pdf("annual_minutes_pdf.html", {**live, **values, "report_id": revision, 'schema': schema})
            changed = scope.filter(approval_date__isnull=True, statement_hash=live["digest"]).update(
                minutes_pdf=content, approval_date=values["meeting"],**changes)
            if not changed:
                raise ValueError("Lo stato della pratica è cambiato. Riapri la pagina.")
        else:
            if not filing.approval_date or filing.filing_date or not filing.approval_date <= values["filed"] <= timezone.localdate():
                raise ValueError("Serve una ricevuta con data compresa tra l’approvazione e oggi.")
            receipt = values["receipt"]
            changed = scope.filter(filing_date__isnull=True).update(protocol=values["protocol"], filing_date=values["filed"],
                                                                    receipt_name=receipt.name, receipt=receipt.read())
            if not changed:
                raise ValueError("La ricevuta è già registrata.")
        AuditEvent.objects.create(organization=member.organization, actor=member.user,
                                  action="annual_filing." + action, target=str(year))


@never_cache
@session_required
@require_http_methods(["GET", "POST"])
def annual_filing(request, organization_id):
    member = membership_for(request, organization_id)
    today = timezone.localdate()
    year_text = request.GET.get("year", str(today.year))
    if not year_text.isascii() or not year_text.isdigit() or len(year_text) != 4 or not 1901 <= int(year_text) <= 9998:
        return HttpResponseBadRequest("Anno non valido.")
    year = int(year_text)
    filing = AnnualFiling.objects.filter(organization=member.organization, year=year).first()
    if request.method == "GET" and "file" in request.GET:
        return download(filing, request.GET["file"])
    owner = member.role == "owner"
    if request.method == "POST" and not owner:
        return HttpResponseForbidden()
    available = 2026 <= year <= today.year
    profile = current_profile(organization_id, year)
    allowed = filing_schemas(profile.payload) if profile else ('E',)
    schema = filing.schema if filing and filing.approval_date else request.GET.get('schema') or (
        filing.schema if filing and filing.schema in allowed else allowed[0] if allowed else 'E')
    if schema not in ('E', 'D', 'ABC'):
        return HttpResponseBadRequest('Schema di bilancio sconosciuto.')
    allowed_now = schema in allowed
    live = {}
    error = ''
    ledger_missing = False
    if available and allowed_now and not (filing and filing.approval_date):
        try:
            if schema == 'E':
                live = books(member, year)
            else:
                from .annual_projection import project_annual
                live = project_annual(member, year, schema)
        except Http404:
            ledger_missing = True
        except (ValueError, OSError, subprocess.TimeoutExpired):
            error = 'Il registro contabile non è disponibile. Riprova dopo il ripristino del collegamento contabile.'
    initial = {key: getattr(filing, key) for key in ("basis", "basis_note", "activities_note", "campaigns_note")} if filing else {"basis": live.get("suggested")}
    if profile and allowed_now:
        initial['basis'] = profile.payload['previous_revenue']
    forms_by_action = {"prepare": Prepare(initial=initial), "approve": Approval(), "deposit": Deposit(),
                       "approve_book":BookApproval(filing=filing,auto_id='book_%s') if filing and owner and not filing.approval_date else None}
    if schema != 'E':
        forms_by_action['prepare'].fields['eligible'].label = 'Confermo lo schema scelto e la completezza delle scritture e dei comparativi.'
    if request.method == "POST":
        action = request.POST.get("action")
        if ledger_missing and action != 'deposit':
            error = 'Collega il registro contabile dell’ente per elaborare il bilancio.'
            action = ''
        if action in ('map', 'detail', 'maturity', 'mission', 'figurative'):
            try:
                save_worksheet(member, year, schema, request.POST)
            except Http404:
                ledger_missing = True
                error = 'Collega il registro contabile dell’ente per elaborare il bilancio.'
            except (ValueError, OSError, subprocess.TimeoutExpired) as exc:
                error = str(exc)
            else:
                query = {'year': year, 'schema': schema}
                if action == 'detail' and request.GET.get('movimento'):
                    query['movimento'] = request.GET['movimento'][:120]
                return redirect(request.path + '?' + urlencode(query))
            action = ''
        elif action == 'deposit' and filing and (profile or filing.schema != 'E'):
            return HttpResponseBadRequest('Registra la ricevuta dalla sezione Fascicolo RUNTS.')
        if not action:
            pass
        elif not available or not forms_by_action.get(action):
            return HttpResponseBadRequest("Esercizio o operazione non disponibile.")
        else:
            kwargs={'filing':filing,'auto_id':'book_%s'} if action=='approve_book' else {}
            form = forms_by_action[action] = type(forms_by_action[action])(request.POST, request.FILES,**kwargs)
            if schema != 'E' and action == 'prepare':
                form.fields['eligible'].label = 'Confermo lo schema scelto e la completezza delle scritture e dei comparativi.'
            if form.is_valid():
                try:
                    if action != 'deposit' and not live:
                        raise ValueError('Verifica lo schema e la disponibilità delle scritture.')
                    transition(member, year, action, form.cleaned_data, live, request.POST.get("revision"), schema)
                except (ValueError, OSError, subprocess.TimeoutExpired) as exc:
                    error = str(exc)
                else:
                    return redirect(f"{request.path}?year={year}&schema={schema}")
    mission_data = live.get('disclosures', {}).get('mission', {})
    facts = live.get('facts', {})
    detail_query = request.GET.get('movimento', '').strip()[:120]
    details = [row for row in live.get('details', []) if detail_query and detail_query.casefold() in row['label'].casefold()]
    mission = [(index, title, prompt, mission_data.get(str(index), ''), facts.get(index, [])) for index,(title,prompt) in enumerate(MISSION, 1)]
    return render(request, "core/annual_filing.html", {**live, **forms_by_action, "org": member.organization,
        "year": year, "filing": filing, "owner": owner, "available": available, "closed": today.year > year,
        'schema': schema, 'allowed': allowed, 'allowed_now': allowed_now, 'profile': profile, 'mission_items': mission,
        'ledger_missing': ledger_missing,
        'figures': figure_rows(live.get('disclosures', {})), 'assisted': bool(profile or schema != 'E'),
        'detail_query': detail_query, 'detail_page': details[:30], 'detail_count': len(details),
        "deadline": date(year, 12, 31) + timedelta(days=180), "error": error,
        "pdf_hash": hashlib.sha256(filing.report_pdf).hexdigest() if filing else "",
        "book_options":bool(forms_by_action['approve_book'] and forms_by_action['approve_book'].fields['motion'].queryset.exists()),
        "stale": filing and live and live["digest"] != filing.statement_hash},
        status=409 if error else 400 if request.method == "POST" else 200)


FIGURE_LABELS = ('Costi figurativi · interesse generale', 'Costi figurativi · attività diverse',
                 'Proventi figurativi · interesse generale', 'Proventi figurativi · attività diverse')


def figure_rows(disclosures):
    figures = disclosures.get('figurative', {})
    return [(index, label, figures.get(str(index), ['', ''])) for index, label in enumerate(FIGURE_LABELS, 1)]


def disclosure_amount(raw):
    value = forms.DecimalField(min_value=0, max_digits=14, decimal_places=2).clean(raw)
    return str(value.quantize(Decimal('0.01')))


def save_worksheet(member, year, schema, post):
    from django.core.exceptions import ValidationError
    from .annual_projection import project_annual
    with transaction.atomic():
        Organization.objects.select_for_update().get(pk=member.organization_id)
        profile = current_profile(member.organization_id, year)
        if (not 2026 <= year <= timezone.localdate().year or not profile or schema == 'E'
                or schema not in filing_schemas(profile.payload)
                or not Membership.objects.filter(pk=member.pk, role='owner', active=True, user__is_active=True).exists()
                or AnnualFiling.objects.filter(organization=member.organization, year=year, approval_date__isnull=False).exists()):
            raise ValueError('Scheda non modificabile per questo esercizio.')
        live = project_annual(member, year, schema)
        if live['digest'] != post.get('revision'):
            raise ValueError('Fonti o classificazioni cambiate. Ricarica e controlla i dati aggiornati.')
        worksheet = live['worksheet'] or AnnualWorksheet(organization=member.organization, year=year, schema=schema)
        action, key = post.get('action'), post.get('key', '')
        if action == 'map':
            row = live['mappings'].get(key)
            target = post.get('target', '')
            if not row or target not in dict(row['options']):
                raise ValueError('Scegli un’origine e una voce compatibili.')
            worksheet.mapping[key] = target
        elif action == 'detail':
            row = next((r for r in live['details'] if r['key'] == key), None)
            if not row:
                raise ValueError('Riga contabile non disponibile.')
            parts = []
            if post.get('target'):
                opts = dict(row['options'])
                if post['target'] not in opts:
                    raise ValueError('Scegli una voce compatibile.')
                amount = abs(row['net'])
                secondary = post.get('secondary', '')
                if secondary:
                    if secondary not in opts or secondary == post['target']:
                        raise ValueError('Scegli due voci diverse e compatibili.')
                    try:
                        first_amount = Decimal(disclosure_amount(post.get('amount')))
                    except ValidationError as exc:
                        raise ValueError('Indica l’importo della prima quota.') from exc
                    if not 0 < first_amount < amount:
                        raise ValueError('La prima quota deve essere positiva e inferiore al movimento.')
                    parts = [[post['target'], str(first_amount)], [secondary, str(amount - first_amount)]]
                else:
                    parts = [[post['target'], str(amount)]]
            worksheet.mapping[key] = parts
        elif action == 'maturity' and schema == 'ABC':
            line = next((e for t in live['balances'] for s in t['sections'] for e in s['entries'] if e['code'] == key and e['disclose']), None)
            if not line:
                raise ValueError('Voce patrimoniale non disponibile.')
            try:
                pair = [disclosure_amount(post.get(name)) for name in ('current', 'previous')]
            except ValidationError as exc:
                raise ValueError('Indica due importi non negativi, al centesimo.') from exc
            if any(Decimal(v) > max(total, 0) for v, total in zip(pair, line['values'])):
                raise ValueError('L’importo per scadenza supera il saldo della voce.')
            worksheet.disclosures.setdefault('maturity', {})[key] = pair
        elif action == 'mission' and schema == 'ABC':
            texts = {str(i): post.get(f'mission_{i}', '').strip() for i in range(1, len(MISSION) + 1)}
            if any(len(body) > 8000 for body in texts.values()):
                raise ValueError('Ogni sezione può contenere al massimo 8.000 caratteri.')
            worksheet.disclosures['mission'] = texts
        elif action == 'figurative':
            try:
                pairs = {str(i): [disclosure_amount(post.get(f'figure_{i}_{p}') or '0') for p in (0,1)]
                         for i in range(1, len(FIGURE_LABELS) + 1)}
            except ValidationError as exc:
                raise ValueError('Controlla gli importi figurativi.') from exc
            reason = post.get('figure_reason', '').strip()
            if len(reason) > 4000 or (any(Decimal(v) for pair in pairs.values() for v in pair) and not reason):
                raise ValueError('Indica il criterio di valorizzazione dei valori figurativi.')
            worksheet.disclosures.update(figurative=pairs, figure_reason=reason)
        else:
            raise ValueError('Operazione non disponibile per questo schema.')
        worksheet.revision += 1
        worksheet.save()
        AuditEvent.objects.create(organization=member.organization, actor=member.user, action='annual_filing.' + action, target=f'{year}:{schema}:{key}'[:100])
