(function () {
  'use strict';

  const documentRoot = document.documentElement;
  const rootSelectors = [
    '.td-post-content',
    '.tdb_single_content',
    '.entry-content',
    '.wp-block-post-content',
    '.mc-comments__list',
  ];
  const rootSelector = rootSelectors.join(',');
  const contentImageSelector = rootSelectors.map(selector => `${selector} img`).join(',');
  const initialImageSelector = [
    contentImageSelector,
    'img.td-modal-image',
    '.td-modal-image img',
    'img[data-hs-lightbox]',
    '[data-hs-lightbox] img',
    'a[data-hs-lightbox] video',
  ].join(',');
  const gallerySelector = [
    '.wp-block-gallery',
    '.hscl-gallery',
    '.gallery',
    '.su-carousel',
    '.tiled-gallery',
    '.td-lightbox-enabled',
    '.mc-comments__item',
  ].join(',');
  const forcedLinkSelector = [
    '.td-modal-image',
    '.gallery-icon > a',
    '.td-lightbox-enabled a',
    '.mc-comments__image-link',
    '[data-hs-lightbox]',
  ].join(',');
  const excludedSelector = [
    '[data-no-lightbox]',
    '.no-lightbox',
    '.hs-lost',
    '.custom-logo-link',
    '.td-main-logo',
    '.td-header-logo',
    '.td-a-rec',
    '.td-adspot-title',
    '.adsbygoogle',
    '.mc-comments__face',
    '.mc-comments__avatar',
    '.mc-profile__hero',
    '.mc-reader__setting',
    '.mc-reader__favorites-list',
    '.avatar',
    '[data-ad]',
    '[data-comments-attachment-preview]',
  ].join(',');
  const imageUrlPattern = /\.(?:avif|gif|jpe?g|png|webp)(?:$|[?#])/i;
  const defaultMessages = {
    title: 'Просмотр изображения',
    close: 'Закрыть',
    previous: 'Предыдущее изображение',
    next: 'Следующее изображение',
    openOriginal: 'Открыть оригинал',
    loading: 'Загрузка изображения',
    error: 'Не удалось загрузить изображение.',
    imageCount: '%1$d из %2$d',
    openImage: 'Открыть изображение: %s',
  };
  const messages = Object.assign({}, defaultMessages, window.hsManacostLightboxConfig || {});
  const reducedMotionQuery = typeof window.matchMedia === 'function' ? window.matchMedia('(prefers-reduced-motion: reduce)') : null;
  // Durations in ms. The backdrop and control fades in lightbox.css use the same values.
  const motion = {
    ease: 'cubic-bezier(0.2, 0.8, 0.2, 1)',
    open: 300,
    close: 260,
    swap: 200,
    fade: 180,
    shift: 14,
  };

  let dialog = null;
  let dialogNodes = null;
  let activeItems = [];
  let activeIndex = 0;
  let opener = null;
  let pointerStart = null;
  let shownOriginal = null;
  // Every open, close and shown image starts a new view; callbacks of an earlier view do nothing.
  let view = 0;
  let closing = false;
  let closeTimer = 0;
  let imageMotion = null;
  const preloadedSources = new Set();

  function safeUrl(value) {
    if (!value) return '';
    try {
      const url = new URL(value, document.baseURI);
      return ['http:', 'https:'].includes(url.protocol) ? url.href : '';
    } catch (_error) {
      return '';
    }
  }

  function looksLikeImageUrl(value) {
    return imageUrlPattern.test(value || '');
  }

  function imageDimensions(image) {
    return {
      width: Number(image.getAttribute('width')) || image.naturalWidth || image.videoWidth || 0,
      height: Number(image.getAttribute('height')) || image.naturalHeight || image.videoHeight || 0,
    };
  }

  function isExcluded(image, trigger) {
    if (image.closest(excludedSelector) || trigger.closest(excludedSelector)) return true;
    const control = image.closest('button, [role="button"]');
    if (control && control !== image) return true;
    const dimensions = imageDimensions(image);
    return dimensions.width > 0 && dimensions.height > 0 && dimensions.width <= 96 && dimensions.height <= 96;
  }

  function findImage(target) {
    if (!(target instanceof Element)) return null;
    if (target.matches('img')) return target;
    if (target.matches('video') && target.closest('a[data-hs-lightbox]')) return target;
    const link = target.closest('a');
    if (!link) return null;
    return link.querySelector('img') || (link.matches('[data-hs-lightbox]') ? link.querySelector('video') : null);
  }

  function itemFromImage(image) {
    if (image?.closest('[data-hs-lightbox-pair]')) return null;
    const contentRoot = image?.closest(rootSelector);
    const forcedContainer = image?.closest(forcedLinkSelector);
    if (!contentRoot && !forcedContainer) return null;

    const link = image.closest('a');
    const trigger = link || image;
    if (isExcluded(image, trigger)) return null;

    const forcedLink = Boolean(forcedContainer);
    const linkUrl = safeUrl(link?.getAttribute('href'));
    if (link && !forcedLink && !looksLikeImageUrl(linkUrl)) return null;

    const source = linkUrl || safeUrl(
      image.dataset.largeFile ||
      image.dataset.origFile ||
      image.dataset.full ||
      image.currentSrc ||
      image.getAttribute('src')
    );
    if (!source) return null;

    const figureCaption = image.closest('.gallery-item, .su-carousel-slide, figure')
      ?.querySelector('figcaption, .gallery-caption, .su-carousel-slide-title');
    const caption = (
      trigger.dataset.caption ||
      image.dataset.caption ||
      figureCaption?.textContent ||
      image.getAttribute('title') ||
      ''
    ).replace(/\s+/g, ' ').trim();
    const alt = (image.getAttribute('alt') || image.getAttribute('aria-label') || caption || messages.title).replace(/\s+/g, ' ').trim();

    return { alt, caption, image, source, trigger };
  }

  function itemFromTarget(target) {
    const zoom = target instanceof Element && target.closest('#hs-card-library .hscl-card__link + a[data-hs-lightbox]');
    if (zoom) {
      const image = zoom.previousElementSibling.querySelector('img');
      const source = safeUrl(zoom.getAttribute('href'));
      if (!image || !source || isExcluded(image, zoom)) return null;
      return { image, source, trigger: zoom, caption: zoom.dataset.caption || '', alt: image.alt || messages.title };
    }
    const image = findImage(target);
    return itemFromImage(image);
  }

  function enhanceItem(item) {
    const { trigger, alt } = item;
    trigger.dataset.hsLightboxTrigger = 'true';
    trigger.setAttribute('aria-haspopup', 'dialog');
    if (trigger.matches('img')) {
      trigger.setAttribute('role', 'button');
      trigger.setAttribute('tabindex', '0');
      trigger.setAttribute('aria-label', messages.openImage.replace('%s', alt));
    }
  }

  function enhance(root) {
    root.querySelectorAll(initialImageSelector).forEach(image => {
      const item = itemFromImage(image);
      if (item) enhanceItem(item);
    });
  }

  function itemsFor(item) {
    const group = item.trigger.closest(gallerySelector) || item.trigger.closest(rootSelector);
    if (!group) return [item];

    const items = [];
    const seen = new Set();
    group.querySelectorAll('img, a[data-hs-lightbox] video').forEach(image => {
      const adjacent = image.closest('.hscl-card__link')?.nextElementSibling;
      const candidate = adjacent?.matches('a[data-hs-lightbox]') ? itemFromTarget(adjacent) : itemFromImage(image);
      if (!candidate || seen.has(candidate.trigger)) return;
      seen.add(candidate.trigger);
      enhanceItem(candidate);
      items.push(candidate);
    });
    return items.length ? items : [item];
  }

  function icon(path) {
    return `<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="${path}"/></svg>`;
  }

  function createDialog() {
    const element = document.createElement('dialog');
    element.className = 'hs-lightbox';
    element.setAttribute('role', 'dialog');
    element.setAttribute('aria-modal', 'true');
    element.setAttribute('aria-labelledby', 'hs-lightbox-title');
    element.innerHTML = `
      <div class="hs-lightbox__surface">
        <h2 class="hs-lightbox__title" id="hs-lightbox-title"></h2>
        <div class="hs-lightbox__toolbar">
          <span class="hs-lightbox__counter" aria-live="polite"></span>
          <span class="hs-lightbox__tools"></span>
          <a class="hs-lightbox__original" target="_blank" rel="noopener">${icon('M14 3h7v7m0-7-9 9M5 5h5M5 5v14h14v-5')}<span class="hs-lightbox__original-label"></span></a>
          <button class="hs-lightbox__control hs-lightbox__close" type="button">${icon('M6 6l12 12M18 6 6 18')}</button>
        </div>
        <div class="hs-lightbox__stage">
          <button class="hs-lightbox__control hs-lightbox__nav hs-lightbox__previous" type="button">${icon('m15 18-6-6 6-6')}</button>
          <figure class="hs-lightbox__figure">
            <span class="hs-lightbox__loading" role="status"></span>
            <img class="hs-lightbox__image" alt="" decoding="async" fetchpriority="high" draggable="false">
            <figcaption class="hs-lightbox__caption"></figcaption>
            <p class="hs-lightbox__error" role="alert"></p>
          </figure>
          <button class="hs-lightbox__control hs-lightbox__nav hs-lightbox__next" type="button">${icon('m9 18 6-6-6-6')}</button>
          <div class="hs-lightbox__pair"></div>
        </div>
      </div>`;
    document.body.append(element);

    const nodes = {
      caption: element.querySelector('.hs-lightbox__caption'),
      close: element.querySelector('.hs-lightbox__close'),
      counter: element.querySelector('.hs-lightbox__counter'),
      error: element.querySelector('.hs-lightbox__error'),
      figure: element.querySelector('.hs-lightbox__figure'),
      image: element.querySelector('.hs-lightbox__image'),
      loading: element.querySelector('.hs-lightbox__loading'),
      next: element.querySelector('.hs-lightbox__next'),
      original: element.querySelector('.hs-lightbox__original'),
      pair: element.querySelector('.hs-lightbox__pair'),
      originalLabel: element.querySelector('.hs-lightbox__original-label'),
      previous: element.querySelector('.hs-lightbox__previous'),
      stage: element.querySelector('.hs-lightbox__stage'),
      title: element.querySelector('.hs-lightbox__title'),
      tools: element.querySelector('.hs-lightbox__tools'),
    };
    nodes.title.textContent = messages.title;
    nodes.close.setAttribute('aria-label', messages.close);
    nodes.previous.setAttribute('aria-label', messages.previous);
    nodes.next.setAttribute('aria-label', messages.next);
    nodes.originalLabel.textContent = messages.openOriginal;
    nodes.original.setAttribute('aria-label', messages.openOriginal);

    nodes.close.addEventListener('click', closeDialog);
    nodes.previous.addEventListener('click', () => showRelative(-1));
    nodes.next.addEventListener('click', () => showRelative(1));
    nodes.stage.addEventListener('pointerdown', event => {
      pointerStart = { id: event.pointerId, x: event.clientX, y: event.clientY };
    });
    nodes.stage.addEventListener('pointerup', handleSwipe);
    nodes.pair.addEventListener('click', event => {
      if (event.target === nodes.pair) closeDialog();
    });
    nodes.stage.addEventListener('click', event => {
      if (event.target === nodes.stage) closeDialog();
    });
    element.addEventListener('cancel', event => {
      // A tool with its own keys (an open list) takes the first close request (Escape, Android back) and
      // closes itself. A repeated request the browser marks non-cancelable closes the viewer as usual.
      if (event.cancelable && document.activeElement?.closest?.('[data-hs-lightbox-own-keys]')) {
        event.preventDefault();
        announce('cancel', { tools: dialogNodes.tools });
        return;
      }
      event.preventDefault();
      closeDialog();
    });
    // Whatever closed the dialog (closeDialog() or the browser itself), the page comes back.
    element.addEventListener('close', () => {
      if (!element.open) restorePage();
    });
    element.addEventListener('click', event => {
      if (event.target === element) closeDialog();
    });

    dialog = element;
    dialogNodes = nodes;
  }

  function formatCount(current, total) {
    return messages.imageCount.replace('%1$d', String(current)).replace('%2$d', String(total));
  }

  // A page picture loaded in CORS mode is reused only by a request in the same mode, so the viewer
  // copies its crossorigin attribute as it is now (the article image frame drops it after a failed CORS load).
  // Otherwise a hotlinked 20–50 MB GIF would download a second time.
  function corsModeOf(image) {
    return image?.getAttribute('crossorigin') ?? null;
  }

  function setCorsMode(image, mode) {
    if (mode === null) image.removeAttribute('crossorigin');
    else image.setAttribute('crossorigin', mode);
  }

  // A full-size file on a host without CORS fails in CORS mode: it loads once more as a plain image.
  function retryWithoutCors(image) {
    if (!image.hasAttribute('crossorigin')) return false;
    image.removeAttribute('crossorigin');
    return true;
  }

  function preloadAdjacent() {
    if (activeItems.length < 2) return;
    [-1, 1].forEach(offset => {
      const item = activeItems[(activeIndex + offset + activeItems.length) % activeItems.length];
      const mode = corsModeOf(item?.image);
      const key = `${mode}|${item?.source}`;
      if (item?.trigger?.dataset.zoomMedium || !item?.source || preloadedSources.has(key)) return;
      if (item.trigger.closest('.su-carousel, .gallery') && !item.source.startsWith(location.origin + '/')) return;
      preloadedSources.add(key);
      const preload = new Image();
      setCorsMode(preload, mode);
      preload.decoding = 'async';
      preload.fetchPriority = 'low';
      preload.src = item.source;
    });
  }

  // The page copy of the shown image steps aside, so a picture that cannot be
  // enlarged (a 760×100 separator) is not seen twice under the light backdrop.
  function markOriginal(image) {
    if (shownOriginal === image) return;
    shownOriginal?.removeAttribute('data-hs-lightbox-shown');
    shownOriginal = image || null;
    shownOriginal?.setAttribute('data-hs-lightbox-shown', 'true');
  }

  // Extensions (e.g. admin-only tools) follow the viewer through these events.
  function announce(type, detail) {
    dialog.dispatchEvent(new CustomEvent(`hs-lightbox:${type}`, { bubbles: true, detail }));
  }

  function prefersReducedMotion() {
    return Boolean(reducedMotionQuery?.matches) || typeof Element.prototype.animate !== 'function';
  }

  function isOnScreen(rect) {
    return rect.width > 0 && rect.height > 0 && rect.bottom > 0 && rect.right > 0 && rect.top < window.innerHeight && rect.left < window.innerWidth;
  }

  // The translate and scale that lay a box placed at `to` exactly over `from` (FLIP).
  function flipTransform(from, to) {
    if (!(from.width > 0 && from.height > 0 && to.width > 0 && to.height > 0)) return '';
    let scaleX = from.width / to.width;
    let scaleY = from.height / to.height;
    // A cropped page thumbnail has another shape: scale evenly rather than squash the picture.
    if (Math.abs(scaleX / scaleY - 1) > 0.04) scaleX = scaleY = Math.min(scaleX, scaleY);
    const x = from.left + from.width / 2 - (to.left + to.width / 2);
    const y = from.top + from.height / 2 - (to.top + to.height / 2);
    return `translate(${x}px, ${y}px) scale(${scaleX}, ${scaleY})`;
  }

  // Animates transform and opacity only; the layer hint lives exactly as long as the motion.
  function animate(element, keyframes, options) {
    element.style.willChange = 'transform, opacity';
    const animation = element.animate(keyframes, Object.assign({ easing: motion.ease }, options));
    const release = () => {
      if (!element.getAnimations().some(other => other !== animation && other.playState === 'running')) element.style.willChange = '';
    };
    animation.addEventListener('finish', release);
    animation.addEventListener('cancel', release);
    return animation;
  }

  function playImage(keyframes, options, kind, target = dialogNodes.image) {
    imageMotion?.animation.cancel();
    const animation = animate(target, keyframes, options);
    imageMotion = { animation, kind };
    return animation;
  }

  function removeGhosts() {
    dialogNodes.figure.querySelectorAll('.hs-lightbox__ghost').forEach(copy => {
      copy.getAnimations().forEach(animation => animation.cancel());
      copy.remove();
    });
  }

  function resetMotion() {
    view += 1;
    closing = false;
    window.clearTimeout(closeTimer);
    imageMotion?.animation.cancel();
    imageMotion = null;
    removeGhosts();
    dialog.classList.remove('is-visible');
  }

  // The backdrop and the controls fade in (CSS transitions): the hidden state gets one style pass first.
  function showDialog() {
    if (typeof dialog.showModal === 'function') dialog.showModal();
    else dialog.setAttribute('open', '');
    void getComputedStyle(dialog).opacity;
    dialog.classList.add('is-visible');
  }

  // The picture grows from its exact place and size on the page to its place in the viewer.
  function zoomIn(pageImage, target = dialogNodes.image) {
    const from = pageImage?.isConnected ? pageImage.getBoundingClientRect() : null;
    const to = target.getBoundingClientRect();
    const transform = from && isOnScreen(from) ? flipTransform(from, to) : '';
    const keyframes = transform
      ? [{ transform }, { transform: 'none' }]
      : [{ opacity: 0, transform: 'scale(0.96)' }, { opacity: 1, transform: 'none' }];
    playImage(keyframes, { duration: motion.open }, 'open', target);
  }

  function slideIn(direction, target) {
    playImage([
      { opacity: 0, transform: `translateX(${direction * motion.shift}px)` },
      { opacity: 1, transform: 'none' },
    ], { duration: motion.swap }, 'swap', target);
  }

  // The outgoing picture stays where it was, out of the layout, and fades away while the next one comes in.
  // An earlier copy still fading (a quick second press, or closing meanwhile) finishes its own fade.
  function crossfadeOut(direction) {
    const image = dialogNodes.image;
    if (prefersReducedMotion() || !image.classList.contains('is-ready')) return;
    const box = image.getBoundingClientRect();
    const frame = dialogNodes.figure.getBoundingClientRect();
    imageMotion?.animation.cancel();
    imageMotion = null;
    const copy = image.cloneNode(false);
    copy.className = image.classList.contains('is-framed') ? 'hs-lightbox__ghost is-framed' : 'hs-lightbox__ghost';
    copy.removeAttribute('style');
    copy.removeAttribute('fetchpriority');
    copy.alt = '';
    copy.setAttribute('aria-hidden', 'true');
    Object.assign(copy.style, {
      left: `${box.left - frame.left}px`,
      top: `${box.top - frame.top}px`,
      width: `${box.width}px`,
      height: `${box.height}px`,
    });
    // Holding an arrow key: only the previous outgoing copy keeps fading next to this one.
    const fading = dialogNodes.figure.querySelectorAll('.hs-lightbox__ghost');
    for (let index = 0; index < fading.length - 1; index += 1) {
      fading[index].getAnimations().forEach(animation => animation.cancel());
      fading[index].remove();
    }
    dialogNodes.figure.append(copy);
    animate(copy, [
      { opacity: 1, transform: 'none' },
      { opacity: 0, transform: `translateX(${-direction * motion.shift}px)` },
    ], { duration: motion.swap, fill: 'forwards' }).finished.then(() => copy.remove(), () => {});
  }

  function revealImage(item, mode, direction, state) {
    if (state.revealed || state.view !== view) return;
    state.revealed = true;
    const image = dialogNodes.image;
    const show = () => {
      if (state.view !== view || closing || !dialog.open) return;
      // On opening, the page copy steps aside only now, as the zoom takes its place: no hole before.
      if (mode === 'open') markOriginal(item.image);
      const preview = dialogNodes.figure.querySelector('.hs-lightbox__preview');
      // Both layers share the same grid cell. Keep the animation clock on upgrade.
      const effect = imageMotion?.animation.effect;
      if (preview && effect?.target === preview) effect.target = image;
      preview?.remove();
      image.classList.add('is-ready');
      if (!preview && !prefersReducedMotion()) {
        if (mode === 'open') zoomIn(item.image);
        else slideIn(direction);
      }
      preloadAdjacent();
    };
    // A decoded picture paints on the first frame of the motion, never a blank box.
    if (prefersReducedMotion() || typeof image.decode !== 'function') show();
    else image.decode().then(show, show);
  }

  // The card already painted on the page covers network and decode time. Upgrade it
  // independently of the original file and its 404 retries, including during swipes.
  function previewCard(item, mode, direction) {
    dialogNodes.figure.querySelector('.hs-lightbox__preview')?.remove();
    const medium = safeUrl(item.trigger?.dataset.zoomMedium);
    const previewSrc = item.image?.naturalWidth
      ? (item.image.currentSrc || item.image.src)
      : (item.image?.matches?.('video') ? safeUrl(item.image.getAttribute('poster')) : '');
    if (!medium || !previewSrc || !item.trigger.closest('#hs-card-library')) return;
    const preview = new Image();
    preview.alt = '';
    preview.className = 'hs-lightbox__preview';
    preview.src = previewSrc;
    dialogNodes.figure.append(preview);
    // Start immediately with the cached thumbnail, even on a slow connection.
    if (!prefersReducedMotion()) {
      if (mode === 'open') zoomIn(item.image, preview);
      else slideIn(direction, preview);
    }
    dialogNodes.loading.hidden = true;
    if (preview.src === medium || navigator.connection?.saveData) return;
    const probe = new Image();
    probe.onload = () => { if (preview.isConnected) preview.src = medium; };
    probe.src = medium;
  }

  function renderItem(mode, direction = 0) {
    const item = activeItems[activeIndex];
    const image = dialogNodes.image;
    view += 1;
    const state = { view, revealed: false };
    if (mode !== 'open') markOriginal(item.image);
    const hasGallery = activeItems.length > 1;
    dialogNodes.counter.textContent = hasGallery ? formatCount(activeIndex + 1, activeItems.length) : '';
    dialogNodes.previous.hidden = !hasGallery;
    dialogNodes.next.hidden = !hasGallery;
    dialogNodes.caption.textContent = item.caption;
    dialogNodes.caption.hidden = !item.caption;
    dialogNodes.original.href = item.source;
    dialogNodes.error.hidden = true;
    dialogNodes.error.textContent = '';
    dialogNodes.loading.hidden = false;
    dialogNodes.loading.textContent = messages.loading;
    image.classList.remove('is-ready');
    // Pictures the article frames (opaque, .hs-img-full) keep the same rounded corners and shadow here.
    image.classList.toggle('is-framed', Boolean(item.image?.classList.contains('hs-img-full')));
    image.alt = item.alt;

    image.onload = () => {
      if (state.view !== view) return;
      dialogNodes.loading.hidden = true;
      revealImage(item, mode, direction, state);
    };
    const backups = [...new Set([item.trigger?.dataset.zoomMedium, item.trigger?.dataset.zoomLegacy]
      .map(safeUrl).filter(url => url && url !== item.source))];
    image.onerror = () => {
      if (state.view !== view || retryWithoutCors(image)) return;
      if (backups.length) {
        const next = backups.shift();
        dialogNodes.original.href = next;
        image.src = next;
        return;
      }
      dialogNodes.loading.hidden = true;
      dialogNodes.figure.querySelector('.hs-lightbox__preview')?.remove();
      dialogNodes.error.hidden = false;
      dialogNodes.error.textContent = messages.error;
    };
    // A new mode with the previous picture still in src would fetch that picture again in the new
    // mode (and replace its cached copy): the old source goes first, so only the next picture loads.
    const corsMode = corsModeOf(item.image);
    if (corsModeOf(image) !== corsMode) {
      image.removeAttribute('src');
      setCorsMode(image, corsMode);
    }
    dialogNodes.figure.classList.toggle('is-library-card', Boolean(item.trigger?.closest('#hs-card-library') && item.trigger.dataset.zoomMedium));
    previewCard(item, mode, direction);
    image.src = item.source;
    if (image.complete && image.naturalWidth > 0) image.onload();
    announce('show', { image: item.image, source: item.source, alt: item.alt, tools: dialogNodes.tools });
  }

  function showRelative(offset) {
    if (activeItems.length < 2 || closing) return;
    window.getSelection?.()?.removeAllRanges();
    const direction = offset < 0 ? -1 : 1;
    crossfadeOut(direction);
    activeIndex = (activeIndex + offset + activeItems.length) % activeItems.length;
    renderItem('swap', direction);
  }

  function handleSwipe(event) {
    if (!pointerStart || pointerStart.id !== event.pointerId) return;
    const deltaX = event.clientX - pointerStart.x;
    const deltaY = event.clientY - pointerStart.y;
    pointerStart = null;
    if (Math.abs(deltaX) < 56 || Math.abs(deltaX) <= Math.abs(deltaY)) return;
    showRelative(deltaX < 0 ? 1 : -1);
  }

  function openDialog(item) {
    if (!dialog) createDialog();
    resetMotion();
    activeItems = itemsFor(item);
    activeIndex = Math.max(0, activeItems.findIndex(candidate => candidate.trigger === item.trigger));
    opener = item.trigger;
    documentRoot.dataset.hsLightboxOpen = 'true';
    showDialog();
    renderItem('open');
    dialogNodes.close.focus({ preventScroll: true });
  }

  function pairFigure(item) {
    const figure = document.createElement('figure');
    figure.className = 'hs-lightbox__pair-item';
    const image = document.createElement('img');
    image.className = 'hs-lightbox__pair-image';
    image.decoding = 'async';
    image.alt = item.alt;
    setCorsMode(image, item.corsMode);
    image.addEventListener('error', () => retryWithoutCors(image));
    image.src = item.source;
    figure.append(image);
    if (item.label) {
      const caption = document.createElement('figcaption');
      caption.className = 'hs-lightbox__pair-caption';
      caption.textContent = item.label;
      figure.append(caption);
    }
    return figure;
  }

  // Decorative arrow between the cards of a pair; it points down when the pair stacks on phones.
  function pairArrow() {
    const arrow = document.createElement('span');
    arrow.className = 'hs-lightbox__pair-arrow';
    arrow.setAttribute('aria-hidden', 'true');
    arrow.innerHTML = '<svg viewBox="0 0 64 44" focusable="false"><path d="M4 14h30V4l26 18-26 18V30H4z"/><path class="hs-lightbox__pair-arrow-shine" d="M8 18h26"/></svg>';
    return arrow;
  }

  // A trigger carrying [data-hs-lightbox-pair] shows its images side by side, e.g. a card before and after a change.
  function openPair(trigger) {
    const images = Array.from(trigger.querySelectorAll('img')).map(image => ({
      source: safeUrl(image.currentSrc || image.getAttribute('src')),
      alt: (image.getAttribute('alt') || '').replace(/\s+/g, ' ').trim(),
      label: image.dataset.hsLabel || '',
      corsMode: corsModeOf(image),
    })).filter(item => item.source);
    if (!images.length) return false;
    if (!dialog) createDialog();
    resetMotion();
    dialogNodes.pair.replaceChildren(...images.flatMap((item, index) => (index ? [pairArrow(), pairFigure(item)] : [pairFigure(item)])));
    dialog.classList.add('is-pair');
    activeItems = [];
    activeIndex = 0;
    opener = trigger;
    dialogNodes.title.textContent = trigger.dataset.hsLightboxTitle || messages.title;
    dialogNodes.counter.textContent = '';
    markOriginal(null);
    documentRoot.dataset.hsLightboxOpen = 'true';
    showDialog();
    dialogNodes.close.focus({ preventScroll: true });
    announce('show', { image: null, source: '', alt: '', tools: dialogNodes.tools });
    return true;
  }

  function restorePage() {
    // Safe twice: closeDialog() restores at once, the dialog's `close` event follows.
    if (documentRoot.dataset.hsLightboxOpen !== 'true') return;
    resetMotion();
    markOriginal(null);
    announce('close', { tools: dialogNodes.tools });
    delete documentRoot.dataset.hsLightboxOpen;
    dialog.classList.remove('is-pair');
    dialogNodes.pair.replaceChildren();
    dialogNodes.title.textContent = messages.title;
    dialogNodes.image.classList.remove('is-ready');
    dialogNodes.figure.querySelector('.hs-lightbox__preview')?.remove();
    dialogNodes.image.removeAttribute('src');
    if (opener?.isConnected) opener.focus({ preventScroll: true });
    opener = null;
  }

  function finishClose() {
    if (typeof dialog.close === 'function' && dialog.open) dialog.close();
    else dialog.removeAttribute('open');
    restorePage();
  }

  // The shown picture flies back onto its page copy; a copy now off-screen or hidden gets a short fade instead.
  // It leaves from where it is now, so closing during the opening zoom or a slide turns back without a jump.
  function playCloseMotion() {
    const preview = dialogNodes.figure.querySelector('.hs-lightbox__preview');
    const image = preview || dialogNodes.image;
    if (dialog.classList.contains('is-pair') || (!preview && !image.classList.contains('is-ready'))) return null;
    const now = getComputedStyle(image);
    const from = { transform: now.transform, opacity: Number(now.opacity) };
    imageMotion?.animation.cancel();
    imageMotion = null;
    const original = preview ? activeItems[activeIndex]?.image : shownOriginal;
    const target = original?.isConnected ? original.getBoundingClientRect() : null;
    const box = image.getBoundingClientRect();
    const transform = target && isOnScreen(target) ? flipTransform(target, box) : '';
    const keyframes = transform
      ? [from, { transform, opacity: 1 }]
      : [from, { opacity: 0, transform: 'scale(0.94)' }];
    return playImage(keyframes, { duration: transform ? motion.close : motion.fade, fill: 'forwards' }, 'close', image);
  }

  function closeDialog() {
    if (!dialog || closing) return;
    if (!dialog.open || prefersReducedMotion()) {
      finishClose();
      return;
    }
    closing = true;
    const closingView = view;
    const done = () => {
      if (closing && closingView === view) finishClose();
    };
    dialog.classList.remove('is-visible');
    const animation = playCloseMotion();
    animation?.finished.then(done, () => {});
    // Also by timer: a hidden tab does not run animation frames.
    closeTimer = window.setTimeout(done, (animation ? Number(animation.effect.getTiming().duration) || motion.close : motion.fade) + 80);
  }

  function interceptActivation(event) {
    if (event.type === 'click' && (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey)) return;
    const pair = event.target instanceof Element ? event.target.closest('[data-hs-lightbox-pair]') : null;
    if (pair) {
      if (!openPair(pair)) return;
      event.preventDefault();
      event.stopPropagation();
      event.stopImmediatePropagation();
      return;
    }
    const item = itemFromTarget(event.target);
    if (!item) return;
    enhanceItem(item);
    event.preventDefault();
    event.stopPropagation();
    event.stopImmediatePropagation();
    openDialog(item);
  }

  document.addEventListener('click', interceptActivation, true);
  document.addEventListener('keydown', event => {
    if (dialog?.hasAttribute('open')) {
      // An open extension panel (e.g. a list of choices) handles its own keys.
      if (event.target instanceof Element && event.target.closest('[data-hs-lightbox-own-keys]')) return;
      if (event.key === 'Escape') {
        event.preventDefault();
        closeDialog();
      } else if (event.key === 'ArrowLeft') {
        event.preventDefault();
        showRelative(-1);
      } else if (event.key === 'ArrowRight') {
        event.preventDefault();
        showRelative(1);
      }
      return;
    }
    if (!(event.target instanceof Element) || !['Enter', ' '].includes(event.key) || !event.target.matches('img[data-hs-lightbox-trigger="true"]')) return;
    interceptActivation(event);
  }, true);

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => enhance(document), { once: true });
  else enhance(document);
  // The card library opens pages in place.
  document.addEventListener('hscl:navigated', () => enhance(document));
}());
