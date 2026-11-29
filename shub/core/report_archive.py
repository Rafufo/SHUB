import hashlib
import uuid

from django.conf import settings
from django.core.files.base import ContentFile
from django.db import transaction
from django.shortcuts import get_object_or_404

from .documents import storage
from .models import AuditEvent, Case, CaseItem, Document, DocumentVersion


def archive_report(member, case_id, report_key, label, filename, content):
    if len(content) > settings.DOCUMENT_MAX_BYTES:
        raise ValueError("Il prospetto supera il limite dell’archivio. Seleziona un periodo più breve.")
    try:
        case_id = uuid.UUID(case_id or "")
    except ValueError:
        raise ValueError("Seleziona un fascicolo in preparazione.") from None
    digest = hashlib.sha256(content).hexdigest()
    saved = None
    try:
        with transaction.atomic():
            case = get_object_or_404(Case.objects.select_for_update(),pk=case_id,organization=member.organization)
            if case.status != "draft":
                raise ValueError("Il fascicolo deve essere in preparazione.")
            item, _ = CaseItem.objects.get_or_create(case=case,report_key=report_key,defaults={"label":label})
            if item.version_id and item.version.sha256 == digest:
                return case,item.version
            doc = item.version.document if item.version_id else Document.objects.create(
                organization=member.organization,title=label)
            saved = storage().save(f"{member.organization_id}/{doc.pk}/{uuid.uuid4().hex}",ContentFile(content))
            version = DocumentVersion.objects.create(document=doc,original_name=filename,storage_key=saved,
                sha256=digest,size=len(content),uploaded_by=member.user)
            item.version=version
            item.checked=False
            item.save(update_fields=["version","checked"])
            AuditEvent.objects.create(organization=member.organization,actor=member.user,
                                      action="case.report_generated",target=str(case.pk))
            return case,version
    except Exception:
        if saved:
            storage().delete(saved)
        raise
