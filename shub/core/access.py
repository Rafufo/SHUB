from functools import wraps
from django.http import JsonResponse, Http404
from django.shortcuts import render
from django.utils.cache import add_never_cache_headers
from .models import Membership


class AccountingNotLinked(Http404):
    def __init__(self, organization_id):
        self.organization_id = str(organization_id)
        super().__init__('Registro contabile da collegare.')


def session_required(view):
    @wraps(view)
    def wrapped(request, *args, **kwargs):
        if not request.user.is_authenticated:
            return JsonResponse({'error': 'Accesso richiesto.'}, status=401)
        try:
            return view(request, *args, **kwargs)
        except AccountingNotLinked as exc:
            member = getattr(request, 'organization_membership', None)
            if not member or str(member.organization_id) != exc.organization_id:
                raise
            if request.path.startswith('/api/'):
                response = JsonResponse({'error': str(exc), 'code': 'accounting_unlinked'}, status=409)
            else:
                from .finance import can_activate_book

                status = 200 if request.method in ('GET', 'HEAD') else 409
                response = render(request, 'core/accounting_unlinked.html', {
                    'org': member.organization, 'owner': member.role == 'owner',
                    'can_activate_book': member.role == 'owner' and can_activate_book(request),
                }, status=status)
            add_never_cache_headers(response)
            return response
    return wrapped


def membership_for(request, organization_id):
    # Never trust the organization selected in the browser or cached in a session.
    member = Membership.objects.select_related('organization').filter(
        user=request.user, organization_id=organization_id, active=True).first()
    if member is None:
        raise Http404
    request.organization_membership = member
    return member
