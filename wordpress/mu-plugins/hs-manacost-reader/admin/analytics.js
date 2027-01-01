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
  function timeline(days) {
    const panel = node('section');
    const table = node('table');
    const row = table.createTHead().insertRow();
    for (const title of ['Дата, UTC', 'Статьи', 'От минуты', 'В закладках']) row.append(node('th', title));
    const max = Math.max(...days.map(day => day.reads));
    const body = table.createTBody();
    for (const day of [...days].reverse()) {
      const line = body.insertRow();
      const date = node('th', day.date.split('-').reverse().join('.'));
      date.scope = 'row';
      line.append(date);
      line.insertCell().append(bar(day.reads, max), String(day.reads));
      line.insertCell().textContent = day.longReads;
      line.insertCell().textContent = day.saved;
    }
    panel.append(node('h3', 'Активность по дням'), node('p', 'Только активные дни. Каждая статья учтена по дате последнего открытия.'), table);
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
  function display(report) {
    const title = 'Профиль №' + report.number;
    const favorite = heroes[report.favoriteClass] || 'не указан';
    const stats = node('section', '', 'stats');
    const sum = key => report.activity.reduce((total, day) => total + day[key], 0);
    for (const [name, value] of [['Статей', report.articles], ['Активных дней', report.activity.length],
      ['Чтений от минуты', sum('longReads')], ['В закладках', sum('saved')]]) {
      const stat = node('div');
      stat.append(node('strong', value), name);
      stats.append(stat);
    }
    const grid = node('div', '', 'grid');
    grid.append(ranking('Классы', report.classes), ranking('Темы и режимы', report.topics));
    result.replaceChildren(node('h2', title), node('p', 'Последние 45 дней · Любимый класс в анкете — ' + favorite),
      stats, grid, node('p', 'Баллы учитывают давность чтения, чтения от минуты и закладки. Одна статья может относиться и к классу, и к теме.'),
      suggestions(report.recommendations), timeline(report.activity));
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
    status.textContent = 'Ищем профиль…';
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
      } else if (report) display(report);
      else status.textContent = empty;
    } catch {
      if (!controller.signal.aborted) status.textContent = 'Не удалось получить отчёт. Повторите поиск позже.';
    } finally {
      if (controller === pending) result.removeAttribute('aria-busy');
    }
  }
  form.addEventListener('submit', event => {
    event.preventDefault();
    search(field.value.trim());
  });
  field.addEventListener('input', clear);
  form.elements.mode.addEventListener('change', () => { clear(); field.value = ''; field.focus(); });
  window.addEventListener('pagehide', () => { clear(); form.reset(); });
})();
