/**
 * Loads the picture of a deck from Deckview into its card. The page also prints this file right after its decks
 * (HS_Decks_Embeds::picture_script), so the first pictures do not wait for the other scripts of the page.
 */
window.hsDeckPicture = window.hsDeckPicture || (() => {
    const origin = 'https://api.decks.hs-manacost.ru';
    const pending = new Map();
    let resumeAt = 0;

    const loaded = card => !!card.querySelector('.hs-deckview:not(.is-waiting)');

    async function requestDeck(code) {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 8000);
        try {
            // Deckview defaults to Russian. Keep its existing cache key and the localized title in WordPress.
            const response = await fetch(origin + '/render?deck_code=' + encodeURIComponent(code) + '&image_style=parchment', {
                // The same mode as in the preload link of the page (HS_Decks_Embeds), or the browser asks twice.
                credentials: 'same-origin', referrerPolicy: 'no-referrer', redirect: 'error', signal: controller.signal
            });
            if (response.status === 429) resumeAt = Date.now() + 60000;
            if (!response.ok) throw new Error('Deckview unavailable');
            const data = await response.json();
            const imageUrl = value => {
                if (!value) return '';
                const url = new URL(value, origin);
                return url.origin === origin && url.pathname.startsWith('/static/generated/') ? url.href : '';
            };
            const full = imageUrl(data.image_path) || imageUrl(data.image_url);
            if (!data.success || !full || (data.image_style && data.image_style !== 'parchment')
                || (data.lang && data.lang !== 'ru') || (data.deck_code && data.deck_code !== code)) {
                throw new Error('Missing deck image');
            }
            return { full, preview: imageUrl(data.preview_image_path) || imageUrl(data.preview_image_url) || full };
        } finally {
            clearTimeout(timer);
        }
    }

    async function loadPicture(image, url) {
        let timer;
        try {
            image.src = url;
            await Promise.race([
                image.decode(),
                new Promise((_, reject) => {
                    timer = setTimeout(() => {
                        image.removeAttribute('src');
                        reject(new Error('Deck picture timed out'));
                    }, 10000);
                })
            ]);
        } finally {
            clearTimeout(timer);
        }
    }

    async function show(card, code, wanted, urgent) {
        if (!pending.has(code)) {
            if (pending.size >= 64) pending.delete(pending.keys().next().value);
            pending.set(code, requestDeck(code));
        }
        const { full, preview } = await pending.get(code);
        if (!wanted(card)) return;
        const image = new Image();
        image.alt = 'Состав колоды ' + (card.querySelector('.deck-title')?.textContent.trim() || '');
        image.referrerPolicy = 'no-referrer';
        image.decoding = 'async';
        // Otherwise a picture waits behind the banners and the scripts of the page.
        if (urgent && card.getBoundingClientRect().top < innerHeight * 1.5) image.fetchPriority = 'high';
        try {
            await loadPicture(image, preview);
        } catch (error) {
            if (preview === full) throw error;
            await loadPicture(image, full);
        }
        if (!wanted(card)) return;
        const place = card.querySelector(':scope > .hs-deckview');
        const link = place || document.createElement('a');
        link.className = 'hs-deckview';
        link.href = full;
        link.dataset.hsLightbox = '';
        link.append(image);
        if (place) {
            place.style.aspectRatio = image.naturalWidth + ' / ' + image.naturalHeight;
            return;
        }
        const anchor = card.querySelector(':scope > .deck-image:not(.deck-image--cards)') || card.querySelector(':scope > .deck-header');
        if (anchor?.classList.contains('deck-feed-preview')) {
            // Reuse the frame so a shorter, title-free image won't move the copy button.
            const original = anchor.querySelector('img');
            const width = original?.naturalWidth || original?.width;
            const height = original?.naturalHeight || original?.height;
            // The frame of a feed card hides the title strip (.is-titled in hs-decks-front.css): 1.02 of the height less 9.8% of the width.
            const cropped = anchor.classList.contains('is-titled');
            if (width && height) (cropped ? link : image).style.aspectRatio = width + ' / ' + (cropped ? 1.02 * height - 0.098 * width : height);
            link.classList.add('deck-image-link');
            link.dataset.caption = image.alt;
            link.referrerPolicy = 'no-referrer';
            const focused = anchor.contains(document.activeElement);
            anchor.replaceChildren(link);
            if (focused) link.focus({ preventScroll: true });
        } else if (anchor) anchor.after(link);
        else card.prepend(link);
    }

    // The deck list takes the place of a picture that will not come.
    function dropPlace(card) {
        card.querySelector(':scope > .hs-deckview.is-waiting')?.remove();
    }

    // One load per card at a time, whoever asks first: the script after the decks or hs-decks-front.js.
    async function load(card, wanted = node => node.isConnected, urgent = false) {
        if (card.dataset.deckviewBusy || loaded(card)) return;
        const code = card.querySelector('.copy-code-btn[data-code]')?.dataset.code.trim() || card.querySelector('.deck-code-input')?.value.trim();
        if (!code || !/^AA[A-Za-z0-9+/=]{8,2046}$/.test(code) || Date.now() < resumeAt) {
            dropPlace(card);
            return;
        }
        card.dataset.deckviewBusy = '1';
        try {
            await show(card, code, wanted, urgent);
        } catch {
            pending.delete(code);
            dropPlace(card);
        } finally {
            delete card.dataset.deckviewBusy;
        }
    }

    // The first deck starts at once, before the layout. The next ones start when they are near the first screen;
    // hs-decks-front.js takes care of the rest.
    function start(box) {
        if (!box.classList.contains('hs-view-deckview')) return;
        const [first, ...next] = [...box.querySelectorAll('.deck-card')].filter(card => card.querySelector('.hs-deckview.is-waiting')).slice(0, 4);
        if (!first) return;
        load(first, undefined, true);
        if (!window.IntersectionObserver || !next.length) return;
        const observer = new IntersectionObserver(entries => {
            for (const { target, isIntersecting } of entries) {
                if (!isIntersecting) continue;
                observer.unobserve(target);
                if (box.classList.contains('hs-view-deckview')) load(target);
            }
        }, { rootMargin: '200px 0px' });
        next.forEach(card => observer.observe(card));
    }

    return { load, start, loaded, dropPlace };
})();
