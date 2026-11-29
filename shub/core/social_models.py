"""Bilancio sociale per esercizio (DM 4 luglio 2019). Importato da core.models a cura dell'integrazione."""
from django.conf import settings
from django.db import models


class SocialReport(models.Model):
    organization = models.ForeignKey('core.Organization', on_delete=models.PROTECT)
    year = models.PositiveSmallIntegerField()
    # Testo redatto dal responsabile per sezione, dati di fonte congelati alla generazione, delibera.
    payload = models.JSONField(default=dict)
    report_pdf = models.BinaryField(null=True, blank=True)
    approval_date = models.DateField(null=True, blank=True)
    published_on = models.DateField(null=True, blank=True)
    public_url = models.URLField(max_length=500, blank=True)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)
    # Protezione da moduli obsoleti e integrità del PDF approvato.
    revision = models.PositiveIntegerField(default=0)
    sources_digest = models.CharField(max_length=64, blank=True)
    pdf_sha256 = models.CharField(max_length=64, blank=True)
    generated_at = models.DateTimeField(null=True, blank=True)

    class Meta:
        app_label = 'core'
        db_table = 'core_socialreport'
        constraints = [models.UniqueConstraint(fields=['organization', 'year'], name='social_report_year')]
