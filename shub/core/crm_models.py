import uuid

from django.conf import settings
from django.db import models
from django.db.models.functions import Lower


class Contact(models.Model):
    id = models.UUIDField(primary_key=True, default=uuid.uuid4, editable=False)
    organization = models.ForeignKey('core.Organization', on_delete=models.PROTECT)
    kind = models.CharField(max_length=12, choices=[('person','Persona'),('entity','Organizzazione')])
    name = models.CharField(max_length=200)
    email = models.EmailField(blank=True)
    phone = models.CharField(max_length=50, blank=True)
    tax_code = models.CharField(max_length=16, blank=True)
    category = models.CharField(max_length=40, blank=True)
    notes = models.TextField(max_length=4000, blank=True)
    member_number = models.PositiveIntegerField(null=True, blank=True)
    volunteer = models.OneToOneField('core.Volunteer',on_delete=models.PROTECT,null=True,blank=True)
    participant_reference = models.CharField(max_length=40,blank=True)
    revision = models.PositiveIntegerField(default=0)

    class Meta:
        constraints = [
            models.UniqueConstraint(Lower('email'),'organization',condition=~models.Q(email=''),name='crm_contact_email'),
            models.UniqueConstraint(fields=['organization','tax_code'],condition=~models.Q(tax_code=''),name='crm_contact_tax'),
            models.UniqueConstraint(fields=['organization','member_number'],name='crm_contact_member'),
            models.UniqueConstraint(fields=['organization','participant_reference'],condition=~models.Q(participant_reference=''),
                                    name='crm_contact_participant'),
        ]
        indexes = [models.Index(fields=['organization','name'],name='crm_contact_search')]

    @property
    def booking_reference(self):
        return self.participant_reference or f'CRM-{self.id.hex.upper()}'


class ContactInteraction(models.Model):
    contact = models.ForeignKey(Contact,on_delete=models.PROTECT,related_name='interactions')
    related = models.ForeignKey(Contact,on_delete=models.PROTECT,null=True,blank=True,related_name='incoming')
    project = models.ForeignKey('core.CulturalProject',on_delete=models.PROTECT,null=True,blank=True)
    document = models.ForeignKey('core.DocumentVersion',on_delete=models.PROTECT,null=True,blank=True)
    kind = models.CharField(max_length=12,choices=[
        ('meeting','Incontro'),('call','Telefonata'),('mail','Corrispondenza'),
        ('partner','Partnership'),('education','Didattica'),('note','Nota'),
    ])
    day = models.DateField()
    title = models.CharField(max_length=180)
    note = models.TextField(max_length=3000)
    due = models.DateField(null=True,blank=True)
    completed = models.DateField(null=True,blank=True)
    outcome = models.CharField(max_length=500,blank=True)
    author = models.ForeignKey(settings.AUTH_USER_MODEL,on_delete=models.PROTECT)


class ContactPermission(models.Model):
    contact = models.ForeignKey(Contact,on_delete=models.PROTECT,related_name='permissions')
    purpose = models.CharField(max_length=16,choices=[('newsletter','Newsletter'),('marketing','Comunicazioni promozionali'),
                                                       ('media','Utilizzo di immagini o testimonianze')])
    granted = models.BooleanField()
    effective = models.DateField()
    reference = models.CharField(max_length=250)
    document = models.ForeignKey('core.DocumentVersion',on_delete=models.PROTECT,null=True,blank=True)
    author = models.ForeignKey(settings.AUTH_USER_MODEL,on_delete=models.PROTECT)


class ConnectorProvider(models.TextChoices):
    LIBIB = 'libib','Libib · catalogo CSV'
    CONTACTS = 'contacts','CRM · contatti CSV'
    DRIVE = 'drive','Google Drive · indice cartella'
    WORDPRESS = 'wordpress','WordPress · articoli e pagine'
    WOO = 'woo','WooCommerce · clienti'


class ConnectorBatch(models.Model):
    id = models.UUIDField(primary_key=True,default=uuid.uuid4,editable=False)
    organization = models.ForeignKey('core.Organization',on_delete=models.PROTECT,related_name='connector_batches')
    provider = models.CharField(max_length=12,choices=ConnectorProvider.choices)
    namespace = models.CharField(max_length=260)
    rows = models.JSONField(default=list)
    baseline = models.CharField(max_length=64)
    continuation = models.CharField(max_length=1400,blank=True)
    parameters = models.JSONField(default=dict)
    status = models.CharField(max_length=12,choices=[
        ('preview','In anteprima'),('applied','Applicato'),('discarded','Scartato'),
    ],default='preview')
    summary = models.JSONField(default=dict)
    author = models.ForeignKey(settings.AUTH_USER_MODEL,on_delete=models.PROTECT,related_name='+')
    applied_by = models.ForeignKey(settings.AUTH_USER_MODEL,on_delete=models.PROTECT,related_name='+',null=True,blank=True)
    created = models.DateTimeField(auto_now_add=True)
    applied_at = models.DateTimeField(null=True,blank=True)

    class Meta:
        indexes = [models.Index(fields=['organization','-created'],name='connector_org_runs')]


class ConnectorLink(models.Model):
    organization = models.ForeignKey('core.Organization',on_delete=models.PROTECT)
    provider = models.CharField(max_length=12,choices=ConnectorProvider.choices)
    namespace = models.CharField(max_length=260)
    external_id = models.CharField(max_length=200)
    external_url = models.URLField(max_length=1000,blank=True)
    digest = models.CharField(max_length=64)
    contact = models.ForeignKey(Contact,on_delete=models.PROTECT,null=True,blank=True,related_name='connector_links')
    record = models.ForeignKey('core.HeritageRecord',on_delete=models.PROTECT,null=True,blank=True,related_name='connector_links')
    drive_document = models.ForeignKey('core.Document',on_delete=models.PROTECT,null=True,blank=True,related_name='+')
    drive_version = models.ForeignKey('core.DocumentVersion',on_delete=models.PROTECT,null=True,blank=True,related_name='+')
    drive_revision = models.CharField(max_length=180,blank=True)

    class Meta:
        constraints = [
            models.UniqueConstraint(fields=['organization','provider','namespace','external_id'],name='connector_remote_key'),
            models.CheckConstraint(condition=(
                models.Q(contact__isnull=False,record__isnull=True) | models.Q(contact__isnull=True,record__isnull=False)
            ),name='connector_one_destination'),
        ]
