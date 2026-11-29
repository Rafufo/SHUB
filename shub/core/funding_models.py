from django.conf import settings
from django.db import models


class FundingAgreement(models.Model):
    source = models.ForeignKey('core.ProjectSource', on_delete=models.PROTECT, related_name='agreements')
    version = models.PositiveIntegerField()
    reference = models.CharField(max_length=160)
    act = models.ForeignKey('core.DocumentVersion', on_delete=models.PROTECT)
    starts = models.DateField()
    ends = models.DateField()
    deadline = models.DateField()
    rate = models.DecimalField(max_digits=5, decimal_places=2)
    portal = models.URLField(max_length=500, blank=True)
    clauses = models.TextField(max_length=2500)
    rules = models.JSONField()
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['source','version'], name='grant_agreement_version')]


class FundingEvidence(models.Model):
    allocation = models.ForeignKey('core.ProjectAllocation', on_delete=models.PROTECT, related_name='funder_evidence')
    document = models.ForeignKey('core.DocumentVersion', on_delete=models.PROTECT)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['allocation','document'], name='grant_cost_proof')]


class FundingPackage(models.Model):
    agreement = models.ForeignKey(FundingAgreement, on_delete=models.PROTECT, related_name='packages')
    stage = models.CharField(max_length=8, choices=[('sal','Stato di avanzamento'),('saldo','Saldo')])
    through = models.DateField()
    payload = models.JSONField()
    digest = models.CharField(max_length=64)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['agreement','digest'], name='grant_package_snapshot')]


class FundingOutcome(models.Model):
    package = models.ForeignKey(FundingPackage, on_delete=models.PROTECT, related_name='outcomes')
    status = models.CharField(max_length=10, choices=[
        ('sent','Inviato'), ('accepted','Accolto'), ('rejected','Da integrare o scartato'),
        ('withdrawn','Ritiro autorizzato'),
    ])
    date = models.DateField()
    reference = models.CharField(max_length=160)
    note = models.CharField(max_length=500, blank=True)
    evidence = models.ForeignKey('core.DocumentVersion', on_delete=models.PROTECT)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['package','status'], name='grant_package_outcome')]
