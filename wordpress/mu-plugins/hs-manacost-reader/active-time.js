// Loaded only after a private Reader response allows time reporting.
let stop;
export function track({ csrfToken, profile }) {
  if (!csrfToken || !profile?.id) return;
  stop?.();
  const controller = new AbortController();
  const options = { signal: controller.signal, passive: true };
  const foreground = () => !document.hidden && document.hasFocus() && !document.prerendering;
  const paused = () => /(?:^|; *)hs_reading_paused=1(?:;|$)/.test(document.cookie);
  let live = foreground() && !paused();
  let last = performance.now();
  let until = last + 60000;
  let elapsed = 0;
  let channel;
  try { channel = new BroadcastChannel('mc-reader-time'); } catch { /* Storage restricted. */ }

  function send() {
    const seconds = Math.min(30, Math.floor(elapsed / 1000));
    if (!seconds) return;
    elapsed -= seconds * 1000;
    fetch('/reader-api/v1/reading-history', {
      method: 'PUT', keepalive: true, cache: 'no-store', mode: 'same-origin', redirect: 'error',
      referrerPolicy: 'no-referrer', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-Reader-CSRF': csrfToken,
        'X-Reader-Profile': profile.id, 'X-Reader-Interests': 'time' },
      body: JSON.stringify({ seconds }),
    }).then(response => {
      if ([401, 403, 404, 409].includes(response.status)) dispose();
    }).catch(() => {});
  }

  function sample(leaving = false) {
    const now = performance.now();
    const allowed = !paused() && document.cookie.split('; ').includes('mc_reader_signed_in=1');
    // Ignore suspended timers and long gaps, including sleeping laptops.
    if (!allowed) elapsed = 0;
    else if (live && now - last <= 10000) elapsed += Math.max(0, Math.min(now, until) - last);
    last = now;
    live = allowed && !leaving && foreground();
    if (elapsed >= 30000 || now >= until || !live) send();
  }
  function interact(event) {
    if (!event.isTrusted || !foreground()) return;
    const now = performance.now();
    if (now >= until || !live) sample();
    until = now + 60000;
  }
  function visibility() {
    sample();
    if (live) until = last + 60000;
  }
  function reset() {
    elapsed = 0;
    last = performance.now();
    live = false;
  }
  function dispose() {
    clearInterval(timer);
    controller.abort();
    channel?.close();
  }
  const timer = setInterval(sample, 5000);
  stop = dispose;
  for (const type of ['pointerdown', 'keydown', 'wheel', 'touchmove']) {
    document.addEventListener(type, interact, options);
  }
  document.addEventListener('visibilitychange', visibility, options);
  window.addEventListener('focus', visibility, options);
  window.addEventListener('blur', () => sample(true), options);
  window.addEventListener('pagehide', () => sample(true), options);
  window.addEventListener('pageshow', visibility, options);
  window.addEventListener('mc-time-reset', event => {
    channel?.postMessage(event.detail ? 'stop' : 'reset');
    if (event.detail) dispose();
    else reset();
  }, options);
  channel?.addEventListener('message', event => event.data === 'stop' ? dispose() : reset(), options);
}
