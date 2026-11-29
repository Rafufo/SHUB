import uuid

from django.conf import settings
from django.db import models


class CultureSync(models.Model):
    id = models.UUIDField(primary_key=True, default=uuid.uuid4, editable=False)
    organization = models.ForeignKey('core.Organization', on_delete=models.PROTECT)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    provider = models.CharField(max_length=14, choices=[
        ('drive','Google Drive'), ('woo','Clienti WooCommerce'), ('woo_orders','Ordini WooCommerce'),
        ('wordpress','WordPress'),
    ])
    namespace = models.CharField(max_length=260)
    collection = models.CharField(max_length=12, blank=True)
    originals = models.BooleanField(default=False)
    interval = models.PositiveSmallIntegerField(default=0)
    cursor = models.CharField(max_length=1400, blank=True)
    due = models.DateTimeField(null=True, blank=True, db_index=True)
    claim = models.UUIDField(null=True, blank=True)
    claimed_at = models.DateTimeField(null=True, blank=True)
    last_report = models.CharField(max_length=500, blank=True)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['organization','provider','namespace','collection'],
                                                 name='culture_sync_source')]


class CultureSyncRun(models.Model):
    profile = models.ForeignKey(CultureSync, on_delete=models.PROTECT, related_name='runs')
    created_at = models.DateTimeField(auto_now_add=True)
    ok = models.BooleanField()
    report = models.CharField(max_length=500)


class WooOrder(models.Model):
    organization = models.ForeignKey('core.Organization', on_delete=models.PROTECT)
    store = models.CharField(max_length=260)
    number = models.CharField(max_length=80)
    remote_id = models.PositiveBigIntegerField()
    modified = models.DateTimeField()
    state = models.CharField(max_length=40)
    currency = models.CharField(max_length=3)
    total = models.DecimalField(max_digits=16, decimal_places=4)
    contact = models.ForeignKey('core.Contact', on_delete=models.PROTECT, null=True, blank=True, related_name='woo_orders')
    snapshot = models.JSONField()
    digest = models.CharField(max_length=64)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['organization','store','remote_id'],name='culture_woo_order')]
        indexes = [models.Index(fields=['organization','-modified'],name='culture_woo_recent')]


class CulturePublication(models.Model):
    record = models.ForeignKey('core.HeritageRecord', on_delete=models.PROTECT, related_name='wordpress_publications')
    profile = models.ForeignKey(CultureSync, on_delete=models.PROTECT)
    edition = models.ForeignKey('core.HeritageEdition', on_delete=models.PROTECT)
    remote_id = models.PositiveBigIntegerField(null=True, blank=True)
    remote_url = models.URLField(max_length=1000, blank=True)
    state = models.CharField(max_length=12, choices=[
        ('running','In corso o da verificare'), ('published','Pubblicata'), ('withdrawn','Ritirata'),
        ('unknown','Da verificare'),
    ])
    report = models.CharField(max_length=500, blank=True)
    updated_at = models.DateTimeField(auto_now=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['record','profile'],name='culture_wordpress_target')]


class CultureAgentJob(models.Model):
    id = models.UUIDField(primary_key=True, default=uuid.uuid4, editable=False)
    organization = models.ForeignKey('core.Organization', on_delete=models.PROTECT)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    kind = models.CharField(max_length=12, choices=[
        ('summary','Sintesi'), ('metadata','Scheda documentale'), ('case','Verifica del fascicolo'),
    ])
    case = models.ForeignKey('core.Case', on_delete=models.PROTECT, null=True, blank=True)
    sources = models.JSONField()
    checklist = models.JSONField(default=list)
    status = models.CharField(max_length=10, choices=[
        ('queued','In coda'), ('running','In elaborazione'), ('done','Completata'), ('failed','Da riprovare'),
    ], default='queued', db_index=True)
    result = models.JSONField(default=dict)
    error = models.CharField(max_length=500, blank=True)
    engine = models.CharField(max_length=120, blank=True)
    created_at = models.DateTimeField(auto_now_add=True)
    updated_at = models.DateTimeField(auto_now=True)
