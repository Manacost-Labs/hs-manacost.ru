(() => {
  'use strict';
  const root = document.querySelector('[data-mc-comments]');
  const defaultAvatar = /^\/wp-content\/mu-plugins\/hs-manacost-reader\/default-avatar\.webp\?ver=[a-f0-9]{12}$/i.test(root?.dataset.defaultAvatarUrl || '') ? root.dataset.defaultAvatarUrl : null;
  const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
  if (!root || !/^[1-9][0-9]*$/.test(root.dataset.postId || '')) return;
  const postId = Number(root.dataset.postId);
  if (!Number.isSafeInteger(postId)) return;
  const endpoint = `/reader-api/v1/threads/${postId}/comments`;
  // The theme prints comments after related posts; readers rarely get that far.
  const related = [...document.querySelectorAll('.td_block_related_posts')].find(node => node.parentElement?.contains(root) && node.compareDocumentPosition(root) & 4);
  if (related) { related.before(root); if (location.hash === '#reader-comments') root.scrollIntoView(); }
  const $ = selector => root.querySelector(selector);
  const total = $('[data-comments-total]'), draftKey = 'hs-reader-comment-draft';
  const classes = new Set('death-knight demon-hunter druid hunter mage paladin priest rogue shaman warlock warrior'.split(' '));
  const status = $('[data-comments-status]'), list = $('[data-comments-list]');
  const form = $('[data-comments-form]'), body = $('[data-comments-body]');
  const submit = $('[data-comments-submit]');
  const retry = $('[data-comments-retry]'), login = $('[data-comments-login]');
  const reply = $('[data-comments-reply]'), cancel = $('[data-comments-cancel]');
  const composerIdentity = $('[data-comments-me]'), count = $('[data-comments-count]');
  const profileNotice = $('[data-comments-profile-notice]'), refreshProfile = $('[data-comments-refresh-profile]');
  const [attachmentInput, attachmentPicker, attachmentPreview, attachmentImage, attachmentStatus, attachmentRemove] = ['input', 'picker', 'preview', 'image', 'status', 'remove'].map(name => $(`[data-comments-attachment-${name}]`));
  const attachmentTypes = new Set(['image/jpeg', 'image/png', 'image/webp']);
  const tooLargeText = 'Изображение больше 4 МБ. Выберите файл меньшего размера.';
  const byTime = (left, right) => left.createdAt - right.createdAt || left.id.localeCompare(right.id);
  const more = document.createElement('button');
  more.type = 'button'; more.textContent = 'Показать ещё'; more.hidden = true;
  more.className = 'mc-comments__more mc-ui-button mc-ui-button--secondary'; list.after(more);
  const reload = more.cloneNode(); reload.textContent = 'Загрузить снова'; status.after(reload);
  // Reused formatters.
  const [shortDate, yearDate] = [{}, { year: 'numeric' }].map(year => new Intl.DateTimeFormat('ru-RU', { day: 'numeric', month: 'short', ...year, hour: '2-digit', minute: '2-digit' }));
  const fullDate = new Intl.DateTimeFormat('ru-RU', { dateStyle: 'long', timeStyle: 'short' });
  const calm = matchMedia('(prefers-reduced-motion: reduce)');
  const requests = new Set();
  const stale = new Error('stale');
  let generation = 0, visible = true, me = null, subscriber = false, csrf = '', rows = [], cursor = null, threadLoaded = false, refreshBootstrap = false;
  let activationObserver = null, activated = false;
  let parentId = null, retryPayload = null, busy = false, commentingBlocked = false;
  let draftOwner = null, stagedAttachment = null, attachmentPreviewUrl = null, attachmentUploading = false;
  let reconcileTimer=0;const reconcileIds=new Set;
  let animateRows = false;
  const rendered = new Map(), blockedText = 'Вам запрещено комментировать. Черновик сохранён.';
  let lastFocus = null; // Chrome blurs disabled row buttons to <body>.
  const forgetFocus = e => { if (!list.contains(e.target)) lastFocus = null; };
  for (const event of ['focusin', 'pointerdown']) document.addEventListener(event, forgetFocus);
  // Quiet: announced only; the new row confirms visually.
  const say = (message, quiet = false) => { status.removeAttribute('data-loading'); status.classList.toggle('mc-comments__status--quiet', quiet); status.textContent = message; };
  const showLoading = () => { say('Загружаем комментарии…'); status.dataset.loading = 'true'; };
  const current = ticket => visible && ticket === generation;
  const release = (ticket, upload = false) => {
    if (!current(ticket)) return;
    if (upload) attachmentUploading = false; else busy = false;
    controls();
  };
  const community = window.hsManacostReaderCommunity?.create({
    root, request, write: () => write(), getMe: () => me, getRows: () => rows.filter(visibleRow),
    sessionKey: () => `${generation}:${csrf}`, expired, say, reload: () => loadComments(),
    updateReactions(id, reactions) {
      const item = rows.find(row => row.id === id);
      if (item) { item.reactions = reactions; community?.patchReactions(id); }
    },
    replaceComment(id, replacement) {
      const index = rows.findIndex(row => row.id === id);
      if (index >= 0) { rows[index] = { ...rows[index], ...replacement }; render(); }
    },
    setCommentingBlocked(blocked) {
      commentingBlocked = blocked === true; controls();
      if (commentingBlocked) say(blockedText);
    },
    setSubscriber(value) { if (subscriber !== value) { subscriber = value; renderComposer(); } },
    offerLogin: () => offerLogin('поставить реакцию'),
  });
  function offerLogin(goal) { login.hidden = false; say(`Войдите, чтобы ${goal}.`); login.querySelector('button, a')?.focus(); }
  function guestMode(on) { root.toggleAttribute('data-guest', on); form.noValidate = on; login.hidden = true; }
  // Guests write first; the draft survives the sign-in round trip in this tab.
  function saveDraft() {
    const text = body.value;
    try {
      if (text) sessionStorage.setItem(draftKey, JSON.stringify({ postId, body: text, parentId, owner: draftOwner, at: Date.now() }));
      else if (JSON.parse(sessionStorage.getItem(draftKey))?.postId === postId) sessionStorage.removeItem(draftKey);
    } catch { /* Login still works without a saved draft. */ }
  }
  function showSignIn() {
    login.hidden = false;
    say('Войдите, чтобы опубликовать комментарий.');
    login.querySelector('button, a')?.focus();
  }
  // One click: the Reader service issues per-visitor OAuth state, then the
  // browser posts it to HearthPulse, which sends the reader to the provider.
  const social = $('[data-comments-social]'), socialError = $('[data-comments-social-error]');
  let socialRequest = null;
  async function signIn(button) {
    const returnTo = social?.dataset.returnTo || '';
    if (socialRequest || !social || !/^\/[^/\\]/.test(returnTo)) return;
    const controller = new AbortController(); socialRequest = controller;
    social.inert = true; if (socialError) socialError.hidden = true;
    const timer = setTimeout(() => controller.abort(), 10000);
    try {
      const response = await fetch(`/reader-auth/email?returnTo=${encodeURIComponent(returnTo)}`, {
        method: 'POST', headers: { 'X-Reader-Email': '1' }, redirect: 'error', cache: 'no-store', signal: controller.signal,
      });
      const attempt = await response.json();
      if (socialRequest !== controller) return;
      if (!response.ok || !/^[a-f0-9]{64}$/.test(attempt?.intent || '')) throw new Error('attempt');
      const fields = { method: button.dataset.provider, consent: 'reader-30d' };
      for (const key of ['state', 'nonce', 'codeChallenge']) {
        if (!/^[A-Za-z0-9_-]{43}$/.test(attempt[key] || '')) throw new Error('attempt');
        fields[key] = attempt[key];
      }
      // A detached form: the buttons live inside the comment form.
      const post = document.createElement('form');
      post.method = 'post'; post.action = 'https://hearthpulse.net/identity/reader/social'; post.hidden = true;
      for (const [name, value] of Object.entries(fields)) {
        const input = document.createElement('input');
        input.type = 'hidden'; input.name = name; input.value = value; post.append(input);
      }
      document.body.append(post);
      saveDraft();
      post.submit();
    } catch {
      if (socialRequest !== controller) return;
      socialRequest = null; social.inert = false;
      if (socialError) socialError.hidden = false;
      button.focus();
    } finally { clearTimeout(timer); }
  }
  for (const button of social?.querySelectorAll('button[data-provider]') || []) {
    if (/^(?:telegram|discord|google|yandex)$/.test(button.dataset.provider)) button.addEventListener('click', () => { void signIn(button); });
  }
  // Back from the provider page restores this page from the cache: unlock it.
  addEventListener('pageshow', event => { if (event.persisted && social) { socialRequest = null; social.inert = false; } });
  function restoreDraft() {
    let draft = null;
    try { draft = JSON.parse(sessionStorage.getItem(draftKey)); } catch { return; }
    const fresh = Date.now() - draft?.at < 36e5;
    // A draft for another article waits for that article; stale drafts are dropped.
    // Text of an expired session waits for its author and never passes to another account.
    if ((draft?.postId === postId && (me || !draft.owner)) || !fresh) try { sessionStorage.removeItem(draftKey); } catch { /* Read-only storage. */ }
    if (draft?.postId !== postId || typeof draft.body !== 'string' || !fresh || body.value || (me && draft.owner && draft.owner !== me.id)) return;
    body.value = draft.body.slice(0, 1000); draftOwner = me ? null : draft.owner;
    if (uuid.test(draft.parentId || '')) {
      const parent = rows.find(item => item.id === draft.parentId && visibleRow(item));
      parentId = draft.parentId; reply.textContent = parent ? `Ответ для ${parent.author.name}` : 'Ответ на комментарий'; reply.hidden = cancel.hidden = false;
    }
    controls();
    if (me) { say('Вы вошли — текст на месте. Нажмите «Опубликовать».'); body.focus(); }
  }

  function controls() {
    const locked = busy || Boolean(retryPayload);
    body.disabled = locked;
    const attaching = locked || attachmentUploading;
    if (attachmentInput) attachmentInput.disabled = attaching;
    if (attachmentPicker) attachmentPicker.disabled = attaching;
    if (attachmentRemove) attachmentRemove.disabled = attaching || !stagedAttachment;
    submit.disabled = attaching || commentingBlocked;
    retry.disabled = busy || commentingBlocked || attachmentUploading;
    submit.hidden = Boolean(retryPayload); retry.hidden = !retryPayload;
    if (!locked) lastFocus = null; else if (list.contains(document.activeElement)) lastFocus = document.activeElement;
    root.querySelectorAll('[data-comment-action]').forEach(button => { button.disabled = locked; });
    cancel.disabled = locked;
    form.setAttribute('aria-busy', String(busy));
    if (refreshProfile && profileNotice) {
      refreshProfile.hidden = profileNotice.hidden = !hasOlderIdentity();
      refreshProfile.disabled = locked;
    }
    updateCount();
  }
  function updateCount() {
    if (!count) return;
    const length = Array.from(body.value).length;
    count.textContent = `${length} / 1000`;
    if (!me && length) login.hidden = false;
    count.dataset.state = length >= 1000 ? 'limit' : length >= 900 ? 'warn' : length ? 'typing' : 'empty';
  }
  function revokeAttachmentPreview() {
    if (attachmentPreviewUrl) URL.revokeObjectURL(attachmentPreviewUrl);
    attachmentPreviewUrl = null;
  }
  function clearAttachment() {
    revokeAttachmentPreview(); stagedAttachment = null;
    if (attachmentInput) attachmentInput.value = '';
    if (attachmentImage) attachmentImage.removeAttribute('src');
    if (attachmentStatus) attachmentStatus.textContent = '';
    if (attachmentPreview) attachmentPreview.hidden = true;
  }
  function clearDraft() {
    body.value = ''; clearAttachment(); parentId = draftOwner = null; retryPayload = null;
    reply.textContent = ''; reply.hidden = cancel.hidden = true; controls();
  }
  function reconcileLater(id, ticket) {
    reconcileIds.add(id); clearTimeout(reconcileTimer);
    reconcileTimer = setTimeout(() => {
      reconcileTimer = 0;
      if (current(ticket) && threadLoaded) void loadComments(false, new Set(reconcileIds));
    }, 1000);
  }
  function clearReconcile() {
    clearTimeout(reconcileTimer); reconcileTimer = 0; reconcileIds.clear();
  }
  function resetPrivate() {
    me = null; subscriber = false; csrf = ''; busy = false; attachmentUploading = false; commentingBlocked = false; community?.reset(); clearDraft();
    composerIdentity?.replaceChildren();
    form.hidden = false; guestMode(true);
    rows = rows.filter(item => item.status !== 'pending'); render();
  }
  function invalidate() {
    generation++;
    clearReconcile();
    for (const controller of requests) controller.abort();
    requests.clear();
  }
  function expired() {
    const text = body.value, parent = parentId, answer = reply.textContent, owner = me?.id || null, picture = stagedAttachment || attachmentUploading;
    invalidate(); resetPrivate();
    if (text) {
      body.value = text; parentId = parent; draftOwner = owner;
      reply.textContent = answer; reply.hidden = cancel.hidden = !parent; controls(); saveDraft();
    }
    const message = `Сессия завершена. Войдите снова${text ? `: текст комментария сохранён${picture ? ', картинку прикрепите снова' : ''}` : ''}.`;
    login.hidden = false; say(message);
    // The loaded thread clears the status line; the reader still has to see why the form changed.
    if (visible) void loadComments().then(loaded => { if (loaded) say(message); });
  }

  // Generation-bound responses; 401 ends the session.
  async function request(url, options = {}, wait = 7000) {
    const ticket = generation, controller = new AbortController();
    requests.add(controller);
    const deadline = setTimeout(() => controller.abort(), wait);
    try {
      const response = await fetch(url, { ...options, credentials: 'same-origin', cache: 'no-store', signal: controller.signal });
      const text = await response.text();
      if (!current(ticket)) throw stale;
      if (response.status === 401) { expired(); throw stale; }
      if (text.length > 524288) throw new Error('response_too_large');
      let data = null;
      try { data = text ? JSON.parse(text) : null; } catch { /* Callers validate their exact success DTO. */ }
      return { response, data };
    } catch (error) {
      if (!current(ticket)) throw stale;
      throw error;
    } finally {
      clearTimeout(deadline); requests.delete(controller);
    }
  }
  const write = () => ({ 'Content-Type': 'application/json', 'X-Reader-CSRF': csrf });
  const sendJson = (url, method, value) => request(url, { method, headers: write(), body: JSON.stringify(value) });
  function validAuthor(author, pending) {
    if (!author || !uuid.test(author.id) || typeof author.name !== 'string' || author.name.length > 160
      || (author.administrator !== undefined && typeof author.administrator !== 'boolean')) return false;
    const platformFlags = (author.hasTwitch === undefined && author.hasYoutube === undefined)
      || (typeof author.hasTwitch === 'boolean' && typeof author.hasYoutube === 'boolean');
    return pending ? author.profileUrl === null && author.avatarUrl === null && author.paidSubscriber === false && platformFlags
      : (author.profileUrl === `/account/?reader=${author.id}`
        || (Number.isSafeInteger(author.number) && author.number > 0 && author.profileUrl === `/user/${author.number}/`))
        && typeof author.paidSubscriber === 'boolean' && platformFlags;
  }
  const side = value => Number.isSafeInteger(value) && value >= 1 && value <= 1600;
  const validImage = value => value && uuid.test(value.id) && side(value.width) && side(value.height);
  function validAttachment(attachment, commentId) {
    return (attachment === undefined || attachment === null) || (validImage(attachment)
      && attachment.url === `/reader-api/v1/comments/${commentId}/attachment`);
  }
  function valid(item) {
    if (!item || !uuid.test(item.id) || item.postId !== postId
      || (item.parentId !== null && !uuid.test(item.parentId))
      || !Number.isSafeInteger(item.version) || item.version < 1
      || !Number.isSafeInteger(item.createdAt) || item.createdAt < 0 || item.createdAt > 8640000000000000
      || !['published', 'deleted', 'pending'].includes(item.status)) return false;
    if (item.status === 'deleted') return item.body === null && item.author === null && (item.attachment === undefined || item.attachment === null);
    if (typeof item.body !== 'string' || Array.from(item.body).length > 1000 || !validAttachment(item.attachment, item.id)
      || !validAuthor(item.author, item.status === 'pending')) return false;
    return true;
  }
  function visibleRow(item) {
    return valid(item) && item.status !== 'deleted' && (item.status !== 'pending' || (me && item.author.id === me.id));
  }
  function showThreadStatus() {
    say(commentingBlocked ? blockedText : rows.some(visibleRow) ? '' : 'Пока нет комментариев.');
  }
  function avatar(author) {
    if (typeof author.avatarVersion === 'string' && /^[A-Za-z0-9_-]{32}$/.test(author.avatarVersion)
      && author.avatarUrl === `/reader-api/v1/readers/${author.id}/avatar?v=${author.avatarVersion}`) return author.avatarUrl;
    return defaultAvatar;
  }
  function element(tag, className, text) {
    const node = document.createElement(tag); if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  }
  function privateAvatar() {
    return typeof me?.avatarUrl === 'string' && /^\/reader-api\/v1\/profile\/avatar\?v=[A-Za-z0-9_-]{32}$/.test(me.avatarUrl) ? me.avatarUrl : null;
  }
  function hasOlderIdentity() {
    if (!me) return false;
    const own = rows.find(item => item.status === 'published' && item.author?.id === me.id)?.author;
    return Boolean(own && (own.name !== me.displayName || (own.avatarVersion || null) !== (privateAvatar()?.split('=')[1] || null)
      || own.hasTwitch !== (typeof me.twitchUrl === 'string') || own.hasYoutube !== (typeof me.youtubeUrl === 'string')));
  }
  function avatarNode(name, photo) {
    const placeholder = element('span', 'mc-comments__avatar mc-comments__avatar--placeholder', Array.from(name)[0] || 'М');
    placeholder.setAttribute('aria-hidden', 'true');
    if (!photo) return placeholder;
    const image = element('img', 'mc-comments__avatar'); image.src = photo; image.alt = ''; image.width = image.height = 40;
    image.decoding = 'async'; image.loading = 'lazy';
    image.addEventListener('error', () => image.replaceWith(placeholder), { once: true });
    return image;
  }
  // The look is keys from the site's own lists; anything else is not shown.
  const lookKey = value => typeof value === 'string' && /^[a-z]+(?:-[a-z]+)*$/.test(value) && value.length < 32 ? value : null;
  const subscriberNicks = ['golden', 'diamond', 'rainbow', 'arcane', 'void'];
  let titles = {}; try { titles = JSON.parse(root.dataset.titles || '{}'); } catch { /* No titles then. */ }
  function nameNode(person, name) {
    const node = element('span', 'mc-comments__name', name), nick = lookKey(person.nick);
    if (nick) node.dataset.nick = nick;
    return node;
  }
  function withTitle(text, person) {
    const title = lookKey(person.title);
    if (!title || !Object.hasOwn(titles, title)) return text;
    const both = element('div', 'mc-comments__who'); both.append(text, element('span', 'mc-comments__title', titles[title])); return both;
  }
  function faceNode(person, name, photo) {
    const face = element('span', 'mc-comments__face'), frame = lookKey(person.frame);
    face.append(avatarNode(name, photo));
    if (!frame) return face;
    const ring = element('img', 'mc-comments__frame'); ring.alt = ''; ring.width = ring.height = 220; ring.loading = 'lazy'; ring.decoding = 'async';
    // The digest of the drawings, as in profile-look.php: a test keeps them equal.
    ring.src = `/wp-content/mu-plugins/hs-manacost-reader/frames/${frame}-small-e795b047.webp`;
    face.classList.add('has-frame');
    ring.addEventListener('error', () => { ring.remove(); face.classList.remove('has-frame'); }, { once: true });
    face.append(ring); return face;
  }
  function renderComposer() {
    if (!composerIdentity || !me) return;
    const name = typeof me.displayName === 'string' ? me.displayName : 'Читатель';
    const text = element('div', 'mc-comments__identity-text');
    // Other readers see a subscriber's name style only while the subscription lasts; so does its owner here.
    text.append(nameNode(subscriber || !subscriberNicks.includes(me.nick) ? me : {}, name));
    if (typeof me.twitchUrl === 'string') text.append(authorBadge('twitch', 'Ваш Twitch'));
    if (typeof me.youtubeUrl === 'string') text.append(authorBadge('youtube', 'Ваш YouTube'));
    composerIdentity.replaceChildren(faceNode(me, name, privateAvatar() || defaultAvatar), withTitle(text, me));
  }
  function authorBadge(service, label) {
    const badge = element('span', `mc-comments__author-badge mc-comments__author-badge--${service}`);
    badge.setAttribute('role', 'img'); badge.setAttribute('aria-label', label); badge.title = label;
    const icon = $('[data-comments-' + service + '-icon]')?.content.firstElementChild;
    if (icon) badge.append(icon.cloneNode(true));
    return badge;
  }
  function commentNode(item) {
    const node = element('article', `mc-comments__comment${item.parentId ? ' mc-comments__reply' : ''}`);
    node.dataset.pending = String(item.status === 'pending'); node.dataset.commentId = item.id;
    const at = new Date(item.createdAt);
    const time = element('time', 'mc-comments__meta', (at.getFullYear() === new Date().getFullYear() ? shortDate : yearDate).format(at));
    time.dateTime = at.toISOString(); time.title = fullDate.format(at);
    if (item.status === 'pending') node.append(element('strong', 'mc-comments__pending', 'Ваш комментарий · На проверке'), time);
    else {
      const header = element('header', 'mc-comments__identity');
      const author = element('a', 'mc-comments__author'); author.href = item.author.profileUrl.replace(/^\/user\//, '/account/id');
      const face = faceNode(item.author, item.author.name, avatar(item.author)), favorite = item.author.favoriteClass;
      if (classes.has(favorite)) {
        const crest = element('img', 'mc-comments__crest'); crest.alt = ''; crest.width = crest.height = 22; crest.loading = 'lazy';
        crest.src = `/wp-content/mu-plugins/hs-manacost-reader/class-icons/small/${favorite.replace('-', '')}.webp`;
        crest.addEventListener('error', () => crest.remove(), { once: true }); face.append(crest);
      }
      author.append(face);
      const identityText = element('span', 'mc-comments__identity-text');
      identityText.append(nameNode(item.author, item.author.name));
      if (item.author.hasTwitch) identityText.append(authorBadge('twitch', 'Автор ведёт Twitch'));
      if (item.author.hasYoutube) identityText.append(authorBadge('youtube', 'Автор ведёт YouTube'));
      const role = item.author.administrator === true ? 'Администратор' : item.author.siteAuthor === true && 'Автор';
      if (role) identityText.append(element('span', `mc-comments__role${role === 'Автор' ? ' mc-comments__role--author' : ''}`, role));
      if (item.author.paidSubscriber === true) {
        const vip = element('span', 'mc-comments__role mc-comments__role--vip', 'VIP');
        vip.title = 'Подписчик Boosty'; identityText.append(vip);
      }
      author.append(withTitle(identityText, item.author)); header.append(author, time); node.append(header);
    }
    node.append(element('p', 'mc-comments__body', item.body));
    if (item.attachment) {
      const attachmentLink = element('a', 'mc-comments__image-link');
      attachmentLink.href = item.attachment.url;
      attachmentLink.target = '_blank'; attachmentLink.rel = 'noopener';
      attachmentLink.setAttribute('aria-label', 'Открыть изображение к комментарию');
      const image = element('img', 'mc-comments__image');
      image.src = item.attachment.url; image.alt = 'Изображение к комментарию';
      image.width = item.attachment.width; image.height = item.attachment.height;
      image.decoding = 'async'; image.loading = 'lazy';
      image.addEventListener('error', () => attachmentLink.remove(), { once: true });
      attachmentLink.append(image); node.append(attachmentLink);
    }
    const actions = element('div', 'mc-comments__actions');
    function action(kind, label, callback) {
      const button = element('button', 'mc-ui-button mc-ui-button--text', label); button.type = 'button'; button.dataset.commentAction = kind;
      button.addEventListener('click', callback); actions.append(button);
    }
    if (item.status === 'published' && !item.parentId) action('reply', 'Ответить', () => {
      if (commentingBlocked) { say(blockedText); return; }
      parentId = item.id; reply.textContent = `Ответ для ${item.author.name}`;
      reply.hidden = cancel.hidden = false; body.focus();
    });
    if (me && item.author.id === me.id) action('delete', 'Удалить', () => { void erase(item); });
    if (actions.childNodes.length) node.append(actions);
    return node;
  }
  // Row signature; community-ui owns controls.
  function rowFields(item) {
    const a = item.author || {}, f = item.attachment || {};
    return [item.status, item.version, item.parentId, item.createdAt, item.body, a.id, a.name, a.profileUrl, a.avatarUrl, a.avatarVersion, a.favoriteClass,
      a.hasTwitch, a.hasYoutube, a.administrator, a.siteAuthor, a.paidSubscriber, a.nick, a.title, a.frame, f.id, f.width, f.height, f.url, Boolean(me && a.id === me.id)];
  }
  // Restore the same control, then the first action.
  const controlKey = node => node.dataset.reaction ? `[data-reaction="${node.dataset.reaction}"]`
    : node.dataset.commentAction ? `[data-comment-action="${node.dataset.commentAction}"]`
    : ['.mc-comments__author', '.mc-comments__image-link', '[data-community-admin]>summary'].find(key => node.matches(key));
  const focusTarget = (row, key) => row && [key, '[data-comment-action]', '[data-reaction]', 'a[href]']
    .map(selector => selector && row.querySelector(selector + ':not(:disabled,[hidden])')).find(Boolean);
  // Preserve unchanged rows; evict hidden rows.
  function render() {
    const next = rows.filter(visibleRow), ids = new Set(next.map(item => item.id));
    const blurred = !document.activeElement || document.activeElement === document.body;
    const active = list.contains(document.activeElement) ? document.activeElement : blurred && list.contains(lastFocus) ? lastFocus : null;
    const activeRow = active?.closest('[data-comment-id]'), siblings = activeRow ? [...list.children] : [], at = siblings.indexOf(activeRow);
    const fallbackId = [...siblings.slice(at), ...siblings.slice(0, at).reverse()].map(node => node.dataset.commentId).find(id => ids.has(id));
    const key = activeRow && fallbackId === activeRow.dataset.commentId ? controlKey(active) : null;
    if (!rendered.size) list.replaceChildren();
    for (const [id, entry] of rendered) if (!ids.has(id)) { entry.node.remove(); rendered.delete(id); }
    let anchor = list.firstElementChild;
    const animate = animateRows && !calm.matches;
    for (const item of next) {
      const fields = rowFields(item), entry = rendered.get(item.id);
      let node = entry?.node;
      if (!entry || entry.fields.some((value, index) => value !== fields[index])) {
        const fresh = commentNode(item);
        if (animate && !entry) enter(fresh);
        if (node) { if (node === anchor) anchor = fresh; node.replaceWith(fresh); }
        node = fresh; rendered.set(item.id, { node, fields });
      }
      if (node === anchor) anchor = node.nextElementSibling; else list.insertBefore(node, anchor);
    }
    while (anchor) { const extra = anchor; anchor = anchor.nextElementSibling; extra.remove(); }
    more.hidden = !cursor; controls(); animateRows = threadLoaded;
    const published = next.filter(item => item.status === 'published').length;
    if (total) { total.hidden = false; total.textContent = '· ' + published + (cursor ? '+' : ''); }
    community?.render();
    if (!activeRow || active.isConnected) return;
    (focusTarget(rendered.get(fallbackId)?.node, key) || (!form.hidden && !body.disabled ? body : login.querySelector('button, a')))?.focus({ preventScroll: true });
  }
  // Transform/opacity only.
  function enter(node) {
    node.classList.add('mc-comments__comment--enter');
    node.addEventListener('animationend', event => {
      if (event.target === node) node.classList.remove(event.pseudoElement ? 'mc-comments__comment--fresh' : 'mc-comments__comment--enter');
    });
  }
  async function loadMe(initial = false, refresh = false) {
    const { response, data } = await window.hsManacostReaderBootstrap(refresh);
    // Keep anonymous prefetch on initial 401.
    if (response.status === 401 && initial) { resetPrivate(); return; }
    if (response.status === 401) { expired(); throw stale; }
    if (!response.ok || !uuid.test(data?.profile?.id) || !Number.isSafeInteger(data.profile.version)
      || data.profile.version < 1 || typeof data.csrfToken !== 'string' || !data.csrfToken) throw new Error('profile_unavailable');
    me = data.profile; csrf = data.csrfToken;
    renderComposer();
    form.hidden = false; login.hidden = true; guestMode(false);
    render();
    if (threadLoaded) showThreadStatus();
  }
  async function loadComments(append = false, preserveIds = null) {
    const ticket = generation;
    more.disabled = true;
    try {
      const { response, data } = await request(endpoint + (append && cursor ? `?cursor=${cursor}` : ''));
      if (!response.ok || !Array.isArray(data?.items) || data.items.length > 20
        || (data.nextCursor !== null && !uuid.test(data.nextCursor))) throw new Error('comments_unavailable');
      const page = data.items.filter(valid);
      const keep = preserveIds instanceof Set ? preserveIds : new Set();
      for (const id of reconcileIds) keep.add(id);
      const received = new Set(page.map(item => item.id));
      if (append) rows = [...rows, ...page.filter(item => !rows.some(old => old.id === item.id))];
      else if (keep.size) {
        const preserved = rows.filter(item => keep.has(item.id) && !received.has(item.id));
        rows = [...page, ...preserved].sort(byTime);
      } else rows = page;
      for (const id of received) reconcileIds.delete(id);
      cursor = data.nextCursor; threadLoaded = true; reload.hidden = true; render();
      if (!(preserveIds instanceof Set)) showThreadStatus();
      return true;
    } catch (error) {
      if (error === stale || !current(ticket)) return;
      if (!(preserveIds instanceof Set)) { rows = []; cursor = null; threadLoaded = false; render(); reload.hidden = false; }
      say('Не удалось загрузить комментарии. Повторите попытку позже.');
      return false;
    } finally { if (current(ticket)) more.disabled = false; }
  }
  async function publishIdentity() {
    if (!me || busy || retryPayload || !hasOlderIdentity()) return;
    const ticket = generation, profileVersion = me.version, profileId = me.id;
    busy = true; controls(); say('Обновляем профиль в комментариях…');
    try {
      const { response, data } = await sendJson('/reader-api/v1/community/profile', 'PUT', { profileVersion });
      if (response.status === 409) {
        await loadMe(false, true); say('Профиль изменился. Проверьте его и обновите комментарии ещё раз.'); return;
      }
      if (!response.ok || data?.profile?.id !== profileId || data.profile.version !== profileVersion) throw new Error('profile_refresh_failed');
      if (await loadComments()) say('Фото и значки в комментариях обновлены.');
    } catch (error) {
      if (error !== stale && current(ticket)) say('Не удалось обновить профиль в комментариях. Повторите попытку.');
    } finally { release(ticket); }
  }
  const discardAttachment = id => request(`/reader-api/v1/comment-attachments/${id}`, {
    method: 'DELETE', headers: { Accept: 'application/json', 'X-Reader-CSRF': csrf },
  });
  function attachmentContentType(file) {
    const supplied = typeof file?.type === 'string' ? file.type.toLowerCase() : '';
    if (attachmentTypes.has(supplied)) return supplied;
    const extension = typeof file?.name === 'string' ? file.name.toLowerCase().match(/\.(jpe?g|png|webp)$/)?.[1] : null;
    return extension ? `image/${extension === 'jpg' ? 'jpeg' : extension}` : null;
  }
  function previewAttachment(file, message) {
    revokeAttachmentPreview();
    attachmentPreviewUrl = URL.createObjectURL(file);
    if (attachmentImage) attachmentImage.src = attachmentPreviewUrl;
    if (attachmentStatus) attachmentStatus.textContent = message;
    if (attachmentPreview) attachmentPreview.hidden = false;
  }
  async function stageAttachment(file) {
    if (!me || busy || retryPayload || attachmentUploading) return;
    const contentType = attachmentContentType(file);
    if (!file || !contentType || file.size < 1) {
      say('Прикрепите JPEG, PNG или WebP.');
      if (attachmentInput) attachmentInput.value = '';
      return;
    }
    const previous = stagedAttachment;
    const ticket = generation;
    attachmentUploading = true;
    // The picture chosen before stays until the new one is known to fit.
    if (!previous) previewAttachment(file, 'Подготавливаем изображение…');
    controls();
    try {
      const source = URL.createObjectURL(file);
      // The service stores at most 1600 px on the longer side.
      const image = await (window.hsManacostReaderFitImage?.(file, source, { edge: 1600, weight: 512 * 1024 }) ?? file);
      URL.revokeObjectURL(source);
      if (!current(ticket)) throw stale;
      if (!image) {
        say(tooLargeText);
        if (!previous) clearAttachment(); else if (attachmentInput) attachmentInput.value = '';
        return;
      }
      clearAttachment();
      previewAttachment(image, 'Загружаем изображение…');
      if (previous && !(await discardAttachment(previous.id)).response.ok) throw new Error('attachment_discard_failed');
      // The service itself gives a picture ten seconds and then says so; wait for that answer.
      const { response, data } = await request('/reader-api/v1/comment-attachments', {
        method: 'PUT', body: image,
        headers: { Accept: 'application/json', 'Content-Type': image === file ? contentType : image.type, 'X-Reader-CSRF': csrf },
      }, 12000);
      if (!response.ok || !validImage(data?.attachment)) {
        const code = response.status;
        say(code === 413 ? tooLargeText
          : code === 429 ? 'Можно подготовить не более трёх изображений одновременно. Уберите ненужное и повторите попытку.'
          : data?.error === 'attachment_busy' ? 'Обработка занята. Повторите через несколько секунд.'
          : code === 503 ? 'Изображения временно недоступны. Повторите.'
          : code === 403 ? 'Сессия изменилась. Обновите страницу и повторите.'
          : code === 400 || data?.error === 'invalid_attachment' ? 'Файл не распознан. Выберите JPEG, PNG или WebP.'
          : 'Не удалось загрузить изображение. Повторите.');
        clearAttachment();
        return;
      }
      stagedAttachment = Object.freeze({ id: data.attachment.id, width: data.attachment.width, height: data.attachment.height });
      if (attachmentStatus) attachmentStatus.textContent = 'Изображение готово и будет опубликовано вместе с комментарием.';
    } catch (error) {
      if (error !== stale && current(ticket)) {
        clearAttachment();
        say('Не удалось подготовить изображение. Повторите попытку.');
      }
    } finally { release(ticket, true); }
  }
  async function removeAttachment() {
    if (!stagedAttachment || busy || retryPayload || attachmentUploading) return;
    const attachment = stagedAttachment;
    const ticket = generation;
    attachmentUploading = true;
    clearAttachment();
    controls();
    try {
      const { response } = await discardAttachment(attachment.id);
      if (!response.ok) throw new Error('attachment_discard_failed');
      say('Изображение убрано.');
    } catch (error) {
      if (error !== stale && current(ticket)) say('Не удалось убрать изображение. Оно останется приватным и будет удалено автоматически.');
    } finally { release(ticket, true); }
  }
  async function erase(item) {
    if (!me || busy || retryPayload || !valid(item) || item.author?.id !== me.id || !confirm('Удалить комментарий?')) return;
    const ticket = generation; busy = true; controls();
    try {
      const { response } = await sendJson(`/reader-api/v1/comments/${item.id}`, 'DELETE', { version: item.version });
      if (!response.ok) throw new Error('remove_failed');
      const node = rendered.get(item.id)?.node;
      if (node && !calm.matches) await node.animate([{ opacity: 1 }, { opacity: 0, transform: 'translateY(-6px)' }], { duration: 180, easing: 'ease-in', fill: 'forwards' }).finished.catch(() => {});
      if (!current(ticket)) return;
      reconcileIds.delete(item.id); rows = rows.filter(row => row.id !== item.id); render();
      await loadComments();
    } catch (error) { if (error !== stale && current(ticket)) say('Не удалось удалить комментарий. Повторите попытку.'); }
    finally { release(ticket); }
  }
  async function send(payload) {
    if(!me || busy || commentingBlocked)return;
    const ticket=generation; busy=true; form.toggleAttribute('data-sending', true); controls();
    let published = null;
    try {
      const { response, data } = await sendJson(endpoint, 'POST', payload);
      if (response.status === 403 && data?.error === 'commenting_blocked') {
        commentingBlocked = true; retryPayload = null; say(blockedText); return;
      }
      if (response.status === 409) {
        retryPayload = null;
        await loadMe(false, true); say('Профиль или обсуждение изменились. Проверьте текст и отправьте комментарий ещё раз.'); return;
      }
      if (response.status >= 400 && response.status < 500) {
        retryPayload = null;
        say(response.status === 429 ? 'Слишком много комментариев. Подождите минуту.' : 'Комментарий не отправлен. Проверьте текст или обновите страницу.'); return;
      }
      if (!response.ok || !valid(data?.comment)) throw new Error('ambiguous_result');
      clearDraft();
      const index = rows.findIndex(item => item.id === data.comment.id);
      if (index >= 0) rows[index] = data.comment;
      else rows = [...rows, data.comment].sort(byTime);
      render();
      if (current(ticket)) {
        say(data.comment.status === 'pending' ? 'Ваш комментарий · На проверке' : 'Комментарий опубликован.', true);
        reconcileLater(data.comment.id, ticket);
        published = rendered.get(data.comment.id)?.node;
        published?.classList.add('mc-comments__comment--fresh');
        published?.scrollIntoView({ block: 'nearest', behavior: calm.matches ? 'auto' : 'smooth' });
      }
    } catch (error) {
      if (error === stale || !current(ticket)) return;
      retryPayload = Object.freeze({ ...payload });
      say('Результат отправки неизвестен. Повторите тот же комментарий — повторная попытка не создаст дубликат.');
    } finally {
      form.removeAttribute('data-sending'); release(ticket);
      // Disabled submit dropped focus.
      if (published?.isConnected && document.activeElement === document.body) body.focus({ preventScroll: true });
    }
  }
  form.addEventListener('submit', event => {
    event.preventDefault(); if (!me) { showSignIn(); return; }
    if (busy || retryPayload) return;
    if (commentingBlocked) { say(blockedText); return; }
    const payload = { body: body.value.trim(), parentId, operationId: crypto.randomUUID(), profileVersion: me.version, attachmentId: stagedAttachment?.id ?? null };
    if (Array.from(payload.body).length < 2 || Array.from(payload.body).length > 1000 || new TextEncoder().encode(JSON.stringify(payload)).length > 4096) {
      say('Комментарий должен содержать от 2 до 1000 символов и помещаться в 4 КБ.'); return;
    }
    void send(payload);
  });
  retry.addEventListener('click', () => { if (retryPayload) void send(retryPayload); });
  refreshProfile?.addEventListener('click', () => { void publishIdentity(); });
  // Blur happens on pointerdown. Shrinking there moves Reply out from under
  // the pointer before click, and WebKit may not focus the submit button.
  body.addEventListener('focus', () => form.setAttribute('data-writing', ''));
  function finishWriting(event) {
    if (!form.contains(event.target)) form.removeAttribute('data-writing');
  }
  document.addEventListener('click', finishWriting, true);
  document.addEventListener('keyup', event => {
    if (event.key === 'Tab') finishWriting(event);
  });
  body.addEventListener('input', () => {
    // An emptied field belongs to whoever writes next.
    if (draftOwner && !body.value) { draftOwner = null; saveDraft(); }
    updateCount();
  });
  login.querySelector('a').addEventListener('click', saveDraft);
  body.addEventListener('paste', event => {
    const item = [...(event.clipboardData?.items || [])].find(candidate => attachmentTypes.has(candidate.type));
    const file = item?.getAsFile();
    if (!file || !me || busy || retryPayload || attachmentUploading) return;
    event.preventDefault();
    void stageAttachment(file);
  });
  attachmentInput?.addEventListener('change', () => { void stageAttachment(attachmentInput.files?.[0]); });
  attachmentPicker?.addEventListener('click', () => { attachmentInput?.click(); });
  attachmentRemove?.addEventListener('click', () => { void removeAttachment(); });
  cancel.addEventListener('click', () => { if (!busy && !retryPayload) { parentId = null; reply.hidden = cancel.hidden = true; body.focus(); } });
  more.addEventListener('click', () => { void loadComments(true); });
  reload.addEventListener('click', () => { reload.hidden = true; showLoading(); void loadComments(); });

  async function start() {
    visible = true; invalidate(); resetPrivate();
    form.hidden = true; // Guest or signed-in composer appears only once identity is known.
    threadLoaded = false; animateRows = false; reload.hidden = true;
    showLoading();
    const ticket = generation;
    // Render public rows immediately; pending rows require verified viewer identity.
    const commentsReady = loadComments();
    const refreshIdentity = refreshBootstrap; refreshBootstrap = false;
    try { await loadMe(true, refreshIdentity); }
    catch (error) {
      if (error !== stale && current(ticket)) resetPrivate();
    }
    await commentsReady;
    if (current(ticket)) restoreDraft();
  }
  function activate() {
    if (activated) return;
    activated = true; activationObserver?.disconnect(); activationObserver = null;
    void start();
  }
  function scheduleStart() {
    if (activated) { void start(); return; }
    if (!('IntersectionObserver' in window)) { activate(); return; }
    activationObserver?.disconnect();
    activationObserver = new IntersectionObserver(entries => {
      if (entries.some(entry => entry.isIntersecting)) activate();
    }, { rootMargin: '640px 0px' });
    activationObserver.observe(root);
  }
  addEventListener('pagehide', () => { if (draftOwner) saveDraft(); visible = false; activationObserver?.disconnect(); activationObserver = null; invalidate(); resetPrivate(); rows = []; cursor = null; refreshBootstrap = true; render(); });
  addEventListener('pageshow', event => { if (event.persisted) scheduleStart(); });
  scheduleStart();
})();
