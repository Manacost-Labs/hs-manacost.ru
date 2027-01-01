jQuery(document).ready(function($) {
    const deckCardSelector = '.deck-card:not(.hs-decks-ad-card)';
    const feedAdSelector = '.hs-decks-ad-card';
    // Карточки, встроенные в чужие страницы (архетипы): без пагинации, рекламы и счётчика просмотров ленты.
    const embedSelector = '[data-hs-decks-embed]';
    // hs-deck-picture.js. Without it (a page kept from an earlier release) the tiles stay.
    const picture = window.hsDeckPicture;
    // One choice of the view for the whole site; an inline script applies it before the first paint.
    const viewKey = 'hs-decks-view-v3';
    const views = ['deckview', 'cards', 'list'];
    const viewBoxes = '.hs-decks-container-server:not(.hs-deck-group-list)';
    let view = 'deckview';
    try {
        const saved = localStorage.getItem(viewKey);
        if (views.includes(saved)) view = saved;
    } catch { /* Without storage the choice lasts until the next load. */ }

    // Pictures load a screen ahead of the reader. When another view is open, those near the screen are
    // made ready too, once the page has loaded, so that the switch shows them at once. The narrow margin
    // keeps a long list within the render limit.
    const waiting = [];
    let running = 0;
    let ahead = false;
    const switching = new WeakMap();
    const visible = new Set();
    const watch = margin => window.IntersectionObserver && new IntersectionObserver(entries => {
        for (const { target, isIntersecting } of entries) {
            if (isIntersecting) visible.add(target);
            else visible.delete(target);
            if (isIntersecting && !waiting.includes(target)) waiting.push(target);
        }
        drain();
    }, { rootMargin: margin + 'px 0px' });
    const openObserver = watch(900);
    const closedObserver = watch(300);

    function needsPicture(card) {
        return card.isConnected && card.closest(ahead ? '.hs-view-deckview, ' + viewBoxes : '.hs-view-deckview');
    }

    function drain() {
        while (running < 4 && waiting.length) {
            const card = waiting.shift();
            if (!visible.has(card)) continue;
            visible.delete(card);
            openObserver?.unobserve(card);
            closedObserver?.unobserve(card);
            if (!needsPicture(card) || card.dataset.deckviewBusy) continue;
            const saved = card.querySelector('.deck-feed-preview img:not([data-deckview-ru])');
            if (saved) {
                // A hidden lazy image would start only after the switch.
                saved.loading = 'eager';
                continue;
            }
            running++;
            picture.load(card, needsPicture).finally(() => {
                running--;
                drain();
            });
        }
    }

    function watchDecks(scope) {
        if (!picture) {
            scope.querySelectorAll('.hs-deckview.is-waiting').forEach(place => place.remove());
            return;
        }
        const cards = scope.querySelectorAll('.hs-view-deckview .deck-card' + (ahead ? ', ' + viewBoxes + ' .deck-card' : ''));
        // Start the first deck at once, the others when the reader comes near.
        const first = [...cards].find(card => !card.matches(feedAdSelector));
        cards.forEach(card => {
            if (card.matches(feedAdSelector) || card.dataset.deckviewBusy || picture.loaded(card)) return;
            const saved = card.querySelector('.deck-feed-preview');
            const open = card.closest('.hs-view-deckview');
            // The browser loads the saved pictures of the open view by itself.
            if (open && saved && !saved.querySelector('[data-deckview-ru]')) return;
            if (card !== first || saved || !open) {
                if (!openObserver) return picture.dropPlace(card);
                (open ? closedObserver : openObserver).unobserve(card);
                (open ? openObserver : closedObserver).observe(card);
                return;
            }
            visible.add(card);
            if (!waiting.includes(card)) waiting.push(card);
        });
        drain();
    }

    // The mark of the open view slides to the pressed button.
    function markPath(from, to) {
        if (!from || from === to || matchMedia('(prefers-reduced-motion: reduce)').matches) return null;
        const shift = from.offsetTop === to.offsetTop ? from.offsetLeft - to.offsetLeft : 0;
        return shift ? [{ transform: 'translateX(' + shift + 'px) scaleX(' + from.offsetWidth / to.offsetWidth + ')' }, { transform: 'none' }] : null;
    }

    function prepareDecks() {
        if (ahead) return;
        ahead = true;
        watchDecks(document);
    }

    function applyView(animate) {
        document.querySelectorAll(viewBoxes).forEach(box => {
            if (box.classList.contains('hs-view-' + view)) return;
            if (animate === true) {
                box.classList.add('is-switching');
                clearTimeout(switching.get(box));
                switching.set(box, setTimeout(() => box.classList.remove('is-switching'), 400));
            }
            box.dispatchEvent(new CustomEvent('hs:view', { bubbles: true, detail: view }));
            views.forEach(name => box.classList.toggle('hs-view-' + name, name === view));
            // A page cached before the short view was removed.
            box.classList.remove('hs-view-brief');
        });
        document.querySelectorAll('.hs-view-btn[data-view]').forEach(button => {
            button.setAttribute('aria-pressed', String(button.dataset.view === view));
        });
        watchDecks(document);
    }

    document.addEventListener('click', event => {
        const button = event.target.closest?.('.hs-view-btn[data-view]');
        if (!button || !views.includes(button.dataset.view)) return;
        view = button.dataset.view;
        const path = markPath(button.parentElement.querySelector('.hs-view-btn[aria-pressed="true"]'), button);
        applyView(true);
        // The mark exists only on the pressed button, so it starts to move after the switch.
        if (path) button.animate?.(path, { duration: 220, easing: 'cubic-bezier(.2,.7,.2,1)', pseudoElement: '::before' });
        try { localStorage.setItem(viewKey, view); } catch { /* Optional. */ }
    });
    // Pages that change in place bring a new switch and new decks.
    ['hs:swap', 'hscl:navigated'].forEach(type => document.addEventListener(type, () => applyView()));
    // The pointer reaches the switch before the click does.
    ['pointerover', 'focusin'].forEach(type => document.addEventListener(type, event => {
        if (event.target.closest?.('.hs-view-btn')) prepareDecks();
    }, { passive: true }));

    // Article shortcodes have no feed controls. The picture uploaded with the deck is the editor's choice
    // and stays; Deckview only fills in for a deck without one, whatever view the reader picked in the feed.
    document.querySelectorAll('.hs-single-deck-container > .deck-single:not(.deck-page)').forEach(card => {
        if (!card.querySelector(':scope > .deck-image img')) card.parentElement.classList.add('hs-view-deckview');
    });
    document.addEventListener('hs:deckview', event => watchDecks(event.target));
    applyView();
    if (!navigator.connection?.saveData) {
        const prepare = () => (window.requestIdleCallback || setTimeout)(prepareDecks);
        if (document.readyState === 'complete') prepare();
        else window.addEventListener('load', prepare, { once: true });
    }

    let modal = $();
    let modalImg = $();
    let modalLastTrigger = null;

    function ensureImageModal() {
        const existingModals = $('[id="image-modal"].hs-modal');
        modal = existingModals.first();

        if (!modal.length) {
            modal = $('<div/>', {
                id: 'image-modal',
                class: 'hs-modal',
                role: 'dialog',
                'aria-modal': 'true',
                'aria-hidden': 'true',
                'aria-label': 'Просмотр изображения колоды'
            });

            const closeButton = $('<button/>', {
                type: 'button',
                class: 'hs-modal-close',
                'aria-label': 'Закрыть просмотр изображения'
            });
            $('<span/>', { 'aria-hidden': 'true', text: '×' }).appendTo(closeButton);
            closeButton.appendTo(modal);
            $('<img/>', { id: 'modal-image', class: 'hs-modal-content', alt: '' }).appendTo(modal);
        }

        if (!modal.parent().is('body')) {
            modal.detach().appendTo(document.body);
        }

        // Дополняем accessibility-атрибуты и для старого HTML из page cache.
        modal.attr({
            role: 'dialog',
            'aria-modal': 'true',
            'aria-label': 'Просмотр изображения колоды'
        });
        if (!modal.is('[aria-hidden]')) {
            modal.attr('aria-hidden', modal.is(':visible') ? 'false' : 'true');
        }

        let closeButton = modal.children('.hs-modal-close').first();
        if (!closeButton.is('button')) {
            const legacyClose = closeButton;
            closeButton = $('<button/>', {
                type: 'button',
                class: 'hs-modal-close',
                'aria-label': 'Закрыть просмотр изображения'
            });
            $('<span/>', { 'aria-hidden': 'true', text: '×' }).appendTo(closeButton);
            if (legacyClose.length) {
                legacyClose.replaceWith(closeButton);
            } else {
                closeButton.prependTo(modal);
            }
        }

        // Старый кэш страницы может ещё содержать modal внутри каждого shortcode.
        // Оставляем только первый, уже перенесённый непосредственно в body.
        $('[id="image-modal"].hs-modal').not(modal).remove();

        modalImg = modal.find('[id="modal-image"]').first();
        if (!modalImg.length) {
            modalImg = $('<img/>', { id: 'modal-image', class: 'hs-modal-content', alt: '' }).appendTo(modal);
        }

        return modal;
    }

    function openImageModal(imageUrl, imageAlt, trigger) {
        if (!imageUrl) {
            return;
        }

        const currentModal = ensureImageModal();
        modalLastTrigger = trigger || document.activeElement;
        modalImg.attr({
            src: imageUrl,
            alt: imageAlt || 'Изображение колоды'
        });
        currentModal.attr('aria-hidden', 'false').stop(true, true).fadeIn(180, function() {
            currentModal.find('.hs-modal-close').trigger('focus');
        });
        $('body').addClass('hs-modal-open');
    }

    function closeImageModal() {
        const currentModal = ensureImageModal();
        currentModal.attr('aria-hidden', 'true').stop(true, true).fadeOut(160, function() {
            modalImg.removeAttr('src').attr('alt', '');
            $('body').removeClass('hs-modal-open');
            if (modalLastTrigger && document.documentElement.contains(modalLastTrigger)) {
                modalLastTrigger.focus();
            }
            modalLastTrigger = null;
        });
    }

    ensureImageModal();

    // A blocked art host can fail a whole feed together. Retry only visible portraits.
    const waitingPortraits = new Set();
    const activePortraits = new Set();
    const portraitLimit = 16;
    const minVisible = 0.001;
    const portraitObserver = typeof window.IntersectionObserver === 'function' ? new IntersectionObserver(entries => {
        for (const { target: img, intersectionRatio } of entries) {
            if (intersectionRatio >= minVisible && img.isConnected && img.dataset.fallback) queuePortrait(img);
            else waitingPortraits.delete(img);
        }
        if (!waitingPortraits.size) stopWatchingRows();
    }, { threshold: minVisible }) : null;

    // The list can close or scroll between measurement and delivery of an
    // intersection. Check the current frame, since the art extends past it.
    function portraitVisible(img) {
        const frame = img.parentElement;
        // Refresh styles before checking visibility. A staged row can retain its
        // old geometry and a newly revealed one can still look hidden.
        if (getComputedStyle(frame).visibility !== 'visible') return false;
        if (frame.checkVisibility?.({ contentVisibilityAuto: true }) === false) return false;
        const rect = frame.getBoundingClientRect();
        let left = Math.max(0, rect.left), right = Math.min(innerWidth, rect.right);
        let top = Math.max(0, rect.top), bottom = Math.min(innerHeight, rect.bottom);
        if (right <= left || bottom <= top) return false;
        for (let box = frame.parentElement; box && box !== document.documentElement; box = box.parentElement) {
            const style = getComputedStyle(box);
            if (style.contentVisibility === 'hidden') return false;
            if (style.overflowX === 'visible' && style.overflowY === 'visible') continue;
            const bounds = box.getBoundingClientRect();
            // Rectangles include CSS zoom. The client and offset sizes do not.
            if (style.overflowX !== 'visible') {
                const scale = bounds.width / (box.offsetWidth || 1);
                const start = bounds.left + box.clientLeft * scale;
                left = Math.max(left, start);
                right = Math.min(right, start + box.clientWidth * scale);
            }
            if (style.overflowY !== 'visible') {
                const scale = bounds.height / (box.offsetHeight || 1);
                const start = bounds.top + box.clientTop * scale;
                top = Math.max(top, start);
                bottom = Math.min(bottom, start + box.clientHeight * scale);
            }
            if (right <= left || bottom <= top) return false;
        }
        return true;
    }

    let portraitFrame;
    const portraitChanges = new MutationObserver(schedulePortraits);
    function stopWatchingRows() {
        portraitChanges.disconnect();
        window.removeEventListener('scroll', schedulePortraits, true);
        window.removeEventListener('contentvisibilityautostatechange', schedulePortraits, true);
        window.removeEventListener('resize', schedulePortraits);
    }

    function schedulePortraits() {
        if (portraitFrame || !waitingPortraits.size || activePortraits.size >= portraitLimit) return;
        portraitFrame = requestAnimationFrame(() => {
            portraitFrame = 0;
            const visible = [];
            const batch = new Set(activePortraits);
            for (const img of waitingPortraits) {
                if (!img.isConnected) waitingPortraits.delete(img);
                else if (portraitVisible(img)) {
                    visible.push(img);
                    batch.add(img.dataset.fallback);
                    if (batch.size === portraitLimit) break;
                }
            }
            // Finish reading layout before changing any image attributes.
            visible.forEach(retryPortrait);
            if (!waitingPortraits.size) stopWatchingRows();
        });
    }

    function queuePortrait(img) {
        if (!waitingPortraits.size) {
            window.addEventListener('scroll', schedulePortraits, true);
            window.addEventListener('contentvisibilityautostatechange', schedulePortraits, true);
            window.addEventListener('resize', schedulePortraits);
        }
        waitingPortraits.add(img);
        // Feed, embed and article view switches can all reveal an existing list.
        for (let box = img.parentElement; box; box = box.parentElement) {
            portraitChanges.observe(box, { childList: true, attributeFilter: ['hidden', 'class', 'style'] });
        }
        schedulePortraits();
    }

    function retryPortrait(img) {
        const url = img.dataset.fallback;
        const starting = !activePortraits.has(url);
        waitingPortraits.delete(img);
        portraitObserver?.unobserve(img);
        img.style.removeProperty('content-visibility');
        if (!url || img.naturalWidth) return;

        // Several decks can share a portrait. Count each in-flight URL once.
        if (starting) {
            activePortraits.add(url);
            const finish = () => {
                img.removeEventListener('load', finish);
                img.removeEventListener('error', finish);
                activePortraits.delete(url);
                schedulePortraits();
            };
            img.addEventListener('load', finish);
            img.addEventListener('error', finish);
        }
        img.src = url;
        img.removeAttribute('data-fallback');
        // A view change must not leave a lazy request holding a slot indefinitely.
        img.loading = 'eager';
    }

    function handleImageError(img) {
        if (!img || !img.matches) {
            return;
        }

        if (img.matches('.deck-class-icon')) {
            img.style.display = 'none';
            return;
        }

        const preview = img.closest('.deck-feed-preview');
        if (preview && (!img.dataset.fallback || img.src === img.dataset.fallback)) {
            const grid = preview.closest('.hs-decks-grid');
            preview.remove();
            if (grid) watchDecks(grid);
            return;
        }

        if (img.matches('.deck-list-card-art img:not([data-fallback])')) {
            // Запасной арт тоже не загрузился: аккуратный кружок вместо значка битой картинки.
            const face = img.closest('.deck-list-card-face');
            if (face) {
                face.classList.add('is-broken');
                // The hidden image no longer gives the link its accessible name.
                const art = img.closest('.deck-list-card-art');
                if (img.alt) {
                    art.setAttribute('role', 'img');
                    art.setAttribute('aria-label', img.alt);
                }
            }
            return;
        }

        if (!img.matches('.deck-list-card-art img[data-fallback], .deck-img-clickable[data-fallback]')) {
            return;
        }

        const fallback = img.getAttribute('data-fallback');
        if (!fallback || img.src === fallback) {
            return;
        }

        img.removeAttribute('srcset');
        if (img.matches('.deck-list-card-art img')) {
            // Keep the frame measurable without painting the browser's broken-image icon.
            img.style.contentVisibility = 'hidden';
            if (portraitObserver) portraitObserver.observe(img);
            else queuePortrait(img);
            return;
        }
        img.removeAttribute('data-fallback');
        img.src = fallback;
    }

    document.addEventListener('error', event => handleImageError(event.target), true);
    // Cached errors and a blocked art host can beat jQuery's ready callback.
    document.querySelectorAll('.deck-feed-preview img, .deck-list-card-art img').forEach(img => {
        if (img.complete && img.naturalWidth === 0 && img.currentSrc) handleImageError(img);
    });

    function trackDeckEvent(deckId, eventType, source, context) {
        if (!eventType || typeof hsDecks === 'undefined' || !hsDecks.ajaxurl) {
            return;
        }
        $.ajax({
            url: hsDecks.ajaxurl,
            type: 'POST',
            data: {
                action: hsDecks.eventAction || 'hs_decks_track_event',
                post_id: deckId || 0,
                event_type: eventType,
                source: source || 'frontend',
                context: context || {},
                nonce: hsDecks.nonce
            }
        });
    }

    const deckViewQueue = [];
    const deckViewQueued = {};
    let deckViewFlushTimer = null;
    const deckViewBatchSize = 30;
    const deckViewFlushDelay = 20000;
    const deckViewLocalTtl = 60 * 60 * 1000;
    const deckCopyLocalTtl = 60 * 1000;

    function deckViewLocalKey(deckId) {
        return 'hsDeckView:' + deckId;
    }

    function wasDeckViewRecentlySent(deckId) {
        try {
            const sentAt = parseInt(window.localStorage.getItem(deckViewLocalKey(deckId)), 10) || 0;
            return sentAt > 0 && (Date.now() - sentAt) < deckViewLocalTtl;
        } catch (e) {
            return false;
        }
    }

    function markDeckViewSent(deckId) {
        try {
            window.localStorage.setItem(deckViewLocalKey(deckId), String(Date.now()));
        } catch (e) {
            // localStorage can be unavailable in strict privacy modes; server-side guards still apply.
        }
    }

    function deckCopyLocalKey(deckId) {
        return 'hsDeckCopy:' + deckId;
    }

    function wasDeckCopyRecentlySent(deckId) {
        try {
            const sentAt = parseInt(window.localStorage.getItem(deckCopyLocalKey(deckId)), 10) || 0;
            return sentAt > 0 && (Date.now() - sentAt) < deckCopyLocalTtl;
        } catch (e) {
            return false;
        }
    }

    function markDeckCopySent(deckId) {
        try {
            window.localStorage.setItem(deckCopyLocalKey(deckId), String(Date.now()));
        } catch (e) {
            // Server-side dedupe still protects the counter.
        }
    }

    function scheduleDeckViewFlush() {
        if (deckViewFlushTimer) {
            return;
        }
        deckViewFlushTimer = window.setTimeout(flushDeckViewQueue, deckViewFlushDelay);
    }

    function flushDeckViewQueue(useBeacon) {
        if (deckViewFlushTimer) {
            window.clearTimeout(deckViewFlushTimer);
            deckViewFlushTimer = null;
        }

        if (!deckViewQueue.length || typeof hsDecks === 'undefined' || !hsDecks.ajaxurl) {
            return;
        }

        const ids = deckViewQueue.splice(0, deckViewBatchSize);
        ids.forEach(function(id) {
            delete deckViewQueued[id];
        });

        const actionName = hsDecks.eventAction || 'hs_decks_track_event';
        if (useBeacon && typeof navigator !== 'undefined' && typeof navigator.sendBeacon === 'function' && typeof URLSearchParams !== 'undefined') {
            const params = new URLSearchParams();
            params.append('action', actionName);
            ids.forEach(function(id) {
                params.append('post_ids[]', String(id));
            });
            params.append('event_type', 'deck_view');
            params.append('source', 'feed');
            if (hsDecks.nonce) {
                params.append('nonce', hsDecks.nonce);
            }
            if (navigator.sendBeacon(hsDecks.ajaxurl, params)) {
                if (deckViewQueue.length) {
                    flushDeckViewQueue(true);
                }
                return;
            }
        }

        $.ajax({
            url: hsDecks.ajaxurl,
            type: 'POST',
            data: {
                action: actionName,
                post_ids: ids,
                event_type: 'deck_view',
                source: 'feed',
                nonce: hsDecks.nonce
            }
        });

        if (deckViewQueue.length) {
            scheduleDeckViewFlush();
        }
    }

    window.addEventListener('pagehide', function() {
        flushDeckViewQueue(true);
    });
    document.addEventListener('visibilitychange', function() {
        if (document.visibilityState === 'hidden') {
            flushDeckViewQueue(true);
        }
    });

    function trackDeckView(deckId) {
        const numericDeckId = parseInt(deckId, 10);
        if (!numericDeckId || deckViewQueued[numericDeckId]) {
            return;
        }
        if (wasDeckViewRecentlySent(numericDeckId)) {
            return;
        }

        deckViewQueued[numericDeckId] = true;
        markDeckViewSent(numericDeckId);
        deckViewQueue.push(numericDeckId);

        if (deckViewQueue.length >= deckViewBatchSize) {
            flushDeckViewQueue();
        } else {
            scheduleDeckViewFlush();
        }
    }

    function setupDeckViewTracking(scope) {
        const cards = (scope ? $(scope) : $(document)).find(deckCardSelector).filter(function() {
            return !this.closest(embedSelector);
        });
        if (!cards.length || typeof IntersectionObserver === 'undefined') {
            return;
        }

        const observer = new IntersectionObserver(function(entries) {
            entries.forEach(function(entry) {
                if (!entry.isIntersecting || entry.intersectionRatio < 0.45) {
                    return;
                }
                const card = $(entry.target);
                if (card.data('viewSent')) {
                    observer.unobserve(entry.target);
                    return;
                }
                card.data('viewSent', true);
                trackDeckView(card.data('deck-id'));
                observer.unobserve(entry.target);
            });
        }, { threshold: [0.45] });

        cards.each(function() {
            observer.observe(this);
        });
    }

    function getDeckCards() {
        return $(deckCardSelector).not('.no-decks-filter').not('.deck-single').filter(function() {
            return !this.closest(embedSelector);
        });
    }

    function placeFeedAds(visibleDecks) {
        const ads = $(feedAdSelector);
        if (!ads.length) {
            return;
        }

        ads.hide();
        let adIndex = 0;
        visibleDecks.each(function(index) {
            const deckPosition = index + 1;
            if (deckPosition % 6 !== 0) {
                return;
            }
            const ad = ads.eq(adIndex);
            if (!ad.length) {
                return;
            }
            ad.insertAfter($(this)).css('display', 'block');
            adIndex++;
        });
    }

    function setupAdImpressions() {
        // Creatives from the «Рекламные места» admin count their own views.
        const ads = $(feedAdSelector).not('.hs-ad-deck-card');
        if (!ads.length || typeof IntersectionObserver === 'undefined') {
            return;
        }

        const observer = new IntersectionObserver(function(entries) {
            entries.forEach(function(entry) {
                if (!entry.isIntersecting || entry.intersectionRatio < 0.3) {
                    return;
                }

                const ad = $(entry.target);
                if (ad.data('impressionSent')) {
                    observer.unobserve(entry.target);
                    return;
                }

                ad.data('impressionSent', true);
                $.ajax({
                    url: hsDecks.ajaxurl,
                    type: 'POST',
                    data: {
                        action: hsDecks.adImpressionAction || 'hs_decks_ad_impression',
                        ad: ad.data('ad-key') || 'boosty_feed',
                        nonce: hsDecks.nonce
                    }
                });
                observer.unobserve(entry.target);
            });
        }, { threshold: [0.3] });

        ads.each(function() {
            observer.observe(this);
        });
    }
    
    $(document).on('click', '.deck-img-clickable', function(e) {
        e.preventDefault();
        trackDeckEvent($(this).closest('.deck-card, .hs-deck-group-card').data('deck-id'), 'image_open', 'deck_card');
        openImageModal($(this).attr('src'), $(this).attr('alt'), this);
    });

    $(document).on('keydown', '.deck-img-clickable', function(e) {
        if (e.key !== 'Enter' && e.key !== ' ') {
            return;
        }
        e.preventDefault();
        $(this).trigger('click');
    });
    
    $(document).on('click', '.proof-btn', function(e) {
        e.preventDefault();
        const proofUrl = $(this).data('proof');
        if (proofUrl) {
            trackDeckEvent($(this).closest('.deck-card, .hs-deck-group-card').data('deck-id'), 'proof_open', 'deck_card');
            openImageModal(proofUrl, 'Доказательство ранга Легенды', this);
        }
    });
    
    $(document).on('click', '.hs-modal-close', function(e) {
        e.preventDefault();
        closeImageModal();
    });

    $(document).on('click', '#image-modal.hs-modal', function(e) {
        if (e.target === this) {
            closeImageModal();
        }
    });
    
    $(document).keyup(function(e) {
        if (e.key === 'Escape' && modal.length && modal.is(':visible')) {
            closeImageModal();
        }
    });

    $(document).on('keydown', '#image-modal.hs-modal', function(e) {
        if (e.key !== 'Tab' || !modal.is(':visible')) {
            return;
        }
        // В диалоге только один интерактивный элемент: удерживаем фокус на нём.
        e.preventDefault();
        modal.find('.hs-modal-close').trigger('focus');
    });

    // Clipboard API недоступен в части встроенных браузеров (Telegram, VK) и без HTTPS.
    function copyTextToClipboard(text) {
        function legacyCopy() {
            const field = document.createElement('textarea');
            field.value = text;
            field.setAttribute('readonly', '');
            field.style.position = 'fixed';
            field.style.top = '-1000px';
            field.style.opacity = '0';
            document.body.appendChild(field);
            field.select();
            let copied = false;
            try {
                copied = document.execCommand('copy');
            } catch (error) {
                copied = false;
            }
            document.body.removeChild(field);
            return copied ? Promise.resolve() : Promise.reject(new Error('copy command failed'));
        }

        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text).catch(legacyCopy);
        }
        return legacyCopy();
    }

    $(document).on('focus click', '.deck-code-input', function() {
        this.select();
    });

    $(document).on('click', '.copy-code-btn', function() {
        const btn = $(this);
        const code = btn.data('code');
        const deckId = btn.closest('.deck-card, .hs-deck-group-card').data('deck-id');
        
        if (!String(code || '').trim()) {
            alert('Код колоды не найден');
            return;
        }
        
        // Подпись меняется в .copy-code-label, чтобы не стереть иконки кнопки.
        const label = btn.find('.copy-code-label');
        const labelTarget = label.length ? label : btn;

        if (typeof btn.data('copyLabel') === 'undefined') {
            btn.data('copyLabel', labelTarget.text());
        }
        const originalText = btn.data('copyLabel');

        const reportCopy = success => this.dispatchEvent(new CustomEvent('hs-deck:copy', {bubbles: true, detail: {success}}));
        copyTextToClipboard(String(code)).then(function() {
            reportCopy(true);
            clearTimeout(btn.data('copyResetTimer'));
            btn.addClass('copy-success');
            labelTarget.text(label.length ? 'Скопировано' : '✓ Скопировано!');
            
            if (deckId && !wasDeckCopyRecentlySent(deckId)) {
                markDeckCopySent(deckId);
                $.ajax({
                    url: hsDecks.ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'copy_deck_code',
                        post_id: deckId,
                        nonce: hsDecks.nonce
                    }
                });
            }
            
            btn.data('copyResetTimer', setTimeout(function() {
                btn.removeClass('copy-success');
                labelTarget.text(originalText);
            }, 2000));
        }, function(err) {
            reportCopy(false);
            // Копирование запрещено браузером: выделяем код, чтобы его можно было скопировать вручную.
            const input = btn.closest('.deck-code-field').find('.deck-code-input');
            if (input.length) {
                input.trigger('focus');
                return;
            }
            window.prompt('Скопируйте код колоды вручную', String(code));
            console.error('Copy failed:', err);
        });
    });
    
    if ($('#decks-grid').data('server-feed')) {
        const form = $('#hs-decks-filter-form');
        const grid = $('#decks-grid');
        const loadMore = $('#hs-load-more');
        const feedback = $('<div role="status"></div>').insertBefore(grid);
        const perPage = parseInt(grid.data('per-page'), 10) || 13;
        let serverFilterTimeout = null;
        let serverRequest = null;
        let pendingFilterKey = '';
        let appliedFilterKey = '';

        // The feed comes from a cache with exact dates. The reader's clock turns them into «сегодня» and «вчера», by Moscow time.
        function showDeckDays(scope) {
            const day = ago => new Date(Date.now() + 3 * 3600000 - ago * 86400000).toISOString().slice(0, 10);
            const names = { [day(0)]: 'сегодня', [day(1)]: 'вчера' };
            scope.querySelectorAll('.legend-who time').forEach(time => {
                const moment = time.getAttribute('datetime');
                const name = names[moment.slice(0, 10)];
                if (name) time.textContent = name + ', ' + moment.slice(11, 16);
            });
        }

        function getActiveServerTags() {
            const tags = [];
            $('.tag-filter-btn.active').each(function() {
                tags.push(String($(this).data('tag') || '').toLowerCase());
            });
            return tags;
        }

        function updateServerTagFields() {
            const tags = getActiveServerTags();
            $('#hs-tags-value').val(tags.join(','));
            $('#hs-tags-mode-value').val($('#tags-all-checkbox').is(':checked') ? 'all' : 'any');
            if (tags.length >= 2) {
                $('#tags-logic-label').fadeIn(120);
            } else {
                $('#tags-logic-label').fadeOut(120);
                $('#tags-all-checkbox').prop('checked', false);
                $('#hs-tags-mode-value').val('any');
            }
        }

        function checkedServerValue(name) {
            return form.find('input[name="' + name + '"]:checked').val() || '';
        }

        function formatDeckCount(count) {
            const value = Math.max(0, parseInt(count, 10) || 0);
            const mod10 = value % 10;
            const mod100 = value % 100;
            let word = 'колод';
            if (mod10 === 1 && mod100 !== 11) {
                word = 'колода';
            } else if (mod10 >= 2 && mod10 <= 4 && (mod100 < 12 || mod100 > 14)) {
                word = 'колоды';
            }
            return value.toLocaleString('ru-RU') + ' ' + word;
        }

        function updateAdvancedFilterCount() {
            const badge = $('#hs-advanced-count');
            let active = getActiveServerTags().length ? 1 : 0;
            $('#filter-period, #filter-games, #filter-winrate, #filter-dust, #filter-archetype, #filter-streamer, #filter-source').each(function() {
                if (String($(this).val() || '').trim() !== '') {
                    active++;
                }
            });
            badge.text(active).prop('hidden', active === 0);
        }

        // Поле с подсказками (datalist): выбранное имя → slug термина. Свободный
        // текст уходит как есть, сервер ищет термин по точному имени.
        function termFieldMatch(input) {
            const field = $(input);
            const text = String(field.val() || '').trim().toLowerCase();
            const listId = field.attr('list');
            if (!text || !listId) {
                return null;
            }
            let match = null;
            $(document.getElementById(listId)).find('option').each(function() {
                if (String(this.value || '').toLowerCase() === text || String($(this).data('slug') || '') === text) {
                    match = this;
                    return false;
                }
                return true;
            });
            return match;
        }

        function termFieldValue(input) {
            const match = termFieldMatch(input);
            return match ? String($(match).data('slug') || '') : String($(input).val() || '').trim();
        }

        function activeChip(clear, label, value) {
            const chip = $('<button type="button" class="hs-active-chip"></button>').attr('data-clear', clear);
            if (value) {
                chip.attr('data-value', value);
            }
            chip.append($('<span></span>').text(label));
            chip.append('<span class="hs-active-chip-x" aria-hidden="true">×</span>');
            chip.append('<span class="screen-reader-text">, убрать фильтр</span>');
            return chip;
        }

        // «Бюджетные» среди стилей — это фильтр «Пыль до» с порогом из data-dust.
        function budgetLimit() {
            return parseInt($('.hs-budget-chip').first().data('dust'), 10) || 0;
        }

        function syncStyleChips() {
            const dust = parseInt($('#filter-dust').val(), 10) || 0;
            const budgetOn = budgetLimit() > 0 && dust > 0 && dust <= budgetLimit();
            $('.hs-budget-chip').toggleClass('active', budgetOn).attr('aria-pressed', budgetOn ? 'true' : 'false');
            form.find('.tag-filter-btn').each(function() {
                $(this).attr('aria-pressed', $(this).hasClass('active') ? 'true' : 'false');
            });
        }

        function renderActiveFilters() {
            const box = $('#hs-active-filters');
            if (!box.length) {
                return;
            }
            const chips = [];
            const archetype = String($('#filter-archetype').val() || '').trim();
            const streamer = String($('#filter-streamer').val() || '').trim();
            const source = $('#filter-source');
            const period = $('#filter-period');
            const games = parseInt($('#filter-games').val(), 10) || 0;
            const winrate = parseFloat(String($('#filter-winrate').val() || '').replace(',', '.')) || 0;
            const dust = parseInt($('#filter-dust').val(), 10) || 0;
            if (period.val()) {
                chips.push(activeChip('period', 'Период: ' + period.find('option:selected').text().trim()));
            }
            if (archetype) {
                chips.push(activeChip('archetype', 'Архетип: ' + archetype));
            }
            if (streamer) {
                chips.push(activeChip('streamer', 'Стример: ' + streamer));
            }
            if (source.val()) {
                chips.push(activeChip('source', 'Источник: ' + source.find('option:selected').text().trim()));
            }
            if (games > 0) {
                chips.push(activeChip('games', 'Игр от ' + games));
            }
            if (winrate > 0) {
                chips.push(activeChip('winrate', 'Винрейт от ' + winrate.toLocaleString('ru-RU', { maximumFractionDigits: 1 }) + '%'));
            }
            if (dust > 0) {
                chips.push(activeChip('dust', 'Пыль до ' + dust.toLocaleString('ru-RU')));
            }
            $('#hs-advanced-filters .tag-filter-btn.active').each(function() {
                chips.push(activeChip('tag', ($(this).hasClass('hs-style-chip') ? 'Стиль: ' : 'Тег: ') + $(this).text().trim(), String($(this).data('tag') || '')));
            });
            box.empty().append(chips).prop('hidden', chips.length === 0);
        }

        function clearActiveFilter(clear, value) {
            const fields = {
                period: '#filter-period',
                archetype: '#filter-archetype',
                streamer: '#filter-streamer',
                source: '#filter-source',
                games: '#filter-games',
                winrate: '#filter-winrate',
                dust: '#filter-dust'
            };
            if (clear === 'tag') {
                $('.tag-filter-btn').filter(function() {
                    return String($(this).data('tag') || '') === value;
                }).removeClass('active');
                updateServerTagFields();
            } else if (fields[clear]) {
                $(fields[clear]).val('');
            }
        }

        function collectServerFilters(page) {
            updateServerTagFields();
            updateAdvancedFilterCount();
            syncStyleChips();
            renderActiveFilters();
            const values = {
                hs_search: $('#deck-search').val() || '',
                hs_period: $('#filter-period').val() || '',
                hs_class: checkedServerValue('hs_class'),
                hs_mode: checkedServerValue('hs_mode') || grid.data('mode') || '',
                hs_archetype: termFieldValue('#filter-archetype') || grid.data('archetype') || '',
                hs_streamer: termFieldValue('#filter-streamer'),
                hs_source: $('#filter-source').val() || '',
                hs_games_min: $('#filter-games').val() || '',
                hs_winrate_min: $('#filter-winrate').val() || '',
                hs_dust_max: $('#filter-dust').val() || '',
                hs_rank: $('#filter-rank').val() || '',
                hs_sort: $('#filter-sort').val() || 'date',
                hs_tags: $('#hs-tags-value').val() || '',
                hs_tags_mode: $('#hs-tags-mode-value').val() || 'any',
                hs_page: page || $('#hs-page').val() || 1
            };
            // «Сбросить» нужна, только когда есть что сбрасывать.
            $('#hs-filter-reset').prop('hidden', !Object.keys(values).some(function(key) {
                return values[key] && key !== 'hs_page' && key !== 'hs_tags_mode' && !(key === 'hs_sort' && values[key] === 'date');
            }));
            return values;
        }

        const initialLocation = window.location.pathname + window.location.search;
        // SSR also resolves legacy tag names and array parameters to canonical slugs.
        const initialTags = getActiveServerTags();
        let lastFilterLocation = initialLocation;

        function serverUrl(filters) {
            const url = new URL(window.location.href);
            // PHP accepts array-form tags too. Drop them before writing the canonical scalar.
            for (const key of Array.from(url.searchParams.keys())) {
                if (key.startsWith('hs_tags[')) url.searchParams.delete(key);
            }
            const isDecksFeedPath = /^\/hearthstone-top-decks\/(?:[^/]+\/)?$/.test(url.pathname);
            Object.keys(filters).forEach(function(key) {
                const value = String(filters[key] || '').trim();
                if (key === 'hs_class' && isDecksFeedPath) {
                    url.pathname = value ? ('/hearthstone-top-decks/' + encodeURIComponent(value) + '/') : '/hearthstone-top-decks/';
                    url.searchParams.delete('hs_class');
                    return;
                }
                if (value && !(key === 'hs_page' && value === '1')) {
                    url.searchParams.set(key, value);
                } else {
                    url.searchParams.delete(key);
                }
            });
            return url;
        }

        function updateServerUrl(filters, pushHistory) {
            if (!window.history || !window.history.replaceState) return;
            const url = serverUrl(filters);
            const nextUrl = url.toString();
            lastFilterLocation = url.pathname + url.search;
            if (pushHistory && window.history.pushState && nextUrl !== window.location.href) {
                window.history.pushState({ hsDecksFilters: filters }, '', nextUrl);
            } else {
                window.history.replaceState({ hsDecksFilters: filters }, '', nextUrl);
            }
        }

        // The server replaces only the grid. Keep the existing page heading and selection in sync.
        // The full-width banner (h1, counters) is moved above the content.
        const feedHeader = grid.siblings('.hs-decks-class-header');
        const feedTop = feedHeader.length ? $('.hs-decks-top').first() : $();
        const feedHeading = feedTop.find('h1').length ? feedTop.find('h1')
            : feedHeader.find('h1').length ? feedHeader.find('h1')
                : grid.closest('.td-main-content').find('.td-page-header h1.td-page-title > span').first();
        const shortcuts = feedHeader.find('.hs-decks-class-shortcuts');
        const initialClass = checkedServerValue('hs_class');
        const initialFilters = feedHeader.length ? getServerFilterKey(collectServerFilters(1)) : '';
        let classHeadings = null;
        if (feedHeader.length) {
            const rawHeadings = feedHeader.attr('data-class-headings');
            if (rawHeadings) {
                try {
                    const parsed = JSON.parse(rawHeadings);
                    if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
                        classHeadings = parsed;
                    }
                } catch (e) {
                    classHeadings = null;
                }
            }
        }

        function updateFeedIntro(filters) {
            if (!feedHeader.length) return;
            let heading = 'Топ колоды игроков Легенды';
            if (classHeadings) {
                if (filters.hs_class && Object.prototype.hasOwnProperty.call(classHeadings, filters.hs_class)
                    && typeof classHeadings[filters.hs_class] === 'string') {
                    heading = classHeadings[filters.hs_class];
                }
            } else {
                grid.siblings('.hs-decks-class-nav').find('[data-feed-class]').each(function() {
                    const active = this.dataset.feedClass === filters.hs_class;
                    if (active) {
                        heading = this.dataset.heading;
                        this.setAttribute('aria-current', 'page');
                    } else {
                        this.removeAttribute('aria-current');
                    }
                    this.style.fontWeight = active ? '700' : '';
                });
            }
            feedHeading.text(heading);
            shortcuts.toggle(filters.hs_class === initialClass);
            feedHeader.add(feedTop).find('.hs-decks-context').toggle(getServerFilterKey(filters) === initialFilters);
        }

        function getServerFilterKey(filters) {
            return JSON.stringify($.extend({}, filters, {
                per_page: perPage
            }));
        }

        function scheduleServerFilters(page, scrollToGrid, delay) {
            // A response for the old selection must not win during the debounce.
            if (serverRequest) serverRequest.abort();
            if (serverFilterTimeout) {
                window.clearTimeout(serverFilterTimeout);
            }
            serverFilterTimeout = window.setTimeout(function() {
                serverFilterTimeout = null;
                applyServerFilters(page, scrollToGrid);
            }, delay || 300);
        }

        function applyServerFilters(page, scrollToGrid, historyMode = 'replace') {
            if (serverFilterTimeout) {
                window.clearTimeout(serverFilterTimeout);
                serverFilterTimeout = null;
            }

            const filters = collectServerFilters(page || 1);
            filters.hs_page = parseInt(filters.hs_page, 10) || 1;
            const filterKey = getServerFilterKey(filters);
            if (filterKey === pendingFilterKey && historyMode !== 'restore') return;
            if (serverRequest) serverRequest.abort();
            const say = window.hsLoadFailed;
            [form[0], loadMore[0]].forEach(place => say?.clear(place));
            feedback.empty();
            if (filterKey === appliedFilterKey) return;

            function showError() {
                if (pendingFilterKey !== filterKey) return;
                const place = (historyMode === 'push' ? loadMore : form)[0];
                if (say && place && historyMode !== 'restore') {
                    // The address bar still describes the visible decks. Link to the requested choice.
                    say(place, serverUrl(filters).href);
                    if (scrollToGrid || historyMode === 'restore') {
                        place.nextElementSibling?.scrollIntoView({ block: 'nearest' });
                    }
                    return;
                }
                const retry = $('<button type="button" class="hs-page-btn">Повторить</button>').on('click', function() {
                    grid.attr('tabindex', '-1').trigger('focus');
                    applyServerFilters(page, scrollToGrid, historyMode);
                });
                feedback.insertBefore(historyMode === 'push' && loadMore.length ? loadMore : grid);
                feedback.text('Не удалось обновить колоды. Показаны прежние результаты. ').append(retry);
                if (scrollToGrid || historyMode === 'restore') retry[0].scrollIntoView({ block: 'nearest' });
            }

            pendingFilterKey = filterKey;
            grid.addClass('hs-decks-grid-loading').attr('aria-busy', 'true');
            serverRequest = $.ajax({
                url: hsDecks.ajaxurl,
                type: 'POST',
                dataType: 'json',
                timeout: 15000,
                data: $.extend({}, filters, {
                    action: hsDecks.filterAction || 'hs_decks_filter',
                    per_page: perPage,
                    nonce: hsDecks.nonce
                }),
                success: function(response) {
                    if (pendingFilterKey !== filterKey) return;
                    if (response?.success !== true || typeof response.data?.html !== 'string'
                        || !response.data.html.trim() || typeof response.data.pagination !== 'string') {
                        showError();
                        return;
                    }
                    grid.html(response.data.html);
                    $('#hs-page').val(filters.hs_page);
                    if (historyMode !== 'restore') updateServerUrl(filters, historyMode === 'push');
                    updateFeedIntro(filters);
                    loadMore.html(response.data.pagination || '');
                    if (typeof response.data.total !== 'undefined') {
                        $('#hs-filters-count').text('Найдено: ' + formatDeckCount(response.data.total));
                    }
                    setupAdImpressions();
                    setupDeckViewTracking(grid);
                    watchDecks(grid[0]);
                    showDeckDays(grid[0]);
                    appliedFilterKey = filterKey;
                    if (scrollToGrid && grid.length) {
                        $('html, body').animate({ scrollTop: grid.offset().top - 150 }, 250);
                    }
                },
                error: function(request, status) {
                    if (status !== 'abort') showError();
                },
                complete: function() {
                    if (pendingFilterKey !== filterKey) return;
                    pendingFilterKey = '';
                    serverRequest = null;
                    grid.removeClass('hs-decks-grid-loading').removeAttr('aria-busy');
                }
            });
        }

        function resetServerFilters() {
            form.find('input[type="text"], input[type="search"], input[type="number"], input[type="hidden"]').val('');
            $('#hs-page').val('1');
            $('#hs-tags-mode-value').val('any');
            form.find('select').each(function() {
                $(this).val($(this).find('option:first').val());
            });
            form.find('input[type="radio"]').each(function() {
                this.checked = this.value === '';
            });
            $('#filter-sort').val('date');
            $('.tag-filter-btn').removeClass('active');
            $('#tags-all-checkbox').prop('checked', false);
            updateServerTagFields();
            appliedFilterKey = '';
            applyServerFilters(1, true);
        }

        $('#hs-advanced-toggle').on('click', function() {
            const btn = $(this);
            const panel = $('#hs-advanced-filters');
            const expanded = btn.attr('aria-expanded') === 'true';
            const change = () => {
                btn.attr('aria-expanded', expanded ? 'false' : 'true');
                panel.prop('hidden', expanded);
            };
            // The decks below slide instead of jumping (hs-smooth-loading).
            if (window.hsUnfold && panel.length) window.hsUnfold(panel.get(), change);
            else change();
        });

        $('#hs-filter-reset').on('click', function() {
            resetServerFilters();
            // The button hides itself: keep the keyboard next to it.
            $('#hs-advanced-toggle').trigger('focus');
        });

        form.on('submit', function(event) {
            event.preventDefault();
            applyServerFilters(1, true);
        });

        $('#deck-search, #filter-games, #filter-winrate, #filter-dust').on('input', function() {
            scheduleServerFilters(1, false, 600);
        });

        $('#filter-period, #filter-rank, #filter-archetype, #filter-streamer, #filter-source, #filter-sort').on('change', function() {
            scheduleServerFilters(1, false, 300);
        });

        // Выбор подсказки или очистка поля применяются сразу; набор текста — по Enter или уходу из поля.
        $('#filter-archetype, #filter-streamer').on('input', function() {
            if (!String($(this).val() || '').trim() || termFieldMatch(this)) {
                scheduleServerFilters(1, false, 150);
            }
        });

        $(document).on('click', '.hs-active-chip', function() {
            const chip = $(this);
            const box = $('#hs-active-filters');
            const index = box.find('.hs-active-chip').index(chip);
            clearActiveFilter(String(chip.attr('data-clear') || ''), String(chip.attr('data-value') || ''));
            applyServerFilters(1, false);
            // Фокус не теряется: на соседний фильтр или на кнопку «Ещё фильтры».
            const rest = box.find('.hs-active-chip');
            (rest.length ? rest.eq(Math.min(index, rest.length - 1)) : $('#hs-advanced-toggle')).trigger('focus');
        });

        form.on('change', 'input[name="hs_class"], input[name="hs_mode"]', function() {
            scheduleServerFilters(1, false, 150);
        });

        $(document).on('click', '.tag-filter-btn', function() {
            $(this).toggleClass('active');
            syncStyleChips();
            updateServerTagFields();
            scheduleServerFilters(1, false, 300);
        });

        $(document).on('click', '.hs-budget-chip', function() {
            const on = $(this).attr('aria-pressed') === 'true';
            $('#filter-dust').val(on ? '' : String(budgetLimit()));
            syncStyleChips();
            scheduleServerFilters(1, false, 150);
        });

        $('#tags-all-checkbox').on('change', function() {
            updateServerTagFields();
            scheduleServerFilters(1, false, 300);
        });

        $(document).on('click', '.hs-feed-pagination-server .hs-page-btn', function(event) {
            // Only the archive template owns the document. An article can embed
            // the same grid with its own page size and needs its AJAX request.
            if (this.closest('.hs-archetype-template .hs-archetype-page')) {
                return;
            }
            if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || (typeof event.button === 'number' && event.button !== 0)) {
                return;
            }
            const btn = $(this);
            if (btn.prop('disabled') || btn.attr('aria-current') === 'page') {
                event.preventDefault();
                return;
            }
            event.preventDefault();
            applyServerFilters(parseInt(btn.attr('data-page'), 10) || 1, true, 'push');
        });

        window.addEventListener('popstate', function() {
            const url = new URL(window.location.href);
            const nextLocation = url.pathname + url.search;
            if (nextLocation === lastFilterLocation) {
                return;
            }
            lastFilterLocation = nextLocation;
            const match = /^\/hearthstone-top-decks\/([^/]+)\/$/.exec(url.pathname);
            let classFromPath = url.searchParams.get('hs_class') || '';
            if (match) {
                try {
                    classFromPath = decodeURIComponent(match[1]);
                } catch (err) {
                    classFromPath = match[1];
                }
            }
            const pageFromUrl = parseInt(url.searchParams.get('hs_page'), 10) || 1;
            form.find('input[name="hs_class"]').each(function() {
                this.checked = this.value === classFromPath;
            });
            const modeFromUrl = url.searchParams.get('hs_mode') || '';
            form.find('input[name="hs_mode"]').each(function() {
                this.checked = this.value === modeFromUrl;
            });
            $('#deck-search').val(url.searchParams.get('hs_search') || '');
            $('#filter-period').val(url.searchParams.get('hs_period') || '');
            $('#filter-rank').val(url.searchParams.get('hs_rank') || '');
            const sort = $('#filter-sort').val(url.searchParams.get('hs_sort') || 'date');
            // Old bookmarked sort values may no longer be present in the select.
            if (!sort.val()) {
                sort.val('date');
            }
            ['hs_archetype', 'hs_streamer', 'hs_source', 'hs_dust_max', 'hs_games_min', 'hs_winrate_min'].forEach(function(param) {
                const field = form.find('[name="' + param + '"]');
                if (field.length) {
                    field.val(url.searchParams.get(param) || '');
                }
            });
            const tags = nextLocation === initialLocation ? initialTags
                : (url.searchParams.get('hs_tags') || '').toLowerCase().split(',');
            form.find('.tag-filter-btn').each(function() {
                $(this).toggleClass('active', tags.includes(String(this.dataset.tag).toLowerCase()));
            });
            $('#tags-all-checkbox').prop('checked', url.searchParams.get('hs_tags_mode') === 'all');
            appliedFilterKey = '';
            applyServerFilters(pageFromUrl, false, 'restore');
        });

        updateServerTagFields();
        showDeckDays(document);
        setupAdImpressions();
        setupDeckViewTracking(document);
        return;
    }
    
    let currentPage = 1;
    const initialPerPage = parseInt($('#decks-grid').data('per-page'), 10) || 13;
    
    function updatePagination() {
        // Игнорируем одиночные карточки (из шортkода [hs_deck])
        const allCards = getDeckCards();
        
        // Получаем все карточки, которые прошли фильтрацию
        let filteredCards = allCards.filter(function() {
            return !$(this).hasClass('deck-filtered-hidden');
        });
        
        const totalCards = filteredCards.length;
        const totalPages = Math.max(1, Math.ceil(totalCards / initialPerPage));
        currentPage = Math.max(1, Math.min(currentPage, totalPages));
        const startIndex = (currentPage - 1) * initialPerPage;
        const endIndex = startIndex + initialPerPage;
        
        // Применяем пагинацию: показываем только карточки текущей страницы.
        filteredCards.each(function(index) {
            if (index >= startIndex && index < endIndex) {
                // Clear the pagination override so the card can use its own grid layout.
                this.style.removeProperty('display');
            } else {
                $(this).css('display', 'none');
            }
        });
        
        // Скрываем отфильтрованные карточки
        allCards.filter('.deck-filtered-hidden').css('display', 'none');
        placeFeedAds(filteredCards.filter(function() {
            return $(this).css('display') !== 'none';
        }));
        
        const loadMoreContainer = $('#hs-load-more');
        
        if (totalCards <= initialPerPage) {
            loadMoreContainer.empty();
            return;
        }

        let paginationHtml = '<nav class="hs-feed-pagination" aria-label="Пагинация колод">';
        paginationHtml += '<button type="button" class="hs-page-btn hs-page-prev" data-page="' + (currentPage - 1) + '"' + (currentPage <= 1 ? ' disabled' : '') + '>Назад</button>';

        const pageWindow = 2;
        let lastRenderedPage = 0;
        for (let page = 1; page <= totalPages; page++) {
            const isEdgePage = page === 1 || page === totalPages;
            const isNearCurrent = Math.abs(page - currentPage) <= pageWindow;

            if (!isEdgePage && !isNearCurrent) {
                if (lastRenderedPage !== -1) {
                    paginationHtml += '<span class="hs-page-ellipsis" aria-hidden="true">…</span>';
                    lastRenderedPage = -1;
                }
                continue;
            }

            paginationHtml += '<button type="button" class="hs-page-btn' + (page === currentPage ? ' active' : '') + '" data-page="' + page + '"' + (page === currentPage ? ' aria-current="page"' : '') + '>' + page + '</button>';
            lastRenderedPage = page;
        }

        paginationHtml += '<button type="button" class="hs-page-btn hs-page-next" data-page="' + (currentPage + 1) + '"' + (currentPage >= totalPages ? ' disabled' : '') + '>Вперёд</button>';
        paginationHtml += '</nav>';
        paginationHtml += '<div class="hs-load-more-info">Страница ' + currentPage + ' из ' + totalPages + ' · показано ' + (startIndex + 1) + '–' + Math.min(endIndex, totalCards) + ' из ' + totalCards + ' колод</div>';

        loadMoreContainer.html(paginationHtml);
    }
    
    $(document).on('click', '.hs-page-btn', function(e) {
        e.preventDefault();
        e.stopPropagation();
        
        const btn = $(this);
        if (btn.prop('disabled')) {
            return;
        }

        const targetPage = parseInt(btn.attr('data-page'), 10);
        if (!targetPage || targetPage === currentPage) {
            return;
        }

        currentPage = targetPage;
        updatePagination();

        const grid = $('#decks-grid');
        if (grid.length) {
            $('html, body').animate({
                scrollTop: grid.offset().top - 150
            }, 300);
        }
    });
    
    let searchTimeout;

    function getActiveTags() {
        const activeTags = [];
        $('.tag-filter-btn.active').each(function() {
            activeTags.push(String($(this).data('tag') || '').toLowerCase());
        });
        return activeTags;
    }

    function getCardTags(card) {
        const rawTags = String(card.attr('data-tags') || '');
        if (!rawTags) {
            return [];
        }
        try {
            const parsed = JSON.parse(rawTags);
            if (Array.isArray(parsed)) {
                return parsed.map(function(tag) {
                    return String(tag || '').toLowerCase();
                });
            }
        } catch (e) {
            return rawTags.split('|').map(function(tag) {
                return String(tag || '').toLowerCase().trim();
            }).filter(Boolean);
        }
        return [];
    }

    function getNumberFilter(selector) {
        const value = parseFloat($(selector).val());
        return Number.isFinite(value) ? value : 0;
    }

    function updateTagsLogicVisibility() {
        const activeTagsCount = $('.tag-filter-btn.active').length;
        if (activeTagsCount >= 2) {
            $('#tags-logic-label').fadeIn(200);
        } else {
            $('#tags-logic-label').fadeOut(200);
            $('#tags-all-checkbox').prop('checked', false);
        }
    }

    function resetFilters() {
        $('#deck-search').val('');
        $('#filter-period').val('');
        $('#filter-class').val('');
        $('#filter-mode').val('');
        $('#filter-dust').val('');
        $('#filter-games').val('');
        $('#filter-winrate').val('');
        $('#filter-sort').val('date');
        $('#filter-streamer').val('');
        $('.tag-filter-btn').removeClass('active');
        $('#tags-all-checkbox').prop('checked', false);
        updateTagsLogicVisibility();
        currentPage = 1;
        filterDecks();
    }

    $('#hs-advanced-toggle').on('click', function() {
        const btn = $(this);
        const panel = $('#hs-advanced-filters');
        const expanded = btn.attr('aria-expanded') === 'true';
        btn.attr('aria-expanded', expanded ? 'false' : 'true');
        btn.toggleClass('active', !expanded);
        panel.prop('hidden', expanded);
    });

    $('#hs-filter-reset').on('click', function() {
        resetFilters();
    });
    
    $('#filter-sort').on('change', function() {
        currentPage = 1;
        filterDecks();
    });
    
    $('#filter-dust, #filter-games, #filter-winrate').on('input', function() {
        clearTimeout(searchTimeout);
        searchTimeout = setTimeout(function() {
            currentPage = 1;
            filterDecks();
        }, 300);
    });
    
    $(document).on('click', '.tag-filter-btn', function() {
        $(this).toggleClass('active');
        updateTagsLogicVisibility();
        
        currentPage = 1;
        filterDecks();
    });
    
    $('#tags-all-checkbox').on('change', function() {
        currentPage = 1;
        filterDecks();
    });
    
    function filterByTags() {
        const activeTags = [];
        $('.tag-filter-btn.active').each(function() {
            activeTags.push($(this).data('tag'));
        });
        
        // Игнорируем одиночные карточки
        const allCards = getDeckCards();
        
        if (activeTags.length > 0) {
            const requireAllTags = $('#tags-all-checkbox').is(':checked');
            let visibleCount = 0;
            
            allCards.each(function() {
                const card = $(this);
                const searchData = String(card.attr('data-search') || '').toLowerCase();
                
                let shouldShow = false;
                
                if (requireAllTags) {
                    shouldShow = activeTags.every(function(activeTag) {
                        return searchData.indexOf(activeTag) !== -1;
                    });
                } else {
                    shouldShow = activeTags.some(function(activeTag) {
                        return searchData.indexOf(activeTag) !== -1;
                    });
                }
                
                if (shouldShow) {
                    card.addClass('deck-filtered-visible').removeClass('deck-filtered-hidden');
                    visibleCount++;
                } else {
                    card.addClass('deck-filtered-hidden').removeClass('deck-filtered-visible');
                }
            });
            
            $('.no-decks-filter').remove();
            if (visibleCount === 0) {
                $('#decks-grid').append('<p class="no-decks no-decks-filter">Колоды с выбранными тегами не найдены</p>');
            }
        } else {
            allCards.removeClass('deck-filtered-hidden deck-filtered-visible');
            $('.no-decks-filter').remove();
        }
        
        updatePagination();
    }
    
    function filterDecks() {
        const search = $('#deck-search').val().toLowerCase().trim();
        const classFilter = $('#filter-class').val();
        const modeFilter = $('#filter-mode').val();
        const periodDays = parseInt($('#filter-period').val(), 10) || 0;
        const sortBy = $('#filter-sort').val();
        const maxDust = getNumberFilter('#filter-dust');
        const minGames = getNumberFilter('#filter-games');
        const minWinrate = getNumberFilter('#filter-winrate');
        const streamerFilter = String($('#filter-streamer').val() || '').toLowerCase();
        const activeTags = getActiveTags();
        const requireAllTags = $('#tags-all-checkbox').is(':checked');
        const minTimestamp = periodDays > 0 ? Math.floor(Date.now() / 1000) - (periodDays * 24 * 60 * 60) : 0;
        
        // Игнорируем одиночные карточки
        let allCards = getDeckCards();
        let visibleCount = 0;
        
        allCards.each(function() {
            const card = $(this);
            const searchData = String(card.attr('data-search') || '').toLowerCase();
            const cardClassString = String(card.attr('data-class') || '');
            const cardModeString = String(card.attr('data-mode') || '');
            const cardClasses = cardClassString.split(',').filter(Boolean);
            const cardModes = cardModeString.split(',').filter(Boolean);
            const cardDust = parseInt(card.attr('data-dust')) || 0;
            const cardGames = parseInt(card.attr('data-games')) || 0;
            const cardWinrate = parseFloat(card.attr('data-winrate')) || 0;
            const cardDate = parseInt(card.attr('data-date')) || 0;
            const cardStreamer = String(card.attr('data-streamer') || '').toLowerCase();
            const cardTags = getCardTags(card);
            
            let visible = true;
            
            if (search && searchData.indexOf(search) === -1) {
                visible = false;
            }
            
            if (classFilter && !(cardClasses.includes(classFilter) || cardClasses.includes('all'))) {
                visible = false;
            }
            
            if (modeFilter && !(cardModes.includes(modeFilter) || cardModes.includes('all'))) {
                visible = false;
            }
            
            if (periodDays > 0 && (!cardDate || cardDate < minTimestamp)) {
                visible = false;
            }

            if (maxDust > 0 && cardDust > maxDust) {
                visible = false;
            }

            if (minGames > 0 && cardGames < minGames) {
                visible = false;
            }

            if (minWinrate > 0 && cardWinrate < minWinrate) {
                visible = false;
            }

            if (streamerFilter && cardStreamer !== streamerFilter) {
                visible = false;
            }

            if (activeTags.length > 0) {
                const tagMatched = requireAllTags
                    ? activeTags.every(function(activeTag) {
                        return cardTags.includes(activeTag);
                    })
                    : activeTags.some(function(activeTag) {
                        return cardTags.includes(activeTag);
                    });
                if (!tagMatched) {
                    visible = false;
                }
            }

            if (sortBy === 'dust' && cardDust <= 0) {
                visible = false;
            }
            
            if (visible) {
                visibleCount++;
                card.addClass('deck-filtered-visible').removeClass('deck-filtered-hidden');
            } else {
                card.addClass('deck-filtered-hidden').removeClass('deck-filtered-visible');
            }
        });
        
        if (sortBy) {
            let visibleCards = allCards.filter('.deck-filtered-visible').get();
            
            visibleCards.sort(function(a, b) {
                const cardA = $(a);
                const cardB = $(b);
                
                if (sortBy === 'dust') {
                    const dustA = parseInt(cardA.attr('data-dust')) || 0;
                    const dustB = parseInt(cardB.attr('data-dust')) || 0;
                    return dustA - dustB;
                } else if (sortBy === 'games') {
                    const gamesA = parseInt(cardA.attr('data-games')) || 0;
                    const gamesB = parseInt(cardB.attr('data-games')) || 0;
                    return gamesB - gamesA;
                } else if (sortBy === 'winrate') {
                    const winrateA = parseFloat(cardA.attr('data-winrate')) || 0;
                    const winrateB = parseFloat(cardB.attr('data-winrate')) || 0;
                    return winrateB - winrateA;
                } else if (sortBy === 'date') {
                    const dateA = parseInt(cardA.attr('data-date')) || 0;
                    const dateB = parseInt(cardB.attr('data-date')) || 0;
                    return dateB - dateA;
                }
                return 0;
            });
            
            const grid = $('#decks-grid');
            const noDecksMsg = $('.no-decks-filter');
            
            if (noDecksMsg.length) {
                noDecksMsg.detach();
            }
            
            $.each(visibleCards, function(index, card) {
                grid.append(card);
            });
            
            if (noDecksMsg.length) {
                grid.append(noDecksMsg);
            }
        }
        
        $('.no-decks-filter').remove();
        if (visibleCount === 0) {
            $('#decks-grid').append('<p class="no-decks no-decks-filter">Колоды не найдены</p>');
        }
        
        updatePagination();
    }
    
    $('#deck-search').on('input', function() {
        clearTimeout(searchTimeout);
        searchTimeout = setTimeout(function() {
            currentPage = 1;
            filterDecks();
        }, 300);
    });
    
    $('#filter-period, #filter-class, #filter-mode, #filter-streamer').on('change', function() {
        currentPage = 1;
        filterDecks();
    });
    
    // Страницы, где есть только встроенные колоды, не трогают раскладку ленты при старте.
    if (getDeckCards().length) {
        updatePagination();
    }
    setupAdImpressions();
    setupDeckViewTracking(document);
});
