(() => {
  const org = document.getElementById('sidebar')?.dataset.documentOrg;
  if (!org) return;
  const scope = '/api/organizations/' + org + '/';
  const token = document.cookie.split('; ').find(item => item.startsWith('csrftoken='))?.slice(10) || '';
  const api = async (url, data) => {
    const options = data ? {method:'POST',body:data,headers:{'X-CSRFToken':token}} : {cache:'no-store'};
    const response = await fetch(url,options);
    const result = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(result.error || 'La lettura PDF non è disponibile.');
    return result;
  };
  const node = (name, text) => {
    const element = document.createElement(name);
    if (text) element.textContent = text;
    return element;
  };
  const urlFor = version => scope + 'lettura-pdf/' + encodeURIComponent(version) + '/';
  const enhanced = new WeakSet();

  function enable(form) {
    if (enhanced.has(form)) return;
    enhanced.add(form);
    const controls = Array.from(form.querySelectorAll('[data-document-profile]'));
    const file = controls.find(control => control.type === 'file');
    const stored = controls.find(control => control !== file);
    const profile = controls[0].dataset.documentProfile;
    const displayOnly = form.hasAttribute('data-document-reading-only');
    const readingId = form.querySelector('[data-document-reading-id]');
    const confirm = form.querySelector('[data-document-confirm]');
    const reuse = form.hasAttribute('data-document-reuse');
    const destinations = form.dataset.documentTargets
      ? Array.from(document.querySelectorAll(form.dataset.documentTargets))
      : [form];
    const box = node('div');
    box.className = 'document-reading-preview';
    const action = node('button', displayOnly ? 'Aggiorna lettura PDF' : 'Leggi PDF');
    action.type = 'button';
    action.className = 'secondary';
    const status = node('p');
    status.className = 'work-status';
    status.setAttribute('role','status');
    const info = node('div');
    box.append(action,status,info);
    const anchor = (file || stored).closest('label, .field, div');
    if (anchor && form.contains(anchor)) anchor.after(box);
    else form.append(box);
    let sequence = 0;
    let lastVersion = '';
    let lastFile = null;

    function setBusy(busy) {
      action.disabled = busy;
      status.classList.toggle('is-active', busy);
      if (busy) info.setAttribute('aria-busy', 'true');
      else info.removeAttribute('aria-busy');
    }

    function show(job, run) {
      info.replaceChildren();
      const details = node('a','Apri la lettura e il testo del PDF');
      details.href = '/organizations/' + org + '/lettura-pdf/' + job.version + '/';
      info.append(details);
      const entries = Object.entries(job.fields);
      if (entries.length) {
        const list = node('ul');
        for (const [,field] of entries) {
          list.append(node('li',`${field.label} · ${field.display || field.value} · pag. ${field.page}`));
        }
        info.append(list);
      }
      if (job.rows.length) {
        const table = node('table');
        const head = table.createTHead().insertRow();
        const columns = Object.entries(job.columns || {});
        const personnelForm = profile === 'payroll' && document.getElementById('staff-line');
        for (const [,label] of columns) head.append(node('th',label));
        head.append(node('th','Pagina del PDF'));
        if (personnelForm) head.append(node('th','Compilazione'));
        const body = table.createTBody();
        for (const row of job.rows) {
          const line = body.insertRow();
          for (const [key] of columns) line.append(node('td',row[key] || '—'));
          line.append(node('td',String(row.page)));
          if (personnelForm) {
            const fill = node('button','Apri scheda');
            fill.type = 'button';
            fill.onclick = () => {
              if (run !== sequence) return;
              for (const [key] of columns) personnelForm.elements.namedItem(key).value = row[key] || '';
              personnelForm.elements.namedItem('area').value = form.elements.namedItem('area').value;
              personnelForm.elements.namedItem('line_reading_id').value = job.id;
              personnelForm.closest('details').open = true;
              personnelForm.elements.namedItem('name').focus();
            };
            line.insertCell().append(fill);
          }
        }
        const wrapper = node('div');
        wrapper.className = 'table-wrap';
        wrapper.append(table);
        info.append(wrapper);
      }
      for (const warning of job.warnings) info.append(node('p',warning));
      if (job.status !== 'ready') return;
      if (job.missing.length) info.append(node('p','Da completare: ' + job.missing.join(', ') + '.'));
      if (readingId && confirm) {
        const complete = job.rows.filter(row => Object.keys(job.columns).every(key => key in row)).length;
        if (complete) {
          readingId.value = job.id;
          confirm.hidden = false;
          confirm.disabled = false;
          info.append(node('p',`${complete} righe pronte. Confrontale con il PDF prima dell’importazione.`));
        } else info.append(node('p','Nessuna riga completa da importare.'));
        return;
      }
      const targets = new Map();
      for (const [key,field] of entries) {
        for (const destination of destinations) {
          const input = destination.elements.namedItem(key)
            || Array.from(destination.elements).find(control => control.name.endsWith('-'+key));
          const textInput = (input instanceof HTMLInputElement || input instanceof HTMLTextAreaElement)
            && !input.readOnly && !['hidden','checkbox','radio','file'].includes(input.type);
          const validChoice = input instanceof HTMLSelectElement && input.hasAttribute('data-document-choice')
            && Array.from(input.options).some(option => option.value === field.value && !option.disabled);
          if ((textInput || validChoice) && !input.disabled) targets.set(input,field.value);
        }
      }
      if (profile !== 'purchase' && !targets.size && !file?.dataset.documentEvidence) return;
      if (profile !== 'purchase' && file?.files[0] && !form.hasAttribute('data-document-review')) {
        for (const [input,value] of targets) {
          if (!input.value || input.value === input.defaultValue) input.value = value;
        }
        if (targets.size) status.textContent = 'Proposta riportata nel modulo. Controlla i campi prima di salvare.';
      }
      const apply = node('button','Compila con i dati letti');
      apply.type = 'button';
      apply.onclick = () => {
        if (run !== sequence) return;
        if (profile === 'purchase') {
          form.dispatchEvent(new CustomEvent('shub:document-reading',{bubbles:true,detail:job}));
        } else {
          for (const [input,value] of targets) input.value = value;
          if (file?.dataset.documentEvidence) {
            const input = form.elements.namedItem(file.dataset.documentEvidence);
            if (input instanceof HTMLSelectElement) {
              if (!Array.from(input.options).some(option => option.value === job.version)) {
                input.add(new Option(job.name,job.version));
              }
              input.value = job.version;
              file.value = '';
            }
          }
        }
        status.textContent = 'Campi riportati nel modulo. Controllali prima del salvataggio.';
        if (form.dataset.documentTargets) targets.keys().next().value?.focus();
      };
      info.append(apply);
    }

    function resetConfirmation() {
      if (readingId && confirm) {
        readingId.value = '';
        confirm.hidden = true;
        confirm.disabled = true;
      }
    }

    async function read(retry = false) {
      const selected = file?.files[0];
      const existing = stored?.value;
      const run = ++sequence;
      resetConfirmation();
      info.replaceChildren();
      if ((!selected && !existing && !lastVersion) || (selected && !/\.pdf$/i.test(selected.name))) {
        status.textContent = 'Seleziona un PDF o una versione PDF già archiviata.';
        return;
      }
      status.textContent = 'Acquisizione del PDF…';
      setBusy(true);
      try {
        let version = existing || lastVersion;
        if (selected) {
          if (selected === lastFile && lastVersion) {
            version = lastVersion;
          } else {
            const data = new FormData();
            data.append('file',selected);
            data.append('reading_profile',profile);
            const uploaded = await api(scope+'documents/',data);
            version = uploaded.version.id;
            if (run !== sequence) return;
            lastFile = selected;
          }
        }
        lastVersion = version;
        const params = new URLSearchParams({profile});
        const data = new FormData();
        data.append('profile',profile);
        if (retry) data.append('retry','1');
        let job = await api(urlFor(version),data);
        if (displayOnly && run === sequence) {
          window.location.reload();
          return;
        }
        for (let count = 0; ['queued','running'].includes(job.status); count += 1) {
          if (run !== sequence) return;
          const message = job.status === 'queued' ? 'Lettura del PDF in coda…' : 'Lettura del PDF in corso…';
          if (status.textContent !== message) status.textContent = message;
          await new Promise(resolve => setTimeout(resolve,count < 20 ? 2000 : 5000));
          if (run !== sequence) return;
          job = await api(urlFor(version)+'?'+params);
        }
        if (run !== sequence) return;
        status.textContent = job.error || (job.status === 'ready' ? 'Dati letti dal PDF.' : 'Lettura in corso. Apri il risultato per seguirla.');
        show(job,run);
      } catch (error) {
        if (run === sequence) status.textContent = error.message;
      } finally {
        if (run === sequence) setBusy(false);
      }
    }

    action.addEventListener('click',() => read(true));
    file?.addEventListener('change',() => {
      sequence += 1;
      resetConfirmation();
      lastFile = null;
      lastVersion = '';
      setBusy(false);
      status.textContent = '';
      info.replaceChildren();
      if (reuse && stored && file.files.length) stored.value = '';
      if (/\.pdf$/i.test(file.files[0]?.name || '')) read();
    });
    if (stored?.tagName === 'SELECT') stored.addEventListener('change',() => {
      sequence += 1;
      resetConfirmation();
      setBusy(false);
      status.textContent = '';
      info.replaceChildren();
      if (reuse) {
        if (file) file.value = '';
        lastFile = null;
        lastVersion = '';
        if (stored.value) read();
      }
    });
  }

  function enableReadings(root) {
    for (const form of root.querySelectorAll('form')) {
      if (form.querySelector('[data-document-profile]')) enable(form);
    }
  }
  enableReadings(document);
  document.addEventListener('shub:job-updated', event => enableReadings(event.detail));
})();
