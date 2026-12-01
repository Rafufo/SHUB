import uuid
from django.conf import settings
from django.db import models


class Organization(models.Model):
    id = models.UUIDField(primary_key=True, default=uuid.uuid4, editable=False)
    name = models.CharField(max_length=200)
    created_at = models.DateTimeField(auto_now_add=True)

    def __str__(self):
        return self.name


class OrganizationSettings(models.Model):
    organization = models.OneToOneField(Organization, on_delete=models.CASCADE)
    sender_name = models.CharField(max_length=150, blank=True)
    sender_email = models.EmailField(blank=True)
    invitation_email = models.EmailField(blank=True)
    reply_to = models.EmailField(blank=True)
    billing_email = models.EmailField(blank=True)
    billing_pec = models.EmailField(blank=True)
    recipient_code = models.CharField(max_length=7, blank=True)


class OrganizationMailConnection(models.Model):
    organization = models.OneToOneField(Organization, on_delete=models.CASCADE)
    host = models.CharField(max_length=253)
    port = models.PositiveSmallIntegerField()
    username = models.CharField(max_length=254)
    encrypted_password = models.TextField(editable=False)
    aliases = models.JSONField(default=list, blank=True)
    verified_at = models.DateTimeField(null=True, blank=True)


class ETSProfileVersion(models.Model):
    """Confirmed facts for a specific exercise; revisions are append-only in the service."""
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    year = models.PositiveSmallIntegerField()
    revision = models.PositiveIntegerField()
    payload = models.JSONField()
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['organization', 'year', 'revision'], name='ets_profile_revision')]


class ETSComplianceEvent(models.Model):
    profile = models.ForeignKey(ETSProfileVersion, on_delete=models.PROTECT)
    code = models.CharField(max_length=24)
    action = models.CharField(max_length=10)
    rules_version = models.CharField(max_length=24)
    performed_on = models.DateField(null=True, blank=True)
    reference = models.CharField(max_length=500, blank=True)
    public_url = models.URLField(max_length=500, blank=True)
    document = models.ForeignKey('DocumentVersion', on_delete=models.PROTECT, null=True, blank=True)
    reason = models.CharField(max_length=1000, blank=True)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)


class SalesXmlProfile(models.Model):
    organization = models.OneToOneField(Organization, on_delete=models.CASCADE)
    indspe = models.CharField(max_length=60)
    capspe = models.CharField(max_length=5)
    citspe = models.CharField(max_length=60)
    prospe = models.CharField(max_length=2)
    regime = models.CharField(max_length=4, choices=[('RF01','RF01 · ordinario')])


class AccountingBook(models.Model):
    organization = models.OneToOneField(Organization, primary_key=True, on_delete=models.PROTECT)
    name = models.CharField(max_length=50)
    tax = models.CharField(max_length=16)
    vat = models.CharField(max_length=11, blank=True)
    created_by = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)


class Membership(models.Model):
    class Role(models.TextChoices):
        OWNER = 'owner', 'Responsabile'
        EDITOR = 'editor', 'Operatore'
        VIEWER = 'viewer', 'Lettore'

    organization = models.ForeignKey(Organization, on_delete=models.CASCADE)
    user = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.CASCADE)
    role = models.CharField(max_length=10, choices=Role.choices)
    active = models.BooleanField(default=True)

    class Meta:
        constraints = [models.UniqueConstraint(
            fields=['organization', 'user'], name='unique_organization_member')]


class AuditEvent(models.Model):
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    actor = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    action = models.CharField(max_length=60)
    target = models.CharField(max_length=100, blank=True)
    created_at = models.DateTimeField(auto_now_add=True)


class LoginAttempt(models.Model):
    # Hash of the account identifier, never a password or clear-text username.
    key = models.CharField(max_length=64, primary_key=True)
    failures = models.PositiveIntegerField(default=0)
    window_start = models.DateTimeField()


class Document(models.Model):
    id = models.UUIDField(primary_key=True, default=uuid.uuid4, editable=False)
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    title = models.CharField(max_length=200)
    created_at = models.DateTimeField(auto_now_add=True)


class DocumentVersion(models.Model):
    id = models.UUIDField(primary_key=True, default=uuid.uuid4, editable=False)
    document = models.ForeignKey(Document, related_name='versions', on_delete=models.PROTECT)
    original_name = models.CharField(max_length=255)
    storage_key = models.CharField(max_length=200, unique=True)
    sha256 = models.CharField(max_length=64)
    size = models.PositiveBigIntegerField()
    uploaded_by = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        ordering = ['-created_at', '-id']


class DocumentReading(models.Model):
    class Status(models.TextChoices):
        QUEUED = 'queued', 'In coda'
        RUNNING = 'running', 'In lettura'
        READY = 'ready', 'Dati disponibili'
        FAILED = 'failed', 'Da riprovare'

    version = models.ForeignKey(DocumentVersion, on_delete=models.CASCADE, related_name='readings')
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    profile = models.CharField(max_length=24)
    status = models.CharField(max_length=8, choices=Status.choices, default=Status.QUEUED, db_index=True)
    result = models.JSONField(default=dict, blank=True)
    error = models.CharField(max_length=400, blank=True)
    native_purchase = models.PositiveBigIntegerField(null=True, blank=True, db_index=True)
    updated = models.DateTimeField(auto_now=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['version', 'profile'], name='document_reading_per_profile')]


class Case(models.Model):
    id = models.UUIDField(primary_key=True, default=uuid.uuid4, editable=False)
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    title = models.CharField(max_length=200)
    status = models.CharField(max_length=20, default='draft', choices=[
        ('draft', 'In preparazione'), ('review', 'Da verificare'), ('approved', 'Verificata')])
    created_at = models.DateTimeField(auto_now_add=True)


class CaseItem(models.Model):
    case = models.ForeignKey(Case, related_name='items', on_delete=models.CASCADE)
    label = models.CharField(max_length=200)
    version = models.ForeignKey(DocumentVersion, null=True, blank=True, on_delete=models.PROTECT)
    checked = models.BooleanField(default=False)
    report_key = models.CharField(max_length=80, null=True, editable=False)

    class Meta:
        constraints = [models.UniqueConstraint(fields=["case","report_key"],name="unique_case_report")]



class BankStatementLine(models.Model):
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    account = models.PositiveBigIntegerField()
    reference = models.CharField(max_length=120)
    booked = models.DateField()
    amount = models.DecimalField(max_digits=14, decimal_places=2)
    description = models.CharField(max_length=250)
    source_pdf = models.ForeignKey(DocumentVersion, null=True, blank=True, on_delete=models.PROTECT)
    journal_line = models.PositiveBigIntegerField(null=True)
    journal_entry = models.PositiveBigIntegerField(null=True)
    matched_by = models.ForeignKey(settings.AUTH_USER_MODEL, null=True, on_delete=models.PROTECT)
    matched_at = models.DateTimeField(null=True)

    class Meta:
        constraints = [
            models.UniqueConstraint(fields=['organization','account','reference'],name='unique_bank_reference'),
            models.UniqueConstraint(fields=['organization','journal_line'],name='unique_bank_match'),
        ]


class BankMatchPart(models.Model):
    statement = models.ForeignKey(BankStatementLine, related_name="parts", on_delete=models.CASCADE)
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    journal_line = models.PositiveBigIntegerField()
    journal_entry = models.PositiveBigIntegerField()

    class Meta:
        constraints = [models.UniqueConstraint(fields=["organization","journal_line"],name="unique_bank_match_part")]


class CashReportRule(models.Model):
    organization = models.ForeignKey(Organization,on_delete=models.PROTECT)
    year = models.PositiveSmallIntegerField()
    cause = models.CharField(max_length=12)
    counterpart = models.PositiveBigIntegerField()
    category = models.CharField(max_length=3)

    class Meta:
        constraints = [models.UniqueConstraint(fields=["organization","year","cause","counterpart"],name="unique_cash_rule")]


class CashReportOverride(models.Model):
    organization = models.ForeignKey(Organization,on_delete=models.PROTECT)
    journal_line = models.PositiveBigIntegerField()
    category = models.CharField(max_length=3)

    shares = models.JSONField(default=dict, blank=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=["organization","journal_line"],name="unique_cash_override")]


class CulturalProject(models.Model):
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    title = models.CharField(max_length=140)
    objective = models.TextField(max_length=1500)
    lead = models.CharField(max_length=100)
    audience = models.CharField(max_length=140)
    starts = models.DateField()
    ends = models.DateField()
    budget = models.DecimalField(max_digits=12, decimal_places=2)
    indicator = models.CharField(max_length=120)
    unit = models.CharField(max_length=40)
    target = models.DecimalField(max_digits=12, decimal_places=2)
    completed = models.BooleanField(default=False)
    revision = models.PositiveIntegerField(default=0)


class ProjectSource(models.Model):
    project = models.ForeignKey(CulturalProject, related_name="sources", on_delete=models.CASCADE)
    kind = models.CharField(max_length=10)
    external_id = models.PositiveBigIntegerField()

    class Meta:
        constraints = [models.UniqueConstraint(fields=["project","kind","external_id"], name="unique_project_source")]


class ProjectObservation(models.Model):
    project = models.ForeignKey(CulturalProject, related_name="observations", on_delete=models.CASCADE)
    observed = models.DateField()
    value = models.DecimalField(max_digits=12, decimal_places=2)
    evidence = models.CharField(max_length=250)
    author = models.ForeignKey(settings.AUTH_USER_MODEL,on_delete=models.PROTECT)


class ProjectBudget(models.Model):
    project = models.ForeignKey(CulturalProject,on_delete=models.PROTECT,related_name='budget_lines')
    title = models.CharField(max_length=120)
    amount = models.DecimalField(max_digits=12,decimal_places=2)
    conditions = models.TextField(max_length=2000)
    require_paid = models.BooleanField(default=True)


class ProjectAllocation(models.Model):
    budget = models.ForeignKey(ProjectBudget,on_delete=models.PROTECT,related_name='allocations')
    kind = models.CharField(max_length=10)
    source_key = models.CharField(max_length=80)
    amount = models.DecimalField(max_digits=12,decimal_places=2)
    award = models.PositiveBigIntegerField(null=True,blank=True)
    legacy_id = models.PositiveBigIntegerField(null=True,blank=True)
    basis = models.CharField(max_length=600)
    source_snapshot = models.JSONField(default=dict)
    timesheet = models.ForeignKey('TimeSheet',on_delete=models.PROTECT,null=True,blank=True,related_name='allocations')
    time_basis = models.JSONField(default=dict,blank=True)
    author = models.ForeignKey(settings.AUTH_USER_MODEL,on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)
    withdrawn_at = models.DateTimeField(null=True)
    withdraw_reason = models.CharField(max_length=300,blank=True)


class ProjectReport(models.Model):
    project = models.ForeignKey(CulturalProject,on_delete=models.PROTECT,related_name='reports')
    payload = models.JSONField()
    html = models.TextField()
    digest = models.CharField(max_length=64)
    author = models.ForeignKey(settings.AUTH_USER_MODEL,on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)


class ProjectChange(models.Model):
    project = models.ForeignKey(CulturalProject,on_delete=models.PROTECT,related_name='changes')
    action = models.CharField(max_length=30)
    reason = models.CharField(max_length=300)
    snapshot = models.JSONField()
    author = models.ForeignKey(settings.AUTH_USER_MODEL,on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)


class AnnualFiling(models.Model):
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    year = models.PositiveSmallIntegerField()
    basis = models.DecimalField(max_digits=14, decimal_places=2)
    basis_note = models.CharField(max_length=250, blank=True)
    activities_note = models.TextField(blank=True)
    campaigns_note = models.TextField(blank=True)
    statement_hash = models.CharField(max_length=64)
    report_pdf = models.BinaryField()
    approval_date = models.DateField(null=True)
    book_resolution = models.ForeignKey('core.AssemblyResolution',on_delete=models.PROTECT,null=True,blank=True,
                                        related_name='approvals_in_book')
    minutes_pdf = models.BinaryField(null=True)
    protocol = models.CharField(max_length=120, blank=True)
    filing_date = models.DateField(null=True)
    receipt = models.BinaryField(null=True)
    receipt_name = models.CharField(max_length=255, blank=True)
    schema = models.CharField(max_length=3, default='E')
    manifest = models.JSONField(default=dict, blank=True)


    class Meta:
        constraints = [models.UniqueConstraint(fields=["organization", "year"], name="unique_annual_filing")]


class AnnualWorksheet(models.Model):
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    year = models.PositiveSmallIntegerField()
    schema = models.CharField(max_length=3)
    mapping = models.JSONField(default=dict)
    disclosures = models.JSONField(default=dict)
    revision = models.PositiveIntegerField(default=0)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['organization', 'year', 'schema'], name='unique_annual_worksheet')]


class AnnualDepositPackage(models.Model):
    filing = models.ForeignKey(AnnualFiling, on_delete=models.PROTECT, related_name='packages')
    manifest = models.JSONField()
    digest = models.CharField(max_length=64)
    archive = models.BinaryField()
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['filing', 'digest'], name='unique_annual_deposit_package')]


class AnnualDepositEvent(models.Model):
    package = models.ForeignKey(AnnualDepositPackage, on_delete=models.PROTECT, related_name='events')
    outcome = models.CharField(max_length=12)
    effective_on = models.DateField()
    protocol = models.CharField(max_length=120)
    note = models.CharField(max_length=1000, blank=True)
    receipt = models.BinaryField()
    receipt_name = models.CharField(max_length=255)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['package', 'outcome', 'protocol'], name='annual_deposit_protocol')]


class ClosingAsset(models.Model):
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    title = models.CharField(max_length=160)
    in_service = models.DateField()
    cost = models.DecimalField(max_digits=14, decimal_places=2)
    residual_value = models.DecimalField(max_digits=14, decimal_places=2, default=0)
    life_months = models.PositiveSmallIntegerField()
    imported_fund = models.DecimalField(max_digits=14, decimal_places=2, default=0)
    imported_through = models.DateField(null=True, blank=True)
    documentary_reference = models.CharField(max_length=250)
    asset_account = models.PositiveBigIntegerField()
    origin_entry = models.PositiveBigIntegerField(null=True, blank=True)
    cost_account = models.PositiveBigIntegerField()
    fund_account = models.PositiveBigIntegerField()
    retired = models.DateField(null=True, blank=True)
    retirement_entry = models.PositiveBigIntegerField(null=True, blank=True)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)


class ClosingEntry(models.Model):
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    end = models.DateField()
    kind = models.CharField(max_length=15)
    reference = models.CharField(max_length=250)
    payload = models.JSONField()
    result = models.JSONField(default=dict)
    status = models.CharField(max_length=10, default='pending')
    key = models.UUIDField(default=uuid.uuid4, unique=True, editable=False)
    asset = models.ForeignKey(ClosingAsset, on_delete=models.PROTECT, null=True)
    reverses = models.ForeignKey('self', on_delete=models.PROTECT, null=True, related_name='reversals')
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['reverses'], condition=models.Q(reverses__isnull=False) & ~models.Q(status='failed'), name='closing_active_reversal')]

class CashSourceRule(models.Model):
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    kind = models.CharField(max_length=12)
    source_id = models.PositiveBigIntegerField()
    category = models.CharField(max_length=3)

    class Meta:
        constraints = [models.UniqueConstraint(fields=["organization", "kind", "source_id"],
                                               name="unique_ets_cash_source")]


class FundraisingCampaign(models.Model):
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    title = models.CharField(max_length=160)
    starts = models.DateField()
    ends = models.DateField()
    purpose_id = models.PositiveBigIntegerField(null=True, blank=True)
    objective = models.CharField(max_length=400)
    narrative = models.TextField(blank=True)
    deficit_reason = models.CharField(max_length=400, blank=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=["organization","purpose_id"],name="unique_campaign_purpose")]


class CampaignMovement(models.Model):
    campaign = models.ForeignKey(FundraisingCampaign, related_name="movements", on_delete=models.CASCADE)
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    journal_line = models.PositiveBigIntegerField()
    category = models.CharField(max_length=16)
    source_purpose = models.PositiveBigIntegerField(null=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=["organization","journal_line"],name="unique_campaign_line")]


class CampaignGiftInKind(models.Model):
    campaign = models.ForeignKey(FundraisingCampaign, related_name="goods", on_delete=models.CASCADE)
    received = models.DateField()
    description = models.CharField(max_length=260)
    market_value = models.DecimalField(max_digits=12, decimal_places=2)
    valuation = models.CharField(max_length=300)


class FiveMilleGrant(models.Model):
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    fiscal_year = models.PositiveSmallIntegerField()
    credit_line = models.PositiveBigIntegerField()
    received = models.DateField()
    amount = models.DecimalField(max_digits=14, decimal_places=2)
    list_date = models.DateField(null=True, blank=True)
    narrative = models.TextField(blank=True)
    reserve = models.DecimalField(max_digits=14, decimal_places=2, default=0)
    resolution = models.CharField(max_length=350, blank=True)
    resolution_date = models.DateField(null=True, blank=True)
    published = models.DateField(null=True, blank=True)
    public_url = models.URLField(blank=True)

    class Meta:
        constraints = [
            models.UniqueConstraint(fields=["organization","credit_line"],name="five_mille_credit"),
            models.UniqueConstraint(fields=["organization","fiscal_year"],name="five_mille_year"),
        ]


class FiveMilleExpense(models.Model):
    grant = models.ForeignKey(FiveMilleGrant, related_name="expenses", on_delete=models.CASCADE)
    journal_line = models.PositiveBigIntegerField()
    entry = models.PositiveBigIntegerField()
    paid = models.DateField()
    category = models.CharField(max_length=3)
    phase = models.CharField(max_length=1)
    reference = models.CharField(max_length=250)
    amount = models.DecimalField(max_digits=14, decimal_places=2)

    class Meta:
        constraints = [models.UniqueConstraint(fields=["grant","journal_line","phase","category"],name="five_mille_expense")]


class PublicBenefit(models.Model):
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    source_id = models.PositiveBigIntegerField(null=True, blank=True)
    origin = models.CharField(max_length=12, default="native")
    source_hash = models.CharField(max_length=64, blank=True)
    received = models.DateField()
    amount = models.DecimalField(max_digits=14, decimal_places=2)
    scope = models.CharField(max_length=16)
    payer = models.CharField(max_length=200)
    payer_tax = models.CharField(max_length=16, blank=True)
    purpose = models.CharField(max_length=500)
    evidence = models.CharField(max_length=500, blank=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=["organization", "source_id"], name="public_benefit_source")]


class PublicDisclosure(models.Model):
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    year = models.PositiveSmallIntegerField()
    digest = models.CharField(max_length=64)
    payload = models.JSONField()
    html = models.TextField()
    created_at = models.DateTimeField(auto_now_add=True)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    published_on = models.DateField(null=True, blank=True)
    public_url = models.URLField(max_length=500, blank=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=["organization", "year", "digest"], name="public_disclosure_version")]


class Volunteer(models.Model):
    id = models.UUIDField(primary_key=True, default=uuid.uuid4, editable=False)
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    number = models.PositiveIntegerField()
    name = models.CharField(max_length=120)
    tax_code = models.CharField(max_length=16)
    birth_date = models.DateField()
    birth_place = models.CharField(max_length=160)
    residence = models.CharField(max_length=240)
    started = models.DateField()
    ended = models.DateField(null=True, blank=True)
    occasional = models.BooleanField(default=False)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=['organization','tax_code'],name='volunteer_tax'),
                       models.UniqueConstraint(fields=['organization','number'],name='volunteer_number')]


class VolunteerInsurance(models.Model):
    volunteer = models.ForeignKey(Volunteer, on_delete=models.PROTECT, related_name='insurance')
    insurer = models.CharField(max_length=150)
    reference = models.CharField(max_length=150)
    starts = models.DateField()
    ends = models.DateField()
    document = models.ForeignKey(DocumentVersion, on_delete=models.PROTECT)


class VolunteerPolicy(models.Model):
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    reference = models.CharField(max_length=180)
    decided = models.DateField()
    conditions = models.TextField(max_length=4000)
    self_declaration = models.BooleanField(default=False)
    document = models.ForeignKey(DocumentVersion, on_delete=models.PROTECT)


class VolunteerClaim(models.Model):
    id = models.UUIDField(primary_key=True, default=uuid.uuid4, editable=False)
    volunteer = models.ForeignKey(Volunteer, on_delete=models.PROTECT, related_name='claims')
    policy = models.ForeignKey(VolunteerPolicy, on_delete=models.PROTECT)
    activity = models.CharField(max_length=200)
    performed = models.DateField()
    due = models.DateField()
    status = models.CharField(max_length=16, default='draft')
    review_note = models.CharField(max_length=500, blank=True)
    revision = models.PositiveIntegerField(default=0)
    created_by = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)
    approved_snapshot = models.JSONField(default=dict)


class VolunteerExpense(models.Model):
    claim = models.ForeignKey(VolunteerClaim, on_delete=models.PROTECT, related_name='expenses')
    spent = models.DateField()
    description = models.CharField(max_length=250)
    amount = models.DecimalField(max_digits=11, decimal_places=2)
    kind = models.CharField(max_length=12, default='documented')
    evidence = models.ForeignKey(DocumentVersion, on_delete=models.PROTECT)


class VolunteerAccountingCommand(models.Model):
    id = models.UUIDField(primary_key=True, default=uuid.uuid4, editable=False)
    volunteer = models.ForeignKey(Volunteer, on_delete=models.PROTECT, related_name='commands')
    claim = models.ForeignKey(VolunteerClaim, on_delete=models.PROTECT, null=True)
    payload = models.JSONField()
    result = models.JSONField(default=dict)
    status = models.CharField(max_length=12, default='pending')
    error = models.CharField(max_length=500, blank=True)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)


class VolunteerRegisterEvent(models.Model):
    volunteer = models.ForeignKey(Volunteer, on_delete=models.PROTECT, related_name='history')
    snapshot = models.JSONField()
    reason = models.CharField(max_length=300)
    author = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)


class PersonnelBatch(models.Model):
    id = models.UUIDField(primary_key=True, default=uuid.uuid4, editable=False)
    organization = models.ForeignKey(Organization, on_delete=models.PROTECT)
    period = models.DateField()
    reference = models.CharField(max_length=100)
    status = models.CharField(max_length=12, default='draft')
    revision = models.PositiveIntegerField(default=0)
    created_by = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)
    class Meta:
        constraints = [models.UniqueConstraint(fields=['organization','period','reference'],name='personnel_source')]


class PersonnelLine(models.Model):
    batch = models.ForeignKey(PersonnelBatch, on_delete=models.PROTECT, related_name='lines')
    name = models.CharField(max_length=100)
    tax_code = models.CharField(max_length=16)
    kind = models.CharField(max_length=12)
    area = models.CharField(max_length=1)
    gross = models.DecimalField(max_digits=11,decimal_places=2)
    employer = models.DecimalField(max_digits=11,decimal_places=2)
    net = models.DecimalField(max_digits=11,decimal_places=2)
    tax = models.DecimalField(max_digits=11,decimal_places=2)
    social = models.DecimalField(max_digits=11,decimal_places=2)
    class Meta:
        constraints = [models.UniqueConstraint(fields=['batch','tax_code'],name='personnel_batch_person')]


class PersonnelCommand(models.Model):
    id = models.UUIDField(primary_key=True,default=uuid.uuid4,editable=False)
    batch = models.ForeignKey(PersonnelBatch,on_delete=models.PROTECT,related_name='commands')
    payload = models.JSONField()
    result = models.JSONField(default=dict)
    status = models.CharField(max_length=12,default='pending')
    error = models.CharField(max_length=500,blank=True)
    author = models.ForeignKey(settings.AUTH_USER_MODEL,on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)


class PersonnelSource(models.Model):
    batch = models.ForeignKey(PersonnelBatch,on_delete=models.PROTECT,related_name='sources')
    document = models.ForeignKey(DocumentVersion,on_delete=models.PROTECT)


class TimeSheet(models.Model):
    id = models.UUIDField(primary_key=True,default=uuid.uuid4,editable=False)
    organization = models.ForeignKey(Organization,on_delete=models.PROTECT)
    tax_code = models.CharField(max_length=16)
    period = models.DateField()
    source_key = models.CharField(max_length=80)
    source_snapshot = models.JSONField(default=dict)
    period_minutes = models.PositiveIntegerField()
    criterion = models.CharField(max_length=600)
    status = models.CharField(max_length=12,default='draft')
    revision = models.PositiveIntegerField(default=0)
    review_note = models.CharField(max_length=300,blank=True)
    author = models.ForeignKey(settings.AUTH_USER_MODEL,on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)
    class Meta:
        constraints=[models.UniqueConstraint(fields=['organization','tax_code','period'],name='timesheet_person_month')]


class TimeEntry(models.Model):
    sheet = models.ForeignKey(TimeSheet,on_delete=models.PROTECT,related_name='entries')
    day = models.DateField()
    started = models.TimeField()
    ended = models.TimeField()
    minutes = models.PositiveIntegerField()
    budget = models.ForeignKey(ProjectBudget,on_delete=models.PROTECT,null=True,blank=True)
    award = models.PositiveBigIntegerField(null=True,blank=True)
    description = models.CharField(max_length=400)
    author = models.ForeignKey(settings.AUTH_USER_MODEL,on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)


class TimeSheetVersion(models.Model):
    sheet = models.ForeignKey(TimeSheet,on_delete=models.PROTECT,related_name='versions')
    payload = models.JSONField()
    html = models.TextField()
    digest = models.CharField(max_length=64)
    author = models.ForeignKey(settings.AUTH_USER_MODEL,on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)


class AgendaTask(models.Model):
    id = models.UUIDField(primary_key=True,default=uuid.uuid4,editable=False)
    organization = models.ForeignKey(Organization,on_delete=models.PROTECT)
    title = models.CharField(max_length=180)
    due = models.DateField()
    reference = models.CharField(max_length=500)
    status = models.CharField(max_length=12,default='open')
    outcome = models.CharField(max_length=1000,blank=True)
    author = models.ForeignKey(settings.AUTH_USER_MODEL,on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)


class AgendaFollowup(models.Model):
    organization = models.ForeignKey(Organization,on_delete=models.PROTECT)
    key = models.CharField(max_length=100)
    assignee = models.ForeignKey(Membership,on_delete=models.SET_NULL,null=True,blank=True)
    note = models.CharField(max_length=1000,blank=True)
    revision = models.PositiveIntegerField(default=0)
    snapshot = models.JSONField(default=dict)
    class Meta:
        constraints=[models.UniqueConstraint(fields=['organization','key'],name='agenda_org_source')]


class AgendaEvent(models.Model):
    followup = models.ForeignKey(AgendaFollowup,on_delete=models.PROTECT,related_name='events')
    action = models.CharField(max_length=20)
    snapshot = models.JSONField()
    reason = models.CharField(max_length=1000,blank=True)
    author = models.ForeignKey(settings.AUTH_USER_MODEL,on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)

# The social balance has its own workflow and is registered with the Core app here.
from .social_models import SocialReport  # noqa: E402, F401

from .fiscal_models import (FiscalSettings, FiscalVatInput, FiscalDeduction, PayrollFiscalFact,
                            FiscalFile, FiscalFileEvent, SdiAttempt, SdiChannel, SdiEvent, SdiTransmission, TaxConservation)
from .five_mille_models import FiveMilleReport
from .operations_models import (Assembly, AssemblyPresence, AssemblyResolution, EmploymentAgreement, EmploymentPresence,
                                GovernanceBody, GovernanceChange, GovernanceMandate, GovernanceReceipt, NatureGift,
                                RecurrenceCompletion, RecurringTask, TeamInvitation, VolunteerShift)
from .heritage_models import HeritageConnection, HeritageCopy, HeritageEdition, HeritageLoan, HeritageRecord, HeritageSite, HeritageTour
from .pa_models import PublicAdministration, PublicAppointment, PublicAppointmentEvent, PublicAppointmentFile
from .funding_models import FundingAgreement, FundingEvidence, FundingOutcome, FundingPackage
from .crm_models import Contact, ContactInteraction, ContactPermission, ConnectorBatch, ConnectorLink
from .culture_models import CultureAgentJob, CulturePublication, CultureSync, CultureSyncRun, WooOrder
from .audience_models import AudienceJob, FundingApplication, Opportunity, SocialAccount, SocialPost
