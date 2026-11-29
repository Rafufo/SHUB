import hashlib
import json
from datetime import timedelta
from django.contrib.auth import authenticate, login, logout
from django.db import transaction
from django.http import Http404, HttpResponseRedirect, JsonResponse
from django.shortcuts import render
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.csrf import ensure_csrf_cookie
from django.views.decorators.http import require_http_methods, require_POST, require_GET
from .access import membership_for, session_required
from .models import AuditEvent, LoginAttempt, Membership, Organization


def body(request):
    try:
        value = json.loads(request.body)
    except (ValueError, UnicodeDecodeError):
        return None
    return value if isinstance(value, dict) else None


def user_memberships(user):
    return Membership.objects.select_related('organization').filter(
        user=user, active=True).order_by('organization__name')


@never_cache
@require_http_methods(['GET', 'POST'])
@ensure_csrf_cookie
def workspace(request):
    if request.method == 'POST':
        username = request.POST.get('username', '')
        _, error, status = authenticate_workspace(request, username, request.POST.get('password', ''))
        if not error:
            return HttpResponseRedirect(request.get_full_path())
        response = render(request, 'core/workspace.html', {
            'login_error': error, 'login_username': username.strip()[:150],
        }, status=status)
        if status == 429:
            response['Retry-After'] = '900'
        return response
    memberships = user_memberships(request.user) if request.user.is_authenticated else ()
    return render(request, 'core/workspace.html', {
        'signed_in': request.user.is_authenticated, 'memberships': memberships,
    })


@never_cache
@require_GET
def organization_guide(request, organization_id):
    if not request.user.is_authenticated:
        return HttpResponseRedirect(f'/?ente={organization_id}')
    from .finance import binding

    member = membership_for(request, organization_id)
    try:
        binding(organization_id)
        books_ready = True
    except (Http404,ValueError):
        books_ready = False
    return render(request, 'core/organization_guide.html', {
        'org': member.organization, 'member': member, 'books_ready': books_ready,
        'owner': member.role == Membership.Role.OWNER,
    })


def authenticate_workspace(request, username, password):
    if not isinstance(username, str) or not isinstance(password, str):
        return None, 'Credenziali non valide.', 400
    username = username.strip()
    if len(username) > 150 or len(password) > 1024:
        return None, 'Credenziali non valide.', 400
    key = hashlib.sha256(username.casefold().encode()).hexdigest()
    now = timezone.now()
    with transaction.atomic():
        attempt, _ = LoginAttempt.objects.select_for_update().get_or_create(
            key=key, defaults={'window_start': now})
        if now - attempt.window_start >= timedelta(minutes=15):
            attempt.failures = 0
            attempt.window_start = now
        if attempt.failures >= 5:
            return None, 'Troppi tentativi. Riprova tra 15 minuti.', 429
        user = authenticate(request, username=username, password=password)
        if user is None:
            attempt.failures += 1
            attempt.save()
            return None, 'Credenziali non valide.', 401
        attempt.delete()
    login(request, user)
    return user, '', 200


@require_POST
def sign_in(request):
    data = body(request) or {}
    user, error, status = authenticate_workspace(request, data.get('username'), data.get('password'))
    if error:
        response = JsonResponse({'error': error}, status=status)
        if status == 429:
            response['Retry-After'] = '900'
        return response
    return JsonResponse({'username': user.username})


@require_POST
def sign_out(request):
    logout(request)
    return JsonResponse({'ok': True})


@require_GET
@session_required
def session(request):
    return JsonResponse({'username': request.user.username})


@require_http_methods(['GET', 'POST'])
@session_required
def organizations(request):
    if request.method == 'GET':
        memberships = user_memberships(request.user)
        return JsonResponse({'organizations': [
            {'id': str(m.organization_id), 'name': m.organization.name, 'role': m.role}
            for m in memberships]})
    data = body(request)
    name = data.get('name') if data else None
    if not isinstance(name, str) or not 1 <= len(name.strip()) <= 200:
        return JsonResponse({'error': 'Inserisci un nome da 1 a 200 caratteri.'}, status=400)
    with transaction.atomic():
        organization = Organization.objects.create(name=name.strip())
        Membership.objects.create(organization=organization, user=request.user, role='owner')
        AuditEvent.objects.create(organization=organization, actor=request.user,
                                  action='organization.created')
    return JsonResponse({'id': str(organization.id), 'name': organization.name, 'role': 'owner'}, status=201)


@require_http_methods(['GET', 'PATCH'])
@session_required
def organization_detail(request, organization_id):
    with transaction.atomic():
        member = membership_for(request, organization_id)
        organization = member.organization
        if request.method == 'PATCH':
            if member.role != Membership.Role.OWNER:
                return JsonResponse({'error': 'Solo il responsabile può modificare l’ente.'}, status=403)
            data = body(request)
            name = data.get('name') if data else None
            if not isinstance(name, str) or not 1 <= len(name.strip()) <= 200:
                return JsonResponse({'error': 'Nome non valido.'}, status=400)
            organization.name = name.strip()
            organization.save(update_fields=['name'])
            AuditEvent.objects.create(organization=organization, actor=request.user,
                                      action='organization.renamed')
    from .finance import binding
    from django.http import Http404
    try:
        binding(organization.id)
        finance_enabled = True
    except Http404:
        finance_enabled = False
    return JsonResponse({'id': str(organization.id), 'name': organization.name, 'role': member.role, 'finance': finance_enabled})
