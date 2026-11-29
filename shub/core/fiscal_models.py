from django.conf import settings
from django.db import models


class FiscalSettings(models.Model):
    organization = models.ForeignKey('core.Organization', on_delete=models.PROTECT)
    year = models.PositiveSmallIntegerField()
    vat_frequency = models.CharField(max_length=12)
    deduction_mode = models.CharField(max_length=12, default='individual')
    opening_credit = models.DecimalField(max_digits=14, decimal_places=2, default=0)
    vat_notes = models.CharField(max_length=1000)
    revision = models.PositiveIntegerField(default=0)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    updated_at = models.DateTimeField(auto_now=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['organization', 'year'], name='fiscal_settings_year')]


class FiscalVatInput(models.Model):
    settings = models.ForeignKey(FiscalSettings, on_delete=models.PROTECT, related_name='period_inputs')
    number = models.PositiveSmallIntegerField()
    annual_credit = models.DecimalField(max_digits=14, decimal_places=2, default=0)
    advance = models.DecimalField(max_digits=14, decimal_places=2, default=0)
    explanation = models.CharField(max_length=500)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['settings', 'number'], name='fiscal_vat_period')]


class FiscalDeduction(models.Model):
    settings = models.ForeignKey(FiscalSettings, on_delete=models.PROTECT, related_name='deductions')
    line = models.PositiveBigIntegerField()
    ratio = models.DecimalField(max_digits=5, decimal_places=2)
    source_digest = models.CharField(max_length=64)
    explanation = models.CharField(max_length=500)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['settings', 'line'], name='fiscal_vat_source')]


class PayrollFiscalFact(models.Model):
    organization = models.ForeignKey('core.Organization', on_delete=models.PROTECT)
    batch = models.UUIDField()
    tax_code = models.CharField(max_length=16)
    payload = models.JSONField()
    source_digest = models.CharField(max_length=64)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    updated_at = models.DateTimeField(auto_now=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['organization', 'batch', 'tax_code'], name='payroll_fiscal_fact')]


class FiscalFile(models.Model):
    organization = models.ForeignKey('core.Organization', on_delete=models.PROTECT)
    year = models.PositiveSmallIntegerField()
    kind = models.CharField(max_length=18)
    period = models.PositiveSmallIntegerField(default=0)
    payload = models.JSONField()
    digest = models.CharField(max_length=64)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['organization', 'year', 'kind', 'period', 'digest'], name='unique_fiscal_file')]


class FiscalFileEvent(models.Model):
    file = models.ForeignKey(FiscalFile, on_delete=models.PROTECT, related_name='events')
    outcome = models.CharField(max_length=12)
    date = models.DateField()
    protocol = models.CharField(max_length=120)
    evidence = models.ForeignKey('core.DocumentVersion', on_delete=models.PROTECT)
    note = models.CharField(max_length=500, blank=True)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['file', 'outcome', 'protocol'], name='unique_fiscal_file_event')]


class SdiAttempt(models.Model):
    organization = models.ForeignKey('core.Organization', on_delete=models.PROTECT)
    invoice_id = models.PositiveBigIntegerField()
    filename = models.CharField(max_length=80)
    xml = models.BinaryField(editable=False)
    sha256 = models.CharField(max_length=64)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['organization', 'filename'], name='unique_sdi_filename')]


class SdiEvent(models.Model):
    attempt = models.ForeignKey(SdiAttempt, on_delete=models.PROTECT, related_name='events')
    outcome = models.CharField(max_length=14)
    effective_on = models.DateField()
    protocol = models.CharField(max_length=120, blank=True)
    evidence = models.ForeignKey('core.DocumentVersion', null=True, on_delete=models.PROTECT)
    payload = models.JSONField(default=dict)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['attempt', 'outcome'], name='unique_sdi_outcome')]


class SdiChannel(models.Model):
    organization = models.OneToOneField('core.Organization',on_delete=models.PROTECT)
    method = models.CharField(max_length=8,choices=[
        ('manual','Invio assistito'),('acube','A-Cube · abbonamento'),('pec','PEC dell’ente'),
    ],default='manual')
    environment = models.CharField(max_length=10,choices=[('sandbox','Sandbox'),('production','Produzione')],default='sandbox')
    pec_recipient = models.EmailField(default='sdi01@pec.fatturapa.it')


class SdiTransmission(models.Model):
    attempt = models.ForeignKey(SdiAttempt,on_delete=models.PROTECT,related_name='transmissions')
    sandbox = models.BooleanField()
    method = models.CharField(max_length=8,choices=[('acube','A-Cube'),('pec','PEC')])
    state = models.CharField(max_length=14,choices=[
        ('sending','Invio in corso o da verificare'),('unknown','Invio da verificare'),
        ('failed','Invio rifiutato dal canale'),('submitted','Preso in carico dal canale'),
        ('delivered','Consegnato'),('unavailable','Messo a disposizione'),('rejected','Scartato da SdI'),
    ])
    reference = models.CharField(max_length=120,blank=True)
    remote_filename = models.CharField(max_length=100,blank=True)
    recipient = models.EmailField(blank=True)
    report = models.CharField(max_length=500,blank=True)
    receipt = models.BinaryField(null=True,editable=False)
    receipt_sha256 = models.CharField(max_length=64,blank=True)
    original = models.BinaryField(null=True,editable=False)
    original_sha256 = models.CharField(max_length=64,blank=True)
    author = models.ForeignKey(settings.AUTH_USER_MODEL,on_delete=models.PROTECT)
    updated = models.DateTimeField(auto_now=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['attempt','sandbox'],name='sdi_attempt_transport_environment')]


class TaxConservation(models.Model):
    organization = models.ForeignKey('core.Organization', on_delete=models.PROTECT)
    invoice_id = models.PositiveBigIntegerField()
    sha256 = models.CharField(max_length=64)
    service = models.CharField(max_length=140)
    reference = models.CharField(max_length=140)
    deposited = models.DateField()
    evidence = models.ForeignKey('core.DocumentVersion', on_delete=models.PROTECT)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['organization', 'invoice_id', 'sha256'], name='unique_tax_conservation')]
