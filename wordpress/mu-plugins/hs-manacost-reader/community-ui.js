(() => {
  'use strict';
  const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
  const { kinds, valid: validReactions, change: optimisticReactions, paint, pop } = window.hsManacostReaderReactions;
  // Material Symbols «add_reaction» (Google, Apache 2.0; the text is in hs-manacost-site-header/icons-LICENSE.txt).
  const addIcon = 'M12 22Q9.9 22 8.1 21.2Q6.3 20.4 4.9 19.1Q3.6 17.7 2.8 15.9Q2 14.1 2 12Q2 9.9 2.8 8.1Q3.6 6.3 4.9 4.9Q6.3 3.6 8.1 2.8Q9.9 2 12 2Q13.1 2 14.1 2.2Q15.1 2.4 16 2.8V5.1Q15.1 4.6 14.1 4.3Q13.1 4 12 4Q8.7 4 6.3 6.3Q4 8.7 4 12Q4 15.3 6.3 17.7Q8.7 20 12 20Q15.3 20 17.7 17.7Q20 15.3 20 12Q20 11.2 19.8 10.4Q19.7 9.7 19.4 9H21.6Q21.8 9.7 21.9 10.5Q22 11.2 22 12Q22 14.1 21.2 15.9Q20.4 17.7 19.1 19.1Q17.7 20.4 15.9 21.2Q14.1 22 12 22ZM20 7V5H18V3H20V1H22V3H24V5H22V7ZM15.5 11Q16.1 11 16.6 10.6Q17 10.1 17 9.5Q17 8.9 16.6 8.4Q16.1 8 15.5 8Q14.9 8 14.4 8.4Q14 8.9 14 9.5Q14 10.1 14.4 10.6Q14.9 11 15.5 11ZM8.5 11Q9.1 11 9.6 10.6Q10 10.1 10 9.5Q10 8.9 9.6 8.4Q9.1 8 8.5 8Q7.9 8 7.4 8.4Q7 8.9 7 9.5Q7 10.1 7.4 10.6Q7.9 11 8.5 11ZM17.1 14H6.9Q7.5 15.6 8.9 16.5Q10.3 17.5 12 17.5Q13.7 17.5 15.1 16.5Q16.5 15.6 17.1 14Z';
  const element = (tag, className, text) => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  };
  const validBan = ban => ban && (ban.id === null || uuid.test(ban.id)) && typeof ban.blocked === 'boolean'
    && Number.isSafeInteger(ban.version) && ban.version >= 0;
  const icon = path => {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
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

    document.addEventListener('pointerdown', event => {
      for (const add of binding.root.querySelectorAll('[data-reaction="more"][aria-expanded="true"]')) {
        if (!add.parentNode.contains(event.target)) setOpen(add.parentNode, false);
      }
    });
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
    const more = group => group.querySelector('[data-reaction="more"]');
    /** The thumb is always here, another kind once somebody has chosen it. The last button shows them all. */
    function paintReactions(group, item, open = more(group).getAttribute('aria-expanded') === 'true') {
      const pending = reacting.has(item.id);
      group.setAttribute('aria-busy', String(pending));
      let seen = 0;
      for (const value of item.reactions) {
        const button = group.querySelector(`[data-reaction="${value.kind}"]`);
        if (!button) continue;
        button.disabled = pending;
        button.hidden = !open && !value.count && !value.selected && value.kind !== 'like';
        seen += Number(!button.hidden);
        paint(button, value);
      }
      group.classList.toggle('mc-comments__reactions--wide', seen > 2);
      const button = more(group), label = open ? 'Свернуть реакции' : 'Другая реакция';
      button.setAttribute('aria-expanded', String(open)); button.setAttribute('aria-label', label); button.title = label;
      return group;
    }
    function setOpen(group, open) {
      const item = latest(group.parentNode.dataset.commentId);
      if (item) paintReactions(group, item, open);
    }
    function reactionButton(kind, label, picture) {
      const button = element('button', 'mc-comments__reaction');
      button.type = 'button'; button.dataset.reaction = kind; button.title = label; button.append(picture);
      return button;
    }
    function reactionGroup(item) {
      const group = element('div', 'mc-comments__reactions'); group.setAttribute('role', 'group');
      group.setAttribute('aria-label', 'Реакции на комментарий');
      for (const [kind, label] of kinds.filter(([key]) => item.reactions.some(value => value.kind === key))) {
        const button = reactionButton(kind, label, element('span', `mc-emoji mc-emoji--${kind}`));
        button.append(element('span', 'mc-comments__reaction-count'));
        button.addEventListener('click', () => { void react(item.id, kind); });
        group.append(button);
      }
      const add = reactionButton('more', '', icon(addIcon));
      add.addEventListener('click', () => { setOpen(group, add.getAttribute('aria-expanded') !== 'true'); });
      group.append(add);
      group.addEventListener('keydown', event => {
        if (event.key !== 'Escape' || add.getAttribute('aria-expanded') !== 'true') return;
        event.stopPropagation(); setOpen(group, false); add.focus({ preventScroll: true });
      });
      return paintReactions(group, item, false);
    }
    function syncReactions(node, item) {
      const prior = node.querySelector(':scope > .mc-comments__reactions');
      if (item?.status !== 'published' || !validReactions(item.reactions)) { prior?.remove(); return; }
      const shape = item.reactions.map(value => value.kind).join(), fields = [binding.sessionKey(), reacting.has(item.id), ...item.reactions.flatMap(value => [value.kind, value.count, value.selected])];
      if (unchanged(prior, fields)) return;
      if (prior?.dataset.kinds === shape) { built.set(paintReactions(prior, item), fields); return; }
      prior?.remove();
      const next = reactionGroup(item); next.dataset.kinds = shape; built.set(next, fields);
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
      const group = rowNode(id)?.querySelector('.mc-comments__reactions');
      if (group) setOpen(group, false);
      if (reaction) pop(group?.querySelector(`[data-reaction="${kind}"]`));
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
          const now = rowNode(id)?.querySelector('.mc-comments__reactions');
          if (now) (now.querySelector(`[data-reaction="${kind}"]:not([hidden])`) ?? more(now)).focus({ preventScroll: true });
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
