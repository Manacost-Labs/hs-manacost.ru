(() => {
  'use strict';
  const root = document.querySelector('.hs-report');
  if (!root) return;
  const form = root.querySelector('form');
  const field = form.elements.query;
  const status = root.querySelector('[role=status]');
  const result = root.querySelector('.hs-report-result');
  const heroes = {
    'death-knight': 'Рыцарь смерти', 'demon-hunter': 'Охотник на демонов', priest: 'Жрец',
    warrior: 'Воин', hunter: 'Охотник', paladin: 'Паладин', druid: 'Друид',
    shaman: 'Шаман', mage: 'Маг', rogue: 'Разбойник', warlock: 'Чернокнижник',
  };
  const labels = {
    'deathknight-hearthstone': heroes['death-knight'], 'oxotnik-na-demonov': heroes['demon-hunter'],
    zhrec: heroes.priest, 'lock-hearthstone': heroes.warlock, 'polya-srazhenij': 'Поля сражений',
    'volnyj-rezhim': 'Вольный режим', 'arena-hearthstone': 'Арена', 'top-decks-article': 'Стандарт',
    pot: 'Потасовка', novosti: 'Новости', 'meta-game': 'Мета',
  };
  const label = tag => labels[tag] || heroes[tag.replace(/-hearthstone$/, '')] || tag;
  const node = (type, text = '', cls = '') => {
    const element = document.createElement(type);
    element.textContent = text;
    if (cls) element.className = 'hs-report-' + cls;
    return element;
  };
  function bar(value, max) {
    const meter = node('progress');
    meter.max = max;
    meter.value = value;
    meter.setAttribute('aria-hidden', 'true');
    return meter;
  }
  function ranking(title, rows) {
    const panel = node('section');
    panel.append(node('h3', title));
    if (!rows.length) panel.append(node('p', 'Пока нет данных'));
    const format = new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 2 });
    for (const row of rows) {
      const item = node('div', '', 'rank');
      item.append(node('strong', label(row.tag)), node('span', format.format(row.score) + ' б.'),
        bar(row.score, rows[0].score),
        node('small', 'Статей — ' + row.reads + ' · От минуты — ' + row.longReads + ' · В закладках — ' + row.saved));
      panel.append(item);
    }
    return panel;
  }
  function duration(seconds) {
    if (!Number.isInteger(seconds) || seconds <= 0) return '—';
    const minutes = Math.floor(seconds / 60);
    if (minutes >= 60) return Math.floor(minutes / 60) + ' ч ' + minutes % 60 + ' мин';
    if (minutes) return minutes + ' мин' + (seconds % 60 ? ' ' + seconds % 60 + ' с' : '');
    return seconds + ' с';
  }
  function timeline(days, activeDays = []) {
    const dates = new Map(days.map(day => [day.date, { ...day }]));
    for (const { date, seconds } of activeDays) {
      if (!dates.has(date)) dates.set(date, { date, reads: 0, longReads: 0, saved: 0 });
      dates.get(date).seconds = seconds;
    }
    const panel = node('section');
    const table = node('table');
    const row = table.createTHead().insertRow();
    for (const title of ['Дата, UTC', 'На сайте', 'Статьи', 'От минуты', 'В закладках']) row.append(node('th', title));
    const max = Math.max(...days.map(day => day.reads));
    const body = table.createTBody();
    for (const day of [...dates.values()].sort((a, b) => b.date.localeCompare(a.date))) {
      const line = body.insertRow();
      const date = node('th', day.date.split('-').reverse().join('.'));
      date.scope = 'row';
      line.append(date);
      line.insertCell().textContent = duration(day.seconds);
      line.insertCell().append(bar(day.reads, max), String(day.reads));
      line.insertCell().textContent = day.longReads;
      line.insertCell().textContent = day.saved;
    }
    panel.append(node('h3', 'Активность по дням'), node('p', 'Время на сайте учитывает активность на разных страницах. Статьи показаны по дате последнего открытия. Прочерк означает, что замеров нет.'), table);
    return panel;
  }
  function suggestions(items) {
    const panel = node('section');
    panel.append(node('h3', 'Что предложить читателю'), node('p', 'По интересам и любимому классу. На главной подборка может отличаться.'));
    if (!items.length) panel.append(node('p', 'Среди последних публикаций нет подходящих непрочитанных статей.'));
    for (const item of items) {
      const url = new URL(item.path, location.origin);
      if (url.origin !== location.origin) continue;
      const link = node('a', item.title);
      link.href = url.href;
      link.referrerPolicy = 'no-referrer';
      const row = node('p', '', 'pick');
      row.append(link, node('small', label(item.tag)));
      panel.append(row);
    }
    return panel;
  }
  const filters = root.querySelector('.hs-report-filters');
  const back = root.querySelector('.hs-report-back');
  let page = 1;
  function filter(name, choices) {
    const label = node('label', name);
    const select = node('select');
    for (const [value, text] of choices) select.add(new Option(text, value));
    select.addEventListener('change', () => directory(1));
    label.append(select);
    filters.append(label);
    return select;
  }
  const hero = filter('Любимый класс', [['', 'Все классы'], ...Object.entries(heroes).sort((a, b) => a[1].localeCompare(b[1], 'ru'))]);
  const days = filter('Последнее чтение', [['45', 'За 45 дней'], ['30', 'За 30 дней'], ['7', 'За 7 дней'], ['1', 'За сутки']]);
  const order = filter('Сортировка', [['recent', 'Сначала недавние'], ['articles', 'Больше статей'],
    ['saved', 'Больше закладок'], ['days', 'Больше активных дней']]);
  function directory(next) {
    page = next;
    field.value = '';
    search([page, hero.value, days.value, order.value].join(':'), 'directory');
  }
  function button(text, click) {
    const item = node('button', text);
    item.type = 'button';
    item.className = 'button';
    item.addEventListener('click', click);
    return item;
  }
  function readers(rows, more) {
    const table = node('table', '', 'directory');
    const header = table.createTHead().insertRow();
    const columns = ['Читатель', 'Любимый класс', 'На сайте', 'Статей', 'Закладок', 'Дней чтения', 'Последнее чтение, UTC'];
    for (const name of columns) header.append(node('th', name));
    const body = table.createTBody();
    for (const reader of rows) {
      const row = body.insertRow();
      const open = button(reader.nickname + ' №' + reader.number, () => search(String(reader.number), 'number'));
      open.className = 'button-link';
      row.insertCell().append(open);
      const values = [heroes[reader.favoriteClass] || 'Не указан', duration(reader.activeSeconds), reader.articles, reader.saved, reader.days,
        reader.lastDate.split('-').reverse().join('.')];
      values.forEach((value, i) => {
        const cell = row.insertCell();
        cell.append(node('span', columns[i + 1]), String(value));
      });
    }
    const nav = node('div', '', 'pages');
    if (page > 1) nav.append(button('Назад', () => directory(page - 1)));
    nav.append(node('span', 'Страница ' + page));
    if (more) nav.append(button('Дальше', () => directory(page + 1)));
    status.textContent = rows.length ? 'Показатели за 45 дней · Читателей на странице — ' + rows.length :
      'Нет читателей с доступной аналитикой по этим условиям.';
    if (rows.length) result.append(table);
    if (page > 1 || more) result.append(nav);
  }
  function reading(rows) {
    const panel = node('section');
    panel.append(node('h3', 'Прочитанные статьи'), node('p', 'До 100 статей по дате последнего открытия, UTC. Время указано по достигнутому порогу.'));
    const list = node('ol', '', 'reading');
    for (const row of rows) {
      const item = node('li');
      const url = row.path && new URL(row.path, location.origin);
      if (url && url.origin === location.origin && row.title) {
        const link = node('a', row.title);
        link.href = url.href;
        link.referrerPolicy = 'no-referrer';
        item.append(link);
      } else item.append('Статья недоступна');
      const info = [row.date.split('-').reverse().join('.'), row.seconds === 60 ? 'От минуты' : 'От 15 секунд'];
      if (row.saved) info.push('В закладках');
      item.append(node('small', info.join(' · ')));
      list.append(item);
    }
    panel.append(list);
    if (rows.length > 10) {
      list.classList.add('hs-report-short');
      const toggle = button('Все статьи (' + rows.length + ')', () => {
        const short = list.classList.toggle('hs-report-short');
        toggle.textContent = short ? 'Все статьи (' + rows.length + ')' : 'Свернуть список';
        toggle.setAttribute('aria-expanded', String(!short));
      });
      toggle.setAttribute('aria-expanded', 'false');
      panel.append(toggle);
    }
    return panel;
  }
  function display(report) {
    const title = 'Профиль №' + report.number + ' · ' + report.nickname;
    const favorite = heroes[report.favoriteClass] || 'не указан';
    const stats = node('section', '', 'stats');
    const sum = key => report.activity.reduce((total, day) => total + day[key], 0);
    for (const [name, value] of [['На сайте', duration(report.activeSeconds)], ['Статей', report.articles], ['Дней чтения', report.activity.length],
      ['Чтений от минуты', sum('longReads')], ['В закладках', sum('saved')]]) {
      const stat = node('div');
      stat.append(node('strong', value), name);
      stats.append(stat);
    }
    const grid = node('div', '', 'grid');
    grid.append(ranking('Классы', report.classes), ranking('Темы и режимы', report.topics));
    result.replaceChildren(node('h2', title), node('p', 'Последние 45 дней · Любимый класс в анкете — ' + favorite),
      stats, grid, node('p', 'Время на сайте — оценка за 45 календарных дней по UTC. Фоновые вкладки и паузы после минуты без действий не учитываются. Баллы учитывают давность чтения, чтения от минуты и закладки. Одна статья может относиться и к классу, и к теме.'),
      reading(report.reading), suggestions(report.recommendations), timeline(report.activity, report.activeDays));
    status.textContent = 'Отчёт загружен для профиля №' + report.number;
  }
  let pending;
  function clear() {
    pending?.abort();
    result.replaceChildren();
    status.textContent = '';
    result.removeAttribute('aria-busy');
  }
  const empty = 'Нет доступного отчёта. Проверьте номер или ник. У читателя может быть отключён отчёт или ещё нет данных.';
  async function search(query, mode = form.elements.mode.value) {
    clear();
    const controller = new AbortController();
    pending = controller;
    result.setAttribute('aria-busy', 'true');
    const listing = mode === 'directory';
    filters.hidden = !listing;
    back.hidden = listing;
    status.textContent = listing ? 'Загружаем читателей…' : 'Ищем профиль…';
    const body = new URLSearchParams({ action: 'hs_reader_report', mode, query, hs_report_nonce: form.elements.hs_report_nonce.value });
    try {
      const response = await fetch(window.ajaxurl, { method: 'POST', body, signal: controller.signal,
        mode: 'same-origin', cache: 'no-store', redirect: 'error' });
      if (controller.signal.aborted) return;
      if (response.status === 403) {
        status.textContent = 'Проверьте права доступа и обновите страницу.';
        return;
      }
      if (response.status === 400) {
        status.textContent = 'Введите положительный номер профиля или точный ник до 40 символов.';
        return;
      }
      const payload = await response.json();
      if (controller.signal.aborted) return;
      if (!response.ok || !payload.success) throw new Error();
      if (listing) {
        readers(payload.data.readers, payload.data.more);
        if (document.activeElement === document.body && !initial) filters.querySelector('select').focus();
        initial = false;
        return;
      }
      const { matches, report } = payload.data;
      if (matches?.length === 1) return search(String(matches[0]), 'number');
      if (matches?.length) {
        status.textContent = 'Выберите номер профиля. Показано до 10 совпадений.';
        for (const number of matches) {
          const button = node('button', '№' + number);
          button.className = 'button';
          button.addEventListener('click', () => search(String(number), 'number'));
          result.append(button);
        }
      } else if (report) {
        display(report);
        const heading = result.querySelector('h2');
        heading.tabIndex = -1;
        heading.focus();
      }
      else status.textContent = empty;
    } catch {
      if (!controller.signal.aborted) {
        status.textContent = 'Не удалось получить отчёт. Повторите поиск позже.';
        result.replaceChildren(button('Повторить', () => search(query, mode)));
      }
    } finally {
      if (controller === pending) result.removeAttribute('aria-busy');
    }
  }
  form.addEventListener('submit', event => {
    event.preventDefault();
    search(field.value.trim());
  });
  let initial = true;
  back.addEventListener('click', () => directory(page));
  function resetResults() {
    clear();
    back.hidden = false;
    filters.hidden = true;
  }
  field.addEventListener('input', resetResults);
  form.elements.mode.addEventListener('change', () => { resetResults(); field.value = ''; field.focus(); });
  directory(1);
  window.addEventListener('pageshow', event => { if (event.persisted) directory(page); });
  window.addEventListener('pagehide', () => { clear(); form.reset(); });
})();
