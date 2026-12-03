(($) => {
  'use strict';

  // Media library picker for the creative image.
  $('[data-hs-media]').each(function () {
    const box = $(this);
    const input = box.find('[data-hs-media-id]');
    const preview = box.find('[data-hs-media-preview]');
    const clear = box.find('[data-hs-media-clear]');
    let frame;

    // A banner with other proportions gets dark bars on the site: say so right away.
    const warn = (width, height) => {
      const size = String(box.attr('data-size') || '').split('×').map(Number);
      const note = box.find('[data-hs-media-warn]');
      if (size.length !== 2 || !size[0] || !size[1] || !width || !height) return note.prop('hidden', true);
      const need = size[0] / size[1];
      const have = width / height;
      if (Math.abs(have - need) / need <= 0.04) return note.prop('hidden', true);
      const where = have < need ? 'по бокам' : 'сверху и снизу';
      note.text(`Картинка ${width}×${height} по пропорциям не совпадает с местом ${size[0]}×${size[1]}: ${where} на сайте останутся тёмные полосы. Лучше сделать картинку точно в размер.`).prop('hidden', false);
    };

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
          warn(image.width, image.height);
        });
      }
      frame.open();
    });

    // Without a chosen picture a built-in place keeps the one it shows now.
    clear.on('click', () => {
      const keep = String(preview.attr('data-keep') || '');
      input.val('');
      box.find('[data-hs-media-warn]').prop('hidden', true);
      preview.empty().append(keep ? $('<img>', { src: keep, alt: '' }) : $('<span>').text('Картинка не выбрана'));
      clear.prop('hidden', true);
    });
  });

  // Copy a link or text from a read-only field; the message appears next to that button.
  $('[data-hs-copy]').on('click', function () {
    const field = $($(this).attr('data-hs-copy'));
    const near = $(this).siblings('.hs-ad-slots-admin__copied');
    const status = near.length ? near : $('.hs-ad-slots-admin__copied');
    const done = () => status.text('Скопировано ✓');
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

  // Copy a place description for an advertiser; the button confirms in its own label.
  const copyFallback = text => {
    const area = $('<textarea readonly>').val(text).css({ position: 'fixed', top: 0, left: '-9999px' }).appendTo('body');
    area[0].select();
    let copied = false;
    try {
      copied = document.execCommand('copy');
    } catch {
      copied = false;
    }
    area.remove();
    return copied;
  };
  $(document).on('click', '[data-hs-copy-text]', function () {
    const button = $(this);
    const text = String(button.attr('data-hs-copy-text') || '');
    const label = button.data('label') || button.text();
    const show = copied => {
      button.data('label', label).text(copied ? 'Скопировано ✓' : 'Не удалось скопировать');
      window.clearTimeout(button.data('timer'));
      button.data('timer', window.setTimeout(() => button.text(label), 2000));
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(() => show(true), () => show(copyFallback(text)));
      return;
    }
    show(copyFallback(text));
  });

  // Place list: state filter, and a click anywhere on a row opens the place.
  const listFilters = $('[data-hs-filter]');
  listFilters.on('click', function () {
    const filter = String($(this).attr('data-hs-filter'));
    listFilters.removeClass('is-active').attr('aria-pressed', 'false');
    $(this).addClass('is-active').attr('aria-pressed', 'true');
    $('.hs-ad-list__row').each(function () {
      const status = String($(this).attr('data-status'));
      $(this).prop('hidden', filter !== 'all' && status !== filter && status !== 'all');
    });
    $('[data-hs-section]').each(function () {
      $(this).prop('hidden', $(this).find('.hs-ad-list__row:not(.is-carousel):not([hidden])').length === 0);
    });
    $('.hs-ad-list__empty').prop('hidden', $('.hs-ad-list__row:not(.is-carousel):not([hidden])').length > 0);
  });
  $(document).on('click', '.hs-ad-list__row[data-href]', function (event) {
    if ($(event.target).closest('a, button, input, label').length) return;
    window.location.href = String($(this).attr('data-href'));
  });

  // Chart tooltip that follows the hovered day.
  $('.hs-ad-chart__box').each(function () {
    const box = $(this);
    const tip = box.find('.hs-ad-chart__tip');
    box.on('mousemove', '.hs-ad-chart__day', function (event) {
      const rect = box[0].getBoundingClientRect();
      tip.text(String($(this).attr('data-tip'))).prop('hidden', false)
        .css({ left: Math.min(event.clientX - rect.left + 12, rect.width - 180), top: Math.max(event.clientY - rect.top - 36, 0) });
      box.find('.hs-ad-chart__day').removeClass('is-hover');
      $(this).addClass('is-hover');
    });
    box.on('mouseleave', () => {
      tip.prop('hidden', true);
      box.find('.hs-ad-chart__day').removeClass('is-hover');
    });
  });

  // Showcase: filters and a proposal from the ticked places.
  const cards = $('.hs-ad-sc-admin__card');
  const groupButtons = $('[data-hs-sc-group]');
  const applyShowcase = () => {
    const group = String(groupButtons.filter('.is-active').attr('data-hs-sc-group') || '');
    const state = String($('[data-hs-sc-state]').val() || '');
    const device = String($('[data-hs-sc-device]').val() || '');
    cards.each(function () {
      const card = $(this);
      const show = (!group || card.attr('data-group') === group)
        && (!state || card.attr('data-state') === state)
        && (!device || String(card.attr('data-devices')).split(' ').indexOf(device) !== -1);
      card.prop('hidden', !show);
    });
    $('.hs-ad-sc-admin__none').prop('hidden', cards.filter(':not([hidden])').length > 0);
  };
  groupButtons.on('click', function () {
    groupButtons.removeClass('is-active').attr('aria-pressed', 'false');
    $(this).addClass('is-active').attr('aria-pressed', 'true');
    applyShowcase();
  });
  $('[data-hs-sc-state], [data-hs-sc-device]').on('change', applyShowcase);

  const bar = $('[data-hs-proposal]');
  const picked = () => $('[data-hs-pick]:checked');
  const updateBar = () => {
    const count = picked().length;
    bar.prop('hidden', count === 0);
    bar.find('[data-hs-proposal-count]').text(`Отмечено мест: ${count}`);
    bar.find('.hs-ad-sc-admin__done').text('');
  };
  $(document).on('change', '[data-hs-pick]', function () {
    $(this).closest('.hs-ad-sc-admin__card').toggleClass('is-picked', this.checked);
    updateBar();
  });
  bar.find('[data-hs-proposal-clear]').on('click', () => {
    picked().prop('checked', false).closest('.hs-ad-sc-admin__card').removeClass('is-picked');
    updateBar();
  });
  bar.find('[data-hs-proposal-copy]').on('click', () => {
    const places = picked().map((index, box) => `${index + 1}. ${String($(box).attr('data-text'))}`).get();
    const text = [
      `Здравствуйте! Предлагаем рекламу на Манакосте (${bar.attr('data-site')}) — сайте о Hearthstone.`,
      '',
      places.join('\n\n'),
      '',
      `Все места со скриншотами: ${bar.attr('data-showcase')}`,
      `Цены и охват: ${bar.attr('data-rates')}`,
      `Связь: ${bar.attr('data-mail')}`,
    ].join('\n');
    const done = copied => bar.find('.hs-ad-sc-admin__done').text(copied ? 'Предложение скопировано ✓' : 'Не удалось скопировать');
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(() => done(true), () => done(copyFallback(text)));
      return;
    }
    done(copyFallback(text));
  });

  // Confirmation before removing a creative.
  $('form[data-hs-confirm]').on('submit', function (event) {
    if (!window.confirm($(this).attr('data-hs-confirm'))) event.preventDefault();
  });
})(jQuery);
