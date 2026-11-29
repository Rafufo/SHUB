"""Collaboratori e ruoli dell'ente: appartenenze esistenti, nessun invito o gestione password."""
import hashlib
from django.contrib.auth import get_user_model
from django.db import transaction
from django.http import Http404, HttpResponseForbidden
from django.shortcuts import redirect, render
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_http_methods
from .access import membership_for, session_required
from .models import AuditEvent, Membership, Organization
from .team_forms import AddMemberForm, RoleForm, StatusForm

ROLES = dict(Membership.Role.choices)
ACTIONS = {'add': 'Account aggiunto', 'role': 'Ruolo modificato', 'deactivate': 'Appartenenza disattivata',
           'reactivate': 'Appartenenza riattivata'}
DONE = {'add': 'Account aggiunto al team.', 'role': 'Ruolo aggiornato.', 'deactivate': 'Appartenenza disattivata.',
        'reactivate': 'Appartenenza riattivata.'}
STALE = 'Il team è cambiato nel frattempo. Ricarica la pagina e ripeti l’operazione.'
UNAVAILABLE = 'Nessun account attivo disponibile con questo nome utente.'


class TeamError(Exception):
    def __init__(self, message, status=400):
        super().__init__(message)
        self.status = status


def members_of(org):
    return list(Membership.objects.filter(organization=org).select_related('user').order_by('user__username', 'pk'))


def team_digest(members):
    state = '\n'.join(f'{m.pk}:{m.user_id}:{m.role}:{int(m.active)}:{int(m.user.is_active)}'
                      for m in sorted(members, key=lambda m: m.pk))
    return hashlib.sha256(state.encode()).hexdigest()


def effective_owners(members):
    return [m for m in members if m.role == 'owner' and m.active and m.user.is_active]


def audit(member, action, target, before, after):
    AuditEvent.objects.create(organization=member.organization, actor=member.user, action='team.' + action,
                              target=f'member:{target.pk} user:{target.user_id} {before}>{after}'[:100])


def history(org, members):
    names = {m.pk: m.user.username for m in members}
    rows = []
    for event in AuditEvent.objects.filter(organization=org, action__startswith='team.').select_related('actor').order_by('-created_at', '-pk')[:50]:
        parts = event.target.split(' ')
        member_pk = parts[0].removeprefix('member:') if parts else ''
        change = parts[2] if len(parts) > 2 else ''
        before, _, after = change.partition('>')
        rows.append({'when': event.created_at, 'actor': event.actor.username,
                     'label': ACTIONS.get(event.action.removeprefix('team.'), event.action),
                     'account': names.get(int(member_pk)) if member_pk.isdigit() else None,
                     'before': '—' if before == '-' else ROLES.get(before, before), 'after': ROLES.get(after, after)})
    return rows


def target_in(members, membership_pk):
    for m in members:
        if m.pk == membership_pk:
            return m
    raise TeamError('Appartenenza non trovata in questo ente.', 404)


def apply(member, action, form, revision):
    org = member.organization
    with transaction.atomic():
        Organization.objects.select_for_update().get(pk=org.pk)
        members = members_of(org)
        if team_digest(members) != revision:
            raise TeamError(STALE, 409)
        me = next((m for m in members if m.pk == member.pk), None)
        if me is None or not me.active or me.role != 'owner' or not me.user.is_active:
            raise TeamError('Solo un responsabile attivo può modificare il team.', 403)
        data = form.cleaned_data
        if action == 'add':
            user = get_user_model().objects.filter(username=data['username']).first()
            if (user is None or not user.is_active or not user.has_usable_password()
                    or user.is_staff or user.is_superuser):
                raise TeamError(UNAVAILABLE)
            existing = next((m for m in members if m.user_id == user.pk), None)
            if existing and existing.active:
                raise TeamError('Questo account fa già parte del team.')
            if existing:
                raise TeamError('L’appartenenza di questo account è disattivata: usa «Riattiva» nell’elenco.')
            target = Membership.objects.create(organization=org, user=user, role=data['role'])
            audit(member, action, target, '-', target.role)
            return
        target = target_in(members, data['membership'])
        others = [m for m in effective_owners(members) if m.pk != target.pk]
        if action == 'role':
            role = data['role']
            if not target.active:
                raise TeamError('Riattiva l’appartenenza prima di cambiarne il ruolo.')
            if role == target.role:
                raise TeamError('Il ruolo indicato è già quello attuale.')
            if role == 'owner' and not target.user.is_active:
                raise TeamError('Un account disattivato non può diventare responsabile.')
            if target.role == 'owner' and not others:
                raise TeamError('L’ente deve conservare almeno un responsabile attivo: nomina prima un altro responsabile.')
            before, target.role = target.role, role
            target.save(update_fields=['role'])
            audit(member, action, target, before, role)
        elif action == 'deactivate':
            if not target.active:
                raise TeamError('L’appartenenza è già disattivata.')
            if target.role == 'owner' and not others:
                raise TeamError('L’ente deve conservare almeno un responsabile attivo: non puoi disattivare l’ultimo.')
            target.active = False
            target.save(update_fields=['active'])
            audit(member, action, target, 'attiva', 'disattivata')
        elif action == 'reactivate':
            if target.active:
                raise TeamError('L’appartenenza è già attiva.')
            if not target.user.is_active or not target.user.has_usable_password():
                raise TeamError('L’account non è attivo sulla piattaforma e non può essere riattivato nel team.')
            target.active = True
            target.save(update_fields=['active'])
            audit(member, action, target, 'disattivata', 'attiva')


FORMS = {'add': AddMemberForm, 'role': RoleForm, 'deactivate': StatusForm, 'reactivate': StatusForm}


@never_cache
@session_required
@require_http_methods(['GET', 'POST'])
def team(request, organization_id):
    member = membership_for(request, organization_id)
    org = member.organization
    owner = member.role == 'owner'
    error, status, add_form = '', 200, AddMemberForm()
    if request.method == 'POST':
        if not owner:
            return HttpResponseForbidden('Solo il responsabile può modificare il team.')
        action = request.POST.get('action', '')
        if action not in FORMS:
            error, status = 'Operazione non disponibile.', 400
        else:
            form = FORMS[action](request.POST)
            if action == 'add':
                add_form = form
            if not form.is_valid():
                error, status = ('Conferma l’operazione con la casella di controllo.' if 'confirmed' in form.errors
                                 else 'Controlla i campi indicati.'), 400
            else:
                try:
                    apply(member, action, form, request.POST.get('revision', ''))
                    return redirect(f'{request.path}?esito={action}')
                except TeamError as exc:
                    if exc.status == 404:
                        raise Http404 from exc
                    error, status = str(exc), exc.status
    members = members_of(org)
    visible = members if owner else [m for m in members if m.active and m.user.is_active]
    active = [m for m in members if m.active and m.user.is_active]
    context = {
        'org': org, 'me': member, 'owner': owner, 'members': visible, 'roles': Membership.Role.choices,
        'revision': team_digest(members), 'error': error, 'add_form': add_form,
        'add_open': request.method == 'POST' and request.POST.get('action') == 'add',
        'done': DONE.get(request.GET.get('esito', '')) if request.method == 'GET' else '',
        'counts': {'active': len(active), 'owner': sum(m.role == 'owner' for m in active),
                   'editor': sum(m.role == 'editor' for m in active), 'viewer': sum(m.role == 'viewer' for m in active),
                   'inactive': len(members) - len(active)},
        'single_owner': len(effective_owners(members)) == 1,
        'history': history(org, members) if owner else [],
    }
    return render(request, 'core/team.html', context, status=status)
