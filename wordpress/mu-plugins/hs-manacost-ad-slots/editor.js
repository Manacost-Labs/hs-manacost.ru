(($) => {
  'use strict';

  const places = (window.hsAdSlotsEditor && window.hsAdSlotsEditor.places) || [];
  const bySlot = {};
  places.forEach(place => { bySlot[place.slot] = place; });
  // A text link sits inside a sentence: it stays plain text in the visual editor.
  const INLINE = ['text_link'];

  const insert = text => {
    if (window.wp && window.wp.media && window.wp.media.editor && window.wp.media.editor.insert) {
      window.wp.media.editor.insert(text);
    } else if (typeof window.send_to_editor === 'function') {
      window.send_to_editor(text);
    }
  };

  let dialog;
  const build = () => {
    dialog = $('<dialog class="hs-ad-pick" aria-labelledby="hs-ad-pick-title"></dialog>');
    const head = $('<div class="hs-ad-pick__head"></div>')
      .append($('<h2 id="hs-ad-pick-title"></h2>').text('Рекламное место в статье'))
      .append($('<button type="button" class="button-link hs-ad-pick__close"></button>').text('Закрыть'));
    const hint = $('<p class="hs-ad-pick__hint"></p>').text('Блок встанет туда, где стоит курсор. В редакторе он виден как плашка «Реклама», а читатели видят его, только пока на этом месте стоит реклама.');
    const list = $('<ul class="hs-ad-pick__list"></ul>');
    places.forEach(place => {
      const item = $('<li class="hs-ad-pick__item"></li>');
      if (place.thumb) item.append($('<img alt="" loading="lazy" width="72" height="72">').attr('src', place.thumb));
      const body = $('<div class="hs-ad-pick__body"></div>')
        .append($('<strong></strong>').text(place.title))
        .append($('<span class="hs-ad-pick__where"></span>').text(place.where))
        .append($('<span class="hs-ad-pick__status"></span>').toggleClass('is-live', !!place.live).text(place.status));
      const actions = $('<div class="hs-ad-pick__actions"></div>')
        .append($('<button type="button" class="button button-primary"></button>').text('Вставить сюда').attr('data-slot', place.slot))
        .append($('<a target="_blank" rel="noopener"></a>').attr('href', place.edit).text(place.live ? 'Изменить рекламу ↗' : 'Поставить рекламу ↗'));
      list.append(item.append(body.append(actions)));
    });
    dialog.append(head, hint, list).appendTo('body');
    dialog.on('click', '.hs-ad-pick__close', () => dialog[0].close());
    dialog.on('click', '[data-slot]', function () {
      const slot = String($(this).attr('data-slot'));
      dialog[0].close();
      insert(`[hs_ad slot="${slot}"]`);
    });
    // A click on the backdrop closes the dialog.
    dialog.on('click', event => { if (event.target === dialog[0]) dialog[0].close(); });
  };

  $(document).on('click', '.hs-ad-pick-open', () => {
    if (!dialog) build();
    if (typeof dialog[0].showModal === 'function') dialog[0].showModal();
    else dialog.attr('open', '');
  });

  // In the visual editor the shortcode is shown as a labelled block.
  if (!window.wp || !window.wp.mce || !window.wp.mce.views || !window.wp.shortcode) return;
  window.wp.mce.views.register('hs_ad', {
    match(content) {
      let offset = 0;
      let found = window.wp.shortcode.next('hs_ad', content, offset);
      while (found) {
        const slot = found.shortcode.attrs.named.slot || '';
        if (INLINE.indexOf(slot) === -1) {
          return { index: found.index, content: found.content, options: { shortcode: found.shortcode } };
        }
        offset = found.index + found.content.length;
        found = window.wp.shortcode.next('hs_ad', content, offset);
      }
      return undefined;
    },
    initialize() {
      const slot = this.shortcode.attrs.named.slot || '';
      const place = bySlot[slot];
      const title = place ? place.title : `Неизвестное место «${slot}»`;
      const status = place ? (place.live ? place.status : 'Свободно — читатели блок не видят') : 'Такого места нет, на сайте ничего не появится';
      const box = $('<div></div>').attr('style', 'padding:12px 16px;border:2px dashed #c026d3;border-radius:8px;background:#fdf4ff;font:14px/1.4 -apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;color:#3b0764');
      box.append($('<strong></strong>').text(`Реклама · ${title}`)).append($('<div></div>').attr('style', 'margin-top:4px;font-size:12px;color:#6b21a8').text(status));
      this.render($('<div></div>').append(box).html());
    },
  });
})(jQuery);
