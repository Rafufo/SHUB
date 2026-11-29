const invitationLink = document.getElementById('invitation-link');
const copyInvitation = document.getElementById('copy-invitation');
const invitationStatus = document.getElementById('invitation-copy-status');

invitationLink.addEventListener('focus', () => invitationLink.select());
copyInvitation.addEventListener('click', async () => {
  try {
    await navigator.clipboard.writeText(invitationLink.value);
    invitationStatus.textContent = 'Link copiato.';
  } catch {
    invitationLink.focus();
    invitationLink.select();
    invitationStatus.textContent = 'Link selezionato. Usa il comando Copia del browser.';
  }
});
