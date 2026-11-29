import time
from datetime import timedelta

from django.core.management.base import BaseCommand
from django.db import close_old_connections
from django.db.models import Q
from django.utils import timezone

from core.audience_jobs import run_job
from core.audience_models import AudienceJob, SocialPost
from core.audience_social import run_publish
from core.culture_agents import run_agent
from core.culture_models import CultureAgentJob, CultureSync
from core.culture_publish import withdraw_expired
from core.culture_sync import run_profile
from core.document_reading import pending_readings, run_reading
from core.models import DocumentReading


class Command(BaseCommand):
    help='Elabora agenti richiesti, sincronizzazioni e ritiri WordPress di SHUB Cultura.'

    def add_arguments(self, parser):
        parser.add_argument('--watch',action='store_true',help='Rimane in ascolto ed esegue i lavori in coda.')

    def handle(self,*args,watch,**kwargs):
        while True:
            close_old_connections()
            now=timezone.now()
            SocialPost.objects.filter(state='sending',updated__lt=now-timedelta(minutes=10)).update(
                state='unknown',report='Invio interrotto. Verifica la cronologia del profilo.',due=None,updated=now)
            for pk in list(SocialPost.objects.filter(state='queued',due__lte=now).order_by('due').values_list('pk',flat=True)[:3]):
                run_publish(pk)
            audience=list(AudienceJob.objects.filter(
                Q(status='queued')|Q(status='running',updated__lt=now-timedelta(minutes=10))
            ).order_by('created').values_list('pk',flat=True)[:2])
            for pk in audience:
                run_job(pk)
            jobs=list(CultureAgentJob.objects.filter(
                Q(status='queued')|Q(status='running',updated_at__lt=now-timedelta(minutes=10))
            ).order_by('created_at').values_list('pk',flat=True)[:3])
            for pk in jobs:
                run_agent(pk)
            readings = DocumentReading.objects.filter(pending_readings(now)).order_by('updated')
            for pk in list(readings.values_list('pk',flat=True)[:2]):
                run_reading(pk)
            profiles=list(CultureSync.objects.filter(due__lte=now).filter(
                Q(claim__isnull=True)|Q(claimed_at__lt=now-timedelta(minutes=20))
            ).order_by('due').values_list('pk',flat=True)[:5])
            for pk in profiles:
                run_profile(pk)
            withdraw_expired()
            if not watch:
                return
            time.sleep(4)
