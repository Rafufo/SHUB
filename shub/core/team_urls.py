from django.urls import path
from .team import team

urlpatterns = [
    path('organizations/<uuid:organization_id>/collaboratori/', team, name='team'),
]
