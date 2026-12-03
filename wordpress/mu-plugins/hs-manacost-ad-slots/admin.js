(($) => {
  'use strict';

  // Media library picker for the creative image.
  $('[data-hs-media]').each(function () {
    const box = $(this);
    const input = box.find('[data-hs-media-id]');
    const preview = box.find('[data-hs-media-preview]');
    const clear = box.find('[data-hs-media-clear]');
    let frame;

    box.find('[data-hs-media-pick]').on('click', () => {
      if (!window.wp || !window.wp.media) return;
      if (!frame) {
        frame = window.wp.media({ title: 'Картинка для рекламного места', library: { type: 'image' }, button: { text: 'Выбрать' }, multiple: false });
        frame.on('select', () => {
          const image = frame.state().get('selection').first().toJSON();
          const size = (image.sizes && (image.sizes.large || image.sizes.full)) || image;
          input.val(String(image.id));
          preview.empty().append($('<img>', { src: size.url, alt: '' }));
          clear.prop('hidden', false);
          box.find('[data-hs-media-pick]').text('Заменить картинку');
        });
      }
      frame.open();
    });

    // Without a chosen picture a built-in place keeps the one it shows now.
    clear.on('click', () => {
      const keep = String(preview.attr('data-keep') || '');
      input.val('');
      preview.empty().append(keep ? $('<img>', { src: keep, alt: '' }) : $('<span>').text('Картинка не выбрана'));
      clear.prop('hidden', true);
    });
  });

  // Copy the showcase link.
  $('[data-hs-copy]').on('click', function () {
    const field = $($(this).attr('data-hs-copy'));
    const status = $('.hs-ad-slots-admin__copied');
    const done = () => status.text('Ссылка скопирована');
    const value = String(field.val() || '');
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(value).then(done, () => {
        field.trigger('select');
        status.text('Выделено — нажмите Ctrl+C');
      });
      return;
    }
    field.trigger('select');
    status.text('Выделено — нажмите Ctrl+C');
  });

  // Confirmation before removing a creative.
  $('form[data-hs-confirm]').on('submit', function (event) {
    if (!window.confirm($(this).attr('data-hs-confirm'))) event.preventDefault();
  });
})(jQuery);
