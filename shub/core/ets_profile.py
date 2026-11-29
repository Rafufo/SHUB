import hashlib
import json
from datetime import date
from decimal import Decimal
from django.db import transaction
from django.http import Http404, HttpResponseBadRequest, HttpResponseForbidden
from django.shortcuts import redirect, render
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods
from .access import membership_for, session_required
from .document_reading import recent_pdf_versions
from .ets_profile_forms import ProfileForm, EvidenceForm, GROUPS
from .ets_rules import RULES_VERSION, SCOPE_NOTE, assess, current_profile
from .models import Organization, Membership, AuditEvent, AnnualFiling, ETSProfileVersion, ETSComplianceEvent


class ProfileError(ValueError):
    def __init__(self, message, status=409):
        super().__init__(message)
        self.status = status


def token(org, year):
    profile = current_profile(org, year)
    event = ETSComplianceEvent.objects.filter(profile__organization_id=org, profile__year=year).order_by('-pk').values_list('pk', flat=True).first()
    filing = AnnualFiling.objects.filter(organization_id=org, year=year).values('approval_date', 'filing_date', 'protocol').first()
    return hashlib.sha256(json.dumps([profile.pk if profile else 0, event, filing, RULES_VERSION], default=str, sort_keys=True).encode()).hexdigest()


def facts(payload):
    form = ProfileForm(year=date.fromisoformat(payload['ends']).year)
    result = []
    for name, field in form.fields.items():
        if name == 'confirmed':
            continue
        value = payload.get(name)
        if hasattr(field, 'choices'):
            value = dict(field.choices).get(value, value)
        elif name in ('starts', 'ends', 'registered_on', 'regime_since') and value:
            value = date.fromisoformat(value).strftime('%d/%m/%Y')
        elif name.endswith('_revenue') and value is not None:
            value = f'{Decimal(value):,.2f}'.replace(',', '_').replace('.', ',').replace('_', '.') + ' €'
        result.append((field.label, value if value not in (None, '') else 'Non indicato'))
    return result


def apply(member, year, action, form, submitted_token, code='', reason=''):
    org = member.organization
    with transaction.atomic():
        Organization.objects.select_for_update().get(pk=org.pk)
        if not Membership.objects.filter(pk=member.pk, organization=org, active=True, role='owner', user__is_active=True).exists():
            raise ProfileError('Solo un responsabile attivo può aggiornare il profilo e i riscontri.', 403)
        if submitted_token != token(org.pk, year):
            raise ProfileError('Il profilo, i riscontri o il fascicolo sono cambiati. Ricarica la pagina prima di salvare.')
        profile = current_profile(org.pk, year)
        if action == 'profile':
            data = {k: str(v) if isinstance(v, (date, Decimal)) else v for k, v in form.cleaned_data.items() if k != 'confirmed'}
            # Facts belong to one explicit period. Prevent the same economic days being assessed twice.
            for other in ETSProfileVersion.objects.filter(organization=org).exclude(year=year).order_by('year', '-revision'):
                latest = current_profile(org.pk, other.year)
                if latest.pk != other.pk:
                    continue
                if data['starts'] <= other.payload['ends'] and other.payload['starts'] <= data['ends']:
                    raise ProfileError(f'L’esercizio si sovrappone al profilo {other.year}. Verifica le date.', 400)
            profile = ETSProfileVersion.objects.create(organization=org, year=year,
                revision=profile.revision + 1 if profile else 1, payload=data, author=member.user)
        else:
            if not profile:
                raise ProfileError('Configura prima il profilo.', 400)
            check = next((c for c in assess(profile) if c['code'] == code), None)
            if check is None:
                raise ProfileError('Adempimento non disponibile.', 400)
            if action == 'evidence':
                if not check['can_record']:
                    raise ProfileError('L’adempimento non è applicabile, l’esercizio è aperto o il riscontro è già presente.', 400)
                d = form.cleaned_data
                if d['performed_on'] <= date.fromisoformat(profile.payload['ends']):
                    raise ProfileError('Il riscontro annuale deve essere successivo alla chiusura dell’esercizio.', 400)
                if code in ('social', 'compensation') and not d['public_url']:
                    raise ProfileError('Indica la pagina pubblica dell’adempimento.', 400)
                ETSComplianceEvent.objects.create(profile=profile, code=code, action='record', rules_version=RULES_VERSION,
                    author=member.user, **{k: v for k, v in d.items() if k != 'confirmed'})
            elif action == 'withdraw':
                if not check['can_withdraw'] or not 1 <= len(reason) <= 1000:
                    raise ProfileError('Puoi ritirare solo un’attestazione esterna corrente, indicando il motivo.', 400)
                ETSComplianceEvent.objects.create(profile=profile, code=code, action='withdraw', rules_version=RULES_VERSION,
                    reason=reason, author=member.user)
            else:
                raise ProfileError('Operazione non disponibile.', 400)
        AuditEvent.objects.create(organization=org, actor=member.user, action='ets.' + action,
            target=f'{year}:v{profile.revision}:{code}')


@never_cache
@session_required
@require_http_methods(['GET', 'POST'])
def ets_profile(request, organization_id):
    member = membership_for(request, organization_id)
    today = timezone.localdate()
    raw_year = request.GET.get('year', str(today.year))
    if not raw_year.isascii() or not raw_year.isdigit() or len(raw_year) != 4 or not 2026 <= int(raw_year) <= today.year + 1:
        return HttpResponseBadRequest('Anno non disponibile: scegli dal 2026 al prossimo esercizio.')
    year = int(raw_year)
    profile = current_profile(organization_id, year)
    initial = dict(profile.payload) if profile else dict(starts=date(year, 1, 1), ends=date(year, 12, 31),
        entity_form='association', legal_personality='unknown', runts_status='unknown', business='unknown',
        tax_status='unknown', tax_regime='unknown', emoluments='unknown')
    initial.pop('reason', None)
    owner = member.role == 'owner'
    action = request.POST.get('action', '') if request.method == 'POST' else ''
    form = ProfileForm(request.POST if action == 'profile' else None, year=year, initial=initial)
    for key in ('section','runts_status'):
        form.fields[key].widget.attrs['data-document-choice'] = ''
    evidence = EvidenceForm(request.POST if action == 'evidence' else None, org=member.organization, prefix='evidence')
    error, status = '', 200
    if request.method == 'POST':
        if not owner:
            return HttpResponseForbidden('Solo il responsabile può modificare il profilo e i riscontri.')
        if action not in ('profile', 'evidence', 'withdraw'):
            error, status = 'Operazione non disponibile.', 400
        elif action in ('profile', 'evidence') and not (form if action == 'profile' else evidence).is_valid():
            error, status = 'Controlla i campi indicati.', 400
        else:
            try:
                apply(member, year, action, form if action == 'profile' else evidence,
                      request.POST.get('revision', ''), request.POST.get('code', ''), request.POST.get('reason', '').strip())
                return redirect(f'{request.path}?year={year}&esito={action}')
            except ProfileError as exc:
                error, status = str(exc), exc.status
    # Error responses retain the submitted token: a stale form cannot silently overwrite a later edit.
    revision = request.POST.get('revision', '') if request.method == 'POST' else token(organization_id, year)
    history = list(ETSProfileVersion.objects.filter(organization_id=organization_id, year=year).select_related('author').order_by('-revision')[:30])
    checks = assess(profile)
    return render(request, 'core/ets_profile.html', dict(org=member.organization, owner=owner, year=year,
        years=list(range(2026, today.year + 2)), profile=profile, revision=revision, profile_form=form,
        pdf_versions=recent_pdf_versions(member.organization) if owner else (),
        profile_groups=[dict(title=title, fields=[form[f] for f in fields]) for title, fields in GROUPS],
        facts=facts(profile.payload) if profile else [], checks=checks, evidence_form=evidence,
        recordable_checks=[c for c in checks if c['can_record']], selected_code=request.POST.get('code', ''), history=history,
        history_rows=[dict(version=v, facts=facts(v.payload)) for v in history],
        events=ETSComplianceEvent.objects.filter(profile__organization_id=organization_id, profile__year=year).select_related('author', 'profile', 'document').order_by('-pk')[:100],
        error=error, done={'profile': 'Profilo salvato in una nuova versione. I riscontri esterni precedenti restano nello storico e vanno riconfermati.',
            'evidence': 'Adempimento esterno registrato.', 'withdraw': 'Attestazione ritirata; adempimento riaperto.'}.get(request.GET.get('esito', ''), '') if request.method == 'GET' else '',
        bound_action=action, rules_version=RULES_VERSION, scope_note=SCOPE_NOTE,
        counts=dict(required=sum(c['status'] == 'required' and not c['completion'] for c in checks),
                    review=sum(c['status'] == 'review' for c in checks), completed=sum(bool(c['completion']) for c in checks))), status=status)
