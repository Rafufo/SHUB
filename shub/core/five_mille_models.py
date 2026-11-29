"""Versioni congelate e ricevute dei rendiconti cinque per mille. Importato da core.models a cura dell'integrazione."""
from django.conf import settings
from django.db import models


class FiveMilleReport(models.Model):
    """Rendiconto principale (A) o dell'accantonamento (B) chiuso alla redazione, con l'eventuale invio assistito."""
    grant = models.ForeignKey('core.FiveMilleGrant', on_delete=models.PROTECT, related_name='reports')
    phase = models.CharField(max_length=1)
    number = models.PositiveIntegerField()
    rules = models.CharField(max_length=40)
    channel = models.CharField(max_length=12)
    snapshot = models.JSONField()
    model_pdf = models.BinaryField(null=True, blank=True)
    report_pdf = models.BinaryField()
    evidence_pdf = models.BinaryField()
    digest = models.CharField(max_length=64)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)
    withdrawn_at = models.DateTimeField(null=True, blank=True)
    withdraw_reason = models.CharField(max_length=500, blank=True)
    sent_on = models.DateField(null=True, blank=True)
    reference = models.CharField(max_length=120, blank=True)
    receipt = models.BinaryField(null=True, blank=True)
    receipt_name = models.CharField(max_length=200, blank=True)
    receipt_sha256 = models.CharField(max_length=64, blank=True)
    link_on = models.DateField(null=True, blank=True)

    class Meta:
        app_label = 'core'
        db_table = 'core_fivemillereport'
        constraints = [models.UniqueConstraint(fields=['grant', 'phase', 'number'], name='five_mille_report_version')]
