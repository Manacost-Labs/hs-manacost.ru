/*
 * PostHog bridge for hs-manacost.ru. Printed inline before the Plausible tracker, only when PostHog is configured.
 * Plausible keeps working unchanged. Nothing is stored or sent until the reader allows statistics.
 * Sent: a fixed list of events with a section, a traffic channel and a few allowlisted values.
 * Never sent: URLs, paths, query strings, referrers, titles, names, post IDs, IP-derived location, autocapture or recordings.
 * Requests go straight to PostHog EU Cloud, so PostHog receives the reader's IP address with each request; the banner says so.
 */
(() => {
    'use strict';
    const config = window.hsPostHogConfig;
    if (!config || typeof config.key !== 'string' || typeof config.host !== 'string') return;
    // Printed once per page; a second copy (cache fragments, plugins) must not double events or wrap Plausible twice.
    if (window.hsAnalytics) return;

    const CONSENT_KEY = 'hs_analytics_consent';
    const ID_KEY = 'hs_ph_id';
    const section = /^[a-z_]{1,24}$/.test(config.section) ? config.section : 'other';
    const enumValue = (value, allowed) => allowed.includes(value) ? value : undefined;
    const slug = value => typeof value === 'string' && /^[a-z0-9_-]{1,32}$/.test(value) ? value : undefined;
    const bucket = value => typeof value === 'string' && /^[0-9+-]{1,6}$/.test(value) ? value : undefined;

    // Plausible events forwarded to PostHog and the only properties that may pass.
    const FORWARD = {
        deck_copy_success: { position: v => enumValue(v, ['feed', 'article']), class: slug, mode: slug },
        bg_filter_apply: { filter: v => enumValue(v, ['hero', 'type', 'rating', 'reset']), sample: bucket },
        vip_cta_click: { position: v => typeof v === 'string' && /^\d{1,3}$/.test(v) ? v : undefined, article_type: slug },
        'Article Read': { depth_bucket: bucket, content_type: slug },
    };

    const storage = {
        get(key) { try { return window.localStorage.getItem(key); } catch { return null; } },
        set(key, value) { try { window.localStorage.setItem(key, value); } catch { /* Private mode: stay anonymous for this page. */ } },
        remove(key) { try { window.localStorage.removeItem(key); } catch { /* Nothing stored. */ } },
    };
    const privacySignal = () => navigator.globalPrivacyControl === true;
    const consent = () => privacySignal() ? 'denied' : (storage.get(CONSENT_KEY) || '').split(':')[0];
    const granted = () => consent() === 'granted';

    function newId() {
        if (window.crypto?.randomUUID) return window.crypto.randomUUID();
        const bytes = new Uint8Array(16);
        window.crypto.getRandomValues(bytes);
        bytes[6] = (bytes[6] & 0x0f) | 0x40;
        bytes[8] = (bytes[8] & 0x3f) | 0x80;
        const hex = Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
        return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
    }
    function distinctId() {
        let id = storage.get(ID_KEY);
        if (!id || !/^[0-9a-f-]{36}$/.test(id)) {
            id = newId();
            storage.set(ID_KEY, id);
        }
        return id;
    }

    // Traffic source as a category only; the referrer and campaign values never leave the page.
    function channel() {
        let medium = '';
        try { medium = (new URLSearchParams(location.search).get('utm_medium') || '').toLowerCase(); } catch { /* Ignore. */ }
        if (/^(cpc|ppc|paid|display|banner|cpm)/.test(medium)) return 'paid';
        if (/^(email|newsletter)/.test(medium)) return 'email';
        if (/^(social|smm)/.test(medium)) return 'social';
        let host = '';
        try { host = document.referrer ? new URL(document.referrer).hostname.replace(/^www\./, '') : ''; } catch { /* Ignore. */ }
        if (!host) return 'direct';
        if (host === location.hostname.replace(/^www\./, '') || /(^|\.)hs-manacost\.(ru|com)$/.test(host)) return 'internal';
        if (/(^|\.)(google|yandex|ya|bing|duckduckgo|mail|rambler|yahoo|ecosia|brave)\.[a-z.]+$/.test(host)) return 'search';
        if (/(^|\.)(vk\.com|vk\.ru|t\.me|telegram\.org|youtube\.com|youtu\.be|twitch\.tv|reddit\.com|ok\.ru|dzen\.ru|boosty\.to|discord\.com|discord\.gg|x\.com|twitter\.com|facebook\.com|instagram\.com|tiktok\.com)$/.test(host)) return 'social';
        return 'referral';
    }
    const trafficChannel = channel();

    function capture(event, props = {}) {
        if (!granted() || document.prerendering) return;
        const properties = {
            ...props,
            section,
            channel: trafficChannel,
            $process_person_profile: false,
            $geoip_disable: true,
            $lib: 'hs-manacost-bridge',
        };
        for (const key of Object.keys(properties)) if (properties[key] === undefined) delete properties[key];
        const body = JSON.stringify({ api_key: config.key, event, distinct_id: distinctId(), properties, timestamp: new Date().toISOString() });
        try {
            fetch(`${config.host}/i/v0/e/`, {
                method: 'POST', keepalive: true, credentials: 'omit', referrerPolicy: 'no-referrer',
                headers: { 'Content-Type': 'application/json' }, body,
            }).catch(() => {});
        } catch {
            // Analytics must never affect reading, copying decks or navigation.
        }
    }

    // Wrap whatever window.plausible becomes (queue stub or tracker) and forward allowlisted custom events.
    let inner;
    function plausibleProxy(name, options) {
        try {
            const rules = FORWARD[name];
            if (rules) {
                const raw = options?.props || {};
                const props = {};
                for (const [key, clean] of Object.entries(rules)) props[key] = clean(raw[key] == null ? undefined : String(raw[key]));
                capture(name, props);
            }
        } catch { /* Keep Plausible working. */ }
        return typeof inner === 'function' ? inner.apply(this, arguments) : undefined;
    }
    try {
        inner = window.plausible;
        // A stub that already queued calls keeps one shared queue, so the tracker still replays them.
        if (typeof inner === 'function' && inner.q) plausibleProxy.q = inner.q;
        Object.defineProperty(window, 'plausible', {
            configurable: true,
            get: () => typeof inner === 'function' ? plausibleProxy : inner,
            set: value => {
                if (value === plausibleProxy) return;
                // The tracker has already read and replayed the stub queue before it replaces the stub.
                if (typeof inner === 'function') delete plausibleProxy.q;
                inner = value;
            },
        });
    } catch { /* A locked property: Plausible stays as is, forwarded events are skipped. */ }

    function onReady(callback) {
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', callback, { once: true });
        else callback();
    }

    let pageSent = false;
    function pageEvents() {
        // Once per page view, even if the reader grants again from the settings bar.
        if (pageSent || !granted() || document.prerendering) return;
        pageSent = true;
        capture('site_visit');
        if (section === 'bg_strategies') {
            capture('bg_strategy_view', { view: /\.html$/.test(location.pathname) ? 'detail' : 'list' });
        }
    }

    document.addEventListener('click', event => {
        const link = event.target?.closest?.('a[href]');
        if (!link) return;
        let url;
        try { url = new URL(link.href, location.href); } catch { return; }
        const host = url.hostname.replace(/^www\./, '');
        if (host === 'boosty.to') {
            const position = link.closest('header, .td-header-wrap, .tdc-header-wrap') ? 'header'
                : link.closest('footer, .td-footer-wrap, .tdc-footer-wrap') ? 'footer'
                    : link.closest('[class*="boosty-promo"]') ? 'promo'
                        : link.closest('aside, .td-ss-main-sidebar, .manacost-smart-sidebar') ? 'sidebar'
                            : link.closest('article, .td-post-content, .entry-content') ? 'article' : 'other';
            capture('boosty_click', { position });
        } else if (section === 'meta' && url.origin === location.origin
            && !link.closest('header, nav, footer, .td-header-wrap, .tdc-header-wrap, .td-footer-wrap, .tdc-footer-wrap')) {
            const target = /^\/deck\/./.test(url.pathname) ? 'deck'
                : /^\/archetypes\/(?:wild\/)?[a-z0-9-]+\/$/.test(url.pathname) && url.pathname !== '/archetypes/wild/' ? 'archetype'
                    : /^\/hearthstone-top-decks\//.test(url.pathname) ? 'deck_feed' : '';
            if (target) capture('meta_to_deck', { target });
        }
    }, true);

    // Consent: a bar until the reader decides; a permanent "Настройки статистики" control in the footer reopens it,
    // and any [data-hs-analytics-consent] control elsewhere (the privacy policy) works too.
    function decide(value) {
        if (value !== 'granted' && value !== 'denied') return;
        storage.set(CONSENT_KEY, `${value}:${Date.now()}`);
        if (value === 'denied') storage.remove(ID_KEY);
        document.getElementById('hs-analytics-consent')?.remove();
        if (value === 'granted') pageEvents();
    }
    function showBar() {
        if (document.getElementById('hs-analytics-consent') || privacySignal()) return;
        const state = consent();
        const bar = document.createElement('div');
        bar.id = 'hs-analytics-consent';
        bar.setAttribute('role', 'region');
        bar.setAttribute('aria-label', 'Статистика посещений');
        bar.innerHTML = '<p>Разрешите статистику посещений в PostHog (облако в ЕС)? Мы сохраним в браузере случайный ID и будем отправлять действия на сайте: '
            + 'просмотр раздела, копирование колоды, фильтры полей сражений, переходы к колодам и на Boosty, дочитывание статьи. '
            + 'Имя, адреса страниц и поисковые запросы не передаются. При отправке PostHog видит IP-адрес вашего устройства, как любой сайт, к которому обращается браузер. '
            + 'Решение можно изменить в любой момент кнопкой «Настройки статистики» внизу страницы. Подробнее в <a href="/politika-konfidencialnosti/">политике конфиденциальности</a>.'
            + (state === 'granted' ? ' Сейчас: разрешено.' : state === 'denied' ? ' Сейчас: запрещено.' : '') + '</p>'
            + '<button type="button" data-hs-analytics-consent="granted">Разрешить</button>'
            + '<button type="button" data-hs-analytics-consent="denied">Запретить</button>';
        document.body.appendChild(bar);
    }
    function mountSettings() {
        if (document.getElementById('hs-analytics-settings') || privacySignal()) return;
        const button = document.createElement('button');
        button.id = 'hs-analytics-settings';
        button.type = 'button';
        button.className = 'hs-analytics-settings';
        button.setAttribute('data-hs-analytics-consent', 'ask');
        button.textContent = 'Настройки статистики';
        const footer = ['.td-sub-footer-copy', '.td-sub-footer-container', 'footer'].map(selector => document.querySelector?.(selector)).find(Boolean);
        if (footer) {
            footer.appendChild(button);
        } else {
            button.className += ' hs-analytics-settings--floating';
            document.body.appendChild(button);
        }
    }
    document.addEventListener('click', event => {
        const control = event.target?.closest?.('[data-hs-analytics-consent]');
        if (!control) return;
        event.preventDefault();
        const value = control.getAttribute('data-hs-analytics-consent');
        if (value === 'ask') showBar();
        else decide(value);
    });

    window.hsAnalytics = Object.freeze({ consent: () => consent() || 'unset', grant: () => decide('granted'), revoke: () => decide('denied'), ask: showBar });

    // A browser privacy signal also clears an ID kept from an earlier consent.
    if (privacySignal()) storage.remove(ID_KEY);

    const start = () => onReady(() => {
        mountSettings();
        if (granted()) pageEvents();
        else if (!consent()) showBar();
    });
    if (document.prerendering) document.addEventListener('prerenderingchange', start, { once: true });
    else start();
})();
