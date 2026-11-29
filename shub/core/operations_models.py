import uuid

from django.conf import settings
from django.db import models


class GovernanceBody(models.Model):
    organization = models.ForeignKey('core.Organization', on_delete=models.PROTECT)
    name = models.CharField(max_length=140)
    kind = models.CharField(max_length=12, choices=[
        ('board','Amministrazione'), ('control','Controllo'), ('other','Altro organo statutario'),
    ])
    statute = models.CharField(max_length=240)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['organization','name'],name='governance_body_name')]


class Assembly(models.Model):
    organization = models.ForeignKey('core.Organization', on_delete=models.PROTECT)
    body = models.ForeignKey(GovernanceBody, on_delete=models.PROTECT, null=True, blank=True)
    title = models.CharField(max_length=180)
    starts = models.DateTimeField()
    place = models.CharField(max_length=240)
    notice = models.CharField(max_length=240)
    statute = models.CharField(max_length=240)
    voting_months = models.PositiveSmallIntegerField(default=3)
    proxy_limit = models.PositiveSmallIntegerField(default=3)
    quorum = models.DecimalField(max_digits=5, decimal_places=2)
    chair = models.CharField(max_length=150, blank=True)
    secretary = models.CharField(max_length=150, blank=True)
    proceedings = models.TextField(max_length=8000, blank=True)
    serial = models.PositiveIntegerField(null=True, blank=True)
    snapshot = models.JSONField(default=dict, blank=True)
    digest = models.CharField(max_length=64, blank=True)
    signed = models.ForeignKey('core.DocumentVersion', on_delete=models.PROTECT, null=True, blank=True)

    class Meta:
        constraints = [
            models.UniqueConstraint(fields=['organization','serial'], condition=models.Q(body__isnull=True),
                                    name='assembly_serial_social_book'),
            models.UniqueConstraint(fields=['body','serial'],name='assembly_serial_organ_book'),
        ]


class AssemblyPresence(models.Model):
    assembly = models.ForeignKey(Assembly, on_delete=models.PROTECT, related_name='presences')
    member = models.PositiveIntegerField()
    proxy = models.PositiveIntegerField(null=True, blank=True)
    proxy_reference = models.CharField(max_length=200, blank=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['assembly', 'member'], name='assembly_presence_member')]


class AssemblyResolution(models.Model):
    assembly = models.ForeignKey(Assembly, on_delete=models.PROTECT, related_name='motions')
    annual_filing = models.ForeignKey('core.AnnualFiling', on_delete=models.PROTECT, null=True, blank=True)
    approved_pdf_digest = models.CharField(max_length=64, blank=True)
    title = models.CharField(max_length=180)
    text = models.TextField(max_length=5000)
    majority = models.DecimalField(max_digits=5, decimal_places=2, default=50)
    base = models.CharField(max_length=12, choices=[('represented','Presenti e rappresentati'),('cast','Voti favorevoli e contrari'),('eligible','Aventi diritto')])
    strict = models.BooleanField(default=True)
    yes = models.PositiveIntegerField()
    no = models.PositiveIntegerField()
    abstain = models.PositiveIntegerField()


class GovernanceMandate(models.Model):
    body = models.ForeignKey(GovernanceBody, on_delete=models.PROTECT, related_name='mandates')
    name = models.CharField(max_length=160)
    tax_code = models.CharField(max_length=16)
    birth_date = models.DateField(null=True, blank=True)
    birthplace = models.CharField(max_length=150, blank=True)
    domicile = models.CharField(max_length=240, blank=True)
    citizenship = models.CharField(max_length=90, blank=True)
    role = models.CharField(max_length=120)
    representation = models.CharField(max_length=12, choices=[
        ('none','Nessuna'), ('sole','Disgiunta'), ('joint','Congiunta'),
    ], default='none')
    powers = models.CharField(max_length=500, blank=True)
    votes = models.BooleanField(default=True)
    starts = models.DateField()
    expires = models.DateField(null=True, blank=True)
    ended = models.DateField(null=True, blank=True)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)


class GovernanceChange(models.Model):
    mandate = models.ForeignKey(GovernanceMandate, on_delete=models.PROTECT, related_name='changes')
    kind = models.CharField(max_length=8, choices=[('appoint','Nomina'),('end','Cessazione')])
    effective = models.DateField()
    notified = models.DateField(null=True, blank=True)
    reason = models.CharField(max_length=300)
    resolution = models.ForeignKey(AssemblyResolution, on_delete=models.PROTECT, null=True, blank=True)
    act = models.ForeignKey('core.DocumentVersion', on_delete=models.PROTECT, null=True, blank=True)
    due = models.DateField(null=True, blank=True)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)

    class Meta:
        constraints = [
            models.UniqueConstraint(fields=['mandate','kind'],name='governance_mandate_event'),
            models.CheckConstraint(condition=(
                models.Q(resolution__isnull=False,act__isnull=True) | models.Q(resolution__isnull=True,act__isnull=False)
            ),name='governance_change_evidence'),
        ]


class GovernanceReceipt(models.Model):
    change = models.ForeignKey(GovernanceChange, on_delete=models.PROTECT, related_name='receipts')
    status = models.CharField(max_length=8, choices=[
        ('sent','Trasmessa'),('accepted','Accolta'),('rejected','Integrazione o rigetto'),
    ])
    date = models.DateField()
    protocol = models.CharField(max_length=120)
    note = models.CharField(max_length=500, blank=True)
    document = models.ForeignKey('core.DocumentVersion', on_delete=models.PROTECT)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)


class VolunteerShift(models.Model):
    volunteer = models.ForeignKey('core.Volunteer', on_delete=models.PROTECT, related_name='shifts')
    activity = models.CharField(max_length=180)
    place = models.CharField(max_length=220)
    starts = models.DateTimeField()
    ends = models.DateTimeField()
    attended_from = models.DateTimeField(null=True, blank=True)
    attended_until = models.DateTimeField(null=True, blank=True)
    break_minutes = models.PositiveSmallIntegerField(default=0)
    outcome = models.CharField(max_length=10, default='planned')
    note = models.CharField(max_length=250, blank=True)


class EmploymentAgreement(models.Model):
    organization = models.ForeignKey('core.Organization', on_delete=models.PROTECT)
    name = models.CharField(max_length=120)
    tax_code = models.CharField(max_length=16)
    kind = models.CharField(max_length=12, choices=[('employee','Dipendente'),('collaborator','Collaboratore')])
    reference = models.CharField(max_length=180)
    starts = models.DateField()
    ends = models.DateField(null=True, blank=True)
    terms = models.CharField(max_length=500)
    document = models.ForeignKey('core.DocumentVersion', on_delete=models.PROTECT)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['organization', 'tax_code', 'starts'], name='employment_start')]

    def __str__(self):
        return f'{self.name} · {self.reference}'


class EmploymentPresence(models.Model):
    agreement = models.ForeignKey(EmploymentAgreement, on_delete=models.PROTECT, related_name='presences')
    day = models.DateField()
    minutes = models.PositiveSmallIntegerField()
    kind = models.CharField(max_length=12, choices=[('worked','Lavoro svolto'),('holiday','Ferie'),('absence','Assenza'),('leave','Permesso')])
    note = models.CharField(max_length=250, blank=True)
    cancelled = models.BooleanField(default=False)
    replaced = models.OneToOneField('self', on_delete=models.PROTECT, null=True, blank=True, related_name='replacement')

    class Meta:
        constraints = [models.UniqueConstraint(fields=['agreement','day'], condition=models.Q(cancelled=False), name='employment_day_active')]


class NatureGift(models.Model):
    organization = models.ForeignKey('core.Organization', on_delete=models.PROTECT)
    native_key = models.UUIDField(default=uuid.uuid4, unique=True, editable=False)
    donor = models.CharField(max_length=120)
    tax_code = models.CharField(max_length=16)
    goods = models.TextField(max_length=2000)
    destination = models.CharField(max_length=250)
    received = models.DateField()
    value = models.DecimalField(max_digits=13, decimal_places=2)
    criteria = models.CharField(max_length=12, choices=[('normal','Valore normale documentato'),('business','Bene strumentale o merce d’impresa'),('appraisal','Perizia giurata')])
    basis = models.CharField(max_length=300)
    donor_document = models.ForeignKey('core.DocumentVersion', on_delete=models.PROTECT, related_name='+')
    appraisal = models.ForeignKey('core.DocumentVersion', on_delete=models.PROTECT, null=True, blank=True, related_name='+')
    appraised = models.DateField(null=True, blank=True)
    journal = models.PositiveIntegerField(null=True, blank=True)
    cancelled = models.BooleanField(default=False)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['organization','journal'], name='nature_gift_journal')]


class TeamInvitation(models.Model):
    id = models.UUIDField(primary_key=True, default=uuid.uuid4, editable=False)
    organization = models.ForeignKey('core.Organization', on_delete=models.PROTECT)
    email = models.EmailField()
    role = models.CharField(max_length=10)
    token_hash = models.CharField(max_length=64)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT, related_name='+')
    expires = models.DateTimeField()
    accepted = models.DateTimeField(null=True, blank=True)
    revoked = models.DateTimeField(null=True, blank=True)


class RecurringTask(models.Model):
    organization = models.ForeignKey('core.Organization', on_delete=models.PROTECT)
    title = models.CharField(max_length=150)
    starts = models.DateField()
    interval = models.PositiveSmallIntegerField(choices=[(1,'Mensile'),(3,'Trimestrale'),(12,'Annuale')])
    reminder_days = models.PositiveSmallIntegerField(default=7)
    owner = models.ForeignKey('core.Membership', on_delete=models.PROTECT, null=True, blank=True)
    active = models.BooleanField(default=True)


class RecurrenceCompletion(models.Model):
    rule = models.ForeignKey(RecurringTask, on_delete=models.PROTECT, related_name='completions')
    due = models.DateField()
    outcome = models.CharField(max_length=300)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    recorded = models.DateTimeField(auto_now_add=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['rule','due'], name='recurrence_occurrence')]
