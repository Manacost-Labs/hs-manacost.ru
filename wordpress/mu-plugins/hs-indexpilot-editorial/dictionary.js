(() => {
  'use strict';
  const json = document.getElementById('hs-dict');
  if (!json) return;
  const form = document.createElement('form');
  json.form.before(form);
  function node(parent, tag, text = '') {
    const element = document.createElement(tag);
    element.textContent = text;
    parent.append(element);
    return element;
  }
  node(form, 'h3', 'Новое правило');
  node(form, 'p', 'Выберите рубрику, метку или обе. Для правила с несколькими рубриками используйте полный словарь ниже.');
  const fields = {};
  function field(key, label, type = 'input') {
    const group = node(form, 'p');
    const caption = node(group, 'label', label);
    const input = node(group, type);
    input.id = caption.htmlFor = 'hs-rule-' + key;
    input.className = 'large-text';
    fields[key] = input;
    return input;
  }
  const status = node(form, 'p');
  status.setAttribute('role', 'status');
  for (const [key, title] of [['categories', 'Рубрика'], ['tags', 'Метка']]) {
    const search = field(key + '-search', title + ' — поиск по названию');
    search.type = 'search';
    const select = field(key, title, 'select');
    select.add(new Option('Без ограничения', ''));
    let timer;
    search.oninput = () => {
      clearTimeout(timer);
      select.length = 1;
      const query = search.value.trim();
      if (!query) return;
      timer = setTimeout(async () => {
        try {
          const terms = await window.wp.apiFetch({path: '/wp/v2/' + key + '?per_page=20&search=' +
            encodeURIComponent(query) + '&_fields=id,name,slug'});
          if (query !== search.value.trim()) return;
          select.length = 1;
          for (const term of terms) {
            if (key !== 'tags' || term.slug !== 'home') select.add(new Option(term.name + ' (#' + term.id + ')', term.id));
          }
          status.textContent = select.length > 1 ? 'Выберите результат в списке.' : 'Совпадений нет.';
        } catch {
          status.textContent = 'Поиск недоступен. Можно указать ID в полном словаре.';
        }
      }, 300);
    };
  }
  for (const [key, title] of Object.entries({topic: 'Тема', format: 'Формат игры', intent: 'Что читатель хочет узнать',
    hub: 'Путь к разделу, например /hearthstone-top-decks/'})) field(key, title).required = true;
  const priority = field('priority', 'Приоритет при равном числе ID (0–10000, по умолчанию 0)');
  Object.assign(priority, {type: 'number', min: '0', max: '10000', step: '1'});
  const lists = {queries: 'Запросы, основной первым', questions: 'Вопросы читателя', synonyms: 'Синонимы'};
  for (const [key, label] of Object.entries(lists)) {
    field(key, label + ' — по одному на строку', 'textarea').required = key !== 'synonyms';
  }
  node(form, 'button', 'Проверить новое правило').className = 'button button-primary';
  form.onsubmit = event => {
    event.preventDefault();
    let rows;
    try { rows = JSON.parse(json.value); } catch { rows = null; }
    if (!Array.isArray(rows)) {
      status.textContent = 'Исправьте JSON полного словаря.';
      json.focus();
      return;
    }
    const row = {};
    for (const key of ['categories', 'tags']) row[key] = fields[key].value ? [Number(fields[key].value)] : [];
    if (!row.categories.length && !row.tags.length) {
      status.textContent = 'Выберите рубрику или метку из списка.';
      fields['categories-search'].focus();
      return;
    }
    for (const key of ['topic', 'format', 'intent', 'hub']) row[key] = fields[key].value.trim();
    for (const key of Object.keys(lists)) row[key] = fields[key].value.split('\n').map(s => s.trim()).filter(Boolean);
    if (priority.value) row.priority = priority.valueAsNumber;
    const candidate = JSON.stringify([...rows, row]);
    if (rows.length >= 256 || new TextEncoder().encode(candidate).length > 524288) {
      status.textContent = 'Словарь вмещает до 256 правил и 512 КиБ. Сократите полный словарь.';
      json.focus();
      return;
    }
    json.value = candidate;
    json.form.requestSubmit();
  };
})();
