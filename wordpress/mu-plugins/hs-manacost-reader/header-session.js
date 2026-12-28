(() => {
  'use strict';
  // Guests skip /me. The hint alone never grants access.
  const hint = 'mc_reader_signed_in';
  // The public number of the signed-in reader, for this tab: somebody else's profile then opens without waiting for /me.
  const remember = number => {
    try { sessionStorage[number > 0 ? 'setItem' : 'removeItem']('mc_reader_number', number); } catch { /* No storage. */ }
  };
  const setHint = on => {
    if (!on) remember();
    document.cookie = `${hint}=${on ? '1; Max-Age=2592000' : '; Max-Age=0'}; Path=/; SameSite=Lax; Secure`;
  };
  window.hsManacostReaderHint = setHint;
  const hinted = document.cookie.split('; ').includes(`${hint}=1`);

  const decorate = data => {
    if (data?.canDownloadCards === true && document.getElementById('hs-card-library')) {
      window.hsCardDownloads = true;
      document.dispatchEvent(new Event('hscl:downloads'));
    }
    const name = typeof data?.user?.displayName === 'string' ? data.user.displayName.trim().slice(0, 40) : '';
    if (!name) return;
    for (const link of document.querySelectorAll('a[data-mc-reader-entry]')) {
      const label = document.createElement('span');
      label.className = 'mc-reader-entry__name';
      label.textContent = name;
      const plain = document.createElement('span');
      plain.className = 'mc-reader-entry__label';
      plain.textContent = 'Кабинет';
      link.replaceChildren(label, plain);
      link.title = `Личный кабинет: ${name}`;
      link.setAttribute('aria-label', `Личный кабинет: ${name}`);
      link.closest('li')?.classList.add('mc-reader-entry--signed-in');
    }
  };

  const run = () => {
    const shared = typeof window.hsManacostReaderBootstrap === 'function';
    if (!shared && !hinted) return;
    const probe = shared
      ? window.hsManacostReaderBootstrap()
      : fetch('/reader-api/v1/me', { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' },
        signal: AbortSignal.timeout(5000) })
        .then(async response => ({ response, data: response.ok ? await response.json() : null }));
    probe.then(({ response, data }) => {
      if (response.status === 401) setHint(false);
      else if (response.ok) { setHint(true); remember(data?.profile?.number); decorate(data); }
    }).catch(() => {});
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', run, { once: true });
  else run();

  window.addEventListener('pageshow', event => {
    if (event.persisted && document.getElementById('hs-card-library')) run();
  });

  let warmed = 0;
  const warm = ({ target }) => {
    const link = target instanceof Element && target.closest('a[href]');
    if (!link || link.origin !== location.origin || link.pathname !== '/account/' || /^\/account\//.test(location.pathname)
      || !document.cookie.split('; ').includes(`${hint}=1`) || Date.now() - warmed < 4000) return;
    warmed = Date.now();
    fetch('/reader-api/v1/me', { credentials: 'same-origin', cache: 'no-store', keepalive: true }).catch(() => {});
  };
  for (const type of ['pointerover', 'pointerdown', 'focusin']) document.addEventListener(type, warm, { passive: true });
})();
