"""Local financial workspace; company selection is server-side, never in the request body."""
import json
import os
import re
import shutil
import subprocess
import logging
from datetime import date
from pathlib import Path
from decimal import Decimal
from uuid import NAMESPACE_URL, UUID, uuid5
from django.utils import timezone
from django.conf import settings
from django.db import DatabaseError
from django.http import JsonResponse, Http404
from django.shortcuts import render
from django.views.decorators.http import require_GET, require_http_methods
from django.views.decorators.csrf import ensure_csrf_cookie
from django.views.decorators.cache import never_cache
from .access import AccountingNotLinked, session_required, membership_for
from . import postgres_ledger
from .models import DocumentReading, SalesXmlProfile
from django import forms


LAB_ISSUER = ('AZIENDA DI PROVA di GAzie', 'GZAGPL05B01F646C')
LAB_NAME = 'Laboratorio fatturazione'


def book_display_name(name, tax_code):
    if settings.DEBUG and (name, tax_code) == LAB_ISSUER:
        return LAB_NAME
    return name


class IssuerForm(forms.ModelForm):
    capspe=forms.RegexField(r'^\d{5}$',label='CAP')
    prospe=forms.RegexField(r'^[A-Z]{2}$',label='Provincia (sigla)')
    regime=forms.ChoiceField(choices=[('','Seleziona il regime'),('RF01','RF01 · ordinario')],label='Regime fiscale dell’ente')
    class Meta:
        model=SalesXmlProfile
        fields=['indspe','capspe','citspe','prospe','regime']
        labels={'indspe':'Indirizzo sede','citspe':'Comune'}


def binding(org):
    if postgres_ledger.enabled():
        return postgres_ledger.ledger_connection(org)
    directory = os.environ.get('SHUB_ACCOUNTING_CONFIG_DIR')
    if directory:
        identifier = UUID(str(org))
        root = Path(directory)
        if not root.is_absolute():
            raise ValueError('La cartella dei registri deve avere un percorso assoluto.')
        try:
            data = json.loads((root / f'{identifier}.json').read_text(encoding='utf-8-sig'))
        except FileNotFoundError:
            raise AccountingNotLinked(org) from None
        except (OSError, ValueError) as exc:
            raise ValueError('Configurazione contabile non leggibile.') from exc
        if not isinstance(data, dict) or data.get('organization') != str(identifier):
            raise Http404
        host = data.get('host', '127.0.0.1')
        port = data.get('port', 3306)
        user = data.get('user', '')
        password = data.get('password', '')
        if (not isinstance(host, str) or not re.fullmatch(r'[A-Za-z0-9.-]{1,253}', host)
                or type(port) is not int or not 1 <= port <= 65535
                or not isinstance(user, str) or not re.fullmatch(r'[A-Za-z0-9_]{1,32}', user)
                or user.casefold() in ('root', 'shub_lab') or not isinstance(password, str) or not password
                or data.get('database') != f'shub_{identifier.hex}'):
            raise ValueError('Configura un archivio contabile dedicato e un utente con accesso limitato.')
        return {'host':host,'port':port,'user':user,'password':password,'database':data['database']}
    if not settings.DEBUG:
        raise AccountingNotLinked(org)
    root = settings.BASE_DIR.parent/'.dev/fiscal-lab'
    for path in [root/'books'/f'{org}.json', root/'connection.json']:
        if path.is_file():
            data=json.loads(path.read_text(encoding='utf8'))
            if str(org)==data['organization']:
                return data
    raise AccountingNotLinked(org)


def php_binary():
    local_php = Path.home()/'php-8.4/php.exe'
    return os.environ.get('SHUB_PHP') or (str(local_php) if local_php.is_file() else shutil.which('php') or 'php')


def execute(config, command):
    backend = config.get('backend', 'mysql')
    ledger_php = os.environ.get('SHUB_LEDGER_PHP') if backend == 'postgresql' else None
    php = [ledger_php or php_binary(), '-d', 'display_errors=0']
    process_env = {**os.environ, 'SHUB_LAB_PASSWORD': config['password'], 'SHUB_BOOK_USER':config.get('user','shub_lab'),
                   'SHUB_BOOK_DB':config.get('database','gazie'), 'SHUB_BOOK_HOST':config.get('host','127.0.0.1'),
                   'SHUB_BOOK_PORT':str(config.get('port',3317)), 'SHUB_BOOK_BACKEND':backend,
                   'SHUB_BOOK_ORGANIZATION': config.get('organization', '')}
    result = subprocess.run([*php, str(settings.BASE_DIR/'finance/engine.php')],
        input=json.dumps(command, ensure_ascii=False).encode(), capture_output=True, timeout=30,
        env=process_env)
    try:
        data = json.loads(result.stdout)
    except (ValueError, UnicodeError) as exc:
        raise ValueError('Il servizio contabile non ha restituito una risposta leggibile.') from exc
    if result.returncode and not data.get('ok'):
        if data.get('error') == 'Operazione contabile non completata.':
            logging.getLogger(__name__).error('Errore del motore GAzie (%s)', command.get('action'))
        raise ValueError(data.get('error', 'Operazione non completata.'))
    return data['result']


def ordinary_sales_block(organization, when):
    from .ets_rules import current_profile
    try:
        day = date.fromisoformat(when)
    except (TypeError, ValueError):
        return ''
    profile = current_profile(organization, day.year)
    if not profile:
        return ''
    regime = profile.payload.get('tax_regime')
    since = profile.payload.get('regime_since')
    if regime in ('art86', 'other') and since and since <= day.isoformat():
        return 'Il regime ETS dichiarato richiede un trattamento distinto da questo ciclo di fatturazione IVA ordinaria. Verifica il documento prima di emetterlo.'
    return ''


def can_activate_book(request):
    return postgres_ledger.enabled() or (settings.DEBUG and not os.environ.get('SHUB_ACCOUNTING_CONFIG_DIR')
            and request.META.get('REMOTE_ADDR') in ('127.0.0.1','::1'))


class BookIdentityForm(forms.Form):
    name = forms.CharField(label='Denominazione', max_length=50)
    tax = forms.RegexField(r'(?i)^(?:[0-9]{11}|[a-z0-9]{16})$', label='Codice fiscale', max_length=16)
    vat = forms.RegexField(r'^[0-9]{11}$', label='Partita IVA', max_length=11, required=False,
                          help_text='Lascia vuoto se l’azienda o l’ente ha solo il codice fiscale.')

    def clean_tax(self):
        return self.cleaned_data['tax'].upper()


@never_cache
@ensure_csrf_cookie
@require_GET
@session_required
def workspace(request, organization_id):
    member = membership_for(request, organization_id)
    try:
        binding(organization_id)
    except AccountingNotLinked:
        if member.role!='owner' or not can_activate_book(request): raise
        return setup_page(request,member.organization)
    profile=SalesXmlProfile.objects.filter(organization_id=organization_id).first()
    return render(request,'core/finance.html',{'org':member.organization,'write':member.role in ('owner','editor'),
        'issuer_form':IssuerForm(instance=profile) if member.role=='owner' else None,'issuer_ready':bool(profile)})


@require_http_methods(['POST'])
@session_required
def activate(request, organization_id):
    from .finance_setup import provision
    from django.shortcuts import redirect
    import pymysql
    member=membership_for(request, organization_id)
    if member.role!='owner' or not can_activate_book(request):
        raise Http404
    try:
        binding(organization_id)
    except AccountingNotLinked:
        form = BookIdentityForm(request.POST)
        if not form.is_valid():
            return setup_page(request, member.organization, form=form, status=400)
        try:
            if postgres_ledger.enabled():
                postgres_ledger.provision(member, form.cleaned_data)
            else:
                provision(member.organization, form.cleaned_data)
        except PermissionError as exc:
            raise Http404 from exc
        except (ValueError, pymysql.Error, OSError, DatabaseError) as exc:
            msg = str(exc) if isinstance(exc, ValueError) else 'Attivazione non riuscita. Riprova o contatta l’amministratore.'
            return setup_page(request, member.organization, form=form, error=msg, status=400)
        if postgres_ledger.enabled():
            return redirect('ledger', organization_id=organization_id)
    return redirect('finance-workspace',organization_id=organization_id)


def setup_page(request, org, *, form=None, error='', status=200):
    from .document_reading import recent_pdf_versions

    if form is None:
        form = BookIdentityForm(initial={'name': org.name})
    return render(request,'core/finance_setup.html',{'org':org,'error':error,
        'pdf_versions':recent_pdf_versions(org),'form':form},status=status)


@never_cache
@require_http_methods(['GET','POST'])
@session_required
def api(request, organization_id):
    member = membership_for(request, organization_id)
    if request.method == 'POST' and member.role not in ('owner', 'editor'):
        return JsonResponse({'error':'Ruolo di sola lettura.'},status=403)
    config = binding(organization_id)
    if request.method == 'GET':
        cmd = {'action':'original_xml' if request.GET.get('original')=='1' else 'detail','id':request.GET['id']} if 'id' in request.GET else {'action':'catalog'}
        if 'grant_entry' in request.GET: cmd={'action':'grant_entry','id':request.GET['grant_entry']}
        if 'loans' in request.GET: cmd={'action':'loans'}
        if 'loan_entry' in request.GET: cmd={'action':'loan_entry','id':request.GET['loan_entry']}
        if 'grants' in request.GET: cmd={'action':'grants'}
        if 'activities' in request.GET: cmd={'action':'activities','year':request.GET['activities']}
        if 'gifts' in request.GET: cmd={'action':'gifts','year':request.GET['gifts']}
        if 'fees' in request.GET: cmd={'action':'fees','year':request.GET['fees']}
    else:
        try:
            cmd = json.loads(request.body)
        except (ValueError,UnicodeError):
            cmd = None
        if isinstance(cmd,dict) and cmd.get('action') in ('fee_plan','fee_assign','fee_reverse','gift_purpose','gift_reverse','activity_create','activity_refund','grant_award','grant_reverse','grant_cost','grant_unassign','loan_open','loan_reverse') and member.role!='owner':
            return JsonResponse({'error':'Operazione riservata al responsabile.'},status=403)
        if isinstance(cmd,dict) and cmd.get('action')=='issuer_profile':
            if member.role!='owner':return JsonResponse({'error':'Profilo modificabile solo dal responsabile.'},status=403)
            form=IssuerForm(cmd)
            if not form.is_valid():return JsonResponse({'error':form.errors.as_text()},status=422)
            SalesXmlProfile.objects.update_or_create(organization_id=organization_id,defaults=form.cleaned_data)
            return JsonResponse({'saved':True})
        if not isinstance(cmd,dict) or cmd.get('action') not in ('quote_order','order_bill','order_cancel','quote_bill','quote_cancel','quote_create','issue','settle','credit','partner','preview_xml','import_xml','export_xml','fee_member','fee_plan','fee_assign','fee_collect','fee_reverse','gift_collect','gift_reverse','gift_purpose','activity_create','activity_book','activity_bill','activity_cancel','activity_refund','grant_award','grant_collect','grant_reverse','grant_cost','grant_unassign','loan_open','loan_pay','loan_reverse'):
            return JsonResponse({'error':'Comando non valido.'},status=400)
        if cmd['action']=='export_xml':
            cmd['issuer_profile']=SalesXmlProfile.objects.filter(organization_id=organization_id).values(*IssuerForm.Meta.fields).first() or {}
    cmd['actor'] = request.user.get_username()[:20]
    try:
        action = cmd['action']
        reading = None
        if 'purchase_reading' in cmd:
            reading_id = cmd.pop('purchase_reading')
            if action!='issue' or cmd.get('side')!='purchase' or type(reading_id) is not int:
                raise ValueError('La lettura si può collegare a una fattura di acquisto.')
            reading = DocumentReading.objects.filter(pk=reading_id,profile='purchase',status='ready',
                version__document__organization_id=organization_id).select_related('version').first()
            if not reading:
                raise ValueError('La lettura PDF non è disponibile per questo ente.')
            if reading.native_purchase:
                return JsonResponse({'id':reading.native_purchase,'already_recorded':True})
            cmd['key'] = str(uuid5(NAMESPACE_URL,f'shub:purchase:{organization_id}:{reading.version.sha256}'))
        if action == 'export_xml':
            document = execute(config, {'action':'detail', 'id':cmd.get('id'), 'actor':cmd['actor']})
            if not document['has_xml'] and (reason := ordinary_sales_block(organization_id, document['datfat'])):
                raise ValueError(reason)
        if action in ('issue', 'credit', 'quote_bill', 'order_bill', 'activity_bill', 'activity_cancel', 'activity_refund'):
            reason = ordinary_sales_block(organization_id, cmd.get('date'))
            if reason:
                cmd['_fiscal_sales_block'] = reason
            else:
                cmd.pop('_fiscal_sales_block', None)
        if cmd['action'] in ('grant_cost','grant_unassign'):
            from .project_finance import grant_operation
            result=grant_operation(member,config,cmd,execute)
        else:result=execute(config,cmd)
        if reading:
            DocumentReading.objects.filter(pk=reading.pk).update(native_purchase=result['id'])
        if action=='detail' and result.get('id_tes'):
            evidence=DocumentReading.objects.filter(profile='purchase',native_purchase=result['id_tes'],
                version__document__organization_id=organization_id).select_related('version').first()
            if evidence:
                from django.urls import reverse
                result['original_pdf_url']=reverse('document-download',args=(organization_id,evidence.version.document_id,evidence.version_id))
        if cmd['action']=='grants':
            from .project_finance import source_usage
            from .models import ProjectSource
            from django.urls import reverse
            reserved=source_usage(organization_id)
            links=dict(ProjectSource.objects.filter(project__organization_id=organization_id,kind='grant')
                       .values_list('external_id','project_id'))
            for award in result['awards']:
                project_id=links.get(int(award['id']))
                if project_id:
                    award['funding_url']=reverse('project-funding',args=(organization_id,project_id,award['id']))
            for source in result['sources']:
                source['project_reserved']=str(reserved.get(('invoice',str(source['id_tes'])),Decimal(0)))
                source['allocated']=str(Decimal(source['allocated'])+Decimal(source['project_reserved']))
        if cmd['action']=='original_xml':
            import base64
            from django.http import HttpResponse
            response=HttpResponse(base64.b64decode(result['xml'],validate=True),content_type='application/octet-stream')
            from django.utils.http import content_disposition_header
            response['Content-Disposition']=content_disposition_header(True,result.get('filename') or f'fattura-{int(cmd["id"])}.xml')
            return response
        return JsonResponse(result)
    except ValueError as exc:
        if isinstance(exc,json.JSONDecodeError):
            return JsonResponse({'error':'Il motore non ha restituito una risposta valida. Verifica lo stato prima di riprovare.'},status=503)
        return JsonResponse({'error':str(exc)},status=422)
    except (OSError,subprocess.TimeoutExpired):
        return JsonResponse({'error':'Motore non raggiungibile. Aggiorna il registro prima di riprovare.'},status=503)


@never_cache
@ensure_csrf_cookie
@require_GET
@session_required
def fees(request, organization_id, receipt_id=None):
    m=membership_for(request,organization_id)
    config=binding(organization_id)
    if receipt_id is not None:
        try: receipt=execute(config,{'action':'fee_receipt','id':receipt_id,'actor':request.user.get_username()[:20]})
        except ValueError: raise Http404
        return render(request,'core/fee_receipt.html',{'r':receipt,'org':m.organization})
    return render(request,'core/fees.html',{'org':m.organization,'owner':m.role=='owner','write':m.role in ('owner','editor')})

@never_cache
@ensure_csrf_cookie
@require_GET
@session_required
def gifts(request, organization_id, receipt_id=None):
    m=membership_for(request,organization_id)
    config=binding(organization_id)
    if receipt_id is not None:
        try: receipt=execute(config,{'action':'gift_receipt','id':receipt_id,'actor':request.user.get_username()[:20]})
        except ValueError: raise Http404
        return render(request,'core/gift_receipt.html',{'r':receipt,'org':m.organization})
    return render(request,'core/gifts.html',{'org':m.organization,'owner':m.role=='owner','write':m.role in ('owner','editor')})


@never_cache
@ensure_csrf_cookie
@require_GET
@session_required
def activities(request,organization_id):
    m=membership_for(request,organization_id)
    binding(organization_id)
    import uuid
    from django.shortcuts import get_object_or_404
    from .models import Contact
    person=None
    if request.GET.get('partecipante'):
        try:
            identifier=uuid.UUID(request.GET['partecipante'])
        except ValueError as exc:
            raise Http404 from exc
        person=get_object_or_404(Contact,organization=m.organization,pk=identifier,kind='person')
    return render(request,'core/activities.html',{'org':m.organization,'owner':m.role=='owner',
        'write':m.role in ('owner','editor'),'crm_person':person})

@never_cache
@ensure_csrf_cookie
@require_GET
@session_required
def grants(request,organization_id):
    m=membership_for(request,organization_id)
    binding(organization_id)
    return render(request,'core/grants.html',{'org':m.organization,'owner':m.role=='owner','write':m.role in ('owner','editor')})

@never_cache
@ensure_csrf_cookie
@require_GET
@session_required
def loans(request,organization_id):
    m=membership_for(request,organization_id)
    binding(organization_id)
    return render(request,'core/loans.html',{'org':m.organization,'owner':m.role=='owner','write':m.role in ('owner','editor')})


@never_cache
@session_required
@require_GET
def desk_dues(request, organization_id):
    membership_for(request, organization_id)
    dues = execute(binding(organization_id), {"action": "desk_dues", "actor": request.user.get_username()[:20]})
    amounts = {"FAI": Decimal(0), "AFA": Decimal(0)}
    overdue = 0
    today = timezone.localdate().isoformat()
    for row in dues:
        amounts[row["tipdoc"]] += Decimal(row["residual"])
        overdue += row["expiry"] < today
    return JsonResponse({"receivable": amounts["FAI"], "payable": amounts["AFA"], "overdue": overdue, "first": dues[:5]})
