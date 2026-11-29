from functools import wraps
from django.http import JsonResponse, Http404
from .models import Membership


def session_required(view):
    @wraps(view)
    def wrapped(request, *args, **kwargs):
        if not request.user.is_authenticated:
            return JsonResponse({'error': 'Accesso richiesto.'}, status=401)
        return view(request, *args, **kwargs)
    return wrapped


def membership_for(request, organization_id):
    # Never trust the organization selected in the browser or cached in a session.
    member = Membership.objects.select_related('organization').filter(
        user=request.user, organization_id=organization_id, active=True).first()
    if member is None:
        raise Http404
    request.organization_membership = member
    return member
