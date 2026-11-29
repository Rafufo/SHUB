import hashlib
import re
import uuid
from collections import Counter
from datetime import timedelta
from pathlib import PurePosixPath

from django.core.files.base import ContentFile
from django.db import transaction
from django.db.models import Q
from django.utils import timezone

from .annual_projection import fingerprint
from .closing_adjustments import check_owner
from .connector_sources import check_rows, drive_rows, site_rows
from .connectors import apply_import, plan, snapshot
from .culture_models import CultureSync, CultureSyncRun, WooOrder
from .culture_sources import DriveUnavailable, drive_file, drive_metadata, drive_revision, drive_token, setting, woo_rows
from .crm_models import ConnectorBatch, ConnectorLink, Contact
from .documents import storage
from .member_operations import actor_audit
from .models import Document, DocumentVersion, Membership, Organization


def archive_drive(member,link,token):
    meta=drive_metadata(link.external_id,link.namespace,token)
    revision=drive_revision(meta)
    if link.drive_version_id and link.drive_revision==revision:
        return link.drive_version,False
    name,content=drive_file(meta,link.namespace,token)
    name=PurePosixPath(name.replace('\\','/')).name
    if not name or name in ('.','..') or any(ord(char)<32 for char in name):
        raise ValueError('Nome del file Drive non valido.')
    digest=hashlib.sha256(content).hexdigest()
    saved=None
    try:
        with transaction.atomic():
            Organization.objects.select_for_update().get(pk=member.organization_id)
            check_owner(member)
            fresh=ConnectorLink.objects.select_related('drive_version','record').get(pk=link.pk,
                organization_id=member.organization_id,provider='drive')
            if fresh.drive_revision!=link.drive_revision:
                if fresh.drive_revision==revision:
                    return fresh.drive_version,False
                raise ValueError('Un altro operatore ha acquisito una versione. Riprova.')
            version=fresh.drive_version
            created=not version or version.sha256!=digest or version.original_name!=name
            if created:
                document_id=fresh.drive_document_id or uuid.uuid4()
                if not fresh.drive_document_id:
                    Document.objects.create(pk=document_id,organization_id=member.organization_id,title=name[:200])
                saved=storage().save(f'{member.organization_id}/{document_id}/{uuid.uuid4().hex}',ContentFile(content))
                version=DocumentVersion.objects.create(document_id=document_id,original_name=name,storage_key=saved,
                    sha256=digest,size=len(content),uploaded_by=member.user)
                if name.casefold().endswith('.pdf') and content.startswith(b'%PDF-'):
                    from .document_reading import queue_reading
                    queue_reading(version,'heritage',member.user)
                record=fresh.record
                if record.master_id in (None,fresh.drive_version_id):
                    record.master=version
                    record.revision+=1
                    record.review=None
                    record.save(update_fields=['master','revision','review'])
                actor_audit(member,'culture.drive_archived',version.pk)
            fresh.drive_document_id=version.document_id
            fresh.drive_version=version
            fresh.drive_revision=revision
            fresh.save(update_fields=['drive_document','drive_version','drive_revision'])
    except Exception:
        if saved:
            storage().delete(saved)
        raise
    return version,created


def apply_orders(member,store,orders):
    counts=Counter()
    for row in orders:
        previous=WooOrder.objects.filter(organization_id=member.organization_id,store=store,remote_id=row['id']).first()
        data=row['data']
        digest=fingerprint([row['number'],row['state'],row['currency'],row['total'],data])
        if previous and row['modified']<previous.modified:
            counts['same']+=1
            continue
        links=ConnectorLink.objects.filter(organization_id=member.organization_id,provider='woo',
            namespace=store,external_id=data['customer_id'],contact__isnull=False)
        contact_id=links.values_list('contact_id',flat=True).first()
        if data['email']:
            match=Contact.objects.filter(organization_id=member.organization_id,email__iexact=data['email']).first()
            if match:
                contact_id=match.pk if contact_id in (None,match.pk) else None
        if previous and digest==previous.digest and previous.modified==row['modified'] and previous.contact_id==contact_id:
            counts['same']+=1
            continue
        fields={key:row[key] for key in ('number','state','modified','currency','total')}
        WooOrder.objects.update_or_create(organization_id=member.organization_id,store=store,remote_id=row['id'],
            defaults={**fields,'contact_id':contact_id,'snapshot':data,'digest':digest})
        counts['update' if previous else 'new']+=1
    return counts


def claim_profile(pk):
    now=timezone.now()
    claim=uuid.uuid4()
    claimed=CultureSync.objects.filter(pk=pk,due__lte=now).filter(
        Q(claim__isnull=True)|Q(claimed_at__lt=now-timedelta(minutes=20))
    ).update(claim=claim,claimed_at=now)
    return CultureSync.objects.get(pk=pk,claim=claim) if claimed else None


def held(profile):
    return CultureSync.objects.filter(pk=profile.pk,claim=profile.claim).exists()


def settle(profile,report,*,ok,cursor):
    now=timezone.now()
    with transaction.atomic():
        Organization.objects.select_for_update().get(pk=profile.organization_id)
        fresh=CultureSync.objects.filter(pk=profile.pk,claim=profile.claim).first()
        if fresh is None:
            return
        if fresh.due is None:
            due=None
        elif ok and cursor:
            due=now
        elif fresh.interval:
            due=now+timedelta(hours=fresh.interval if ok else 1)
        else:
            due=None
        CultureSyncRun.objects.create(profile=fresh,ok=ok,report=report[:500])
        fresh.cursor=cursor
        fresh.due=due
        fresh.claim=None
        fresh.claimed_at=None
        fresh.last_report=report[:500]
        fresh.save(update_fields=['cursor','due','claim','claimed_at','last_report'])


def run_profile(pk):
    profile=claim_profile(pk)
    if profile is None:
        return
    try:
        member=Membership.objects.select_related('organization','user').filter(organization_id=profile.organization_id,
            user_id=profile.author_id,role='owner',active=True,user__is_active=True).first()
        if not member:
            raise ValueError('Il responsabile del profilo deve essere un membro attivo.')
        source=profile.provider
        size=10 if profile.originals else 50
        page=int(profile.cursor or '1') if source!='drive' else 1
        token=''
        if source=='drive':
            token=drive_token(profile)
            rows,cursor=drive_rows(profile.namespace,token,profile.cursor,size)
        elif source=='woo_orders':
            rows,cursor=woo_rows(profile,page,size)
        else:
            rows,cursor=site_rows(source,profile.namespace,profile.collection,page,size,setting(profile,'USER'),setting(profile,'SECRET'))
        if cursor and cursor==profile.cursor:
            raise ValueError('La sorgente ha ripetuto il cursore di sincronizzazione.')
        with transaction.atomic():
            Organization.objects.select_for_update().get(pk=profile.organization_id)
            check_owner(member)
            if not held(profile):
                return
            if source=='woo_orders':
                counts=apply_orders(member,profile.namespace,rows)
            else:
                batch=ConnectorBatch(organization_id=profile.organization_id,provider=source,namespace=profile.namespace,
                    rows=check_rows(rows),author=member.user)
                site,proposals=plan(batch)
                batch.baseline=snapshot(site,proposals)
                batch.save()
                apply_import(batch,member)
                counts=Counter(batch.summary)
        archived=skipped=0
        if token and profile.originals:
            for link in ConnectorLink.objects.filter(organization_id=profile.organization_id,provider='drive',
                    namespace=profile.namespace,external_id__in=[row['id'] for row in rows]):
                if not held(profile):
                    return
                try:
                    _,created=archive_drive(member,link,token)
                    archived+=int(created)
                except DriveUnavailable:
                    skipped+=1
        report=(f"{len(rows)} letti · {counts['new']} nuovi · {counts['update']} aggiornati · "
                f"{counts['link']} collegati · {counts['conflict']} conflitti")
        if token and profile.originals:
            report+=f' · {archived} file versionati · {skipped} file da verificare'
        settle(profile,report,ok=True,cursor=cursor)
    except (ValueError,OSError) as exc:
        settle(profile,str(exc),ok=False,cursor=profile.cursor)
    except (KeyError,TypeError,AttributeError):
        settle(profile,'La sorgente ha restituito un formato inatteso.',ok=False,cursor=profile.cursor)
