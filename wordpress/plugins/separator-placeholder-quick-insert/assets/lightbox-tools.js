/**
 * «В разделители и заглушки» inside the site lightbox. Loaded only for administrators.
 *
 * The viewer (hs-manacost-lightbox) announces every shown image with `hs-lightbox:show`
 * and its closing with `hs-lightbox:close`; this script puts one button into the viewer's
 * tool slot. The REST nonce is requested from admin-ajax.php when the panel first opens,
 * so the page itself carries no token.
 */
(function () {
  'use strict';

  const config = window.spqiLightboxTools;
  if (!config || !config.rest || !config.nonceUrl) return;

  const t = config.i18n || {};
  // Material Icons Outlined «library_add» (Google, Apache License 2.0).
  const icon = '<svg class="spqi-lbt__icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M3.98 6H2.02V20.02C2.02 21.09 2.91 21.98 3.98 21.98H18V20.02H3.98V6ZM20.02 2.02H8.02C6.89 2.02 6 2.91 6 3.98V15.98C6 17.11 6.89 18 8.02 18H20.02C21.09 18 21.98 17.11 21.98 15.98V3.98C21.98 2.91 21.09 2.02 20.02 2.02ZM20.02 15.98H8.02V3.98H20.02V15.98ZM12.98 14.02H15V11.02H18V9H15V6H12.98V9H9.98V11.02H12.98V14.02Z"/></svg>';

  let ui = null;
  let current = null;
  let nonce = '';
  let loadToken = 0;
  let busy = false;

  function format(template, value) {
    return String(template || '').replace('%s', value);
  }

  // WordPress marks article images with their attachment: class="wp-image-123".
  function attachmentIdOf(image) {
    const match = /(?:^|\s)wp-image-(\d+)(?:\s|$)/.exec(image.getAttribute('class') || '');
    return match ? Number(match[1]) : 0;
  }

  function validHttpUrl(raw) {
    if (typeof raw !== 'string') return '';
    const trimmed = raw.trim();
    if (!trimmed) return '';
    try {
      const parsed = /^https?:\/\//i.test(trimmed)
        ? new URL(trimmed)
        : new URL(trimmed, window.location.href);
      return parsed.protocol === 'http:' || parsed.protocol === 'https:' ? parsed.href : '';
    } catch (_error) {
      return '';
    }
  }

  function imageFrom(detail) {
    if (!detail || !(detail.image instanceof Element)) return null;
    const attachmentId = attachmentIdOf(detail.image);
    const url = validHttpUrl(detail.source);
    if (!url) return null;
    return { attachmentId, url, resolvedId: 0 };
  }

  function endpoint(path, params) {
    const url = new URL(config.rest, window.location.href);
    const route = url.searchParams.get('rest_route');
    if (route !== null) url.searchParams.set('rest_route', route.replace(/\/?$/, '/') + path);
    else url.pathname = url.pathname.replace(/\/?$/, '/') + path;
    Object.entries(params || {}).forEach(([key, value]) => {
      if (value) url.searchParams.set(key, String(value));
    });
    return url.toString();
  }

  async function restNonce(force) {
    if (nonce && !force) return nonce;
    const response = await fetch(config.nonceUrl, { credentials: 'same-origin', cache: 'no-store' });
    const text = (await response.text()).trim();
    if (!response.ok || !/^[a-f0-9]{10}$/i.test(text)) {
      const error = new Error('nonce');
      error.status = 401;
      throw error;
    }
    nonce = text;
    return nonce;
  }

  async function api(path, params, options, retried) {
    const token = await restNonce(retried);
    const headers = { Accept: 'application/json', 'X-WP-Nonce': token };
    if (options && options.body) headers['Content-Type'] = 'application/json';
    const response = await fetch(endpoint(path, params), Object.assign({ credentials: 'same-origin', cache: 'no-store' }, options || {}, { headers }));
    let data = null;
    try {
      data = await response.json();
    } catch (_error) {
      data = null;
    }
    if (!retried && data && data.code === 'rest_cookie_invalid_nonce') return api(path, params, options, true);
    if (!response.ok) {
      const error = new Error(data && typeof data.message === 'string' ? data.message : 'request');
      error.status = response.status;
      error.code = data && data.code ? String(data.code) : '';
      throw error;
    }
    return data;
  }

  function messageFor(error, fallback) {
    if (error.status === 401 || error.status === 403) return t.sessionError;
    if (error.code && error.code.indexOf('spqi_') === 0) return error.message;
    return fallback;
  }

  function setStatus(text, tone, action) {
    ui.status.textContent = text || '';
    ui.status.dataset.tone = tone || '';
    ui.status.hidden = !text;
    if (action) {
      ui.status.append(' ', action);
    }
  }

  function retryButton() {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'spqi-lbt__retry';
    button.textContent = t.retry;
    button.addEventListener('click', () => {
      load();
      ui.toggle.focus();
    });
    return button;
  }

  function optionMeta(section) {
    return section.contains ? t.inSection : String(section.count);
  }

  function renderSections(sections) {
    ui.list.replaceChildren(...sections.map(section => {
      const item = document.createElement('li');
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'spqi-lbt__option';
      button.dataset.key = section.key;
      const label = document.createElement('span');
      label.className = 'spqi-lbt__option-label';
      label.textContent = section.label;
      const meta = document.createElement('span');
      meta.className = 'spqi-lbt__option-meta';
      meta.textContent = optionMeta(section);
      button.append(label, meta);
      button.classList.toggle('is-in', Boolean(section.contains));
      button.addEventListener('click', () => add(section, button));
      item.append(button);
      return item;
    }));
    ui.list.hidden = sections.length === 0;
  }

  async function load() {
    const token = ++loadToken;
    const image = current;
    renderSections([]);
    setStatus(t.loading, 'busy');
    try {
      const data = await api('sections', { url: image.url, attachment_id: image.attachmentId });
      if (token !== loadToken) return;
      image.resolvedId = Number(data.attachment_id) || 0;
      const sections = Array.isArray(data.sections) ? data.sections : [];
      if (!image.resolvedId && !image.url) {
        setStatus(t.notInLibrary, 'error');
        return;
      }
      renderSections(sections);
      setStatus(image.resolvedId ? '' : (t.willImport || ''), image.resolvedId ? '' : 'info');
    } catch (error) {
      if (token !== loadToken) return;
      setStatus(messageFor(error, t.loadError), 'error', error.status === 401 || error.status === 403 ? null : retryButton());
    }
  }

  async function add(section, button) {
    if (busy || !current || (!current.resolvedId && !current.url)) return;
    busy = true;
    const image = current;
    const isExternalImport = !image.resolvedId;
    button.setAttribute('aria-busy', 'true');
    ui.panel.classList.add('is-busy');
    setStatus(format(isExternalImport && t.importing ? t.importing : t.adding, section.label), 'busy');
    try {
      const data = await api(`sections/${encodeURIComponent(section.key)}/items`, null, {
        method: 'POST',
        body: JSON.stringify({ attachment_id: image.resolvedId, url: image.url }),
      });
      if (image !== current) return;
      const savedId = data && Number(data.attachment_id) ? Number(data.attachment_id) : 0;
      if (savedId) image.resolvedId = savedId;
      section.contains = true;
      section.count = data && data.section ? Number(data.section.count) : section.count;
      button.classList.add('is-in');
      button.querySelector('.spqi-lbt__option-meta').textContent = optionMeta(section);
      const name = data && data.section && data.section.label ? data.section.label : section.label;
      setStatus(format(data && data.status === 'added' ? t.added : t.exists, name), data && data.status === 'added' ? 'success' : 'info');
    } catch (error) {
      if (image === current) setStatus(messageFor(error, t.addError), 'error');
    } finally {
      busy = false;
      button.removeAttribute('aria-busy');
      ui.panel.classList.remove('is-busy');
    }
  }

  function isOpen() {
    return Boolean(ui) && !ui.panel.hidden;
  }

  function openPanel() {
    ui.panel.hidden = false;
    ui.toggle.setAttribute('aria-expanded', 'true');
    ui.root.setAttribute('data-hs-lightbox-own-keys', '');
    load();
  }

  function closePanel(returnFocus) {
    if (!ui) return;
    loadToken += 1;
    ui.panel.hidden = true;
    ui.toggle.setAttribute('aria-expanded', 'false');
    ui.root.removeAttribute('data-hs-lightbox-own-keys');
    if (returnFocus) ui.toggle.focus({ preventScroll: true });
  }

  function options() {
    return Array.from(ui.list.querySelectorAll('.spqi-lbt__option'));
  }

  function onKeydown(event) {
    if (!isOpen()) return;
    if (event.key === 'Escape') {
      event.preventDefault();
      event.stopPropagation();
      closePanel(true);
      return;
    }
    if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
    const list = options();
    if (!list.length) return;
    event.preventDefault();
    const index = list.indexOf(document.activeElement);
    const step = event.key === 'ArrowDown' ? 1 : -1;
    const next = index < 0 ? (step > 0 ? 0 : list.length - 1) : (index + step + list.length) % list.length;
    list[next].focus();
  }

  function build(tools) {
    const root = document.createElement('div');
    root.className = 'spqi-lbt';
    root.hidden = true;
    root.innerHTML = `
      <button type="button" class="spqi-lbt__toggle" aria-expanded="false" aria-controls="spqi-lbt-panel">${icon}<span class="spqi-lbt__label"></span></button>
      <div class="spqi-lbt__panel" id="spqi-lbt-panel" role="group" aria-labelledby="spqi-lbt-heading" hidden>
        <p class="spqi-lbt__heading" id="spqi-lbt-heading"></p>
        <ul class="spqi-lbt__list" hidden></ul>
        <p class="spqi-lbt__status" role="status" aria-live="polite" hidden></p>
        <a class="spqi-lbt__manage" target="_blank" rel="noopener"></a>
      </div>`;
    const nodes = {
      root,
      toggle: root.querySelector('.spqi-lbt__toggle'),
      panel: root.querySelector('.spqi-lbt__panel'),
      list: root.querySelector('.spqi-lbt__list'),
      status: root.querySelector('.spqi-lbt__status'),
      manage: root.querySelector('.spqi-lbt__manage'),
    };
    nodes.toggle.querySelector('.spqi-lbt__label').textContent = t.button;
    nodes.toggle.title = t.button;
    root.querySelector('.spqi-lbt__heading').textContent = t.heading;
    nodes.manage.textContent = t.manage;
    nodes.manage.href = config.manageUrl;
    nodes.toggle.addEventListener('click', () => (isOpen() ? closePanel(false) : openPanel()));
    root.addEventListener('keydown', onKeydown);
    tools.prepend(root);

    const viewer = tools.closest('dialog');
    viewer?.addEventListener('pointerdown', event => {
      if (isOpen() && !root.contains(event.target)) closePanel(false);
    });
    return nodes;
  }

  document.addEventListener('hs-lightbox:show', event => {
    const detail = event.detail || {};
    if (!ui && detail.tools instanceof Element) ui = build(detail.tools);
    if (!ui) return;
    closePanel(false);
    current = imageFrom(detail);
    ui.root.hidden = !current;
  });

  // A close request (Escape, the Android back gesture) while the list is open closes the list first.
  document.addEventListener('hs-lightbox:cancel', () => {
    if (isOpen()) closePanel(true);
  });

  document.addEventListener('hs-lightbox:close', () => {
    closePanel(false);
    current = null;
  });
}());
