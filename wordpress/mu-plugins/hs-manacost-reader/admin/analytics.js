/* The list of readers, its filters and the switch to one reader's report (analytics-card.js). */
(() => {
  'use strict';
  const root = document.querySelector('.hs-report');
  if (!root) return;
  const { node, avatar, hero, duration, day, number, plural, totals, card } = window.hsReaderReport;
  const form = root.querySelector('form');
  const { search, hero: heroes, days, sort } = form.elements;
  const reset = form.querySelector('[type=reset]');
  const status = root.querySelector('[role=status]');
  const result = root.querySelector('.hs-report-result');
  const size = 20;
  const defaults = { page: '1', hero: '', days: '45', sort: 'recent' };
  // Title, order and a shorter label for phones.
  const columns = [
    ['Читатель'], ['Любимый класс'], ['На сайте', 'time'], ['Статьи', 'articles'],
    ['Закладки', 'saved'], ['Дни чтения', 'days', 'Дни'], ['Последнее чтение', 'recent', 'Читал'],
  ];
  let list = '#';
  let target = '';
  let pending;
  let typing;

  // The address keeps the open profile number, page and filters, so Back and reload work.
  // It is a fragment: the server never receives it. A nickname stays in the field.
  const params = () => new URLSearchParams(location.hash.slice(1));
  function address(changes) {
    const next = new URLSearchParams();
    const values = { page: '1', hero: heroes.value, days: days.value, sort: sort.value, ...changes };
    for (const [name, value] of Object.entries(values)) if (value !== defaults[name]) next.set(name, value);
    return '#' + next;
  }
  function go(hash) {
    if ((location.hash || '#') === hash) route();
    else location.hash = hash;
  }

  function button(text, click, cls = 'button') {
    const item = node('button', text);
    item.type = 'button';
    item.className = cls;
    item.addEventListener('click', click);
    return item;
  }
  function back() {
    const link = node('a', '← Все читатели', 'back');
    link.href = list;
    return link;
  }
  function message(text, kind = '', ...actions) {
    const box = node('div', '', 'message');
    if (kind === 'error') box.className += ' notice notice-error inline';
    box.append(node('p', text), ...actions);
    result.replaceChildren(box);
    status.textContent = text;
  }

  function heading([title, key]) {
    const cell = node('th');
    cell.scope = 'col';
    if (!key) {
      cell.textContent = title;
      return cell;
    }
    const active = sort.value === key;
    cell.className = 'hs-report-number';
    if (active) cell.setAttribute('aria-sort', 'descending');
    const order = button(title, () => { target = `[data-sort=${key}]`; go(address({ sort: key })); }, 'hs-report-sort');
    order.dataset.sort = key;
    cell.append(order);
    return cell;
  }
  function line(reader) {
    const row = node('tr');
    const cell = node('td', '', 'first');
    const who = node('div', '', 'who');
    const link = node('a', reader.nickname);
    link.href = '#reader=' + reader.number;
    const name = node('span');
    name.append(link, node('small', '№' + reader.number));
    who.append(avatar(reader, 36), name);
    cell.append(who);
    const favorite = node('td', '', 'favorite');
    favorite.append(hero(reader.favoriteClass) ?? node('span', 'Не указан', 'muted'));
    row.append(cell, favorite);
    const values = [duration(reader.activeSeconds), number(reader.articles), number(reader.saved), number(reader.days), day(reader.lastDate)];
    values.forEach((value, index) => {
      const [title, , label = title] = columns[index + 2];
      const fact = node('td', value, 'number');
      fact.dataset.label = label;
      if (value === '—' || value === '0') fact.classList.add('hs-report-muted');
      row.append(fact);
    });
    return row;
  }
  function pager(page, total) {
    const nav = node('nav', '', 'pager');
    nav.setAttribute('aria-label', 'Страницы списка');
    const last = Math.ceil(total / size);
    const from = (page - 1) * size + 1;
    nav.append(node('span', from + '–' + Math.min(total, page * size) + ' из ' + number(total)));
    if (last === 1) return nav;
    const step = (text, label, to) => {
      const item = button(text, () => { target = 'table'; go(address({ page: String(to) })); });
      item.setAttribute('aria-label', label);
      item.disabled = to < 1 || to > last;
      return item;
    };
    nav.append(step('‹', 'Предыдущая страница', page - 1), node('span', page + ' из ' + last), step('›', 'Следующая страница', page + 1));
    return nav;
  }
  function directory({ readers, total, sums }, page) {
    if (!total && page > 1) {
      // Replace the address, otherwise Back would return here again and again.
      history.replaceState(null, '', address());
      route();
      return;
    }
    if (!total) {
      message(reset.hidden ? 'Пока нет читателей с отчётом.' : 'Никого не нашли. Измените ник, номер или фильтры.');
      return;
    }
    const table = node('table', '', 'list');
    table.tabIndex = -1;
    table.append(node('caption', 'Читатели'));
    table.caption.className = 'screen-reader-text';
    table.createTHead().insertRow().append(...columns.map(heading));
    table.createTBody().append(...readers.map(line));
    const panel = node('div', '', 'panel');
    panel.append(table, pager(page, total));
    const active = document.activeElement;
    const idle = active === document.body || result.contains(active);
    result.replaceChildren(totals([
      [number(total), plural(total, 'читатель', 'читателя', 'читателей')],
      [duration(sums.activeSeconds), 'на сайте'],
      [number(sums.articles), plural(sums.articles, 'прочитанная статья', 'прочитанные статьи', 'прочитанных статей')],
      [number(sums.saved), plural(sums.saved, 'закладка', 'закладки', 'закладок')],
    ]), panel);
    status.textContent = 'Найдено: ' + total + '. Страница ' + page + '.';
    // Keep the place after a redraw: the opened row, the pressed heading or the top of a new page.
    const place = target && idle && result.querySelector(target);
    target = '';
    if (!place) return;
    place.focus({ preventScroll: place === table });
    if (place === table && panel.getBoundingClientRect().top < 0) panel.scrollIntoView();
  }
  function report(data, id) {
    if (!data) {
      message('Отчёта нет. Читатель ещё ничего не прочитал или отключил отчёт.', '', back());
      return;
    }
    result.replaceChildren(back(), card(data));
    target = `a[href="#reader=${id}"]`;
    status.textContent = 'Открыт отчёт читателя ' + data.nickname;
    result.querySelector('h2').focus();
  }

  function skeleton() {
    const box = node('div', '', 'panel');
    box.classList.add('hs-report-skeleton');
    for (let index = 0; index < 8; index++) box.append(node('div'));
    result.replaceChildren(box);
  }
  async function request(fields) {
    pending?.abort();
    const controller = new AbortController();
    pending = controller;
    if (!result.children.length || result.querySelector('noscript, .hs-report-message')) skeleton();
    result.setAttribute('aria-busy', 'true');
    status.textContent = 'Загрузка…';
    const body = new URLSearchParams({ action: 'hs_reader_report', hs_report_nonce: form.elements.hs_report_nonce.value, ...fields });
    try {
      const response = await fetch(window.ajaxurl, { method: 'POST', body, signal: controller.signal,
        mode: 'same-origin', cache: 'no-store', redirect: 'error' });
      const text = await response.text();
      // WordPress answers 403 to an expired form and a bare zero to a signed-out browser.
      if (response.status === 403 || text === '0') {
        message('Сеанс истёк или не хватает прав. Обновите страницу.', 'error');
        return undefined;
      }
      const payload = JSON.parse(text);
      if (!response.ok || !payload.success) throw new Error();
      return payload.data;
    } catch {
      if (!controller.signal.aborted) message('Не удалось загрузить данные.', 'error', button('Повторить', route), ...form.hidden ? [back()] : []);
      return undefined;
    } finally {
      if (controller === pending) result.removeAttribute('aria-busy');
    }
  }

  async function route() {
    clearTimeout(typing);
    const hash = params();
    const id = hash.get('reader') ?? '';
    const single = /^[1-9]\d{0,14}$/.test(id);
    form.hidden = single;
    if (single) {
      const data = await request({ number: id });
      if (data) report(data.report, id);
      return;
    }
    for (const [name, field] of Object.entries({ hero: heroes, days, sort })) {
      field.value = hash.get(name) ?? defaults[name];
      if (field.selectedIndex < 0) field.value = defaults[name];
    }
    const page = /^[1-9]\d{0,8}$/.test(hash.get('page')) ? hash.get('page') : '1';
    // A pasted tab is not accepted by the server.
    const text = search.value.replace(/\p{Cc}/gu, ' ').trim();
    list = address({ page });
    reset.hidden = !text && !heroes.value && days.value === defaults.days;
    const data = await request({ page, hero: heroes.value, days: days.value, sort: sort.value, search: text });
    if (data) directory(data, Number(page));
  }

  const filter = () => go(address());
  search.addEventListener('input', () => { clearTimeout(typing); typing = setTimeout(filter, 300); });
  for (const field of [heroes, days, sort]) field.addEventListener('change', filter);
  form.addEventListener('submit', event => { event.preventDefault(); filter(); });
  form.addEventListener('reset', () => setTimeout(() => { filter(); search.focus(); }));
  window.addEventListener('hashchange', route);
  // Leave no names behind in a page restored from the browser's memory.
  window.addEventListener('pagehide', () => { pending?.abort(); result.replaceChildren(); search.value = ''; });
  window.addEventListener('pageshow', event => { if (event.persisted) route(); });
  route();
})();
