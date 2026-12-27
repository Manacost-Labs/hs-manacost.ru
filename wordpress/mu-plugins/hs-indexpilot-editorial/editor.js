(() => {
  'use strict';
  const root = document.querySelector('#hs-ip');
  if (!root) return;
  const status = root.querySelector('[role=status]');
  const result = root.querySelector('.hs-ip-result');
  const value = id => document.getElementById(id)?.value.trim() || '';
  const add = (parent, tag, text) => {
    const node = document.createElement(tag);
    node.textContent = text;
    parent.append(node);
    return node;
  };
  function offer(id, label, suggestion) {
    const field = document.getElementById('indexpilot_' + id);
    if (!field || !suggestion) return;
    const line = add(result, 'p', suggestion + ' ');
    const apply = add(line, 'button', label);
    apply.type = 'button';
    apply.className = 'button';
    apply.onclick = () => {
      if (field.value.trim() && !window.confirm('Заменить заполненное поле?\n' + field.value)) return;
      field.value = suggestion;
      for (const type of ['input', 'change']) field.dispatchEvent(new Event(type, { bubbles: true }));
      status.textContent = 'Поле изменено. Для сохранения обновите запись.';
    };
  }
  function show({ brief, terms, cover_warnings }) {
    if (Array.isArray(cover_warnings) && cover_warnings.length) {
      for (const note of cover_warnings) {
        const line = add(result, 'p', '');
        add(line, 'strong', 'Обложка: ');
        line.append(document.createTextNode(note));
      }
    }
    if (!brief.topic) {
      status.textContent = brief.conflict ? 'Совпали несколько тем. Уточните рубрики и метки.' :
        'Нет однозначной темы. Проверьте сочетание рубрик и меток.';
      return;
    }
    status.textContent = brief.topic + ' · ' + terms.join(', ');
    add(result, 'p', brief.intent);
    add(result, 'p', 'Фразы для ориентира. Используйте только подходящие по смыслу.');
    const list = add(result, 'ul', '');
    const editor = window.tinymce?.get('content');
    const body = editor && !editor.isHidden() ? editor.getContent({format: 'text'}) : value('content');
    const text = (value('title') + ' ' + body).toLowerCase();
    for (const query of brief.queries) {
      add(list, 'li', query + (text.includes(query.toLowerCase()) ? ' — есть в тексте или заголовке' : ''));
    }
    if (brief.synonyms?.length) add(result, 'p', 'Синонимы — ' + brief.synonyms.join(', '));
    add(result, 'strong', 'Дайте короткий ответ в начале. Проверьте факты и отделите мнение от статистики.');
    const questions = add(result, 'ul', '');
    for (const q of brief.questions) add(questions, 'li', '• ' + q);
    const link = add(result, 'a', 'Раздел для внутренней ссылки — ' + brief.hub);
    if (/^\/(?![\/\\])/.test(brief.hub)) {
      link.href = brief.hub;
      link.target = '_blank';
      link.rel = 'noopener';
    }
    offer('focus_keyword', 'Выбрать главный запрос', brief.queries[0]);
    offer('keywords', 'Внести похожие запросы', brief.queries.slice(1, 5).join(', '));
    offer('title', 'Взять заголовок статьи', value('title'));
    offer('description', 'Взять отрывок статьи', value('excerpt'));
    if (!value('excerpt')) add(result, 'p', 'Для описания заполните поле «Отрывок».');
  }
  let timer, controller;
  function refresh() {
    clearTimeout(timer);
    controller?.abort();
    result.replaceChildren();
    status.textContent = 'Проверяем рубрики и метки…';
    timer = setTimeout(async () => {
      controller = new AbortController();
      const { signal } = controller;
      const categories = [...document.querySelectorAll('#categorychecklist input:checked')].map(el => el.value);
      const tags = [value('tax-input-post_tag'), value('new-tag-post_tag')];
      const params = {
        action: 'hs_indexpilot_brief',
        post_id: root.dataset.post,
        _ajax_nonce: root.dataset.nonce,
        categories: categories.join(','),
        tags: tags.join(','),
      };
      if (document.getElementById('_thumbnail_id')) params.thumbnail_id = value('_thumbnail_id');
      if (document.getElementById('indexpilot_og_image_id')) params.og_image_id = value('indexpilot_og_image_id');
      const body = new URLSearchParams(params);
      try {
        const response = await fetch(window.ajaxurl, { method: 'POST', body, signal });
        const data = await response.json();
        if (!data.success) throw new Error();
        if (!signal.aborted) show(data.data);
      } catch {
        if (!signal.aborted) {
          result.replaceChildren();
          status.textContent = 'Подсказки недоступны. Повторите попытку или обновите страницу.';
        }
      }
    }, 350);
  }
  document.addEventListener('change', event => {
    if (event.target.matches('#categorydiv input, #tax-input-post_tag, #_thumbnail_id, #indexpilot_og_image_id')) refresh();
  });
  document.addEventListener('input', event => {
    if (event.target.matches('#new-tag-post_tag, #title, #excerpt')) refresh();
  });
  const tags = document.querySelector('#tagsdiv-post_tag .tagchecklist');
  if (tags) new MutationObserver(refresh).observe(tags, {childList: true, subtree: true});
  const featured = document.querySelector('#postimagediv .inside');
  if (featured) new MutationObserver(refresh).observe(featured, {childList: true, subtree: true});
  const ogCard = document.querySelector('[data-indexpilot-card-image]');
  if (ogCard) new MutationObserver(refresh).observe(ogCard, {childList: true, subtree: true});
  root.querySelector('button').onclick = refresh;
  refresh();
})();
