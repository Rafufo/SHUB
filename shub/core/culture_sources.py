import base64
import hashlib
import json
import os
import re
from decimal import Decimal, InvalidOperation
from urllib.parse import urlencode, urlsplit

from django.conf import settings
from django.utils.dateparse import parse_datetime
from django.utils.timezone import is_aware, make_aware
from datetime import timezone

from .connector_sources import GOOGLE, clean_email, decode_json, exchange, read_json, safe_url, text


GOOGLE_TYPES = {
    'application/vnd.google-apps.document': ('application/vnd.openxmlformats-officedocument.wordprocessingml.document','.docx'),
    'application/vnd.google-apps.spreadsheet': ('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','.xlsx'),
    'application/vnd.google-apps.presentation': ('application/vnd.openxmlformats-officedocument.presentationml.presentation','.pptx'),
}


class DriveUnavailable(ValueError):
    pass


def setting(profile,name):
    return os.environ.get(f'SHUB_SYNC_{profile.pk.hex.upper()}_{name}','')


def drive_token(profile):
    form={key:setting(profile,suffix) for key,suffix in (
        ('refresh_token','REFRESH_TOKEN'),('client_id','CLIENT_ID'),('client_secret','CLIENT_SECRET'),
    )}
    if not all(form.values()):
        raise ValueError('Configura le credenziali OAuth Google del profilo nel servizio SHUB.')
    raw,_=exchange('oauth2.googleapis.com','/token',{},method='POST',
        body=urlencode({**form,'grant_type':'refresh_token'}).encode(),
        content_type='application/x-www-form-urlencoded',limit=64*1024)
    data=decode_json(raw)
    token=data.get('access_token') if isinstance(data,dict) else None
    if not isinstance(token,str) or not re.fullmatch(r'[A-Za-z0-9._~+/-]{16,4096}=*',token):
        raise ValueError('Google non ha restituito un token utilizzabile.')
    return token


def site_auth(profile):
    user,secret=setting(profile,'USER'),setting(profile,'SECRET')
    if not user or not secret:
        if profile.provider=='wordpress' and not (user or secret):
            return ''
        raise ValueError('Configura utente e credenziale API del profilo nel servizio SHUB.')
    return 'Basic '+base64.b64encode(f'{user}:{secret}'.encode()).decode()


def drive_metadata(key,folder,token):
    if not re.fullmatch(r'[A-Za-z0-9_-]{1,200}',key):
        raise ValueError('Identificativo Drive non valido.')
    fields='id,name,mimeType,version,modifiedTime,md5Checksum,parents,trashed,capabilities(canDownload)'
    meta,_=read_json(GOOGLE,f'/drive/v3/files/{key}',{'fields':fields,'supportsAllDrives':'true'},'Bearer '+token)
    if not isinstance(meta,dict) or meta.get('id')!=key or not isinstance(meta.get('parents'),list) or folder not in meta['parents']:
        raise DriveUnavailable('Il file è uscito dalla cartella autorizzata.')
    if meta.get('trashed') or not meta.get('capabilities',{}).get('canDownload'):
        raise DriveUnavailable('Il file risulta nel cestino o il download è disabilitato.')
    if str(meta.get('mimeType','')).startswith('application/vnd.google-apps.') and meta['mimeType'] not in GOOGLE_TYPES:
        raise DriveUnavailable('Il formato nativo Drive richiede un’esportazione manuale.')
    return meta


def drive_revision(meta):
    revision=str(meta.get('version') or meta.get('modifiedTime') or '')
    if not revision or len(revision)>180:
        raise ValueError('Versione Drive assente o non valida.')
    return revision


def drive_file(meta,folder,token):
    key=meta['id']
    mime=meta.get('mimeType','')
    name=text(meta.get('name'),240)
    if not name:
        raise ValueError('Nome del file Drive assente.')
    path=f'/drive/v3/files/{key}'
    if mime in GOOGLE_TYPES:
        mime,extension=GOOGLE_TYPES[mime]
        name+=extension if not name.lower().endswith(extension) else ''
        path+='/export'
        query={'mimeType':mime}
    else:
        query={'alt':'media','supportsAllDrives':'true'}
    content,_=exchange(GOOGLE,path,query,'Bearer '+token,accept='application/octet-stream',limit=settings.DOCUMENT_MAX_BYTES)
    if not content:
        raise ValueError('Drive ha restituito un file vuoto.')
    checksum=meta.get('md5Checksum')
    if checksum and hashlib.md5(content,usedforsecurity=False).hexdigest()!=checksum:
        raise ValueError('Il file Drive è cambiato durante la lettura.')
    if not checksum and drive_revision(drive_metadata(key,folder,token))!=drive_revision(meta):
        raise ValueError('Il file Drive è cambiato durante la lettura.')
    return name,content


def woo_money(value):
    try:
        amount=Decimal(str(value))
        if not amount.is_finite() or abs(amount)>=Decimal('1e12') or amount!=amount.quantize(Decimal('0.0001')):
            raise ValueError
    except (InvalidOperation,ValueError) as exc:
        raise ValueError('Importo WooCommerce non leggibile.') from exc
    return format(amount,'f')


def woo_rows(profile,page,size):
    site=urlsplit(profile.namespace)
    fields='id,number,status,currency,total,date_created_gmt,date_modified_gmt,customer_id,billing,line_items,refunds'
    values,headers=read_json(site.hostname,site.path+'/wp-json/wc/v3/orders',
        {'orderby':'id','order':'asc','page':page,'per_page':size,'_fields':fields},site_auth(profile))
    if not isinstance(values,list) or len(values)>size:
        raise ValueError('Risposta ordini WooCommerce non valida.')
    orders=[]
    for row in values:
        if type(row.get('id')) is not int or not 0<row['id']<2**63:
            raise ValueError('Identificativo ordine non valido.')
        modified=parse_datetime(row.get('date_modified_gmt') or row.get('date_created_gmt') or '')
        currency=text(row.get('currency'),8)
        if not modified or not re.fullmatch(r'[A-Z]{3}',currency):
            raise ValueError('Data di aggiornamento o valuta ordine non valida.')
        if not is_aware(modified):
            modified=make_aware(modified,timezone.utc)
        billing=row.get('billing') or {}
        orders.append({
            'id':row['id'],'modified':modified,'currency':currency,'total':woo_money(row['total']),
            'number':text(row.get('number'),80) or str(row['id']),'state':text(row.get('status'),40),
            'data':{
                'created':text(row.get('date_created_gmt'),40),'customer_id':str(row.get('customer_id') or ''),
                'name':text(' '.join(str(billing.get(key) or '') for key in ('first_name','last_name')),200),
                'email':clean_email(billing.get('email')),
                'lines':[{'name':text(line.get('name'),240),'sku':text(line.get('sku'),120),
                          'quantity':text(line.get('quantity'),30),'total':woo_money(line['total'])}
                         for line in row.get('line_items',[])],
                'refunds':[{'id':refund['id'],'total':woo_money(refund['total']),'reason':text(refund.get('reason'),300)}
                           for refund in row.get('refunds',[])],
            },
        })
    if len({row['id'] for row in orders})!=len(orders):
        raise ValueError('La pagina degli ordini contiene identificativi duplicati.')
    return orders,next_page(headers,page)


def next_page(headers,page):
    pages=headers.get('x-wp-totalpages',headers.get('x-wc-totalpages',''))
    return str(page+1) if pages.isascii() and pages.isdigit() and len(pages)<10 and page<int(pages) else ''


def wordpress_post(profile,slug,remote_id,content):
    site=urlsplit(profile.namespace)
    path=site.path+'/wp-json/wp/v2/posts'
    auth=site_auth(profile)
    if not auth:
        raise ValueError('Serve un’Application Password WordPress abilitata a pubblicare.')
    if not remote_id:
        current,_=read_json(site.hostname,path,{'slug':slug,'context':'edit','status':'any','_fields':'id,slug'},auth)
        if not isinstance(current,list) or len(current)>1 or current and current[0].get('slug')!=slug:
            raise ValueError('Corrispondenza WordPress ambigua. Verifica il sito.')
        remote_id=current[0]['id'] if current else None
    if remote_id:
        current,_=read_json(site.hostname,f'{path}/{remote_id}',{'context':'edit','_fields':'id,slug'},auth)
        if current.get('slug')!=slug or current.get('id')!=remote_id:
            raise ValueError('L’articolo remoto è stato rinominato o sostituito. Verifica il sito.')
    elif content['status']=='draft':
        return None,''
    raw,_=exchange(site.hostname,f'{path}/{remote_id}' if remote_id else path,{},auth,method='POST',
        body=json.dumps({'slug':slug,**content},ensure_ascii=False).encode(),
        content_type='application/json',statuses=(200,201),limit=512*1024)
    saved=decode_json(raw)
    if (not isinstance(saved,dict) or saved.get('slug')!=slug or saved.get('status')!=content['status']
            or type(saved.get('id')) is not int or not 0<saved['id']<2**63):
        raise ValueError('WordPress ha restituito un esito da verificare.')
    return saved['id'],safe_url(saved.get('link'))
