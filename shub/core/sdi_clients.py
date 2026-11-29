import http.client
import json
import os
import re
import smtplib
import ssl
import uuid
from email.message import EmailMessage
from email.policy import SMTP

from django.core.cache import cache
from django.core.validators import validate_email
from django.core.exceptions import ValidationError
from django.utils.crypto import salted_hmac

ACUBE_HOSTS={'sandbox':'api-sandbox.acubeapi.com','production':'api.acubeapi.com'}
MAX_XML=5*1024*1024
MAX_RECEIPT=512*1024


class TransportError(ValueError):
    def __init__(self,message,*,uncertain=False):
        super().__init__(message)
        self.uncertain=uncertain


def credentials(org,method,environment):
    prefix=f'SHUB_SDI_{org.hex.upper()}_'
    def value(key):
        return os.environ.get(prefix+key,'').strip()
    if method=='acube':
        stem='ACUBE_'+environment.upper()+'_'
        config={'email':value(stem+'EMAIL'),'password':value(stem+'PASSWORD')}
    else:
        config={'address':value('PEC_ADDRESS'),'password':value('PEC_PASSWORD'),'host':value('PEC_HOST'),
                'port':value('PEC_PORT') or '465','user':value('PEC_USER') or value('PEC_ADDRESS')}
        if config['address']:
            try:
                validate_email(config['address'])
            except ValidationError as exc:
                raise TransportError('Indirizzo della casella PEC non valido.') from exc
        if config['port'] not in ('465','587') or config['host'] and not re.fullmatch(r'[a-zA-Z0-9.-]{1,253}',config['host']):
            raise TransportError('Verifica host SMTP PEC e porta TLS (465 o 587).')
    if not all(config.values()):
        raise TransportError('Credenziali del canale da configurare sul servizio SHUB.')
    return config


def api_request(host,path,*,method='GET',data=None,headers=None,success=200,limit=MAX_RECEIPT,sending=False):
    client=http.client.HTTPSConnection(host,timeout=12)
    try:
        client.request(method,path,body=data,headers=headers or {})
        response=client.getresponse()
        if response.status!=success:
            if response.status in (401,403):
                raise TransportError('A-Cube ha rifiutato le credenziali o i permessi.')
            if response.status in (400,415,422):
                raise TransportError(f'A-Cube ha rifiutato il file o la richiesta (HTTP {response.status}).')
            raise TransportError(f'Risposta A-Cube HTTP {response.status}. Verifica il canale.',uncertain=sending)
        content=response.read(limit+1)
        if len(content)>limit:
            raise TransportError('La risposta A-Cube supera il limite gestito.',uncertain=sending)
        return content
    except (OSError,http.client.HTTPException) as exc:
        raise TransportError('A-Cube non ha restituito una risposta verificabile.',uncertain=sending) from exc
    finally:
        client.close()


def json_data(content,*,sending=False):
    try:
        return json.loads(content)
    except (ValueError,UnicodeError) as exc:
        raise TransportError('Risposta A-Cube non leggibile.',uncertain=sending) from exc


def acube_token(org,config,environment):
    scope=salted_hmac('shub.sdi.acube',f'{org}:{environment}:{config["email"]}:{config["password"]}',algorithm='sha256').hexdigest()
    key='sdi:token:'+scope
    token=cache.get(key)
    if not token:
        content=api_request('common.api.acubeapi.com','/login',method='POST',
            headers={'Content-Type':'application/json','Accept':'application/json'},
            data=json.dumps({**config,'environment':environment}).encode())
        data=json_data(content)
        token=data.get('token') if isinstance(data,dict) else None
        if not isinstance(token,str) or not re.fullmatch(r'[A-Za-z0-9._-]{16,8192}',token):
            raise TransportError('A-Cube non ha restituito un token valido.')
        cache.set(key,token,timeout=20*60*60)
    return 'Bearer '+token


def acube_send(org,config,environment,content):
    token=acube_token(org,config,environment)
    response=api_request(ACUBE_HOSTS[environment],'/invoices',method='POST',data=content,success=202,sending=True,
        headers={'Authorization':token,'Content-Type':'application/xml','Accept':'application/json'})
    try:
        return str(uuid.UUID(json_data(response,sending=True)['uuid']))
    except (KeyError,IndexError,TypeError,ValueError,AttributeError) as exc:
        raise TransportError('Presa in carico senza un identificativo A-Cube verificabile.',uncertain=True) from exc


def acube_receipt(org,config,environment,reference):
    token=acube_token(org,config,environment)
    host=ACUBE_HOSTS[environment]
    base=f'/invoices/{uuid.UUID(reference)}'
    headers={'Authorization':token,'Accept':'application/json'}
    invoice=json_data(api_request(host,base,headers=headers))
    if not isinstance(invoice,dict) or invoice.get('uuid')!=reference:
        raise TransportError('L’identificativo restituito da A-Cube non coincide.')
    filename=invoice.get('filename') or ''
    if not isinstance(filename,str) or filename and not re.fullmatch(r'[A-Za-z0-9_-]{1,84}\.xml(?:\.p7m)?',filename,re.IGNORECASE):
        raise TransportError('Nome del file trasmesso non riconosciuto.')
    notices=json_data(api_request(host,base+'/notifications',headers=headers))
    if isinstance(notices,dict):
        notices=notices.get('hydra:member',notices.get('member',notices.get('notifications')))
    if not isinstance(notices,list) or any(not isinstance(item,dict) for item in notices):
        raise TransportError('Elenco notifiche A-Cube non leggibile.')
    definitive=[item for item in notices if item.get('type') in ('NS','RC','MC')]
    if not definitive:
        return filename,b'',b'',str(invoice.get('marking') or '')[:100],''
    if not filename or len(definitive)!=1 or definitive[0].get('invoice_uuid') not in ('',None,reference):
        raise TransportError('Le notifiche ricevute richiedono una verifica prima dell’acquisizione.')
    try:
        identifier=str(uuid.UUID(definitive[0].get('uuid')))
    except (ValueError,TypeError,AttributeError) as exc:
        raise TransportError('Identificativo della notifica non valido.') from exc
    receipt=api_request(host,f'/notifications/{identifier}',headers={**headers,'Accept':'application/xml'})
    original=b''
    if definitive[0]['type'] in ('RC','MC') and environment=='production':
        original=api_request(host,base,headers={**headers,'Accept':'application/octet-stream'},limit=MAX_XML)
        if not original:
            raise TransportError('File trasmesso non disponibile dal provider.')
    return filename,receipt,original,str(invoice.get('marking') or '')[:100],definitive[0]['type']


def pec_send(config,recipient,reference,filename,content):
    msg=EmailMessage(policy=SMTP)
    msg['From']=config['address']
    msg['To']=recipient
    msg['Message-ID']=reference
    msg['Subject']=f'Fattura elettronica {filename}'
    msg.set_content('Trasmissione fattura elettronica al Sistema di Interscambio.')
    msg.add_attachment(content,maintype='application',subtype='xml',filename=filename)
    context=ssl.create_default_context()
    port=int(config['port'])
    client=None
    sending=False
    try:
        if port==465:
            client=smtplib.SMTP_SSL(config['host'],port,context=context,timeout=12)
        else:
            client=smtplib.SMTP(config['host'],port,timeout=12)
            client.starttls(context=context)
        client.login(config['user'],config['password'])
        sending=True
        client.send_message(msg)
    except (smtplib.SMTPAuthenticationError,smtplib.SMTPRecipientsRefused,smtplib.SMTPSenderRefused,smtplib.SMTPDataError) as exc:
        raise TransportError('Il server PEC ha rifiutato l’accesso o il messaggio.') from exc
    except (OSError,smtplib.SMTPException) as exc:
        raise TransportError('Il server PEC non ha restituito una risposta verificabile.',uncertain=sending) from exc
    finally:
        if client:
            client.close()
    return reference
