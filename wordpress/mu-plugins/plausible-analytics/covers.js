// Measure the card, but accept navigation only from its thumbnail anchor.
(() => {
    'use strict';
    const tracker = document.querySelector('script[data-domain="hs-manacost.ru"][data-api="https://hs-manacost.ru/mca/event"]');
    if (!tracker || location.hostname !== 'hs-manacost.ru' || !window.fetch || tracker.dataset.coversBound) return;
    tracker.dataset.coversBound = "1";
    const selector = '.td-module-thumb > a.td-image-wrap[href], a.hs-sf-thumb[href], a.hs-cat-row__thumb[href]';
    const map = JSON.parse(document.getElementById('hs-cover-map')?.textContent || '{}');
    const cards = new WeakMap();
    const timers = new Map();

    function describe(link) {
        const card = link.closest('.td-big-grid-flex-post, .td_module_wrap, .hs-sf-card, .hs-sf-row, .hs-cat-row, .hs-cat-card');
        if (!card || link.origin !== location.origin) return;
        const image = link.querySelector('img[data-cover-id]');
        const ids = map[link.href] || [];
        const article = link.dataset.articleId || image?.dataset.articleId || card.dataset.id || ids[0];
        const cover = link.dataset.coverId || image?.dataset.coverId || ids[1];
        if (!/^[1-9]\d*$/.test(article) || !/^[1-9]\d*$/.test(cover)) return;
        let placement;
        if (card.matches('.hs-sf-card')) placement = 'feed_featured';
        else if (card.matches('.hs-sf-row')) placement = 'feed_list';
        else if (card.matches('.hs-cat-lead')) placement = 'archive_lead';
        else if (card.matches('.hs-cat-card')) placement = 'archive_grid';
        else if (card.matches('.hs-cat-row')) placement = 'archive_list';
        else if (card.matches('.td-big-grid-flex-post')) placement = 'home_featured';
        else if (card.closest('.td-ss-main-sidebar, .td-main-sidebar, aside')) placement = 'sidebar';
        else placement = location.pathname === '/' ? 'home_list' : 'archive_module';
        return { card, props: { article_id: String(article), placement, cover_id: String(cover) } };
    }

    // Use the site's Plausible endpoint directly. The generic tracker appends
    // page author metadata and forwards calls through an optional bridge.
    function send(name, props) {
        try {
            if (localStorage.getItem('plausible_ignore') === 'true' || navigator.webdriver) return;
            fetch(tracker.dataset.api, {
                method: 'POST', keepalive: true, credentials: 'omit', referrerPolicy: 'no-referrer',
                headers: { 'Content-Type': 'text/plain' },
                body: JSON.stringify({ n: name, d: tracker.dataset.domain, u: location.origin + (location.pathname.startsWith('/author/') ? '/author/' : location.pathname), p: props })
            }).catch(() => {});
        } catch { /* Analytics must not interrupt navigation. */ }
    }

    function cancel(card) {
        clearTimeout(timers.get(card));
        timers.delete(card);
    }

    function impression(card, state) {
        if (state.seen) return;
        state.seen = true;
        cancel(card);
        observer?.unobserve(card);
        send('cover_impression', state.props);
    }

    function active() {
        return !document.prerendering && document.visibilityState === 'visible' && document.hasFocus();
    }

    function changes(entries) {
        for (const entry of entries) {
            const card = entry.target;
            const state = cards.get(card);
            if (!state || state.seen) continue;
            if (!active() || !entry.isIntersecting || entry.intersectionRatio < 0.5) {
                cancel(card);
            } else if (!timers.has(card)) {
                const timer = setTimeout(() => {
                    changes(observer.takeRecords());
                    if (timers.get(card) !== timer) return;
                    cancel(card);
                    if (active() && card.isConnected && state.link.isConnected) impression(card, state);
                }, 1000);
                timers.set(card, timer);
            }
        }
    }

    const observer = window.IntersectionObserver ? new IntersectionObserver(changes, { threshold: 0.5 }) : null;

    function watch(link) {
        const info = describe(link);
        if (!info) return;
        const { card, props } = info;
        let state = cards.get(card);
        if (!state || state.props.article_id !== props.article_id || state.props.cover_id !== props.cover_id) {
            cancel(card);
            observer?.unobserve(card);
            state = { link, props };
            cards.set(card, state);
        }
        state.link = link;
        if (!state.seen && active()) observer?.observe(card);
        return { card, state };
    }

    function scan(root) {
        if (root.matches?.(selector)) watch(root);
        root.querySelectorAll(selector).forEach(watch);
    }

    function pause() {
        observer?.disconnect();
        timers.forEach((timer, card) => cancel(card));
    }

    function resume() {
        if (active()) scan(document);
        else pause();
    }

    function click(event) {
        if (event.defaultPrevented || event.button !== (event.type === 'auxclick' ? 1 : 0)) return;
        const link = event.target.closest?.(selector);
        if (!link || link.hasAttribute('download')) return;
        const info = watch(link);
        if (!info || info.state.clicked) return;
        impression(info.card, info.state);
        info.state.clicked = true;
        send('cover_click', info.state.props);
    }

    window.addEventListener('click', click);
    window.addEventListener('auxclick', click);
    window.addEventListener('pagehide', pause);
    window.addEventListener('pageshow', resume);
    window.addEventListener('blur', pause);
    window.addEventListener('focus', resume);
    document.addEventListener('visibilitychange', resume);
    document.addEventListener('prerenderingchange', resume);
    new MutationObserver(records => {
        for (const record of records) {
            for (const node of record.removedNodes) {
                if (node.nodeType !== 1) continue;
                if (node.matches(selector)) observer?.unobserve(node.closest('.td-big-grid-flex-post, .td_module_wrap, article') || node);
                for (const link of node.querySelectorAll(selector)) {
                    const card = link.closest('.td-big-grid-flex-post, .td_module_wrap, article');
                    if (card) observer?.unobserve(card);
                }
                timers.forEach((timer, card) => {
                    if (node.contains(card) || node.contains(cards.get(card).link)) cancel(card);
                });
            }
            for (const node of record.addedNodes) {
                if (node.nodeType === 1 && node.isConnected) scan(node);
            }
        }
    }).observe(document.body, { childList: true, subtree: true });
    resume();
})();
