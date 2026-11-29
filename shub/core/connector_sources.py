import base64
import csv
import http.client
import io
import ipaddress
import json
import re
import socket
from collections import Counter
from urllib.parse import urlencode, urlsplit, urlunsplit

from django.core.exceptions import ValidationError
from django.core.validators import validate_email
from django.utils.html import strip_tags

from .annual_projection import fingerprint

MAX_ROWS=1000
MAX_RESPONSE=6*1024*1024
GOOGLE='www.googleapis.com'


def text(value, limit):
    return str(value or '').replace('\x00','').strip()[:limit]


def safe_url(value):
    if not isinstance(value,str) or len(value)>1000 or re.search(r'[\s\x00-\x1f\\]',value):
        return ''
    try:
        parts=urlsplit(value)
        if parts.scheme=='https' and parts.hostname and parts.username is None and parts.password is None and parts.port in (443,None):
            return value
    except ValueError:
        pass
    return ''


def canonical_site(value):
    if not safe_url(value):
        raise ValueError('Indica un indirizzo HTTPS del sito.')
    parts=urlsplit(value)
    host=parts.hostname.encode('idna').decode('ascii').lower()
    path=parts.path.rstrip('/')
    if (len(host)>253 or '.' not in host or not re.fullmatch(r'[a-z0-9.-]+',host) or
            parts.query or parts.fragment or not re.fullmatch(r'(?:/[A-Za-z0-9_.~-]+)*',path) or
            any(segment in ('.','..') for segment in path.split('/'))):
        raise ValueError('Usa l’indirizzo principale di WordPress, incluso un eventuale sottopercorso.')
    site=urlunsplit(('https',host,path,'',''))
    if len(site)>260:
        raise ValueError('Indirizzo del sito troppo lungo.')
    return site


class PublicHTTPS(http.client.HTTPSConnection):
    def connect(self):
        endpoints=socket.getaddrinfo(self.host,443,type=socket.SOCK_STREAM)
        if not endpoints or any(not ipaddress.ip_address(row[4][0]).is_global or
                                ipaddress.ip_address(row[4][0]).is_multicast for row in endpoints):
            raise ValueError('Il connettore richiede un servizio HTTPS con indirizzi pubblici.')
        # Connect to the addresses just checked, with the requested host still used for SNI and TLS verification.
        for family,kind,protocol,_,address in endpoints:
            connection=socket.socket(family,kind,protocol)
            connection.settimeout(self.timeout)
            try:
                connection.connect(address)
                self.sock=self._context.wrap_socket(connection,server_hostname=self.host)
                return
            except OSError:
                connection.close()
        raise OSError('Servizio non raggiungibile.')


class ConnectorHTTPError(ValueError):
    def __init__(self, status, message):
        super().__init__(message)
        self.status=status


def exchange(host,path,query,authorization='',*,method='GET',body=None,content_type='',accept='application/json',
             limit=MAX_RESPONSE,statuses=(200,),extra_headers=None):
    connection=PublicHTTPS(host,timeout=8)
    headers={'Accept':accept,'User-Agent':'SHUB/1'}
    if authorization:
        headers['Authorization']=authorization
    if content_type:
        headers['Content-Type']=content_type
    if extra_headers:
        headers.update(extra_headers)
    try:
        target=path+'?'+urlencode(query) if query else path
        connection.request(method,target,body=body,headers=headers)
        response=connection.getresponse()
        if response.status in (401,403):
            raise ConnectorHTTPError(response.status,'Accesso rifiutato dal servizio. Verifica autorizzazione e credenziali.')
        if response.status not in statuses:
            raise ConnectorHTTPError(response.status,f'Il servizio ha restituito HTTP {response.status}. Verifica indirizzo o pagina richiesta.')
        content=response.read(limit+1)
        if len(content)>limit:
            raise ValueError('La risposta supera il limite gestito.')
        return content,{name.lower():value for name,value in response.getheaders()}
    except (OSError,http.client.HTTPException) as exc:
        raise ValueError('Servizio HTTPS non raggiungibile.') from exc
    finally:
        connection.close()


def decode_json(raw):
    try:
        return json.loads(raw)
    except (UnicodeError,json.JSONDecodeError) as exc:
        raise ValueError('Risposta del servizio non leggibile.') from exc


def read_json(host,path,query,authorization=''):
    content,headers=exchange(host,path,query,authorization)
    return decode_json(content),headers


def clean_email(value):
    email=text(value,255).casefold()
    if email:
        try:
            validate_email(email)
        except ValidationError as exc:
            raise ValueError('Indirizzo email non valido.') from exc
    return email


def html_text(value,limit):
    from html import unescape
    return text(unescape(strip_tags(str(value or ''))),limit)


def source_record(key,url,**fields):
    if not key or len(key)>200:
        raise ValueError('Identificativo esterno mancante o troppo lungo.')
    label='name' if 'name' in fields else 'title'
    if not fields.get(label):
        raise ValueError('Nome o titolo mancante.')
    return {'id':key,'url':safe_url(url),'data':fields}


def csv_rows(upload):
    if not upload or upload.size>3*1024*1024:
        raise ValueError('Seleziona un CSV fino a 3 MiB.')
    raw=upload.read().decode('utf-8-sig')
    if not raw.strip():
        return
    dialect=csv.Sniffer().sniff(raw.splitlines()[0],delimiters=',;\t')
    reader=csv.DictReader(io.StringIO(raw,newline=''),dialect=dialect,strict=True)
    names=[re.sub(r'[^a-z0-9]+','_',name.lower()).strip('_') for name in reader.fieldnames or []]
    if not names or len(set(names))!=len(names) or '' in names:
        raise ValueError('Intestazioni del CSV mancanti o ripetute.')
    reader.fieldnames=names
    for row in reader:
        if None in row or None in row.values():
            raise ValueError(f'Controlla il numero di colonne alla riga {reader.line_num}.')
        if any(value.strip() for value in row.values()):
            yield reader.line_num,row


def first(row,*keys):
    return next((str(row[k]).strip() for k in keys if row.get(k) and str(row[k]).strip()),'')


def from_csv(provider,upload):
    rows=[]
    for number,row in csv_rows(upload):
        if len(rows)>=MAX_ROWS:
            raise ValueError(f'Suddividi il CSV in lotti fino a {MAX_ROWS} righe.')
        try:
            if provider=='contacts':
                email=clean_email(first(row,'email','e_mail'))
                key=first(row,'id','external_id','codice') or email
                tax=first(row,'tax_code','codice_fiscale','cf').upper()
                if tax and not re.fullmatch(r'[0-9]{11}|[A-Z0-9]{16}',tax):
                    raise ValueError('Codice fiscale non valido.')
                raw_kind=first(row,'kind','tipo').lower()
                if raw_kind not in ('','entity','ente','organizzazione','person','persona'):
                    raise ValueError('Tipo del contatto non valido.')
                rows.append(source_record(key,'',name=text(first(row,'name','nome','denominazione'),200),email=email,
                    phone=text(first(row,'phone','telefono'),50),kind='entity' if raw_kind in ('entity','ente','organizzazione') else 'person',
                    tax_code=tax))
            else:
                title=text(first(row,'title','titolo','name'),240)
                creator=text(first(row,'creators','creator','authors','author','autore'),200)
                identifier=text(first(row,'upc_isbn13','isbn_13','isbn13','upc','isbn','identifier'),260)
                publisher=text(first(row,'publisher','editore'),260)
                media=first(row,'item_type','media_type','type','collection_type').casefold()
                kind='book' if media in ('','book','books','libro','libri') or first(row,'isbn','isbn13') else 'media'
                key=first(row,'item_id','libib_id','id','barcode') or identifier or fingerprint([title.casefold(),creator.casefold(),publisher.casefold()])
                metadata=({'identifier':identifier,'publisher':publisher,'edition':text(first(row,'edition'),260),
                           'subject':text(first(row,'tags','subjects'),260)} if kind=='book' else {'format':text(media,260),'credits':creator})
                rows.append(source_record(key,'',kind=kind,title=title,creator=creator,fields=metadata,
                    description=html_text(first(row,'description','summary'),8000),
                    period=text(first(row,'published_date','publication_date','year','date'),140),
                    location=text(first(row,'call_number','location','collocazione'),180)))
        except ValueError as exc:
            raise ValueError(f'Riga {number}. {exc}') from exc
    return rows


def drive_rows(folder,token,cursor,page_size):
    query={'q':f"'{folder}' in parents and trashed=false and mimeType!='application/vnd.google-apps.folder'",
        'fields':'nextPageToken,incompleteSearch,files(id,name,mimeType,webViewLink,modifiedTime,description)',
        'supportsAllDrives':'true','includeItemsFromAllDrives':'true','pageSize':page_size}
    if cursor:
        query['pageToken']=cursor
    payload,_=read_json(GOOGLE,'/drive/v3/files',query,'Bearer '+token)
    if not isinstance(payload,dict) or not isinstance(payload.get('files'),list) or payload.get('incompleteSearch'):
        raise ValueError('Google Drive ha restituito una ricerca incompleta.')
    rows=[]
    for entry in payload['files']:
        key=str(entry['id'])
        if not re.fullmatch(r'[-_a-zA-Z0-9]{1,200}',key):
            raise ValueError('Identificativo di Google Drive non valido.')
        rows.append(source_record(key,entry.get('webViewLink') or f'https://drive.google.com/open?id={key}',kind='media',
            title=text(entry['name'],240),fields={'format':text(entry['mimeType'],260)},
            description=text(entry.get('description'),8000),creator='',period=text(entry.get('modifiedTime'),140),location=''))
    return rows,text(payload.get('nextPageToken'),1400)


def site_rows(provider,site,collection,page,page_size,user,secret):
    parts=urlsplit(site)
    authorization='Basic '+base64.b64encode(f'{user}:{secret}'.encode()).decode() if user and secret else ''
    query={'page':page,'per_page':page_size,'orderby':'id','order':'asc'}
    if provider=='wordpress':
        endpoint='wp/v2/'+collection
        query.update({'status':'publish','_fields':'id,title,content,date,link'})
    else:
        endpoint='wc/v3/customers'
        query['_fields']='id,first_name,last_name,email,billing'
    payload,headers=read_json(parts.hostname,parts.path+'/wp-json/'+endpoint,query,authorization)
    if not isinstance(payload,list):
        raise ValueError('Il sito non ha restituito una raccolta REST.')
    rows=[]
    for entry in payload:
        key=str(entry['id'])
        if not re.fullmatch(r'[1-9][0-9]{0,20}',key):
            raise ValueError('Identificativo del sito non valido.')
        if provider=='wordpress':
            rows.append(source_record(collection+':'+key,entry.get('link'),kind='media',
                title=html_text(entry['title']['rendered'],240),description=html_text(entry['content']['rendered'],8000),
                fields={'format':'Articolo WordPress' if collection=='posts' else 'Pagina WordPress'},
                creator='',period=text(entry.get('date'),140),location=''))
        else:
            billing=entry.get('billing') or {}
            name=' '.join(filter(None,(first(entry,'first_name') or first(billing,'first_name'),
                                       first(entry,'last_name') or first(billing,'last_name'))))
            email=clean_email(entry.get('email'))
            rows.append(source_record(key,'',name=text(name or email,200),email=email,
                kind='person',phone=text(billing.get('phone'),50),tax_code=''))
    pages=headers.get('x-wp-totalpages','')
    continuation=str(page+1) if pages.isascii() and pages.isdigit() and len(pages)<10 and page<int(pages) else ''
    return rows,continuation


def check_rows(rows):
    if len(rows)>MAX_ROWS:
        raise ValueError('La sorgente supera il numero di righe gestibili per lotto.')
    keys=Counter(row['id'] for row in rows)
    if any(count>1 for count in keys.values()):
        raise ValueError('Identificativi sorgente ripetuti nel lotto. Usa identificativi stabili e distinti.')
    return rows
