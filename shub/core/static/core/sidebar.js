(() => {
  const sidebar = document.getElementById('sidebar');
  const toggle = document.querySelector('.sidebar-toggle');
  const backdrop = document.querySelector('.sidebar-backdrop');
  const shell = document.querySelector('.shell');
  const compact = window.matchMedia('(max-width: 860px)');

  function setOpen(open, returnFocus = false) {
    document.body.classList.toggle('sidebar-open', open);
    toggle.setAttribute('aria-expanded', String(open));
    toggle.setAttribute('aria-label', open ? 'Chiudi menu' : 'Apri menu');
    backdrop.hidden = !open;
    if (shell) shell.inert = open;
    if (open) {
      const current = sidebar.querySelector('[aria-current="location"], [aria-current="page"]');
      const group = current?.closest('details');
      if (group) group.open = true;
      (current || sidebar.querySelector('.brand')).focus();
    }
    if (returnFocus) toggle.focus();
  }

  toggle.addEventListener('click', () => setOpen(backdrop.hidden, !backdrop.hidden));
  backdrop.addEventListener('click', () => setOpen(false, true));
  compact.addEventListener('change', () => setOpen(false));
  document.addEventListener('keydown', event => {
    if (backdrop.hidden) return;
    if (event.key === 'Escape') {
      setOpen(false, true);
    }
    if (event.key === 'Tab') {
      const visible = [toggle, ...sidebar.querySelectorAll('a[href], button, summary')]
        .filter(control => control.getClientRects().length && !control.disabled &&
          (control.tagName === 'SUMMARY' || !control.closest('details:not([open])')));
      const next = event.shiftKey ? visible[0] : visible.at(-1);
      if (document.activeElement === next) {
        event.preventDefault();
        (event.shiftKey ? visible.at(-1) : visible[0]).focus();
      }
    }
  });

  const sectionLinks = [...sidebar.querySelectorAll('[data-section-link]')];
  function showCurrentSection() {
    for (const link of sectionLinks) {
      const current = link.pathname === location.pathname && link.hash === location.hash;
      if (current) {
        link.setAttribute('aria-current', 'location');
        link.closest('details').open = true;
        const section = document.getElementById(link.hash.slice(1));
        const details = section?.querySelector('[data-open-for-section]');
        if (details) details.open = true;
      } else {
        link.removeAttribute('aria-current');
      }
    }
  }
  window.addEventListener('hashchange', showCurrentSection);
  showCurrentSection();

  sidebar.addEventListener('click', event => {
    const link = event.target.closest('a[href], button');
    if (!link || !compact.matches || backdrop.hidden) return;
    setOpen(false);
    const isSection = link.matches('[data-section-link]') && link.pathname === location.pathname;
    if (isSection) {
      const section = document.getElementById(link.hash.slice(1));
      if (section) {
        section.setAttribute('tabindex', '-1');
        section.focus({preventScroll: true});
      }
    } else if (link.tagName === 'BUTTON') {
      toggle.focus();
    }
  });
})();
