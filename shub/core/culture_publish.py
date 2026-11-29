import os
from datetime import timedelta

from django.db import transaction
from django.urls import reverse
from django.utils import timezone
from django.utils.html import escape, linebreaks

from .annual_projection import fingerprint
from .closing_adjustments import check_owner
from .connector_sources import safe_url
from .culture_models import CulturePublication
from .culture_sources import wordpress_post
from .heritage_models import HeritageRecord
from .member_operations import actor_audit
from .models import Organization


def selected_edition(record):
    edition=record.publication
    if (not edition or edition.record_id!=record.pk or not record.site.online or
            edition.expires and edition.expires<timezone.localdate() or
            fingerprint(edition.data)!=edition.digest):
        raise ValueError('Serve una scheda pubblicata con diritti validi e impronta verificata.')
    return edition


def public_post(record,edition):
    title=escape(edition.data['title'])
    content=linebreaks(escape(edition.data['description']))
    origin=os.environ.get('SHUB_CULTURA_PUBLIC_ORIGIN','').rstrip('/')
    if origin and safe_url(origin):
        path=reverse('heritage-public-record',args=(record.site.slug,record.pk))
        content+=f'<p><a href="{escape(origin+path)}">Scheda completa sul portale culturale</a></p>'
    return {'title':title,'content':str(content),'status':'publish'}


def reserve(member,record,profile,action,edition_id):
    with transaction.atomic():
        Organization.objects.select_for_update().get(pk=member.organization_id)
        check_owner(member)
        record=HeritageRecord.objects.select_related('site','publication').get(pk=record.pk,site__organization_id=member.organization_id)
        target=CulturePublication.objects.filter(record=record,profile=profile).first()
        if target and target.state=='running' and target.updated_at>timezone.now()-timedelta(minutes=5):
            raise ValueError('C’è già un’operazione WordPress in corso.')
        if action=='publish':
            edition=selected_edition(record)
            if str(edition.pk)!=edition_id:
                raise ValueError('L’edizione pubblicata è cambiata. Ricarica prima di continuare.')
            if target and target.state=='published' and target.edition_id==edition.pk:
                return None
            content=public_post(record,edition)
        elif target:
            if action=='withdraw_expired' and record.site.online and record.publication_id and (
                    not target.edition.expires or target.edition.expires>=timezone.localdate()):
                return None
            edition=target.edition
            if target.state=='withdrawn':
                return None
            content={'status':'draft'}
        else:
            raise ValueError('Articolo WordPress assente.')
        target,_=CulturePublication.objects.update_or_create(record=record,profile=profile,
            defaults={'edition':edition,'state':'running','report':''})
        actor_audit(member,'culture.wordpress_'+action,target.pk)
        return target,content


def finish(target,content):
    scope=CulturePublication.objects.filter(pk=target.pk,state='running',updated_at=target.updated_at)
    slug='shub-'+target.record_id.hex
    try:
        remote_id,url=wordpress_post(target.profile,slug,target.remote_id,content)
    except (ValueError,OSError,KeyError,TypeError,AttributeError) as exc:
        report=str(exc) if isinstance(exc,ValueError) else 'Risposta WordPress da verificare.'
        scope.update(state='unknown',report=report[:500],updated_at=timezone.now())
        return
    scope.update(remote_id=remote_id,remote_url=url,state='published' if content['status']=='publish' else 'withdrawn',
        updated_at=timezone.now())


def withdraw_expired(limit=10):
    from django.db.models import Q
    from .models import Membership
    targets=CulturePublication.objects.filter(
        Q(state='published')|Q(state__in=['unknown','running'],updated_at__lt=timezone.now()-timedelta(minutes=30))
    ).filter(
        Q(edition__expires__lt=timezone.localdate())|Q(record__publication__isnull=True)|Q(record__site__online=False)
    ).select_related('record__site','profile')[:limit]
    for target in targets:
        member=Membership.objects.filter(organization_id=target.profile.organization_id,user_id=target.profile.author_id,
            role='owner',active=True,user__is_active=True).first()
        if member:
            try:
                work=reserve(member,target.record,target.profile,'withdraw_expired','')
                if work:
                    finish(*work)
            except ValueError:
                continue
