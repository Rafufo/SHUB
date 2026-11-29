from datetime import timedelta

from django.db.models import Q
from django.utils import timezone

from .audience_models import AudienceJob
from .audience_research import discover
from .audience_social import analyze
from .models import Membership


def run_job(pk):
    now=timezone.now()
    scope=AudienceJob.objects.filter(pk=pk)
    if not scope.filter(Q(status='queued')|Q(status='running',updated__lt=now-timedelta(minutes=10))).update(
            status='running',updated=now):
        return
    active=scope.filter(status='running',updated=now)
    job=active.select_related('account').get()
    try:
        if not Membership.objects.filter(organization_id=job.organization_id,user_id=job.author_id,
                active=True,user__is_active=True,role__in=('owner','editor')).exists():
            raise ValueError('L’operatore non ha più accesso al CRM.')
        if job.kind=='metrics':
            if not job.account or not job.account.enabled or job.account.organization_id!=job.organization_id:
                raise ValueError('Profilo social non disponibile.')
            result=analyze(job)
        else:
            result=discover(job.kind,job.parameters)
        active.update(status='done',result=result,error='',updated=timezone.now())
    except (ValueError,OSError) as exc:
        active.update(status='failed',error=str(exc)[:500],updated=timezone.now())
    except (KeyError,TypeError,AttributeError):
        active.update(status='failed',error='La sorgente ha restituito un formato inatteso.',updated=timezone.now())
