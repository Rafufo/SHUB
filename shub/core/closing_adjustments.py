"""Year-end adjustments use idempotent GAzie postings and an auditable work register."""
import json
import hashlib
import uuid
from datetime import date, timedelta
from decimal import Decimal, ROUND_HALF_UP
from subprocess import TimeoutExpired

from django import forms
from django.db import transaction
from django.http import HttpResponseBadRequest, HttpResponseForbidden
from django.shortcuts import get_object_or_404, redirect, render
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods

from .access import membership_for, session_required
from .finance import binding, execute
from .models import AnnualFiling, AuditEvent, ClosingAsset, ClosingEntry, Membership, Organization

CENT = Decimal('0.01')
KINDS = {
    'rateo_attivo': 'Rateo attivo', 'rateo_passivo': 'Rateo passivo',
    'risconto_attivo': 'Risconto attivo', 'risconto_passivo': 'Risconto passivo',
    'correction': 'Rettifica', 'depreciation': 'Ammortamento', 'reverse': 'Storno',
}
DEFERRALS = tuple(KINDS)[:4]
DATE = forms.DateInput(format='%Y-%m-%d', attrs={'type': 'date'})


class AssetForm(forms.ModelForm):
    confirmed = forms.BooleanField(label='Confermo il piano, i conti e il valore già rilevato in contabilità.')

    class Meta:
        model = ClosingAsset
        fields = ['title', 'origin_entry', 'documentary_reference', 'in_service', 'cost', 'residual_value', 'life_months',
                  'imported_fund', 'imported_through', 'asset_account', 'cost_account', 'fund_account']
        labels = {'origin_entry': 'Prima nota dell’acquisto o del saldo iniziale', 'title': 'Bene', 'cost': 'Valore iscritto',
                  'in_service': 'Entrata in funzione', 'residual_value': 'Valore residuo stimato',
                  'life_months': 'Vita utile in mesi', 'imported_fund': 'Ammortamenti già rilevati prima del piano',
                  'imported_through': 'Ultima data coperta dal fondo iniziale', 'asset_account': 'Conto del bene',
                  'cost_account': 'Conto del costo di ammortamento', 'fund_account': 'Conto del fondo ammortamento',
                  'documentary_reference': 'Estremi del documento e criterio della stima'}
        widgets = {'in_service': DATE, 'imported_through': DATE}

    def __init__(self, *args, accounts, **kwargs):
        super().__init__(*args, **kwargs)
        for name, group in [('asset_account', 1), ('cost_account', 3), ('fund_account', 1)]:
            choices = [(str(a['codice']), f'{a["codice"]} · {a["descri"]}') for a in accounts if int(a['codice']) // 100000000 == group]
            label = self.fields[name].label
            self.fields[name] = forms.TypedChoiceField(label=label, choices=[('', 'Scegli il conto'), *choices], coerce=int)
        self.fields['origin_entry'].required = True
        self.fields['origin_entry'].min_value = 1
        self.fields['life_months'].min_value = 1
        self.fields['life_months'].max_value = 1200

    def clean(self):
        data = super().clean()
        if self.errors:
            return data
        cost, residual, imported = (data[k] for k in ('cost', 'residual_value', 'imported_fund'))
        if not 0 <= residual < cost or not 0 <= imported <= cost - residual:
            raise forms.ValidationError('Valore residuo e fondo iniziale devono essere coerenti con il costo del bene.')
        if data['asset_account'] == data['fund_account']:
            raise forms.ValidationError('Scegli conti distinti per il bene e per il fondo.')
        through = data.get('imported_through')
        if data['in_service'] > timezone.localdate() or imported and not through:
            raise forms.ValidationError('Verifica la data di entrata in funzione e la data coperta dal fondo iniziale.')
        if through and not data['in_service'] <= through <= timezone.localdate():
            raise forms.ValidationError('La data del fondo iniziale deve essere compresa tra l’entrata in funzione e oggi.')
        if through and months_elapsed(data['in_service'], through) >= data['life_months'] and imported != cost - residual:
            raise forms.ValidationError('Un piano esaurito richiede il fondo iniziale per l’intero valore ammortizzabile.')
        return data


class DeferralForm(forms.Form):
    kind = forms.ChoiceField(label='Tipo', choices=[(k, KINDS[k]) for k in DEFERRALS])
    debit = forms.ChoiceField(label='Conto in dare')
    credit = forms.ChoiceField(label='Conto in avere')
    amount = forms.DecimalField(label='Importo complessivo (€)', min_value=CENT, max_digits=10, decimal_places=2)
    starts = forms.DateField(label='Inizio del periodo di competenza', widget=DATE, required=False)
    ends = forms.DateField(label='Fine del periodo di competenza', widget=DATE, required=False)
    reference = forms.CharField(label='Documento, contratto o criterio di calcolo', max_length=160)
    release = forms.BooleanField(label='Registra anche il giroconto inverso il giorno successivo', required=False)

    def __init__(self, *args, accounts, **kwargs):
        super().__init__(*args, **kwargs)
        choices = [('', 'Scegli il conto'), *((str(r['codice']), f'{r["codice"]} · {r["descri"]}') for r in accounts)]
        self.fields['debit'].choices = self.fields['credit'].choices = choices


class CorrectionForm(forms.Form):
    entries = forms.CharField(label='Righe della scrittura', max_length=3000, widget=forms.Textarea(attrs={'rows': 5}),
        help_text='Una riga per conto: codice D 100.00 oppure codice A 100.00.')
    reference = forms.CharField(label='Motivo e documento della rettifica', max_length=160)


def months_elapsed(start, end):
    if end < start:
        return 0
    return (end.year - start.year) * 12 + end.month - start.month + 1


def depreciation(asset, end):
    base = asset.cost - asset.residual_value - asset.imported_fund
    imported_months = months_elapsed(asset.in_service, asset.imported_through) if asset.imported_through else 0
    remaining = asset.life_months - imported_months
    last = min(end, asset.retired) if asset.retired else end
    if remaining <= 0 or base <= 0 or last < asset.in_service:
        return Decimal(0)

    def cumulative(day):
        elapsed = max(0, min(remaining, months_elapsed(asset.in_service, day) - imported_months))
        return (base * elapsed / remaining).quantize(CENT, rounding=ROUND_HALF_UP)

    return max(Decimal(0), cumulative(last) - cumulative(date(end.year - 1, 12, 31)))


def portion(data, end):
    starts, ends = data.get('starts'), data.get('ends')
    if not starts and not ends:
        return data['amount']
    if not starts or not ends or not starts <= end < ends or ends > date(end.year + 1, 12, 31):
        raise ValueError('Per il calcolo giornaliero indica un periodo che attraversi la chiusura e termini nell’esercizio successivo.')
    days = (ends - starts).days + 1
    if data['kind'].startswith('rateo'):
        if starts < date(end.year, 1, 1):
            raise ValueError('L’inizio della competenza del rateo deve ricadere nell’esercizio in chiusura.')
        relevant = (end - starts).days + 1
    else:
        relevant = (ends - end).days
    amount = (data['amount'] * relevant / days).quantize(CENT, rounding=ROUND_HALF_UP)
    if not amount:
        raise ValueError('La quota al centesimo è pari a zero.')
    return amount


def request_rows(debit, credit, amount):
    return [{'account': int(debit), 'side': 'D', 'amount': str(amount)},
            {'account': int(credit), 'side': 'A', 'amount': str(amount)}]


def correction_rows(text, accounts):
    lines = []
    seen = set()
    total = Decimal(0)
    catalog = {int(r['codice']) for r in accounts}
    for raw in text.splitlines():
        if not raw.strip():
            continue
        parts = raw.upper().replace(',', '.').split()
        if len(parts) != 3 or not parts[0].isascii() or not parts[0].isdigit() or len(parts[0]) != 9 or parts[1] not in ('D', 'A'):
            raise ValueError('Usa codice conto, D oppure A e importo per ciascuna riga.')
        account = int(parts[0]); side = parts[1]
        try:
            amount = forms.DecimalField(min_value=CENT, max_digits=10, decimal_places=2).clean(parts[2])
        except forms.ValidationError as exc:
            raise ValueError('Gli importi devono essere positivi e al centesimo.') from exc
        if account in seen or account not in catalog:
            raise ValueError('Conto non disponibile oppure ripetuto.')
        seen.add(account)
        lines.append({'account': account, 'side': side, 'amount': str(amount.quantize(CENT))})
        total += amount if side == 'D' else -amount
    if not 2 <= len(lines) <= 20 or total:
        raise ValueError('La scrittura deve quadrare e avere da due a venti righe.')
    return lines


def active_depreciation(org, end):
    entries = ClosingEntry.objects.filter(organization=org, end=end, kind='depreciation', status__in=('pending', 'done'))
    return entries.exclude(reversals__status='done')


def asset_rows(org, end):
    scheduled = {entry.asset_id: entry for entry in active_depreciation(org, end)}
    return [{'asset': asset, 'quota': depreciation(asset, end), 'entry': scheduled.get(asset.pk)}
            for asset in ClosingAsset.objects.filter(organization=org).order_by('title', 'pk')]


def check_owner(member):
    if not Membership.objects.filter(pk=member.pk, role='owner', active=True, user__is_active=True).exists():
        raise ValueError('L’operazione richiede un responsabile attivo.')


def open_period(member, end, config):
    if end >= timezone.localdate() or end.month != 12 or end.day != 31 or end.year < 2025:
        raise ValueError('Seleziona un esercizio solare terminato dal 2025.')
    if AnnualFiling.objects.filter(organization=member.organization, year__gte=end.year, schema='ABC', approval_date__isnull=False).exists():
        raise ValueError('Esiste un bilancio per competenza già approvato su questo esercizio o sui comparativi successivi.')
    history = execute(config, {'action': 'closing_history', 'actor': member.user.get_username()[:20]})
    if any(r['datreg'] >= end.isoformat() and r['caucon'] == 'CHI' for r in history):
        raise ValueError('Il periodo contabile è già chiuso.')


def origin_amount(origin, account):
    return sum((Decimal(row['import']) * (1 if row['darave'] == 'D' else -1)
                for row in origin['rows'] if int(row['codcon']) == account), Decimal(0))


def register_asset(member, data, config):
    origin = execute(config, {'action': 'closing_origin', 'entry': data['origin_entry'], 'actor': member.user.get_username()[:20]})
    used = sum((a.cost for a in ClosingAsset.objects.filter(organization=member.organization,
               origin_entry=data['origin_entry'], asset_account=data['asset_account'])), Decimal(0))
    if used + data['cost'] > origin_amount(origin, data['asset_account']):
        raise ValueError('Il valore già attribuito più il costo del bene supera il dare della prima nota di origine.')
    return ClosingAsset.objects.create(organization=member.organization, author=member.user,
        **{key: value for key, value in data.items() if key != 'confirmed'})


def retire_asset(member, post, config):
    asset = get_object_or_404(ClosingAsset, organization=member.organization, pk=post.get('asset'))
    reference = forms.IntegerField(min_value=1).clean(post.get('origin_entry'))
    origin = execute(config, {'action': 'closing_origin', 'entry': reference, 'actor': member.user.get_username()[:20]})
    day = date.fromisoformat(origin['header']['datreg'])
    if asset.retired or not asset.in_service <= day <= timezone.localdate():
        raise ValueError('Cespito già dismesso oppure data incoerente.')
    used = sum((a.cost for a in ClosingAsset.objects.filter(organization=member.organization,
                retirement_entry=reference, asset_account=asset.asset_account)), Decimal(0))
    if used + asset.cost > -origin_amount(origin, asset.asset_account):
        raise ValueError('La prima nota non rileva lo scarico del valore iscritto del bene.')
    if active_depreciation(member.organization, date(day.year, 12, 31)).filter(asset=asset).exists():
        raise ValueError('Rettifica prima l’ammortamento dell’anno di dismissione.')
    asset.retired, asset.retirement_entry = day, reference
    asset.save(update_fields=['retired', 'retirement_entry'])
    return asset


def persist_command(member, end, action, post, selected, config, accounts):
    org = member.organization
    key = uuid.UUID(post.get('key', ''))
    identity = hashlib.sha256(json.dumps({k:v for k,v in post.items() if k not in ('csrfmiddlewaretoken', 'key')},
                                          sort_keys=True, ensure_ascii=False).encode()).hexdigest()
    existing = ClosingEntry.objects.filter(organization=org, key=key, end=end).first()
    if existing:
        if existing.payload.get('identity') != identity:
            raise ValueError('Identificativo già usato. Ricarica la pagina prima di una nuova operazione.')
        return existing
    open_period(member, end, config)
    pending = ClosingEntry.objects.filter(organization=org, status='pending').exists()
    if pending:
        raise ValueError('Riprendi prima la registrazione contabile in attesa.')
    command = {'actor': member.user.get_username()[:20], 'action': 'closing_adjustment', 'date': end.isoformat(), 'key': str(key), 'identity': identity}
    asset = original = None
    if action == 'depreciation':
        asset = get_object_or_404(ClosingAsset, organization=org, pk=post.get('asset'))
        amount = depreciation(asset, end)
        if asset.retired and asset.retired.year <= end.year:
            raise ValueError('La quota dell’anno di dismissione va rilevata prima dello scarico, nella relativa rettifica.')
        if amount <= 0 or active_depreciation(org, end).filter(asset=asset).exists() or str(amount) != post.get('quota'):
            raise ValueError('Quota assente, già registrata o cambiata. Ricarica l’anteprima.')
        reference, kind = f'Ammortamento {asset.title}'[:160], 'depreciation'
        command['lines'] = request_rows(asset.cost_account, asset.fund_account, amount)
    elif action == 'reverse':
        original = get_object_or_404(ClosingEntry, organization=org, end=end, pk=post.get('entry'), status='done')
        if original.kind == 'reverse' or ClosingEntry.objects.filter(reverses=original).exclude(status='failed').exists():
            raise ValueError('La scrittura non è stornabile o è già stornata.')
        reference = (post.get('reason') or '').strip()
        if not 1 <= len(reference) <= 160:
            raise ValueError('Indica il motivo dello storno.')
        kind = 'reverse'
        command.update(entry=original.result['entry'], release=bool(original.result.get('release')))
    elif action == 'deferral':
        data = selected.cleaned_data
        reference, kind = data['reference'], data['kind']
        command.update(lines=request_rows(data['debit'], data['credit'], portion(data, end)), release=data['release'])
    else:
        data = selected.cleaned_data
        reference, kind = data['reference'], 'correction'
        command['lines'] = correction_rows(data['entries'], accounts)
    command.update(kind=kind, reference=reference)
    return ClosingEntry.objects.create(organization=org, end=end, kind=kind, reference=reference,
        payload=command, key=key, asset=asset, reverses=original, author=member.user)


def finish_command(member, command, config):
    with transaction.atomic():
        Organization.objects.select_for_update().get(pk=member.organization_id)
        check_owner(member)
        entry = ClosingEntry.objects.select_for_update().get(pk=command.pk, organization=member.organization)
        if entry.status != 'pending':
            return entry
        try:
            entry.result = execute(config, entry.payload)
        except (TimeoutExpired, OSError, json.JSONDecodeError):
            raise ValueError('Esito contabile da verificare. Riprendi la stessa registrazione.') from None
        except ValueError as exc:
            entry.status = 'failed'
            entry.result = {'error': str(exc)[:500]}
        else:
            entry.status = 'done'
        entry.save(update_fields=['status', 'result'])
        AuditEvent.objects.create(organization=member.organization, actor=member.user,
            action=f'closing.{entry.status}', target=str(entry.pk))
        return entry


@never_cache
@session_required
@require_http_methods(['GET', 'POST'])
def adjustments(request, organization_id):
    member = membership_for(request, organization_id)
    org = member.organization
    owner = member.role == 'owner'
    if request.method == 'POST' and not owner:
        return HttpResponseForbidden()
    try:
        end = date.fromisoformat(request.GET.get('date', f'{timezone.localdate().year - 1}-12-31'))
        if not 2025 <= end.year < 9999 or (end.month, end.day) != (12, 31):
            raise ValueError
    except ValueError:
        return HttpResponseBadRequest('Indica il 31 dicembre di un esercizio.')
    config = binding(org.pk)
    accounts = execute(config, {'action': 'closing_accounts', 'actor': member.user.get_username()[:20]})
    action = request.POST.get('action', '')
    forms_by_action = {
        'asset': AssetForm(request.POST if action == 'asset' else None, accounts=accounts, auto_id='asset_%s'),
        'deferral': DeferralForm(request.POST if action == 'deferral' else None, accounts=accounts, auto_id='deferral_%s'),
        'correction': CorrectionForm(request.POST if action == 'correction' else None, auto_id='correction_%s'),
    }
    preview = None
    error = ''
    if request.method == 'POST':
        try:
            selected = forms_by_action.get(action)
            if selected and not selected.is_valid():
                raise ValueError('Controlla i campi indicati.')
            with transaction.atomic():
                Organization.objects.select_for_update().get(pk=org.pk)
                check_owner(member)
                command = None
                if action in ('asset', 'retire'):
                    asset = register_asset(member, selected.cleaned_data, config) if action == 'asset' else retire_asset(member, request.POST, config)
                    AuditEvent.objects.create(organization=org, actor=member.user, action='closing.' + action, target=str(asset.pk))
                elif action == 'resume':
                    command = get_object_or_404(ClosingEntry, organization=org, end=end, pk=request.POST.get('entry'))
                elif action in ('depreciation', 'reverse', 'deferral', 'correction'):
                    if action in ('deferral', 'correction') and request.POST.get('confirm') != 'on':
                        data = selected.cleaned_data
                        lines = request_rows(data['debit'], data['credit'], portion(data, end)) if action == 'deferral' else correction_rows(data['entries'], accounts)
                        preview = {'kind': KINDS[data['kind']] if action == 'deferral' else KINDS[action], 'lines': lines,
                                   'input': [(k, v) for k, v in request.POST.items() if k not in ('csrfmiddlewaretoken', 'confirm', 'key', 'action')], 'action': action}
                        release = action == 'deferral' and data['release']
                        preview['release'] = end + timedelta(days=1) if release else None
                    else:
                        command = persist_command(member, end, action, request.POST, selected, config, accounts)
                else:
                    raise ValueError('Operazione non disponibile.')
            if command:
                result = finish_command(member, command, config)
                if result.status == 'failed':
                    raise ValueError(result.result['error'])
            if not preview:
                return redirect(f'{request.path}?date={end.isoformat()}')
        except (ValueError, OSError, TimeoutExpired, forms.ValidationError) as exc:
            error = str(exc)
    entries = list(ClosingEntry.objects.filter(organization=org, end=end).order_by('-pk'))
    reversed_ids = {entry.reverses_id for entry in entries if entry.status == 'done' and entry.reverses_id}
    for entry in entries:
        entry.label = KINDS[entry.kind]
        entry.reversed = entry.pk in reversed_ids
    return render(request, 'core/closing_adjustments.html', {'org': org, 'end': end.isoformat(), 'year': end.year, 'owner': owner,
        'key': str(uuid.uuid4()), 'entries': entries, 'assets': asset_rows(org, end), 'forms': forms_by_action,
        'action': action, 'preview': preview, 'error': error}, status=400 if error else 200)
