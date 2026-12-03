(() => {
  'use strict';

  const config = window.hsAdSlots;
  if (!config || !config.url || !config.action) return;

  const DAY = 864e5;
  const sent = new Set();
  const timers = new Map();
  let queue = [];
  let flushTimer = 0;

  // One request carries every creative seen in the last moments of the visit.
  const flush = () => {
    window.clearTimeout(flushTimer);
    flushTimer = 0;
    if (!queue.length) return;
    const body = new URLSearchParams({ action: config.action, ids: queue.join(',') });
    queue = [];
    if (navigator.sendBeacon && navigator.sendBeacon(config.url, body)) return;
    window.fetch(config.url, { method: 'POST', body, credentials: 'same-origin', keepalive: true }).catch(() => {});
  };

  const count = element => {
    const id = element.getAttribute('data-hs-ad');
    if (!id || sent.has(id)) return;
    sent.add(id);
    queue.push(id);
    window.clearTimeout(flushTimer);
    flushTimer = window.setTimeout(flush, 1500);
  };

  // A carousel slide counts only while it is the slide on screen.
  const shown = element => {
    if (element.hidden) return false;
    if (element.classList.contains('site-partnership__item')) {
      const root = element.closest('.site-partnership');
      if (root && root.hasAttribute('data-enhanced')) return element.classList.contains('is-active');
      return element === element.parentElement.firstElementChild;
    }
    return window.getComputedStyle(element).display !== 'none';
  };

  const stop = element => {
    window.clearInterval(timers.get(element));
    timers.delete(element);
  };

  const observer = 'IntersectionObserver' in window ? new IntersectionObserver(entries => {
    entries.forEach(entry => {
      const element = entry.target;
      if (!entry.isIntersecting || entry.intersectionRatio < 0.5) {
        stop(element);
        return;
      }
      if (timers.has(element)) return;
      // At least half of the block stays on screen for a second.
      timers.set(element, window.setInterval(() => {
        if (!shown(element)) return;
        count(element);
        stop(element);
        observer.unobserve(element);
      }, 1000));
    });
  }, { threshold: [0, 0.5] }) : null;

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
    document.addEventListener('click', event => {
      if (!event.target.closest || !event.target.closest('.copy-code-btn')) return;
      toast.hidden = false;
      later();
    });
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
    const watched = new WeakSet();
    const watch = root => {
      if (root.matches && root.matches('[data-hs-ad]') && !watched.has(root)) {
        watched.add(root);
        observer.observe(root);
      }
      if (root.querySelectorAll) root.querySelectorAll('[data-hs-ad]').forEach(watch);
    };
    watch(document);
    // Deck feed filters and pagination insert cards after the page has loaded.
    new MutationObserver(records => records.forEach(record => record.addedNodes.forEach(node => {
      if (node.nodeType === 1) watch(node);
    }))).observe(document.body, { childList: true, subtree: true });
  }
  window.addEventListener('pagehide', flush);
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') flush();
  });
})();
