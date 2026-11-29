from django.urls import path

from .heritage import heritage, public_heritage
from .pa_appointments import pa_appointments

urlpatterns = [
    path('organizations/<uuid:organization_id>/patrimonio/',heritage,name='heritage'),
    path('organizations/<uuid:organization_id>/patrimonio/<uuid:record_id>/',heritage,name='heritage-record'),
    path('cultura/<slug:slug>/',public_heritage,name='heritage-public'),
    path('cultura/<slug:slug>/schede/<uuid:record_id>/',public_heritage,name='heritage-public-record'),
    path('cultura/<slug:slug>/schede/<uuid:record_id>/<str:kind>/',public_heritage,name='heritage-public-media'),
    path('cultura/<slug:slug>/percorsi/<int:tour_id>/',public_heritage,name='heritage-public-tour'),
    path('pa/<uuid:organization_id>/incarichi/',pa_appointments,name='pa-appointments'),
    path('pa/<uuid:organization_id>/incarichi/<int:appointment_id>/',pa_appointments,name='pa-appointment'),
]
