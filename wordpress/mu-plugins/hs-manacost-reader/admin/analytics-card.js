/* Parts shared by the list and the report of one reader. Every text goes through textContent. */
window.hsReaderReport = (() => {
  'use strict';
  const root = document.querySelector('.hs-report');
  if (!root) return {};
  const names = Object.fromEntries([...root.querySelector('[name=hero]').options].slice(1).map(item => [item.value, item.text]));
  // Article tags that differ from «class-hearthstone».
  const tags = { 'deathknight-hearthstone': 'death-knight', 'oxotnik-na-demonov': 'demon-hunter', zhrec: 'priest', 'lock-hearthstone': 'warlock' };
  const topics = {
    'polya-srazhenij': 'Поля сражений', 'volnyj-rezhim': 'Вольный режим', 'arena-hearthstone': 'Арена',
    'top-decks-article': 'Стандарт', pot: 'Потасовка', novosti: 'Новости', 'meta-game': 'Мета',
  };
  const classOf = tag => tags[tag] ?? tag.replace(/-hearthstone$/, '');
  const dayMs = 86400000;

  function node(type, text = '', cls = '') {
    const element = document.createElement(type);
    element.textContent = text;
    if (cls) element.className = 'hs-report-' + cls;
    return element;
  }
  const number = value => new Intl.NumberFormat('ru-RU').format(value);
  const rules = new Intl.PluralRules('ru');
  const plural = (value, one, few, many) => ({ one, few })[rules.select(value)] ?? many;
  function duration(seconds) {
    if (!seconds) return '—';
    if (seconds < 60) return seconds + ' с';
    const minutes = Math.floor(seconds / 60);
    const hours = Math.floor(minutes / 60);
    const rest = minutes % 60 ? minutes % 60 + ' мин' : '';
    return hours ? [number(hours) + ' ч', hours < 100 && rest].filter(Boolean).join(' ') : rest;
  }
  const iso = time => new Date(time).toISOString().slice(0, 10);
  const short = new Intl.DateTimeFormat('ru-RU', { day: 'numeric', month: 'short', timeZone: 'UTC' });
  const calendar = date => short.format(new Date(date)).replace('.', '');
  function day(date) {
    if (date === iso(Date.now())) return 'сегодня';
    return date === iso(Date.now() - dayMs) ? 'вчера' : calendar(date);
  }

  function picture(src, size) {
    const image = node('img');
    Object.assign(image, { src, width: size, height: size, alt: '', loading: 'lazy', decoding: 'async' });
    return image;
  }
  function avatar({ number: id, avatarVersion }, size) {
    const own = /^[\w-]{32}$/.test(avatarVersion ?? '');
    const image = picture(own ? '/reader-api/v1/readers/' + id + '/avatar?v=' + avatarVersion : root.dataset.avatar, size);
    image.className = 'hs-report-avatar';
    image.addEventListener('error', () => { image.src = root.dataset.avatar; }, { once: true });
    return image;
  }
  function hero(slug) {
    if (!names[slug]) return null;
    const box = node('span', '', 'hero');
    box.append(picture(root.dataset.icons + slug.replace('-', '') + '.webp', 20), names[slug]);
    return box;
  }
  const subject = tag => hero(classOf(tag)) ?? node('span', topics[tag] ?? tag);

  function totals(items) {
    const strip = node('dl', '', 'totals');
    for (const [value, label] of items) {
      const item = node('div');
      item.append(node('dt', label), node('dd', value));
      strip.append(item);
    }
    return strip;
  }
  function panel(title, hint = '') {
    const box = node('section', '', 'panel');
    box.append(node('h3', title));
    if (hint) box.append(node('p', hint, 'hint'));
    return box;
  }
  function article({ title, path }) {
    const url = path && title ? new URL(path, location.origin) : null;
    if (url?.origin !== location.origin) return node('span', 'Статья недоступна', 'muted');
    const link = node('a', title);
    Object.assign(link, { href: url.href, target: '_blank', rel: 'noopener', referrerPolicy: 'no-referrer' });
    return link;
  }

  // Long lists open in place.
  function folded(list, limit) {
    const extra = [...list.children].slice(limit);
    if (!extra.length) return [list];
    for (const item of extra) item.hidden = true;
    const toggle = node('button', 'Показать все ' + list.children.length);
    toggle.type = 'button';
    toggle.className = 'button';
    toggle.setAttribute('aria-expanded', 'false');
    toggle.addEventListener('click', () => {
      const open = toggle.getAttribute('aria-expanded') !== 'true';
      for (const item of extra) item.hidden = !open;
      toggle.setAttribute('aria-expanded', String(open));
      toggle.textContent = open ? 'Свернуть' : 'Показать все ' + list.children.length;
    });
    return [list, toggle];
  }
  function reading(rows) {
    const box = panel('Прочитанные статьи');
    const list = node('ol', '', 'articles');
    for (const row of rows) {
      const item = node('li');
      const info = node('span', '', 'info');
      if (row.saved) info.append(node('span', 'в закладках', 'tag'));
      if (row.seconds === 60) info.append(node('span', 'от минуты', 'tag'));
      info.append(node('time', day(row.date)));
      item.append(article(row), info);
      list.append(item);
    }
    box.append(...folded(list, 10));
    return box;
  }
  function interests({ classes, topics: modes }) {
    const box = panel('Интересы', 'Недавние, долгие и сохранённые статьи весят больше.');
    for (const [title, rows] of [['Классы', classes], ['Темы и режимы', modes]]) {
      if (!rows.length) continue;
      const list = node('ul', '', 'ranks');
      for (const row of rows) {
        const item = node('li');
        const meter = node('span', '', 'meter');
        meter.style.setProperty('--share', row.score / rows[0].score);
        item.append(subject(row.tag), node('span', row.reads + ' ' + plural(row.reads, 'статья', 'статьи', 'статей'), 'muted'), meter);
        list.append(item);
      }
      box.append(node('h4', title), ...folded(list, 5));
    }
    return box;
  }
  function suggestions(items) {
    const box = panel('Что предложить');
    if (!items.length) box.append(node('p', 'Среди последних публикаций нет подходящих непрочитанных статей.', 'hint'));
    const list = node('ul', '', 'articles');
    for (const item of items) {
      const row = node('li');
      const info = node('span', '', 'info');
      info.append(subject(item.tag));
      row.append(article(item), info);
      list.append(row);
    }
    if (items.length) box.append(list);
    return box;
  }

  // At least two weeks, so that the first days of a new report do not look like one fat column.
  function timeline({ activity, activeDays }) {
    const known = new Map();
    for (const { date, seconds } of activeDays) known.set(date, { date, seconds, reads: 0, longReads: 0, saved: 0 });
    for (const item of activity) known.set(item.date, { ...known.get(item.date), ...item });
    const today = Date.parse(iso(Date.now()));
    const first = Math.min(today - 13 * dayMs, ...[...known.keys()].map(Date.parse));
    const days = [];
    for (let time = first; time <= today; time += dayMs) {
      days.push(known.get(iso(time)) ?? { date: iso(time), reads: 0, longReads: 0, saved: 0 });
    }
    return days;
  }
  const facts = [
    ['На сайте', item => duration(item.seconds)], ['Статьи', item => item.reads],
    ['От минуты', item => item.longReads], ['В закладках', item => item.saved],
  ];
  function daily(days) {
    const details = node('details');
    const table = node('table', '', 'days');
    const header = table.createTHead().insertRow();
    for (const title of ['Дата', ...facts.map(([name]) => name)]) {
      const cell = node('th', title);
      cell.scope = 'col';
      header.append(cell);
    }
    const body = table.createTBody();
    for (const item of days.filter(row => row.reads || row.seconds).reverse()) {
      const row = body.insertRow();
      const date = node('th', item.date.split('-').reverse().join('.'));
      date.scope = 'row';
      row.append(date, ...facts.map(([, value]) => node('td', String(value(item)))));
    }
    details.append(node('summary', 'Показать таблицей'), table);
    return details;
  }

  function svg(type, attributes, text = '') {
    const element = document.createElementNS('http://www.w3.org/2000/svg', type);
    for (const [name, value] of Object.entries(attributes)) element.setAttribute(name, value);
    element.textContent = text;
    return element;
  }
  const ceiling = (value, steps) => steps.find(step => step >= value) ?? steps.at(-1);
  const measures = [
    { title: 'Время на сайте', height: 120, value: item => (item.seconds ?? 0) / 60, steps: [2, 10, 20, 60, 120, 240, 480, 960, 1440], tick: value => duration(value * 60) },
    { title: 'Статьи', height: 64, value: item => item.reads, steps: [2, 4, 10, 20, 40, 100], tick: String },
  ];
  function column(x, base, width, height) {
    const r = Math.min(4, width / 2, height);
    return `M${x} ${base}v${r - height}q0 ${-r} ${r} ${-r}h${width - 2 * r}q${r} 0 ${r} ${r}v${height - r}z`;
  }
  // Two charts over the same days. Each has its own scale, the pointer reads both.
  function plot(days, width) {
    const left = 48;
    const band = (width - left) / days.length;
    const bar = Math.min(24, Math.max(2, band * 0.65));
    const shown = measures.filter(({ value }) => days.some(value));
    const canvas = svg('svg', { width, role: 'img', 'aria-label': 'Активность по дням, значения есть в таблице ниже' });
    const mark = svg('rect', { class: 'hs-report-mark', width: band, y: 0, visibility: 'hidden' });
    canvas.append(mark);
    let base = 0;
    for (const { title, height, value, steps, tick } of shown) {
      base += height + 40;
      const top = ceiling(Math.max(...days.map(value)), steps);
      canvas.append(svg('text', { class: 'hs-report-title', x: 0, y: base - height - 16 }, title));
      for (const part of [0, 0.5, 1]) {
        const y = Math.round(base - height * part) + 0.5;
        canvas.append(svg('line', { class: part ? 'hs-report-grid' : 'hs-report-base', x1: left, x2: width, y1: y, y2: y }));
        if (part) canvas.append(svg('text', { x: left - 8, y: y + 4, 'text-anchor': 'end' }, tick(top * part)));
      }
      days.forEach((item, index) => {
        const size = Math.min(1, value(item) / top) * height;
        if (size) canvas.append(svg('path', { class: 'hs-report-column', d: column(left + band * index + (band - bar) / 2, base, bar, Math.max(2, size)) }));
      });
    }
    const every = Math.ceil(56 / band);
    days.forEach((item, index) => {
      const back = days.length - 1 - index;
      if (back % every) return;
      const edge = !back && band < 44;
      canvas.append(svg('text', { x: edge ? width : left + band * (index + 0.5), y: base + 18, 'text-anchor': edge ? 'end' : 'middle' }, calendar(item.date)));
    });
    canvas.setAttribute('height', base + 24);
    mark.setAttribute('height', base);
    return { canvas, at: x => Math.min(days.length - 1, Math.max(0, Math.floor((x - left) / band))), mark, left, band };
  }
  function activity(data) {
    const box = panel('Активность по дням');
    const days = timeline(data);
    const chart = node('div', '', 'chart');
    const tip = node('div', '', 'tip');
    tip.hidden = true;
    let current;
    new ResizeObserver(([entry]) => {
      const width = Math.round(entry.contentRect.width);
      if (!width || current?.width === width) return;
      current = { width, ...plot(days, width) };
      chart.replaceChildren(current.canvas, tip);
    }).observe(chart);
    const hide = () => { tip.hidden = true; current?.mark.setAttribute('visibility', 'hidden'); };
    const show = event => {
      if (!current) return;
      const index = current.at(event.clientX - chart.getBoundingClientRect().left);
      const item = days[index];
      const x = current.left + current.band * index;
      current.mark.setAttribute('x', x);
      current.mark.setAttribute('visibility', 'visible');
      tip.replaceChildren(node('strong', calendar(item.date)));
      for (const [name, value] of facts) tip.append(node('span', name), node('b', String(value(item))));
      tip.hidden = false;
      tip.style.left = Math.max(0, Math.min(current.width - tip.offsetWidth, x + current.band / 2 - tip.offsetWidth / 2)) + 'px';
    };
    for (const type of ['pointermove', 'pointerdown']) chart.addEventListener(type, show);
    for (const type of ['pointerleave', 'pointercancel']) chart.addEventListener(type, hide);
    box.append(chart, daily(days));
    return box;
  }

  function person(data) {
    const box = node('header', '', 'person');
    const about = node('div');
    const title = node('h2', data.nickname);
    title.tabIndex = -1;
    const info = node('p');
    info.append('№' + data.number);
    const favorite = hero(data.favoriteClass);
    if (favorite) info.append(favorite);
    if (data.reading.length) info.append(node('span', 'последнее чтение — ' + day(data.reading[0].date)));
    about.append(title, info);
    const profile = node('a', 'Профиль на сайте');
    Object.assign(profile, { className: 'button', href: '/account/id' + data.number + '/', target: '_blank', rel: 'noopener' });
    box.append(avatar(data, 72), about, profile);
    return box;
  }
  function method() {
    const details = node('details', '', 'method');
    const list = node('ul');
    for (const text of [
      'Показатели охватывают последние 45 дней, даты указаны по UTC.',
      'Время на сайте считается в открытой вкладке. После минуты без действий отсчёт останавливается.',
      'Статья попадает в отчёт после 15 секунд чтения. Отметка «от минуты» означает минуту и больше.',
      'Статья стоит в том дне, когда её открывали последний раз. В списке до 100 статей.',
      'Подборка на главной может отличаться от предложенных статей.',
    ]) list.append(node('li', text));
    details.append(node('summary', 'Как считаются показатели'), list);
    return details;
  }
  function card(data) {
    const box = node('article');
    const sum = key => data.activity.reduce((total, item) => total + item[key], 0);
    const long = sum('longReads');
    const saved = sum('saved');
    const count = data.activity.length;
    const articles = node('div');
    articles.append(reading(data.reading), suggestions(data.recommendations));
    const columns = node('div', '', 'columns');
    columns.append(articles, interests(data));
    box.append(person(data), totals([
      [duration(data.activeSeconds), 'на сайте'],
      [number(data.articles), plural(data.articles, 'статья', 'статьи', 'статей')],
      [number(long), plural(long, 'чтение от минуты', 'чтения от минуты', 'чтений от минуты')],
      [number(saved), plural(saved, 'закладка', 'закладки', 'закладок')],
      [number(count), plural(count, 'день чтения', 'дня чтения', 'дней чтения')],
    ]), activity(data), columns, method());
    return box;
  }

  return { node, avatar, hero, duration, day, number, plural, totals, card };
})();
