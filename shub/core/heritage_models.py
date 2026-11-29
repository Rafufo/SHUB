import uuid

from django.conf import settings
from django.db import models


class HeritageSite(models.Model):
    organization = models.OneToOneField('core.Organization', on_delete=models.PROTECT)
    slug = models.SlugField(max_length=90, unique=True)
    title = models.CharField(max_length=150)
    introduction = models.TextField(max_length=1800, blank=True)
    online = models.BooleanField(default=False)


class HeritageRecord(models.Model):
    class Kind(models.TextChoices):
        BOOK = 'book', 'Bibliotheca'
        OBJECT = 'object', 'Antiquarium'
        ARCHIVE = 'archive', 'Archivio'
        PHOTO = 'photo', 'Fotografia'
        TRADITION = 'tradition', 'Patrimonio immateriale'
        PLACE = 'place', 'Luoghi e architetture'
        MEDIA = 'media', 'Media digitali'

    id = models.UUIDField(primary_key=True, default=uuid.uuid4, editable=False)
    site = models.ForeignKey(HeritageSite, on_delete=models.PROTECT, related_name='records')
    kind = models.CharField(max_length=12, choices=Kind.choices)
    schema = models.PositiveSmallIntegerField(default=1)
    inventory = models.CharField(max_length=100)
    title = models.CharField(max_length=240)
    description = models.TextField(max_length=8000, blank=True)
    creator = models.CharField(max_length=200, blank=True)
    period = models.CharField(max_length=140, blank=True)
    location = models.CharField(max_length=180, blank=True)
    private_notes = models.TextField(max_length=4000, blank=True)
    fields = models.JSONField(default=dict)
    parent = models.ForeignKey('self', on_delete=models.PROTECT, null=True, blank=True, related_name='children')
    master = models.ForeignKey('core.DocumentVersion', on_delete=models.PROTECT, null=True, blank=True, related_name='+')
    image = models.ForeignKey('core.DocumentVersion', on_delete=models.PROTECT, null=True, blank=True, related_name='+')
    audio = models.ForeignKey('core.DocumentVersion', on_delete=models.PROTECT, null=True, blank=True, related_name='+')
    alternative = models.CharField(max_length=280, blank=True)
    transcript = models.TextField(max_length=12000, blank=True)
    rights = models.CharField(max_length=250, blank=True)
    rights_until = models.DateField(null=True, blank=True)
    revision = models.PositiveIntegerField(default=1)
    review = models.ForeignKey('HeritageEdition', on_delete=models.PROTECT, null=True, blank=True, related_name='+')
    publication = models.ForeignKey('HeritageEdition', on_delete=models.PROTECT, null=True, blank=True, related_name='+')

    class Meta:
        constraints = [models.UniqueConstraint(fields=['site','inventory'], name='heritage_inventory')]
        indexes = [models.Index(fields=['site','kind','title'], name='heritage_catalog_search')]


class HeritageEdition(models.Model):
    record = models.ForeignKey(HeritageRecord, on_delete=models.PROTECT, related_name='editions')
    number = models.PositiveIntegerField()
    data = models.JSONField()
    digest = models.CharField(max_length=64)
    image = models.ForeignKey('core.DocumentVersion', on_delete=models.PROTECT, null=True, blank=True, related_name='+')
    audio = models.ForeignKey('core.DocumentVersion', on_delete=models.PROTECT, null=True, blank=True, related_name='+')
    expires = models.DateField(null=True, blank=True)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created = models.DateTimeField(auto_now_add=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['record','number'], name='heritage_edition_number')]


class HeritageConnection(models.Model):
    record = models.ForeignKey(HeritageRecord, on_delete=models.CASCADE, related_name='connections')
    contact = models.ForeignKey('core.Contact', on_delete=models.PROTECT, null=True, blank=True)
    project = models.ForeignKey('core.CulturalProject', on_delete=models.PROTECT, null=True, blank=True)
    related = models.ForeignKey(HeritageRecord, on_delete=models.PROTECT, null=True, blank=True)
    role = models.CharField(max_length=100)

    class Meta:
        constraints = [
            models.CheckConstraint(condition=(
                models.Q(contact__isnull=False, project__isnull=True, related__isnull=True)
                | models.Q(contact__isnull=True, project__isnull=False, related__isnull=True)
                | models.Q(contact__isnull=True, project__isnull=True, related__isnull=False)
            ), name='heritage_connection_one_target'),
            models.UniqueConstraint(fields=['record','contact'], name='heritage_connection_contact'),
            models.UniqueConstraint(fields=['record','project'], name='heritage_connection_project'),
            models.UniqueConstraint(fields=['record','related'], name='heritage_connection_record'),
        ]


class HeritageTour(models.Model):
    site = models.ForeignKey(HeritageSite, on_delete=models.PROTECT, related_name='tours')
    title = models.CharField(max_length=180)
    description = models.TextField(max_length=3000)
    stops = models.JSONField()
    online = models.BooleanField(default=False)


class HeritageCopy(models.Model):
    record = models.ForeignKey(HeritageRecord, on_delete=models.PROTECT, related_name='copies')
    site = models.ForeignKey(HeritageSite, on_delete=models.PROTECT)
    number = models.CharField(max_length=100)
    location = models.CharField(max_length=160)
    condition = models.CharField(max_length=260, blank=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['site','number'], name='heritage_copy_number')]


class HeritageLoan(models.Model):
    copy = models.ForeignKey(HeritageCopy, on_delete=models.PROTECT, related_name='loans')
    borrower = models.CharField(max_length=180)
    reference = models.CharField(max_length=180)
    started = models.DateField()
    due = models.DateField()
    returned = models.DateField(null=True, blank=True)
    return_note = models.CharField(max_length=250, blank=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['copy'],condition=models.Q(returned__isnull=True),name='heritage_copy_on_loan')]
