(() => {
  'use strict';

  const config = window.hsAdSlots;
  if (!config || !config.url || !config.action) return;

  const DAY = 864e5;
  const VIEW_DEDUPE_MS = 120 * 1000;
  const sent = new Set();
  const visible = new Map();
  const wallpaperImages = new Map();
  const maxIds = config.maxIds || 12;
  let queue = [];
  let flushTimer = 0;

  const wasViewRecentlySent = id => {
    try {
      const ts = Number(window.sessionStorage.getItem('hs-ad-v:' + id)) || 0;
      const diff = Date.now() - ts;
      return ts > 0 && diff >= 0 && diff < VIEW_DEDUPE_MS;
    } catch (error) {
      return false;
    }
  };

  const markViewSent = id => {
    try {
      window.sessionStorage.setItem('hs-ad-v:' + id, String(Date.now()));
    } catch (error) {
      // Private mode: server-side 120s Redis dedupe still applies.
    }
  };

  // Keep each batch within the collector's limit and give late views their own batch.
  const flush = () => {
    window.clearTimeout(flushTimer);
    flushTimer = 0;
    while (queue.length) {
      const body = new URLSearchParams({ action: config.action, ids: queue.splice(0, maxIds).join(',') });
      if (navigator.sendBeacon && navigator.sendBeacon(config.url, body)) continue;
      window.fetch(config.url, { method: 'POST', body, credentials: 'same-origin', keepalive: true }).catch(() => {});
    }
  };

  const count = id => {
    sent.add(id);
    if (wasViewRecentlySent(id)) return;
    markViewSent(id);
    queue.push(id);
    if (queue.length >= maxIds) flush();
    else if (!flushTimer) flushTimer = window.setTimeout(flush, 1500);
  };

  const wallpaperLoaded = () => {
    const style = window.getComputedStyle(document.body);
    const imageUrl = name => style.getPropertyValue(name).trim().match(/^url\("(.*)"\)$/)?.[1];
    const full = imageUrl('--mc-full-art');
    const compact = imageUrl('--mc-compact-src');
    if (!full || !compact) return false;
    const wide = window.matchMedia('(min-width: 1600px)').matches;
    const key = wide ? full : compact + '|' + full;
    if (!wallpaperImages.has(key)) {
      // Use the same density choices as the CSS. An already-loaded background
      // can be reused by the browser. Do not fetch anything on a hidden layout.
      const image = new Image();
      const checkFields = () => {
        for (const element of visible.keys()) {
          if (element.hasAttribute('data-hs-ad-wallpaper')) refresh(element);
        }
      };
      image.addEventListener('load', checkFields);
      wallpaperImages.set(key, image);
      if (!wide && compact !== full) image.srcset = compact + ' 1x, ' + full + ' 2x';
      image.src = wide ? full : compact;
    }
    const image = wallpaperImages.get(key);
    return image.complete && image.naturalWidth > 0;
  };

  const shown = element => {
    if (document.hidden || !element.isConnected || element.hidden) return false;
    const style = window.getComputedStyle(element);
    if (style.display === 'none' || style.visibility !== 'visible') return false;
    // The wallpaper link itself is zero-height. Observe the actual fields and
    // ignore slivers beside the central column as well as hidden mobile artwork.
    if (element.hasAttribute('data-hs-ad-wallpaper') && (element.offsetWidth < 32 || !wallpaperLoaded())) return false;
    if (element.classList.contains('site-partnership__item')) {
      const root = element.closest('.site-partnership');
      const active = root && root.hasAttribute('data-enhanced')
        ? element.classList.contains('is-active')
        : element === element.parentElement.firstElementChild;
      if (!active) return false;
    }
    const image = element.querySelector('img');
    return !image || (image.complete && image.naturalWidth > 0);
  };

  const refresh = element => {
    const state = visible.get(element);
    if (!state) return;
    if (!shown(element)) {
      window.clearTimeout(state.timer);
      state.timer = 0;
      return;
    }
    if (state.timer) return;
    state.timer = window.setTimeout(() => {
      // Drain queued intersection changes before accepting an elapsed timer.
      updateIntersections(observer.takeRecords());
      if (visible.get(element) !== state || !state.timer) return;
      state.timer = 0;
      const id = element.getAttribute('data-hs-ad');
      if (!id || !shown(element)) return;
      if (!sent.has(id)) count(id);
      visible.delete(element);
      observer.unobserve(element);
      wallpaperResize?.unobserve(element);
    }, 1000);
  };

  const updateIntersections = entries => {
    entries.forEach(({ target, isIntersecting, intersectionRatio }) => {
      if (!isIntersecting || intersectionRatio < 0.5) {
        window.clearTimeout(visible.get(target)?.timer);
        visible.delete(target);
        return;
      }
      if (!visible.has(target)) visible.set(target, { timer: 0 });
      refresh(target);
    });
  };
  const observer = 'IntersectionObserver' in window ? new IntersectionObserver(updateIntersections, { threshold: [0, 0.5] }) : null;
  const wallpaperResize = observer && typeof ResizeObserver === 'function'
    ? new ResizeObserver(entries => entries.forEach(({ target }) => refresh(target)))
    : null;

  // Theme blocks without a server hook: move each footer template next to its target.
  document.querySelectorAll('template.hs-ad-move').forEach(template => {
    const target = document.querySelector(template.getAttribute('data-target') || '');
    const block = template.content.firstElementChild;
    if (!target || !block) return;
    const at = template.getAttribute('data-at');
    const before = at === 'end' ? null : target.children[Number(at)] || null;
    target.insertBefore(document.importNode(block, true), before);
  });

  // Partner message after a deck code is copied; shown for a few seconds.
  const toast = document.querySelector('.hs-ad--toast');
  if (toast) {
    let hideTimer = 0;
    const hide = () => {
      toast.hidden = true;
    };
    const later = () => {
      window.clearTimeout(hideTimer);
      hideTimer = window.setTimeout(hide, 8000);
    };
    const show = () => {
      toast.hidden = false;
      later();
    };
    document.addEventListener('click', event => {
      // Clear any previous confirmation while the next copy is pending.
      if (event.target.closest?.('.copy-code-btn')) hide();
    });
    document.addEventListener('hs-deck:copy', event => {
      if (event.detail?.success === true) show();
      else hide();
    });
    document.querySelector('.hs-ad-trial__copy')?.addEventListener('click', show);
    // The message stays while the reader points at it or tabs into it.
    ['pointerenter', 'focusin'].forEach(type => toast.addEventListener(type, () => window.clearTimeout(hideTimer)));
    ['pointerleave', 'focusout'].forEach(type => toast.addEventListener(type, later));
    const closeToast = toast.querySelector('.hs-ad__close');
    if (closeToast) closeToast.addEventListener('click', hide);
  }

  const storageKey = bar => 'hs-ad-sticky-' + bar.getAttribute('data-hs-ad');
  const readClosed = bar => {
    try {
      return Number(window.localStorage.getItem(storageKey(bar))) || 0;
    } catch (error) {
      return 0;
    }
  };

  document.querySelectorAll('.hs-ad--sticky').forEach(bar => {
    if (!window.matchMedia('(max-width: 767px)').matches || Date.now() - readClosed(bar) < DAY) return;
    bar.hidden = false;
    document.body.classList.add('hs-ad-has-sticky');
    const close = bar.querySelector('.hs-ad__close');
    if (!close) return;
    close.addEventListener('click', () => {
      bar.hidden = true;
      document.body.classList.remove('hs-ad-has-sticky');
      try {
        window.localStorage.setItem(storageKey(bar), String(Date.now()));
      } catch (error) {
        // Private mode: the bar simply returns on the next page.
      }
    });
  });

  if (observer) {
    const watch = root => {
      if (root.matches && root.matches('[data-hs-ad]') && !sent.has(root.getAttribute('data-hs-ad'))) {
        observer.observe(root);
        if (root.hasAttribute('data-hs-ad-wallpaper')) wallpaperResize?.observe(root);
      }
      if (root.querySelectorAll) root.querySelectorAll('[data-hs-ad]').forEach(watch);
    };
    watch(document);
    // A page opened in place is a new page view: its places count again, under the same two-minute limit.
    document.addEventListener('hs:pageview', () => {
      sent.clear();
      watch(document);
    });
    // Carousel layers keep the same geometry when rotating. Observe the actual
    // activation and image-load transitions, not just intersection changes.
    new MutationObserver(records => records.forEach(record => {
      if (record.type === 'attributes') {
        if (record.attributeName === 'data-enhanced') record.target.querySelectorAll('[data-hs-ad]').forEach(refresh);
        else refresh(record.target);
      } else {
        record.addedNodes.forEach(node => { if (node.nodeType === 1) watch(node); });
        for (const element of visible.keys()) {
          if (element.isConnected) continue;
          window.clearTimeout(visible.get(element).timer);
          visible.delete(element);
          observer.unobserve(element);
          wallpaperResize?.unobserve(element);
        }
      }
    })).observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['class', 'hidden', 'data-enhanced'] });
    const imageChanged = event => {
      if (event.target.tagName === 'IMG') refresh(event.target.closest('[data-hs-ad]'));
    };
    document.addEventListener('load', imageChanged, true);
    document.addEventListener('error', imageChanged, true);
  }
  window.addEventListener('pagehide', flush);
  document.addEventListener('visibilitychange', () => {
    for (const element of visible.keys()) refresh(element);
    if (document.hidden) flush();
  });
})();
