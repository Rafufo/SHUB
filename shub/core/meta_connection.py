import hmac
import logging
import os
import re
import secrets
from urllib.parse import urlencode, urlsplit

from django.conf import settings
from django.db import transaction
from django.http import HttpResponseForbidden
from django.shortcuts import redirect, render
from django.urls import reverse
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.debug import sensitive_variables
from django.views.decorators.http import require_GET, require_POST

from .access import membership_for, session_required
from .audience_models import SocialAccount
from .closing_adjustments import check_owner
from .connector_sources import ConnectorHTTPError, decode_json, exchange
from .member_operations import actor_audit
from .models import Organization
from .organization_mail import credential_cipher


GRAPH = 'graph.facebook.com'
TOKEN_PATTERN = r'[A-Za-z0-9._|\-]{12,4096}'
AUTH_SLOT = 'meta_authorization'
PROFILE_SLOT = 'meta_profiles'
SCOPES = ('pages_show_list','pages_read_engagement','pages_manage_posts','pages_read_user_content',
          'instagram_basic','instagram_content_publish','instagram_manage_comments')
PAGE_FIELDS = 'id,name,access_token,instagram_business_account{id,username,name}'
LOGGER = logging.getLogger(__name__)


def graph_version():
    return os.environ.get('SHUB_META_GRAPH_VERSION','v27.0')


@sensitive_variables('secret')
def meta_app(request):
    app_id = os.environ.get('SHUB_META_APP_ID','').strip()
    secret = os.environ.get('SHUB_META_APP_SECRET','').strip()
    version = graph_version()
    callback = request.build_absolute_uri(reverse('meta-callback'))
    configured = os.environ.get('SHUB_META_REDIRECT_URI','').strip()
    target = urlsplit(callback)
    if (not re.fullmatch(r'[0-9]{1,30}',app_id) or not re.fullmatch(r'[a-fA-F0-9]{32}',secret)
            or not re.fullmatch(r'v[0-9]{1,3}\.0',version) or not configured or callback!=configured
            or not (target.scheme=='https' or settings.DEBUG and target.hostname in ('localhost','127.0.0.1','::1'))):
        return None
    return app_id, secret, version, callback


def lookup_token(payload):
    value = payload.get('access_token','') if isinstance(payload,dict) else ''
    if not isinstance(value,str) or not re.fullmatch(TOKEN_PATTERN,value):
        raise ValueError('Meta non ha autorizzato il collegamento. Riprova dalla sezione Social.')
    return value


@sensitive_variables()
def granted_pages(app_id, secret, version, token, proof, listed_ids):
    raw, _ = exchange(GRAPH, f'/{version}/debug_token', {'input_token': token},
                      f'Bearer {app_id}|{secret}', limit=128 * 1024)
    payload = decode_json(raw)
    grant = payload.get('data') if isinstance(payload, dict) else None
    if not isinstance(grant, dict) or grant.get('is_valid') is not True or str(grant.get('app_id')) != app_id:
        return []
    grants = grant.get('granular_scopes')
    if not isinstance(grants, list):
        return []
    page_ids = {}
    for scope in grants:
        if not isinstance(scope, dict) or scope.get('scope') != 'pages_show_list':
            continue
        targets = scope.get('target_ids')
        if isinstance(targets, list):
            for target in targets:
                if re.fullmatch(r'[0-9]{1,35}', str(target)) and str(target) not in listed_ids:
                    page_ids[str(target)] = None
    entries = []
    for page_id in list(page_ids)[:50]:
        try:
            raw, _ = exchange(GRAPH, f'/{version}/{page_id}',
                              {'fields': PAGE_FIELDS, 'appsecret_proof': proof},
                              'Bearer ' + token, limit=128 * 1024)
        except ConnectorHTTPError as exc:
            if exc.status not in (400, 403, 404):
                raise
            continue
        entry = decode_json(raw)
        if isinstance(entry, dict) and entry.get('id') == page_id:
            entries.append(entry)
    if page_ids and len(entries) != len(page_ids):
        LOGGER.warning('Meta ha restituito %d di %d Pagine aggiuntive dagli accessi espliciti.',
                       len(entries), len(page_ids))
    return entries


@sensitive_variables()
def meta_catalog(app, code, org):
    app_id, secret, version, callback = app
    path = f'/{version}/oauth/access_token'
    raw, _ = exchange(GRAPH,path,{'client_id':app_id,'client_secret':secret,'redirect_uri':callback,'code':code},
                      limit=32*1024)
    short = lookup_token(decode_json(raw))
    raw, _ = exchange(GRAPH,path,{'client_id':app_id,'client_secret':secret,'grant_type':'fb_exchange_token',
                                 'fb_exchange_token':short},limit=32*1024)
    token = lookup_token(decode_json(raw))
    proof = hmac.digest(secret.encode(), token.encode(), 'sha256').hex()
    query = {'fields': PAGE_FIELDS, 'limit': 50, 'appsecret_proof': proof}
    pages = []
    for _ in range(4):
        raw, _ = exchange(GRAPH,f'/{version}/me/accounts',query,'Bearer '+token,limit=1024*1024)
        result = decode_json(raw)
        entries = result.get('data') if isinstance(result,dict) else None
        if not isinstance(entries,list):
            raise ValueError('Meta non ha restituito le pagine autorizzate.')
        pages.extend(entry for entry in entries[:50] if isinstance(entry, dict)
                     and re.fullmatch(TOKEN_PATTERN, str(entry.get('access_token') or '')))
        paging = result.get('paging') or {}
        cursors = paging.get('cursors') or {}
        after = cursors.get('after')
        if not (paging.get('next') and isinstance(after,str) and 0<len(after)<=512):
            break
        query['after'] = after
    listed_ids = {str(entry.get('id')) for entry in pages}
    try:
        pages.extend(granted_pages(app_id, secret, version, token, proof, listed_ids))
    except ValueError:
        if not pages:
            raise
        LOGGER.warning('Verifica delle Pagine autorizzate singolarmente non disponibile.')
    if not pages:
        return {}
    profiles = {}
    cipher = credential_cipher(org, create=True, purpose='meta')
    for entry in pages:
        page_id = entry.get('id')
        if not isinstance(page_id, str) or not re.fullmatch(r'[0-9]{1,35}', page_id):
            continue
        try:
            value = lookup_token(entry)
        except ValueError:
            continue
        encrypted = cipher.encrypt(value.encode()).decode()
        title = str(entry.get('name') or 'Pagina Facebook')[:120]
        profiles['facebook:' + page_id] = {
            'network': 'facebook', 'remote_id': page_id, 'title': title, 'access': encrypted,
        }
        instagram = entry.get('instagram_business_account')
        if isinstance(instagram, dict):
            identifier = instagram.get('id')
            if isinstance(identifier, str) and re.fullmatch(r'[0-9]{1,35}', identifier):
                title = str(instagram.get('username') or instagram.get('name') or 'Instagram professionale')[:120]
                profiles['instagram:' + identifier] = {
                    'network': 'instagram', 'remote_id': identifier, 'title': title, 'access': encrypted,
                }
    return profiles


@never_cache
@session_required
@require_POST
def start(request, organization_id):
    member = membership_for(request,organization_id)
    if member.role!='owner':
        return HttpResponseForbidden()
    app = meta_app(request)
    if not app:
        return redirect(reverse('audience-social',args=[organization_id])+'?meta=unavailable')
    app_id, _, version, callback = app
    state = secrets.token_urlsafe(32)
    request.session.pop(PROFILE_SLOT,None)
    request.session[AUTH_SLOT] = {'state':state,'organization':str(organization_id),
        'user':str(request.user.pk),'expires':int(timezone.now().timestamp())+600}
    parameters = {'client_id':app_id,'redirect_uri':callback,'state':state,'response_type':'code'}
    config_id = os.environ.get('SHUB_META_LOGIN_CONFIG_ID','')
    if re.fullmatch(r'[0-9]{1,30}',config_id):
        parameters['config_id'] = config_id
    else:
        parameters['scope'] = ','.join(SCOPES)
    return redirect(f'https://www.facebook.com/{version}/dialog/oauth?'+urlencode(parameters))


def active_session(request, key):
    state = request.session.get(key)
    return state if (state and state.get('user')==str(request.user.pk)
                     and state.get('expires',0)>timezone.now().timestamp()) else None


@never_cache
@session_required
@require_GET
@sensitive_variables('app','profiles','code')
def callback(request):
    state = active_session(request,AUTH_SLOT)
    received_state = request.GET.get('state','')
    if (not state or not re.fullmatch(r'[A-Za-z0-9_-]{43}',received_state)
            or not hmac.compare_digest(state['state'],received_state)):
        return HttpResponseForbidden('Collegamento scaduto. Riparti da Social.')
    request.session.pop(AUTH_SLOT,None)
    member = membership_for(request,state['organization'])
    if member.role!='owner':
        return HttpResponseForbidden()
    social = reverse('audience-social',args=[member.organization_id])
    app = meta_app(request)
    code = request.GET.get('code','')
    if not app or not re.fullmatch(r'[A-Za-z0-9._\-]{1,4096}',code):
        return redirect(social+'?meta=denied')
    try:
        profiles = meta_catalog(app,code,member.organization)
    except (ValueError,OSError,KeyError,TypeError,AttributeError):
        return redirect(social+'?meta=failed')
    if not profiles:
        return redirect(social+'?meta=empty')
    request.session[PROFILE_SLOT] = {'organization':str(member.organization_id),
        'user':str(request.user.pk),'expires':int(timezone.now().timestamp())+600,'profiles':profiles}
    return redirect('meta-select',member.organization_id)


@never_cache
@session_required
@require_POST
def connect(request, organization_id):
    member = membership_for(request,organization_id)
    if member.role!='owner':
        return HttpResponseForbidden()
    selection = active_session(request,PROFILE_SLOT)
    if not selection or selection['organization']!=str(organization_id):
        return redirect(reverse('audience-social',args=[organization_id])+'?meta=expired')
    keys = set(request.POST.getlist('profile'))
    if not keys or not keys.issubset(selection['profiles']):
        return selection_page(request,organization_id,error='Scegli almeno un profilo autorizzato da Meta.')
    with transaction.atomic():
        Organization.objects.select_for_update().get(pk=organization_id)
        try:
            check_owner(member)
        except ValueError:
            return HttpResponseForbidden()
        for key in sorted(keys):
            profile = selection['profiles'][key]
            account,_ = SocialAccount.objects.update_or_create(organization_id=organization_id,
                network=profile['network'],remote_id=profile['remote_id'],
                defaults={'title':profile['title'],'meta_access':profile['access'],'enabled':True})
            actor_audit(member,'audience.meta_connected',account.pk)
    request.session.pop(PROFILE_SLOT,None)
    return redirect(reverse('audience-social',args=[organization_id])+'?meta=connected')


@never_cache
@session_required
@require_GET
def select(request, organization_id):
    return selection_page(request,organization_id)


def selection_page(request, organization_id, error=''):
    member = membership_for(request,organization_id)
    selection = active_session(request,PROFILE_SLOT)
    if member.role!='owner':
        return HttpResponseForbidden()
    if not selection or selection['organization']!=str(organization_id):
        return redirect(reverse('audience-social',args=[organization_id])+'?meta=expired')
    choices = [{'key':key,'title':row['title'],'network':row['network']}
               for key,row in selection['profiles'].items()]
    return render(request,'core/meta_selection.html',{'org':member.organization,'profiles':choices,'error':error},
                  status=400 if error else 200)
