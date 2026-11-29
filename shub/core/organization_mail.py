import ipaddress
import os
import re
import smtplib
import socket
import ssl
from base64 import urlsafe_b64encode
from contextlib import suppress
from pathlib import Path
from tempfile import NamedTemporaryFile
from time import monotonic

from cryptography.fernet import Fernet, InvalidToken
from django.conf import settings
from django.core.exceptions import ValidationError
from django.core.mail.backends.smtp import EmailBackend
from django.core.validators import validate_email
from django.utils.crypto import salted_hmac


HOST_PATTERN = (r'\A(?=.{1,253}\Z)(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+'
                r'[a-zA-Z](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\Z')
PORTS = (465, 587)


def credential_cipher(org, *, create=False, purpose='mail'):
    master_key = settings.SECRET_KEY
    if settings.DEBUG:
        path = Path(settings.MAIL_KEY_PATH)
        if create and not path.exists():
            path.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
            with NamedTemporaryFile(dir=path.parent, delete=False) as temporary:
                temp_path = Path(temporary.name)
                temporary.write(Fernet.generate_key())
            try:
                with suppress(FileExistsError):
                    os.link(temp_path, path)
            finally:
                temp_path.unlink()
        master_key = path.read_bytes()
    key = salted_hmac('shub.organization.'+purpose, str(org.pk), secret=master_key, algorithm='sha256').digest()
    return Fernet(urlsafe_b64encode(key))


def encrypt_password(org, password):
    try:
        return credential_cipher(org, create=True).encrypt(password.encode()).decode('ascii')
    except OSError:
        raise ValueError('Non è stato possibile salvare la password della casella.') from None


def decrypt_password(connection):
    try:
        return credential_cipher(connection.organization).decrypt(connection.encrypted_password.encode()).decode()
    except (OSError, InvalidToken, UnicodeError):
        raise ValueError('Inserisci nuovamente la password della casella e salva il collegamento.') from None


def legacy_settings(org):
    prefix = f'SHUB_MAIL_{org.pk.hex.upper()}_'
    host = os.environ.get(prefix+'HOST','')
    port = os.environ.get(prefix+'PORT','587')
    username = os.environ.get(prefix+'USER','')
    password = os.environ.get(prefix+'PASSWORD','')
    if not (re.fullmatch(r'[A-Za-z0-9.-]{1,253}',host) and port in ('465','587') and username and password):
        return None
    aliases = os.environ.get(prefix+'SENDERS',username).split(',')
    return host, int(port), username, password, aliases


def platform_mail_settings():
    prefix = 'SHUB_PLATFORM_MAIL_'
    host = os.environ.get(prefix+'HOST','')
    port = os.environ.get(prefix+'PORT','587')
    username = os.environ.get(prefix+'USER','')
    password = os.environ.get(prefix+'PASSWORD','')
    sender = os.environ.get(prefix+'FROM','')
    if not (re.fullmatch(HOST_PATTERN,host) and port in ('465','587') and username and password):
        return None
    try:
        validate_email(sender)
    except ValidationError:
        return None
    return sender, {'host':host,'port':int(port),'username':username,'password':password,
                    'use_ssl':port=='465','use_tls':port=='587','timeout':8}


def public_smtp_socket(host, port, timeout):
    if port not in PORTS:
        raise ValueError('Scegli una delle due connessioni protette.')
    endpoints = socket.getaddrinfo(host, port, type=socket.SOCK_STREAM)
    addresses = [ipaddress.ip_address(endpoint[4][0]) for endpoint in endpoints]
    addresses = [getattr(address,'ipv4_mapped',None) or address for address in addresses]
    if not addresses or any(not address.is_global or address.is_multicast for address in addresses):
        raise ValueError('Usa il server di posta pubblico indicato dal tuo fornitore.')
    deadline = monotonic()+timeout
    for family, kind, protocol, _, address in endpoints:
        remaining = deadline-monotonic()
        if remaining <= 0:
            break
        connection = socket.socket(family, kind, protocol)
        try:
            connection.settimeout(remaining)
            connection.connect(address)
            connection.settimeout(timeout)
            return connection
        except OSError:
            connection.close()
    raise OSError('Server di posta non raggiungibile.')


class PublicSMTP(smtplib.SMTP):
    def _get_socket(self, host, port, timeout):
        return public_smtp_socket(host, port, timeout)


class PublicSMTPSSL(smtplib.SMTP_SSL):
    def _get_socket(self, host, port, timeout):
        connection = public_smtp_socket(host, port, timeout)
        try:
            return self.context.wrap_socket(connection, server_hostname=host)
        except OSError:
            connection.close()
            raise


class PublicEmailBackend(EmailBackend):
    @property
    def connection_class(self):
        return PublicSMTPSSL if self.use_ssl else PublicSMTP


def connection_backend(org, connection, sender=None, *, password=None):
    if connection:
        host, port, username = connection.host, connection.port, connection.username
        allowed = {value.casefold() for value in [username, *connection.aliases]}
        backend_class = PublicEmailBackend
    else:
        legacy = legacy_settings(org)
        if not legacy:
            raise ValueError('Collega la casella di posta in Configurazioni dell’ente.')
        host, port, username, password, aliases = legacy
        allowed = {value.strip().casefold() for value in aliases}
        backend_class = EmailBackend
    if sender is not None and (not sender or sender.casefold() not in allowed):
        raise ValueError('Aggiungi il mittente agli indirizzi autorizzati dal tuo fornitore di posta.')
    if connection and password is None:
        password = decrypt_password(connection)
    return backend_class(host=host, port=port, username=username, password=password,
                         use_ssl=port==465, use_tls=port==587, timeout=8)


def verify_connection(backend):
    try:
        backend.open()
    except smtplib.SMTPAuthenticationError:
        raise ValueError('La casella ha rifiutato l’accesso. Controlla nome utente e password.') from None
    except UnicodeError:
        raise ValueError('Il gestore richiede credenziali compatibili con il collegamento di posta. Verifica la password per le app.') from None
    except (ssl.SSLError, smtplib.SMTPNotSupportedError):
        raise ValueError('Il server ha rifiutato la connessione protetta. Verifica il server e il tipo di protezione.') from None
    except (OSError, smtplib.SMTPException):
        raise ValueError('Impossibile raggiungere il server di posta. Controlla l’indirizzo indicato dal fornitore.') from None
    finally:
        with suppress(OSError, smtplib.SMTPException):
            backend.close()
