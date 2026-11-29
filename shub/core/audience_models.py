import uuid

from django.conf import settings
from django.db import models


class SocialAccount(models.Model):
    id = models.UUIDField(primary_key=True, default=uuid.uuid4, editable=False)
    organization = models.ForeignKey('core.Organization', on_delete=models.PROTECT)
    network = models.CharField(max_length=12, choices=[('facebook','Pagina Facebook'),('instagram','Instagram professionale')])
    remote_id = models.CharField(max_length=35)
    title = models.CharField(max_length=120)
    enabled = models.BooleanField(default=True)
    meta_access = models.TextField(blank=True,editable=False)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['organization','network','remote_id'],name='social_owned_account')]


class SocialPost(models.Model):
    account = models.ForeignKey(SocialAccount,on_delete=models.PROTECT,related_name='posts')
    author = models.ForeignKey(settings.AUTH_USER_MODEL,on_delete=models.PROTECT)
    message = models.CharField(max_length=2200)
    link = models.URLField(max_length=1000,blank=True)
    image = models.URLField(max_length=1000,blank=True)
    alternative = models.CharField(max_length=220,blank=True)
    state = models.CharField(max_length=12,choices=[
        ('draft','Bozza'),('queued','In coda'),('sending','Invio in corso'),('published','Pubblicato'),
        ('failed','Da correggere'),('unknown','Esito da riconciliare'),
    ],default='draft')
    container = models.CharField(max_length=54,blank=True)
    remote_id = models.CharField(max_length=80,blank=True)
    due = models.DateTimeField(null=True,blank=True,db_index=True)
    updated = models.DateTimeField(auto_now=True)
    report = models.CharField(max_length=400,blank=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['account','remote_id'],condition=~models.Q(remote_id=''),name='social_remote_post')]


class AudienceJob(models.Model):
    id = models.UUIDField(primary_key=True,default=uuid.uuid4,editable=False)
    organization = models.ForeignKey('core.Organization',on_delete=models.PROTECT)
    author = models.ForeignKey(settings.AUTH_USER_MODEL,on_delete=models.PROTECT)
    kind = models.CharField(max_length=12,choices=[('funding','Ricerca bandi'),('leads','Ricerca lead'),('metrics','Analisi social')])
    account = models.ForeignKey(SocialAccount,on_delete=models.PROTECT,null=True,blank=True)
    parameters = models.JSONField(default=dict)
    status = models.CharField(max_length=10,choices=[('queued','In coda'),('running','In corso'),
        ('done','Completata'),('failed','Da riprovare')],default='queued',db_index=True)
    result = models.JSONField(default=dict)
    error = models.CharField(max_length=500,blank=True)
    created = models.DateTimeField(auto_now_add=True)
    updated = models.DateTimeField(auto_now=True)


class Opportunity(models.Model):
    organization = models.ForeignKey('core.Organization',on_delete=models.PROTECT)
    kind = models.CharField(max_length=8,choices=[('funding','Bando'),('leads','Lead')])
    source = models.URLField(max_length=1000)
    source_key = models.CharField(max_length=64)
    title = models.CharField(max_length=240)
    description = models.CharField(max_length=1600,blank=True)
    origin = models.CharField(max_length=80)
    deadline = models.DateField(null=True,blank=True)
    verified_at = models.DateTimeField(null=True,blank=True)
    stage = models.CharField(max_length=10,choices=[
        ('review','Da valutare'),('follow','In lavorazione'),('archived','Archiviato'),
    ],default='review')
    due = models.DateField(null=True,blank=True)
    contact = models.ForeignKey('core.Contact',on_delete=models.PROTECT,null=True,blank=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['organization','kind','source_key'],name='audience_unique_opportunity')]


class FundingApplication(models.Model):
    opportunity = models.OneToOneField(Opportunity, on_delete=models.PROTECT, related_name='application')
    case = models.OneToOneField('core.Case', on_delete=models.PROTECT, related_name='funding_application')
    project = models.OneToOneField('core.CulturalProject', on_delete=models.PROTECT, null=True, blank=True,
                                  related_name='funding_application')
    objective = models.TextField(max_length=1500, blank=True)
    requested = models.DecimalField(max_digits=12, decimal_places=2, null=True, blank=True)
    submission = models.CharField(max_length=180, blank=True)
    submitted_on = models.DateField(null=True, blank=True)
    submitted_documents = models.JSONField(default=list, blank=True)
    outcome = models.CharField(max_length=12, blank=True, choices=[('awarded','Finanziata'),('rejected','Non finanziata')])
    decision = models.ForeignKey('core.DocumentVersion', on_delete=models.PROTECT, null=True, blank=True)
    award_amount = models.DecimalField(max_digits=12, decimal_places=2, null=True, blank=True)
