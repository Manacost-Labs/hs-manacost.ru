/* Only loaded with the site's Plausible tracker. No additional tracker, storage or pageviews. */
(() => {
    'use strict';
    const id = value => /^\d{1,12}$/.test(value) ? value : '';
    const slug = value => /^[a-z0-9-]{1,32}$/.test(value) ? value : '';
    const pageId = id(document.body.className.match(/(?:postid|page-id)-(\d+)/)?.[1]);
    const send = (name, section, position, props) => {
        if (document.prerendering || typeof window.plausible !== 'function') return;
        try {
            // Search terms and codes can be part of the current query string.
            const url = location.origin + location.pathname;
            window.plausible(name, {
                u: url, url,
                props: { version: '1', page_type: pageId ? 'singular' : 'tool', post_id: pageId, section, position, ...props },
            });
        } catch {
            // An unavailable tracker must not affect navigation, filtering or clipboard access.
        }
    };

    const viewed = new WeakSet();
    function observe(note) {
        let timer;
        const observer = new IntersectionObserver(entries => {
            for (const entry of entries) {
                clearTimeout(timer);
                if (entry.intersectionRatio < 0.5 || document.hidden) continue;
                timer = setTimeout(() => {
                    if (document.hidden || !note.isConnected || viewed.has(note)) return;
                    viewed.add(note);
                    observer.disconnect();
                    document.removeEventListener('visibilitychange', refresh);
                    send('archive_notice_view', 'bg', 'intro', { source_post_id: id(note.dataset.postId) });
                }, 1000);
            }
        }, { threshold: 0.5 });
        function refresh() {
            clearTimeout(timer);
            observer.disconnect();
            if (!document.hidden) observer.observe(note);
        }
        document.addEventListener('visibilitychange', refresh);
        refresh();
    }
    if ('IntersectionObserver' in window) document.querySelectorAll('.hs-season-note').forEach(observe);

    document.addEventListener('click', event => {
        const link = event.target.closest?.('a[href]');
        if (!link || event.defaultPrevented) return;
        const note = link.closest('.hs-season-note');
        const locker = link.closest('.svl-wrapper');
        if (note && ['games', 'heroes', 'strategies'].includes(link.dataset.tool)) {
            send('archive_tool_click', 'bg', 'intro', {
                source_post_id: id(note.dataset.postId), target: link.dataset.tool, viewed: viewed.has(note) ? 'yes' : 'no',
            });
        } else if (locker && link.matches('.svl-subscribe-cta')) {
            send('vip_cta_click', 'vip', id(locker.dataset.index), {
                post_id: id(locker.dataset.postId), article_type: 'locked',
            });
        } else if (link.closest('.hs-decks-picks') && id(link.dataset.pickId) && /^\d+(?:\.\d+){1,3}$/.test(link.dataset.patch)) {
            send('meta_to_deck', 'decks', 'intro', { deck_id: id(link.dataset.pickId), patch: link.dataset.patch });
        }
    });

    document.addEventListener('hs-deck:copy', event => {
        const card = event.target.closest?.('.deck-card, .hs-deck-group-card');
        if (!card || !id(card.dataset.deckId) || typeof event.detail?.success !== 'boolean') return;
        send(event.detail.success ? 'deck_copy_success' : 'deck_copy_error', 'decks',
            card.closest('#decks-grid') ? 'feed' : 'article', {
                deck_id: id(card.dataset.deckId),
                class: slug(card.dataset.copyClass ?? card.dataset.class) || 'unknown',
                mode: slug(card.dataset.mode) || 'unknown',
            });
    });

    document.addEventListener('hs-bgg:content', event => {
        const { filter, found } = event.detail || {};
        if (!['hero', 'type', 'rating', 'reset'].includes(filter) || !Number.isInteger(found) || found < 0) return;
        const sample = found < 3 ? '0-2' : found < 10 ? '3-9' : found < 50 ? '10-49' : '50+';
        send('bg_filter_apply', 'bg', 'filters', { filter, sample });
    });
})();
