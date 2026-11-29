from django.conf import settings
from django.db import models


class PublicAdministration(models.Model):
    organization = models.OneToOneField('core.Organization', on_delete=models.PROTECT)
    ipa = models.CharField(max_length=26)
    office = models.CharField(max_length=180)


class PublicAppointment(models.Model):
    administration = models.ForeignKey(PublicAdministration, on_delete=models.PROTECT, related_name='appointments')
    appointee = models.CharField(max_length=180)
    tax_code = models.CharField(max_length=16, blank=True)
    title = models.CharField(max_length=240)
    reason = models.TextField(max_length=2400)
    act = models.CharField(max_length=160)
    awarded = models.DateField()
    starts = models.DateField()
    ends = models.DateField(null=True, blank=True)
    compensation = models.DecimalField(max_digits=12, decimal_places=2)
    other_positions = models.TextField(max_length=2000)
    public_act = models.ForeignKey('core.DocumentVersion', on_delete=models.PROTECT, related_name='+')
    public_cv = models.ForeignKey('core.DocumentVersion', on_delete=models.PROTECT, related_name='+')
    public_statement = models.ForeignKey('core.DocumentVersion', on_delete=models.PROTECT, related_name='+')
    revision = models.PositiveIntegerField(default=1)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['administration','act','appointee'], name='pa_appointment_act_appointee')]


class PublicAppointmentFile(models.Model):
    appointment = models.ForeignKey(PublicAppointment, on_delete=models.PROTECT, related_name='files')
    number = models.PositiveIntegerField()
    revision = models.PositiveIntegerField()
    data = models.JSONField()
    digest = models.CharField(max_length=64)
    owner = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created = models.DateTimeField(auto_now_add=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['appointment','number'], name='pa_appointment_file_number'),
                       models.UniqueConstraint(fields=['appointment','revision'], name='pa_appointment_file_revision')]


class PublicAppointmentEvent(models.Model):
    file = models.ForeignKey(PublicAppointmentFile, on_delete=models.PROTECT, related_name='events')
    kind = models.CharField(max_length=14, choices=[('communicated','Comunicazione PerlaPA'),('published','Pubblicazione'),
                                                    ('rejected','Scarto o integrazione'),('withdrawn','Ritiro pubblicazione')])
    day = models.DateField()
    reference = models.CharField(max_length=180)
    url = models.URLField(max_length=500, blank=True)
    evidence = models.ForeignKey('core.DocumentVersion', on_delete=models.PROTECT)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['file','kind','reference'], name='pa_appointment_event_reference')]
