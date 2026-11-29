from django.urls import path

from .coordination import accept_invitation, invitations, notices, recurring
from .governance import governance
from .member_operations import assemblies, members
from .work_operations import employment, nature, shifts

base = 'organizations/<uuid:organization_id>/'
urlpatterns = [
    path(base+'soci/', members, name='operations-members'),
    path(base+'assemblee/', assemblies, name='operations-assemblies'),
    path(base+'assemblee/<int:assembly_id>/', assemblies, name='operations-assembly'),
    path(base+'organi/',governance,name='governance'),
    path(base+'organi/<int:body_id>/',governance,name='governance-body'),
    path(base+'organi/<int:body_id>/variazioni/<int:change_id>/',governance,name='governance-change'),
    path(base+'turni/', shifts, name='operations-shifts'),
    path(base+'presenze/', employment, name='operations-employment'),
    path(base+'presenze/<int:agreement_id>/', employment, name='operations-agreement'),
    path(base+'donazioni-in-natura/', nature, name='operations-nature'),
    path(base+'inviti/', invitations, name='operations-invitations'),
    path(base+'promemoria/', recurring, name='operations-recurring'),
    path('inviti/<uuid:invitation_id>/', accept_invitation, name='operations-accept'),
    path('api/'+base+'notifiche/', notices, name='operations-notices'),
]
