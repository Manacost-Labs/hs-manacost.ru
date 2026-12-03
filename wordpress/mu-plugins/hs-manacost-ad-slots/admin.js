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

  // Header carousel preview: the same order and delay as on the site.
  $('[data-hs-carousel]').each(function () {
    const root = $(this);
    const slides = root.find('.hs-ad-board__slide');
    const order = root.find('.hs-ad-board__order li');
    const bar = root.find('.hs-ad-board__progress i');
    let delay = Math.min(30000, Math.max(3000, Number(root.attr('data-interval')) || 6000));
    let active = 0;
    let timer;
    let paused = false;
    if (slides.length < 2) return;
    const show = index => {
      active = index;
      slides.removeClass('is-active').eq(index).addClass('is-active');
      order.removeClass('is-active').eq(index).addClass('is-active');
      bar.css({ transition: 'none', width: 0 });
      window.clearTimeout(timer);
      if (paused) return;
      void bar[0].offsetWidth;
      bar.css({ transition: `width ${delay}ms linear`, width: '100%' });
      timer = window.setTimeout(() => show((active + 1) % slides.length), delay);
    };
    root.find('.hs-ad-board__stage').on('mouseenter', () => {
      paused = true;
      window.clearTimeout(timer);
      bar.css({ transition: 'none', width: bar.width() });
    }).on('mouseleave', () => {
      paused = false;
      show(active);
    });
    order.find('button').on('click', function () {
      show(Number($(this).attr('data-index')));
    });
    // A new delay typed in the field is previewed before saving.
    root.find('#hs-ad-seconds').on('input', function () {
      const seconds = Number($(this).val());
      if (seconds >= 3 && seconds <= 30) {
        delay = seconds * 1000;
        show(active);
      }
    });
    show(0);
  });

  // Confirmation before removing a creative.
  $('form[data-hs-confirm]').on('submit', function (event) {
    if (!window.confirm($(this).attr('data-hs-confirm'))) event.preventDefault();
  });
})(jQuery);
