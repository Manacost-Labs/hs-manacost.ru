(() => {
  'use strict';
  // Keys never change. «thanks» was a thin heart before the pictures of 2026-12-28.
  const kinds = Object.freeze([['like', 'Нравится'], ['thanks', 'Обожаю'], ['fire', 'Огонь'], ['laugh', 'Смешно'], ['wow', 'Ого'], ['sad', 'Грустно'],
    ['angry', 'Злит'], ['dislike', 'Не нравится']]);
  const labels = new Map(kinds);
  /** The service may be older or newer than the page: fewer kinds are fine, unknown ones are not shown. */
  const valid = reactions => Array.isArray(reactions) && reactions.length >= 3 && reactions[0]?.kind === 'like'
    && new Set(reactions.map(value => value?.kind)).size === reactions.length
    && reactions.every(value => typeof value?.kind === 'string' && Number.isSafeInteger(value.count) && value.count >= 0 && typeof value.selected === 'boolean')
    && reactions.filter(value => value.selected).length <= 1;
  /** One vote: the next kind replaces the previous one, null takes it back. */
  const change = (reactions, next) => reactions.map(value => value.kind === next
    ? { ...value, selected: true, count: value.count + Number(!value.selected) }
    : value.selected ? { ...value, selected: false, count: Math.max(0, value.count - 1) } : { ...value });
  const chosen = reactions => reactions.find(value => value.selected)?.kind ?? null;
  const short = count => count < 1000 ? String(count || '') : `${(count < 10000 ? Math.floor(count / 100) / 10 : Math.floor(count / 1000)).toLocaleString('ru')}К`;
  /** Patched in place: transitions and keyboard focus survive new counts. */
  function paint(button, value) {
    button.setAttribute('aria-pressed', String(value.selected));
    button.setAttribute('aria-label', `${labels.get(value.kind)}: ${value.count}`);
    button.lastElementChild.textContent = short(value.count);
  }
  function pop(button) {
    if (matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    button?.firstElementChild.animate([{ transform: 'none' }, { transform: 'translateY(-5px) scale(1.4) rotate(-14deg)' }, { transform: 'none' }],
      { duration: 420, easing: 'cubic-bezier(.3,1.6,.5,1)' });
  }
  window.hsManacostReaderReactions = Object.freeze({ kinds, valid, change, chosen, paint, pop });

  // The row at the end of an article. Guests may react too.
  const root = document.querySelector('[data-article-reactions]');
  const postId = Number(root?.dataset.postId);
  if (!root || !Number.isSafeInteger(postId) || postId < 1) return;
  const problem = root.querySelector('[data-article-reactions-problem]');
  const buttons = new Map([...root.querySelectorAll('button[data-kind]')].map(button => [button.dataset.kind, button]));
  const path = `/reader-api/v1/threads/${postId}/reactions`;
  let shown = kinds.map(([kind]) => ({ kind, count: 0, selected: false })); // what the reader sees
  let known = null; // what the service has said
  let loading = null, busy = false, wanted = null;
  const draw = next => {
    shown = next;
    for (const [kind, button] of buttons) paint(button, next.find(value => value.kind === kind) ?? { kind, count: 0, selected: false });
  };
  async function ask(options = {}) {
    const response = await fetch(path, { credentials: 'same-origin', cache: 'no-store', signal: AbortSignal.timeout(8000), ...options });
    const data = response.ok ? await response.json() : null;
    if (!valid(data?.reactions)) throw Object.assign(new Error('reactions'), { status: response.status });
    return data.reactions;
  }
  const load = () => loading ??= ask({ headers: { Accept: 'application/json' } })
    .then(reactions => { known = reactions; if (!busy) draw(reactions); }).finally(() => { loading = null; });
  async function put(reaction, again = false) {
    const session = await window.hsManacostReaderBootstrap(again).catch(() => null);
    try {
      return await ask({ method: 'PUT', body: JSON.stringify({ reaction }),
        headers: { 'Content-Type': 'application/json', 'X-Reader-Reaction': '1', 'X-Reader-CSRF': session?.data?.csrfToken ?? '' } });
    } catch (error) {
      // The session has ended or appeared since the page was opened.
      if (again || ![401, 403].includes(error.status)) throw error;
      return put(reaction, true);
    }
  }
  /** A press shows at once. While the service works on one, only the last of the next ones is kept. */
  async function press(kind) {
    wanted = (busy ? wanted : chosen(shown)) === kind ? null : kind;
    draw(change(known ?? shown.map(value => ({ ...value, selected: false, count: 0 })), wanted));
    if (wanted) pop(buttons.get(kind));
    problem.hidden = true;
    if (busy) return;
    busy = true;
    try {
      if (!known) { await load(); draw(change(known, wanted)); }
      while (wanted !== chosen(known)) {
        const asked = wanted;
        known = await put(asked);
        if (wanted === asked) break;
      }
    } catch (error) {
      problem.textContent = error.status === 429 ? 'Слишком много реакций. Подождите немного.' : 'Не удалось сохранить реакцию. Попробуйте ещё раз.';
      problem.hidden = false;
    } finally { busy = false; draw(known ?? change(shown, null)); }
  }
  for (const [kind, button] of buttons) button.addEventListener('click', () => { void press(kind); });
  const start = () => { void load().catch(() => {}); };
  if ('IntersectionObserver' in window) {
    const observer = new IntersectionObserver(entries => {
      if (entries.some(entry => entry.isIntersecting)) { observer.disconnect(); start(); }
    }, { rootMargin: '640px 0px' });
    observer.observe(root);
  } else start();
  addEventListener('pageshow', event => { if (event.persisted) start(); });
})();
