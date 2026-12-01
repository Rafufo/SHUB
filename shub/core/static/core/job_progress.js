(() => {
  const active = '[data-job-state="queued"], [data-job-state="running"], [data-job-state="sending"]';
  const submitted = new Map();
  let timer;
  let checking = false;
  let failures = 0;
  let stopped = false;

  document.addEventListener('submit', event => {
    const form = event.target;
    if (submitted.has(form)) {
      event.preventDefault();
      return;
    }
    const button = event.submitter;
    const message = button?.dataset.waitLabel || form.dataset.waitLabel;
    if (!message || event.defaultPrevented) return;

    const status = document.createElement('p');
    status.className = 'work-status is-active';
    status.setAttribute('role', 'status');
    form.after(status);
    status.textContent = message;
    form.setAttribute('aria-busy', 'true');
    button?.setAttribute('aria-disabled', 'true');
    submitted.set(form, {button, status});
  });

  function schedule(delay = 2500) {
    clearTimeout(timer);
    if (!stopped && !checking && !document.hidden && document.querySelector(active)) {
      timer = setTimeout(refresh, delay);
    }
  }

  function monitoringMessage(message) {
    for (const job of document.querySelectorAll(active)) {
      job.querySelector('[data-job-label]')?.classList.toggle('is-active', !stopped);
      const notice = job.querySelector('[data-job-notice]');
      if (notice && notice.textContent !== message) {
        notice.hidden = !message;
        notice.textContent = message;
      }
    }
  }

  async function refresh() {
    if (checking || stopped || document.hidden) return;
    checking = true;
    try {
      const response = await fetch(window.location.href, {
        cache: 'no-store',
        headers: {Accept: 'text/html'},
        signal: AbortSignal.timeout(12000),
      });
      if ([401, 403, 404].includes(response.status) || response.redirected) {
        stopped = true;
        monitoringMessage('Aggiornamento interrotto. Ricarica la pagina per verificare l’accesso e lo stato.');
        return;
      }
      if (!response.ok) throw new Error('Aggiornamento indisponibile');
      const fresh = new DOMParser().parseFromString(await response.text(), 'text/html');
      const jobs = Array.from(document.querySelectorAll(active));
      if (jobs.some(job => !fresh.getElementById(job.id)?.hasAttribute('data-job-state'))) {
        stopped = true;
        monitoringMessage('Stato del lavoro non disponibile. Ricarica la pagina per verificarlo.');
        return;
      }
      let changed = false;
      for (const job of jobs) {
        const updated = fresh.getElementById(job.id);
        if (job.dataset.jobState === updated.dataset.jobState) continue;
        const restoreFocus = job.contains(document.activeElement);
        // Keep the live region in the document so state changes can be announced.
        const live = job.querySelector('[data-job-label]');
        const nextLabel = updated.querySelector('[data-job-label]');
        if (live?.parentNode === job && nextLabel?.parentNode === updated) {
          for (const child of Array.from(job.childNodes)) {
            if (child !== live) child.remove();
          }
          const children = Array.from(updated.childNodes);
          const index = children.indexOf(nextLabel);
          live.before(...children.slice(0, index));
          live.after(...children.slice(index + 1));
          live.className = nextLabel.className;
          live.textContent = nextLabel.textContent;
        } else {
          job.replaceChildren(...updated.childNodes);
        }
        job.dataset.jobState = updated.dataset.jobState;
        document.dispatchEvent(new CustomEvent('shub:job-updated', {detail: job}));
        if (restoreFocus) job.focus({preventScroll: true});
        changed = true;
      }
      if (changed) {
        for (const summary of document.querySelectorAll('[data-job-summary]')) {
          const updated = fresh.getElementById(summary.id);
          if (updated && !summary.contains(document.activeElement)) {
            summary.replaceChildren(...updated.childNodes);
          }
        }
      }
      failures = 0;
      monitoringMessage('');
    } catch {
      failures += 1;
      monitoringMessage('Aggiornamento in pausa per un problema di connessione. Nuovo tentativo tra poco.');
    } finally {
      checking = false;
      schedule(failures ? Math.min(failures * 5000, 15000) : 2500);
    }
  }

  document.addEventListener('visibilitychange', () => schedule(500));
  window.addEventListener('pageshow', event => {
    if (!event.persisted) return;
    for (const [form, {button, status}] of submitted) {
      form.removeAttribute('aria-busy');
      button?.removeAttribute('aria-disabled');
      status.remove();
    }
    submitted.clear();
    stopped = false;
    monitoringMessage('');
    schedule(500);
  });
  schedule();
})();
