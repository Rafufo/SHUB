import re
from email.utils import formataddr
from smtplib import SMTPException
from subprocess import TimeoutExpired

from django import forms
from django.core.exceptions import ValidationError
from django.core.mail import EmailMessage
from django.core.validators import validate_email
from django.db import transaction
from django.http import Http404, HttpResponseForbidden, JsonResponse
from django.shortcuts import redirect, render
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.debug import sensitive_post_parameters
from django.views.decorators.http import require_GET, require_http_methods

from .access import membership_for, session_required
from .closing_adjustments import check_owner
from .document_reading import recent_pdf_versions
from .finance import IssuerForm, binding, book_display_name, can_activate_book, execute
from .mail_autoconfig import MailProvider, discover_mail_provider, mail_domain
from .member_operations import actor_audit
from .models import Organization, OrganizationMailConnection, OrganizationSettings, SalesXmlProfile
from .organization_mail import (HOST_PATTERN, PublicEmailBackend, connection_backend, encrypt_password,
                                legacy_settings, platform_mail_settings, verify_connection)


class OrganizationNameForm(forms.ModelForm):
    class Meta:
        model = Organization
        fields = ('name',)
        labels = {'name':'Nome dell’ente in SHUB'}


class SettingsForm(forms.ModelForm):
    recipient_code = forms.RegexField(r'^[A-Z0-9]{6,7}$', required=False,
                                      label='Codice destinatario dell’ente')

    class Meta:
        model = OrganizationSettings
        fields = ('sender_name','sender_email','invitation_email','reply_to','billing_email','billing_pec','recipient_code')
        labels = {'sender_name':'Nome visualizzato come mittente','sender_email':'Email mittente predefinita',
                  'invitation_email':'Mittente per gli inviti (facoltativo)','reply_to':'Indirizzo per le risposte',
                  'billing_email':'Email amministrativa','billing_pec':'PEC di fatturazione dell’ente'}


class MailConnectionForm(forms.Form):
    host = forms.RegexField(HOST_PATTERN, max_length=253, label='Server di posta in uscita',
                            error_messages={'invalid':'Inserisci il nome del server indicato dal gestore, ad esempio smtp.esempio.it.'},
                            widget=forms.TextInput(attrs={'placeholder':'smtp.esempio.it','autocapitalize':'none'}))
    port = forms.TypedChoiceField(label='Protezione della connessione', coerce=int, initial=587,
                                  choices=[(587,'STARTTLS · porta 587'),(465,'SSL/TLS · porta 465')])
    username = forms.CharField(label='Email o nome utente della casella', max_length=254)
    password = forms.CharField(label='Password della casella o password per le app', max_length=1024,
                               strip=False, required=False, widget=forms.PasswordInput(attrs={'autocomplete':'new-password'}))
    aliases = forms.CharField(label='Altri indirizzi autorizzati dal fornitore', required=False, max_length=2000,
                              help_text='Un indirizzo per riga. Compila solo se usi indirizzi diversi dalla casella.',
                              widget=forms.Textarea(attrs={'rows':2}))

    def __init__(self, data=None, *, connection=None, sender=''):
        initial = {'username':sender}
        if connection:
            initial = {'host':connection.host,'port':connection.port,'username':connection.username,
                       'aliases':'\n'.join(connection.aliases)}
        super().__init__(data, initial=initial)
        self.connection = connection
        if connection:
            self.fields['password'].help_text = 'Lascia vuoto per usare la password già salvata.'
        else:
            self.fields['password'].required = True

    def clean_host(self):
        return self.cleaned_data['host'].lower()

    def clean_aliases(self):
        values = list(dict.fromkeys(address.strip().casefold() for address
            in re.split(r'[,\r\n]+', self.cleaned_data['aliases']) if address.strip()))
        if len(values)>25:
            raise ValidationError('Puoi aggiungere fino a 25 indirizzi.')
        for address in values:
            validate_email(address)
        return values

    def clean(self):
        data = super().clean()
        if self.connection and not self.errors and not data['password']:
            if any(data[key]!=getattr(self.connection,key) for key in ('host','port','username')):
                self.add_error('password','Inserisci la password per confermare i nuovi dati di accesso.')
        return data

    def save(self, org, *, verified=False):
        values = self.cleaned_data.copy()
        password = values.pop('password')
        if password:
            values['encrypted_password'] = encrypt_password(org,password)
            values['verified_at'] = None
        if verified:
            values['verified_at'] = timezone.now()
        OrganizationMailConnection.objects.update_or_create(organization=org,defaults=values)


class AutomaticMailForm(forms.Form):
    email = forms.EmailField(label='Indirizzo della casella',max_length=254,
                             widget=forms.EmailInput(attrs={'autocomplete':'email'}))
    password = forms.CharField(label='Password della casella',max_length=1024,strip=False,required=False,
                               widget=forms.PasswordInput(attrs={'autocomplete':'new-password'}))


@never_cache
@session_required
@require_GET
def mail_autoconfig(request, organization_id):
    member = membership_for(request,organization_id)
    if member.role!='owner':
        return HttpResponseForbidden()
    domain = mail_domain(request.GET.get('domain',''))
    provider = discover_mail_provider(domain)
    if not provider:
        return JsonResponse({'found':False})
    return JsonResponse({'found':True,'provider':provider.name,'authentication':provider.authentication,
                         'help_url':provider.help_url})


def prepare_automatic_mail(form, connection):
    if not form.is_valid():
        raise ValueError('Controlla l’indirizzo della casella.')
    email = form.cleaned_data['email']
    local, domain = email.rsplit('@',1)
    provider = discover_mail_provider(domain)
    if not provider and connection and connection.username.casefold()==email.casefold():
        provider = MailProvider('Casella dell’ente',connection.host,connection.port)
    if not provider:
        raise ValueError('Per questo dominio puoi compilare i dati del fornitore in Configurazione manuale.')
    if provider.authentication=='oauth2':
        raise ValueError(f'{provider.name} richiede l’accesso con il pulsante del gestore. Questo collegamento non è ancora disponibile in SHUB.')
    username = local if provider.username=='%EMAILLOCALPART%' else email
    same_mailbox = connection and (connection.host,connection.port,connection.username.casefold())==(
        provider.host,provider.port,username.casefold())
    password = form.cleaned_data['password']
    if not password and not same_mailbox:
        form.add_error('password','Inserisci la password richiesta dal gestore della casella.')
        raise ValueError('Completa i dati di accesso alla casella.')
    aliases = list(connection.aliases) if same_mailbox else []
    if username!=email and email.casefold() not in {alias.casefold() for alias in aliases}:
        aliases.append(email)
    return {'host':provider.host,'port':provider.port,'username':username,'password':password,
            'aliases':'\n'.join(aliases)}


def outgoing_mail_mode(org, connection):
    if (connection and connection.verified_at) or (not connection and legacy_settings(org)):
        return 'own'
    if platform_mail_settings():
        return 'platform'
    return 'link'


def mail_connection(org, sender):
    connection = OrganizationMailConnection.objects.filter(organization=org).first()
    return connection_backend(org,connection,sender)


def send_organization_mail(org, purpose, recipient, subject, body):
    profile = OrganizationSettings.objects.filter(organization=org).first()
    connection = OrganizationMailConnection.objects.filter(organization=org).first()
    platform = platform_mail_settings() if outgoing_mail_mode(org,connection)=='platform' else None
    reply = profile.reply_to if profile else ''
    if platform:
        sender, options = platform
        backend = PublicEmailBackend(**options)
        if profile and not reply:
            reply = profile.sender_email or profile.billing_email
    else:
        sender = ''
        if profile:
            sender = (profile.invitation_email if purpose=='invite' else '') or profile.sender_email
        if not sender and connection:
            try:
                validate_email(connection.username)
            except ValidationError:
                pass
            else:
                sender = connection.username
        if not sender:
            raise ValueError('Collega la casella o imposta l’indirizzo mittente in Posta in uscita.')
        backend = mail_connection(org,sender)
    name = (profile.sender_name if profile else '') or org.name
    from_address = formataddr((name,sender))
    try:
        delivered = EmailMessage(subject,body,from_address,[recipient],connection=backend,
                                 reply_to=[reply] if reply else []).send()
    except (OSError, SMTPException) as exc:
        raise ValueError('Invio email non confermato. Verifica la casella in Posta in uscita.') from exc
    if delivered != 1:
        raise ValueError('Il server email non ha confermato l’invio.')


@never_cache
@sensitive_post_parameters('password')
@session_required
@require_http_methods(['GET','POST'])
def settings_home(request, organization_id):
    member = membership_for(request,organization_id)
    if member.role != 'owner':
        return HttpResponseForbidden()
    org = member.organization
    action = request.POST.get('action','')
    data = OrganizationSettings.objects.filter(organization=org).first()
    connection = OrganizationMailConnection.objects.filter(organization=org).first()
    smtp_form = MailConnectionForm(connection=connection,sender=data.sender_email if data else '')
    mailbox = data.sender_email if data else ''
    if connection and '@' in connection.username:
        mailbox = connection.username
    auto_form = AutomaticMailForm(request.POST if action=='connect_auto' else None,initial={'email':mailbox},
                                  auto_id='mail_auto_%s')
    profile = SalesXmlProfile.objects.filter(organization=org).first()
    contact_form = SettingsForm(request.POST if action=='contact' else None,instance=data)
    billing_form = IssuerForm(request.POST if action=='invoice' else None,instance=profile)
    billing_form.fields['regime'].widget.attrs['data-document-choice'] = ''
    name_form = OrganizationNameForm(request.POST if action=='identity' else None,instance=org)
    error = ''
    if request.method == 'POST':
        try:
            if action in ('identity','contact','invoice'):
                form, model = {'identity':(name_form,Organization),'contact':(contact_form,OrganizationSettings),
                               'invoice':(billing_form,SalesXmlProfile)}[action]
                if form.is_valid():
                    with transaction.atomic():
                        locked_org = Organization.objects.select_for_update().get(pk=org.pk)
                        check_owner(member)
                        if model is Organization:
                            locked_org.name = form.cleaned_data['name']
                            locked_org.save(update_fields=['name'])
                        else:
                            model.objects.update_or_create(organization=org,defaults=form.cleaned_data)
                        actor_audit(member,'settings.'+action,org.pk)
                    return redirect(request.path+'?salvato='+action)
                error = 'Controlla i campi evidenziati.'
            elif action in ('smtp','connect_mail','connect_auto'):
                automatic = action=='connect_auto'
                if automatic:
                    submitted = prepare_automatic_mail(auto_form,connection)
                    connection_form = MailConnectionForm(submitted,connection=connection)
                else:
                    smtp_form = connection_form = MailConnectionForm(request.POST,connection=connection)
                if not connection_form.is_valid():
                    raise ValueError('Controlla i campi evidenziati nella sezione Posta in uscita.')
                verify = action!='smtp'
                if verify:
                    values = connection_form.cleaned_data
                    trial = OrganizationMailConnection(organization=org,host=values['host'],port=values['port'],
                        username=values['username'],aliases=values['aliases'],
                        encrypted_password=connection.encrypted_password if connection else '')
                    verify_connection(connection_backend(org,trial,password=values['password'] or None))
                with transaction.atomic():
                    Organization.objects.select_for_update().get(pk=org.pk)
                    check_owner(member)
                    current = OrganizationMailConnection.objects.filter(organization=org).values(
                        'pk','encrypted_password','aliases').first()
                    original = ({'pk':connection.pk,'encrypted_password':connection.encrypted_password,
                                 'aliases':connection.aliases} if connection else None)
                    if current!=original:
                        raise ValueError('La casella è stata aggiornata nel frattempo. Ricarica la pagina.')
                    connection_form.save(org,verified=verify)
                    if automatic:
                        OrganizationSettings.objects.update_or_create(organization=org,
                            defaults={'sender_email':auto_form.cleaned_data['email']})
                    actor_audit(member,'settings.smtp',org.pk)
                return redirect(request.path+f'?salvato={"connect_mail" if automatic else action}#posta')
            elif action=='check_mail':
                check_owner(member)
                existing = OrganizationMailConnection.objects.filter(organization=org)
                if connection:
                    existing = existing.filter(encrypted_password=connection.encrypted_password)
                try:
                    verify_connection(connection_backend(org,connection))
                except ValueError:
                    if connection and existing.update(verified_at=None):
                        connection.verified_at = None
                    raise
                if connection and not existing.update(verified_at=timezone.now()):
                    raise ValueError('Il collegamento è cambiato durante la verifica. Prova di nuovo.')
                actor_audit(member,'settings.check_mail',org.pk)
                return redirect(request.path+'?salvato=check_mail#posta')
            elif action=='test_mail':
                check_owner(member)
                if not data or not data.sender_email:
                    raise ValueError('Salva il mittente prima di inviare un messaggio di prova.')
                send_organization_mail(org,'test',data.sender_email,'Verifica posta SHUB',
                                       f'Messaggio di prova per {org.name}.')
                actor_audit(member,'settings.test_mail',org.pk)
                return redirect(request.path+'?salvato=test_mail#posta')
            else:
                raise ValueError('Operazione non disponibile.')
        except ValueError as exc:
            error = str(exc)

    book = None
    book_issue = ''
    try:
        book = execute(binding(org.pk),{'action':'book_identity'})
        book['name'] = book_display_name(book['name'],book['tax'])
    except Http404:
        book_issue = 'Archivio contabile da attivare o collegare.'
    except (ValueError,OSError,TimeoutExpired):
        book_issue = 'Contabilità temporaneamente indisponibile.'

    return render(request,'core/organization_settings.html',{'org':org,'contact_form':contact_form,
        'billing_form':billing_form,'name_form':name_form,'pdf_versions':recent_pdf_versions(org),
        'error':error,'saved':request.GET.get('salvato'), 'data':data,
        'book':book,'book_issue':book_issue,'can_activate_book':can_activate_book(request),
        'smtp_form':smtp_form,'mail_account':connection,
        'mail_configured':bool(connection or legacy_settings(org)), 'mail_mode':outgoing_mail_mode(org,connection),
        'editing_mail':action in ('smtp','connect_mail','check_mail','test_mail'),
        'auto_form':auto_form,'editing_auto':action=='connect_auto'},status=400 if error else 200)
