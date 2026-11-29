from django import forms
from .models import Membership

ROLE_CHOICES = Membership.Role.choices


class AddMemberForm(forms.Form):
    username = forms.CharField(label='Nome utente esatto', max_length=150,
        help_text='L’account deve già esistere ed essere attivo. Nessun invito o email viene inviato.')
    role = forms.ChoiceField(label='Ruolo nell’ente', choices=ROLE_CHOICES, initial='viewer')

    def clean_username(self):
        return self.cleaned_data['username'].strip()


class RoleForm(forms.Form):
    membership = forms.IntegerField(min_value=1, widget=forms.HiddenInput)
    role = forms.ChoiceField(label='Ruolo', choices=ROLE_CHOICES)


class StatusForm(forms.Form):
    membership = forms.IntegerField(min_value=1, widget=forms.HiddenInput)
    confirmed = forms.BooleanField(required=True)
