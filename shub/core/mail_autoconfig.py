from dataclasses import dataclass
import http.client
import re
from xml.etree import ElementTree

from django.core.cache import cache

from .connector_sources import PublicHTTPS
from .organization_mail import HOST_PATTERN


@dataclass(frozen=True)
class MailProvider:
    name: str
    host: str
    port: int
    username: str = '%EMAILADDRESS%'
    authentication: str = 'password'
    help_url: str = ''


GOOGLE = MailProvider('Gmail','smtp.gmail.com',465,authentication='app_password',
                      help_url='https://support.google.com/accounts/answer/185833?hl=it')
YAHOO = MailProvider('Yahoo Mail','smtp.mail.yahoo.com',465,authentication='app_password',
                     help_url='https://help.yahoo.com/kb/sln4724.html')
ICLOUD = MailProvider('iCloud Mail','smtp.mail.me.com',587,authentication='app_password',
                      help_url='https://support.apple.com/it-it/102654')
LIBERO = MailProvider('Libero Mail','smtp.libero.it',465,
                      help_url='https://aiuto.libero.it/articolo/mail/configurare-libero-mail-con-client-di-posta-imap-e-smtp/')
ARUBA_PEC = MailProvider('Aruba PEC','smtps.pec.aruba.it',465,
                         help_url='https://guide.aruba.it/pec/configurazione-programmi-di-posta/client-posta-e-dispositivi-mobili')
OUTLOOK = MailProvider('Outlook.com','smtp-mail.outlook.com',587,authentication='oauth2',
                       help_url='https://support.microsoft.com/it-it/outlook/pop-imap-and-smtp-settings-for-outlook-com')

PROVIDERS = {
    'gmail.com':GOOGLE, 'googlemail.com':GOOGLE,
    'yahoo.com':YAHOO, 'yahoo.it':YAHOO,
    'icloud.com':ICLOUD, 'me.com':ICLOUD, 'mac.com':ICLOUD,
    'libero.it':LIBERO, 'iol.it':LIBERO, 'blu.it':LIBERO, 'inwind.it':LIBERO,
    'pec.it':ARUBA_PEC,
    'outlook.com':OUTLOOK, 'outlook.it':OUTLOOK, 'hotmail.com':OUTLOOK, 'hotmail.it':OUTLOOK, 'live.it':OUTLOOK,
}
MAX_CONFIG_BYTES = 64 * 1024
PROTECTED_PORTS = {'SSL':465, 'STARTTLS':587}


def mail_domain(value):
    try:
        domain = value.strip().encode('idna').decode().lower()
    except UnicodeError:
        return ''
    return domain if re.fullmatch(HOST_PATTERN,domain) else ''


def read_autoconfig(host, path):
    connection = PublicHTTPS(host,timeout=2)
    try:
        connection.request('GET',path,headers={'Accept':'application/xml, text/xml','User-Agent':'SHUB/1'})
        response = connection.getresponse()
        if response.status==200:
            body = response.read(MAX_CONFIG_BYTES+1)
            if len(body)<=MAX_CONFIG_BYTES:
                return body
    except (OSError, ValueError, http.client.HTTPException):
        pass
    finally:
        connection.close()
    return b''


def parse_autoconfig(body, domain):
    try:
        content = body.decode('utf-8-sig')
        if re.search(r'<!\s*(DOCTYPE|ENTITY)',content,re.IGNORECASE):
            return None
        config = ElementTree.fromstring(content)
    except (UnicodeError, ElementTree.ParseError):
        return None
    for provider in config.findall('./emailProvider'):
        if domain not in {mail_domain(node.text or '') for node in provider.findall('domain')}:
            continue
        name = (provider.findtext('displayShortName') or provider.findtext('displayName') or domain).strip()[:90]
        oauth = None
        for server in provider.findall("outgoingServer[@type='smtp']"):
            host = mail_domain(server.findtext('hostname',''))
            port = PROTECTED_PORTS.get(server.findtext('socketType','').strip().upper())
            if not host or not port or server.findtext('port','').strip()!=str(port):
                continue
            username = server.findtext('username','%EMAILADDRESS%').strip()
            if username not in ('%EMAILADDRESS%','%EMAILLOCALPART%'):
                continue
            methods = {node.text for node in server.findall('authentication')}
            if methods & {'password-cleartext','password-encrypted'}:
                return MailProvider(name,host,port,username)
            if 'OAuth2' in methods:
                oauth = MailProvider(name,host,port,username,authentication='oauth2')
        if oauth:
            return oauth
    return None


def discover_mail_provider(domain):
    domain = mail_domain(domain)
    if not domain:
        return None
    if domain in PROVIDERS:
        return PROVIDERS[domain]
    key = 'mail:autoconfig:'+domain
    previous = cache.get(key)
    if previous is not None:
        return previous or None
    endpoints = (('autoconfig.thunderbird.net',f'/v1.1/{domain}'),
                 (f'autoconfig.{domain}','/mail/config-v1.1.xml'),
                 (domain,'/.well-known/autoconfig/mail/config-v1.1.xml'))
    for host, path in endpoints:
        provider = parse_autoconfig(read_autoconfig(host,path),domain)
        if provider:
            cache.set(key,provider,86400)
            return provider
    cache.set(key,False,300)
    return None
