(() => {
  const form = document.getElementById('mail-autoconfig-form');
  if (!form) return;

  const address = form.elements.namedItem('email');
  const password = form.elements.namedItem('password');
  const passwordGroup = document.getElementById('mail-autoconfig-password');
  const status = document.getElementById('mail-provider-status');
  const help = document.getElementById('mail-provider-help');
  const connect = form.querySelector('button');
  const section = form.closest('details');
  let pending;

  function reset() {
    pending?.abort();
    status.textContent = '';
    status.classList.remove('is-active');
    password.labels[0].textContent = 'Password della casella';
    passwordGroup.hidden = false;
    password.disabled = false;
    connect.disabled = false;
    help.hidden = true;
  }

  async function lookup() {
    reset();
    const email = address.value.trim();
    if (!email || !address.validity.valid) return;
    const domain = email.slice(email.lastIndexOf('@') + 1);
    if (!domain.includes('.')) return;
    const request = new AbortController();
    pending = request;
    status.textContent = 'Cerco le impostazioni del gestore…';
    status.classList.add('work-status', 'is-active');
    try {
      const params = new URLSearchParams({domain});
      const response = await fetch(form.dataset.lookup+'?'+params,{signal:request.signal});
      if (!response.ok) throw new Error();
      const result = await response.json();
      if (request.signal.aborted) return;
      if (!result.found) {
        status.textContent = email.toLowerCase() === form.dataset.currentEmail.toLowerCase()
          ? 'SHUB userà le impostazioni già salvate per questa casella.'
          : 'Per questo indirizzo apri «Configurazione manuale».';
        return;
      }
      if (result.help_url) {
        help.href = result.help_url;
        help.hidden = false;
      }
      if (result.authentication === 'oauth2') {
        status.textContent = result.provider+' richiede l’accesso tramite il gestore. Il collegamento è ancora da integrare.';
        connect.disabled = true;
        password.disabled = true;
        passwordGroup.hidden = true;
      } else {
        status.textContent = 'Impostazioni trovate per '+result.provider+'.';
        if (result.authentication === 'app_password') password.labels[0].textContent = 'Password per le app';
      }
    } catch {
      if (!request.signal.aborted) status.textContent = 'Completa il collegamento per riprovare la ricerca.';
    } finally {
      if (pending === request) status.classList.remove('is-active');
    }
  }

  address.addEventListener('input',reset);
  address.addEventListener('change',lookup);
  section.addEventListener('toggle',() => { if (section.open) lookup(); });
  if (section.open) lookup();
})();
