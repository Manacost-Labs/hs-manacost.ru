(() => {
  'use strict';
  const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
  const kinds = Object.freeze([
    ['like', 'Нравится', 'M5 12.5h3v7H5zM10 19.5h6.5a2 2 0 0 0 2-1.6l1-5A2 2 0 0 0 17.5 10H14l.5-3.1A2.4 2.4 0 0 0 12.2 4L9.5 10v9.5Z'],
    ['thanks', 'Спасибо', 'M12 20S4 15 4 9.5a4.5 4.5 0 0 1 8-2.8 4.5 4.5 0 0 1 8 2.8C20 15 12 20 12 20Z'],
    ['fire', 'Огонь', 'M12 21c4 0 6.5-2.5 6.5-6.3 0-3-2-4.8-4.3-7.7-.1 2.4-1.1 3.9-2.7 4.9C12 8.5 9.5 7 8.3 5c-1.1 3-2.8 5.3-2.8 9.7C5.5 18.5 8 21 12 21Z'],
  ]);
  const element = (tag, className, text) => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  };
  const validReactions = reactions => Array.isArray(reactions) && reactions.length === 3
    && kinds.every(([kind]) => reactions.some(value => value?.kind === kind && Number.isSafeInteger(value.count)
      && value.count >= 0 && typeof value.selected === 'boolean'))
    && reactions.filter(value => value.selected).length <= 1;
  const validBan = ban => ban && (ban.id === null || uuid.test(ban.id)) && typeof ban.blocked === 'boolean'
    && Number.isSafeInteger(ban.version) && ban.version >= 0;
  const icon = path => {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.classList.add('mc-comments__reaction-icon'); svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true'); svg.setAttribute('focusable', 'false');
    const shape = document.createElementNS('http://www.w3.org/2000/svg', 'path'); shape.setAttribute('d', path);
    svg.append(shape); return svg;
  };

  function create(binding) {
    let session = null, checked = false, permissionPending = null;
    let moderator = false;
    let loaded = '', loading = null;
    const reacting = new Set(), generations = new Map(), moderating = new Set();
    // Node-local control signatures.
    const built = new WeakMap(), latest = id => binding.getRows().find(row => row.id === id);
    const unchanged = (node, fields) => built.get(node)?.every((value, index) => value === fields[index]) === true;
    const sendJson = (path, method, value) => binding.request(path, { method, headers: binding.write(), body: JSON.stringify(value) });
    const commentPath = id => '/reader-api/v1/comments/' + id;
    const adminPath = id => '/reader-api/v1/moderation/comments/' + id;
    const banPath = id => '/reader-api/v1/moderation/readers/' + id + '/ban';
    const rowNode = id => binding.root.querySelector('[data-comments-list] [data-comment-id="' + id + '"]');
    // request handles 401; reject stale replies.
    const current = ticket => { if (ticket !== binding.sessionKey()) throw new Error('stale'); };

    function clearAdmin() {
      moderator = false;
      binding.root.querySelectorAll('[data-community-admin]').forEach(node => node.remove());
    }
    function reset() {
      session = binding.sessionKey(); checked = false; permissionPending = null;
      loaded = ''; loading = null;
      // Clear the previous reader’s selection.
      for (const item of binding.getRows()) if (validReactions(item.reactions)) item.reactions = item.reactions.map(value => ({ ...value, selected: false }));
      reacting.clear(); generations.clear(); moderating.clear(); clearAdmin(); binding.setCommentingBlocked(false);
    }
    async function authority() {
      const ticket = binding.sessionKey();
      if (!binding.getMe()) { clearAdmin(); return false; }
      const { response, data } = await binding.request('/reader-api/v1/community/me');
      current(ticket);
      checked = true;
      if (!response.ok || typeof data?.canModerateComments !== 'boolean' || typeof data?.commentingBlocked !== 'boolean') {
        clearAdmin(); throw new Error();
      }
      moderator = data.canModerateComments;
      binding.setSubscriber?.(moderator || data.paidSubscriber === true);
      binding.setCommentingBlocked(data.commentingBlocked);
      if (!moderator) clearAdmin();
      return moderator;
    }
    async function requireModerator() {
      try { return await authority(); }
      catch (error) {
        if (error.message !== 'stale') binding.say('Не удалось проверить права администратора. Повторите попытку.');
        return false;
      }
    }
    function authError(response) {
      if (response.status === 403) { clearAdmin(); binding.say('Права администратора больше недоступны.'); return true; }
      return false;
    }
    // Patch in place: transitions and keyboard focus survive count updates.
    function paintReaction(button, item, label) {
      const value = item.reactions.find(reaction => reaction.kind === button.dataset.reaction);
      button.disabled = reacting.has(item.id);
      button.setAttribute('aria-pressed', String(value.selected)); button.setAttribute('aria-label', label + ': ' + value.count);
      button.lastChild.textContent = value.count ? String(value.count) : '';
    }
    function reactionButton(item, kind, label, path) {
      const button = element('button', 'mc-comments__reaction');
      button.type = 'button'; button.dataset.reaction = kind; button.title = label;
      button.append(icon(path), element('span', 'mc-comments__reaction-label', label), element('span', 'mc-comments__reaction-count'));
      paintReaction(button, item, label);
      button.addEventListener('click', () => { void react(item.id, kind); });
      return button;
    }
    function reactionGroup(item) {
      if (!validReactions(item.reactions)) return null;
      const group = element('div', 'mc-comments__reactions'); group.setAttribute('role', 'group');
      group.setAttribute('aria-label', 'Реакции на комментарий');
      group.setAttribute('aria-busy', String(reacting.has(item.id)));
      group.append(...kinds.map(args => reactionButton(item, ...args)));
      return group;
    }
    // Toggling the selected kind sends null.
    const optimisticReactions = (reactions, next) => reactions.map(value => value.kind === next
      ? { ...value, selected: true, count: value.count + 1 }
      : value.selected ? { ...value, selected: false, count: Math.max(0, value.count - 1) } : { ...value });
    function syncReactions(node, item) {
      const prior = node.querySelector(':scope > .mc-comments__reactions');
      if (item?.status !== 'published' || !validReactions(item.reactions)) { prior?.remove(); return; }
      const fields = [binding.sessionKey(), reacting.has(item.id), ...item.reactions.flatMap(value => [value.kind, value.count, value.selected])];
      if (unchanged(prior, fields)) return;
      if (prior) {
        prior.setAttribute('aria-busy', String(reacting.has(item.id)));
        for (const [kind, label] of kinds) paintReaction(prior.querySelector(`[data-reaction="${kind}"]`), item, label);
        built.set(prior, fields); return;
      }
      const next = reactionGroup(item); built.set(next, fields);
      // Reactions lead the footer row, so DOM and visual order agree.
      node.insertBefore(next, node.querySelector(':scope > .mc-comments__actions, :scope > [data-community-admin]'));
    }
    function patchReactions(id) {
      const node = rowNode(id);
      if (node) syncReactions(node, latest(id));
    }
    function reactionItems(idle = false) {
      return binding.getRows().filter(item => uuid.test(item.id) && item.status === 'published'
        && validReactions(item.reactions) && (!idle || !reacting.has(item.id)));
    }
    const selection = (items = reactionItems()) => binding.sessionKey() + '|' + items.map(item => item.id + ':'
      + (item.reactions.find(value => value.selected)?.kind ?? '')).join(',');
    async function hydrateReactions() {
      if (!binding.getMe() || loading) return;
      const items = reactionItems(true);
      if (!items.length) return;
      const requested = selection(items);
      if (requested === loaded) return;
      const ticket = binding.sessionKey();
      let skipped = false;
      loading = (async () => {
        for (let offset = 0; offset < items.length; offset += 50) {
          const batch = items.slice(offset, offset + 50);
          const prior = new Map(batch.map(item => [item.id, generations.get(item.id) ?? 0]));
          const query = new URLSearchParams(batch.map(item => ['comment', item.id]));
          const { response, data } = await binding.request('/reader-api/v1/community/reactions?' + query);
          current(ticket);
          const ids = new Set();
          if (!response.ok || !Array.isArray(data?.items) || data.items.length !== batch.length
            || !data.items.every(item => uuid.test(item?.commentId) && batch.some(row => row.id === item.commentId)
              && !ids.has(item.commentId) && ids.add(item.commentId) && validReactions(item.reactions))) {
            throw new Error();
          }
          for (const item of data.items) {
            if (!reacting.has(item.commentId)
              && (generations.get(item.commentId) ?? 0) === prior.get(item.commentId)) {
              binding.updateReactions(item.commentId, item.reactions);
            } else skipped = true;
          }
        }
        if (!skipped) loaded = selection();
      })().catch(error => {
        if (error.message !== 'stale') loaded = '';
      }).finally(() => {
        loading = null;
        const latest = selection();
        if (ticket === binding.sessionKey() && latest !== loaded && (skipped || latest !== requested)) void hydrateReactions();
      });
    }
    async function react(id, kind) {
      if (!binding.getMe()) { binding.offerLogin(); return; }
      const item = latest(id);
      if (!item || reacting.has(id) || !validReactions(item.reactions)) return;
      const ticket = binding.sessionKey();
      const reaction = item.reactions.some(value => value.kind === kind && value.selected) ? null : kind;
      const previous = item.reactions.map(value => ({ ...value }));
      generations.set(id, (generations.get(id) ?? 0) + 1);
      let saved = false;
      reacting.add(id); binding.updateReactions(id, optimisticReactions(previous, reaction));
      // Composite-only pop for the chosen icon.
      if (reaction && !matchMedia('(prefers-reduced-motion: reduce)').matches) rowNode(id)?.querySelector(`[data-reaction="${kind}"] svg`)
        ?.animate([{ transform: 'scale(1)' }, { transform: 'scale(1.3)' }, { transform: 'scale(1)' }], { duration: 260, easing: 'ease-out' });
      try {
        const { response, data } = await sendJson(commentPath(id) + '/reaction', 'PUT', { reaction });
        if (ticket !== binding.sessionKey()) return;
        if (!response.ok || !validReactions(data?.reactions)) throw response;
        binding.updateReactions(id, data.reactions);
        saved = true;
        loaded = selection();
      } catch (error) {
        if (error.message !== 'stale' && ticket === binding.sessionKey()) {
          binding.updateReactions(id, previous);
          binding.say(error.status === 429 ? 'Слишком много реакций. Подождите немного.'
            : error.status === 404 ? 'Комментарий больше недоступен.' : 'Не удалось сохранить реакцию. Попробуйте ещё раз.');
        }
      }
      finally {
        if (ticket === binding.sessionKey()) {
          reacting.delete(id); patchReactions(id);
          if (!saved) { loaded = ''; void hydrateReactions(); }
          rowNode(id)?.querySelector('[data-reaction="' + kind + '"]')?.focus({ preventScroll: true });
        }
      }
    }
    async function moderate(item, action) {
      if (moderating.has(item.id)) return;
      const ticket = binding.sessionKey();
      moderating.add(item.id); renderControls();
      try {
        if (!await requireModerator()) return;
        await action();
      } catch (error) { if (error.message !== 'stale') binding.say('Не удалось выполнить действие. Попробуйте ещё раз.'); }
      finally { if (ticket === binding.sessionKey()) { moderating.delete(item.id); renderControls(); } }
    }
    async function remove(item) {
      if (!confirm('Удалить комментарий? Это действие нельзя отменить.')) return;
      const { response, data } = await sendJson(adminPath(item.id), 'DELETE', { version: item.version });
      if (authError(response)) return;
      if (response.status === 409) { await binding.reload(); binding.say('Комментарий изменился. Список обновлён.'); return; }
      if (!response.ok || data?.id !== item.id || data.status !== 'deleted' || !Number.isSafeInteger(data.version)) throw new Error();
      binding.replaceComment(item.id, { status: 'deleted', body: null, author: null, version: data.version });
      binding.say('Комментарий удалён.');
    }
    async function ban(item) {
      let { response, data } = await binding.request(banPath(item.author.id));
      if (authError(response)) return;
      if (!response.ok || !validBan(data?.ban)) throw new Error();
      if (data.ban.blocked) { binding.say('У этого читателя уже отключены комментарии.'); return; }
      if (!confirm('Запретить ' + item.author.name + ' комментировать?')) return;
      ({ response, data } = await sendJson(banPath(item.author.id), 'PUT', { version: data.ban.version }));
      if (authError(response)) return;
      if (response.status === 409) { binding.say('Статус изменился. Повторите действие, чтобы проверить его.'); return; }
      if (!response.ok || !validBan(data?.ban) || !data.ban.blocked) throw new Error();
      binding.say('Комментирование запрещено.');
    }
    function adminActions(id) {
      const details = element('details', 'mc-comments__moderation-actions'); details.dataset.communityAdmin = '';
      details.append(element('summary', '', 'Модерация'));
      const menu = element('div', 'mc-comments__moderation-menu');
      for (const [label, action] of [['Удалить комментарий', remove], ['Запретить комментировать', ban]]) {
        const button = element('button', 'mc-ui-button mc-ui-button--text', label);
        button.type = 'button'; button.disabled = moderating.has(id);
        button.addEventListener('click', () => {
          const item = latest(id);
          if (item && details.isConnected) void moderate(item, () => action(latest(id) ?? item));
        });
        menu.append(button);
      }
      details.append(menu); return details;
    }
    function syncAdmin(node, item) {
      const prior = node.querySelector(':scope > [data-community-admin]');
      if (!moderator || item?.status !== 'published') { prior?.remove(); return; }
      const fields = [binding.sessionKey(), item.author?.id, item.author?.name];
      if (unchanged(prior, fields)) {
        prior.querySelectorAll('button').forEach(button => { button.disabled = moderating.has(item.id); });
        return;
      }
      const next = adminActions(item.id); built.set(next, fields);
      if (prior) prior.replaceWith(next); else node.append(next);
    }
    function renderControls() {
      const items = new Map(binding.getRows().filter(item => uuid.test(item.id)).map(item => [item.id, item]));
      for (const node of binding.root.querySelectorAll('[data-comments-list] [data-comment-id]')) {
        const item = items.get(node.dataset.commentId);
        syncReactions(node, item); syncAdmin(node, item);
      }
    }
    function render() {
      if (session !== binding.sessionKey()) reset();
      renderControls();
      void hydrateReactions();
      if (!binding.getMe() || checked || permissionPending) return;
      const ticket = binding.sessionKey();
      permissionPending = authority().then(renderControls).catch(error => {
        if (error.message !== 'stale') binding.say('Настройки сообщества временно недоступны.');
      }).finally(() => { if (ticket === binding.sessionKey()) permissionPending = null; });
    }
    return { render, reset, patchReactions };
  }
  window.hsManacostReaderCommunity = Object.freeze({ create });
})();
