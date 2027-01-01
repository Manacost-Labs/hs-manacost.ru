// Aggregate time milestones in Plausible. Optional guest recommendations never send the local scores.
(() => {
    'use strict';
    const tracker = document.querySelector('script[data-reading-kind]');
    const meta = tracker?.dataset;
    if (!meta || window.hsReadingInterests) return;
    const classes = new Set([
        'warrior-hearthstone', 'druid-hearthstone', 'zhrec', 'mage-hearthstone', 'hunter-hearthstone',
        'oxotnik-na-demonov', 'paladin-hearthstone', 'rogue-hearthstone', 'deathknight-hearthstone',
        'lock-hearthstone', 'shaman-hearthstone',
    ]);
    const modes = new Set(['polya-srazhenij', 'volnyj-rezhim', 'arena-hearthstone', 'top-decks-article', 'pot', 'novosti', 'meta-game']);
    const tags = (meta.readingTopics || '').split(' ');
    const hero = tags.find(tag => classes.has(tag));
    const mode = tags.find(tag => modes.has(tag));
    const consent = 'hs-interest-opt-in';
    const key = 'hs-reading-weights';
    const day = 86400000;
    const guest = () => !/(?:^|;\s*)mc_reader_signed_in=1(?:;|$)/.test(document.cookie);
    const paused = () => navigator.globalPrivacyControl === true || window.hsAnalytics?.consent?.() === 'denied'
        || /(?:^|;\s*)hs_reading_paused=1(?:;|$)/.test(document.cookie);
    function enabled() {
        try { return guest() && !paused() && localStorage.getItem(consent) === '1'; } catch { return false; }
    }

    // One score per known topic. Halve it every week and discard after 30 days without a new read.
    function weights() {
        const result = {};
        if (!enabled()) return result;
        try {
            const saved = JSON.parse(localStorage.getItem(key) || '{}');
            for (const tag of [...classes, ...modes]) {
                const entry = saved?.[tag];
                const age = (Date.now() - entry?.at) / day;
                if (age >= 0 && age < 30 && Number.isFinite(entry.score) && entry.score > 0) {
                    result[tag] = entry;
                }
            }
            if (Object.keys(result).length !== Object.keys(saved).length) localStorage.setItem(key, JSON.stringify(result));
        } catch { /* Storage is optional. */ }
        return result;
    }
    const score = entry => Math.min(10, entry.score * 2 ** ((entry.at - Date.now()) / (7 * day)));
    window.hsReadingInterests = () => Object.fromEntries(Object.entries(weights()).map(([tag, value]) => [tag, Math.ceil(score(value))]));
    function learn(amount) {
        if (!enabled() || !(hero || mode)) return;
        const saved = weights();
        for (const tag of [hero, mode].filter(Boolean)) {
            const previous = saved[tag] ? score(saved[tag]) : 0;
            saved[tag] = { score: Math.min(10, previous + amount), at: Date.now() };
        }
        try { localStorage.setItem(key, JSON.stringify(saved)); } catch { /* No persistent storage. */ }
    }

    const anchor = document.querySelector('#hs-home [data-hsh-related]');
    if (anchor && guest()) {
        const label = document.createElement('label');
        label.className = 'hsh-note';
        const control = document.createElement('input');
        control.type = 'checkbox';
        label.append(control, ' Учитывать время чтения в рекомендациях. Интересы хранятся в этом браузере до 30 дней. Снимите отметку, чтобы удалить их.');
        anchor.before(label);
        function sync() {
            label.hidden = !guest();
            try {
                control.checked = localStorage.getItem(consent) === '1';
                control.disabled = label.hidden || (paused() && !control.checked);
            } catch {
                control.checked = false;
                control.disabled = true;
            }
            window.dispatchEvent(new Event('hs-reading-interests'));
        }
        control.addEventListener('change', () => {
            try {
                if (control.checked && !paused() && guest()) localStorage.setItem(consent, '1');
                else {
                    localStorage.removeItem(consent);
                    localStorage.removeItem(key);
                }
            } catch { /* Reflect the actual stored choice. */ }
            sync();
        });
        window.addEventListener('storage', event => {
            if (!event.key || [key, consent, 'hs_analytics_consent'].includes(event.key)) sync();
        });
        window.addEventListener('pageshow', sync);
        sync();
    }

    // The Reader client can join progress and active time in either order. No account data here.
    let reached = 0;
    window.hsArticleInterest = () => reached && !paused() && (hero || mode)
        ? { seconds: reached, hero: hero || null, topic: mode || null } : null;
    const milestones = [15, 60, 180, 600];
    let last = performance.now(), idleAt = last + 45000, active = 0;
    let visible = !document.hidden && !document.prerendering;
    const canReport = () => !location.search && !location.hash && typeof window.plausible === 'function';
    const article = meta.readingKind === 'article' && (document.querySelector('article')
        || document.querySelector('.entry-content, .post-content, .td-post-content') || document.body);
    const thresholds = [100, 90, 75, 50, 25, 0];
    let depth = -1, sentDepth = -1, read = false;
    function depthPercent() {
        if (article === document.body) {
            const page = document.scrollingElement || document.documentElement;
            const range = page.scrollHeight - window.innerHeight;
            return range > 0 ? 100 * page.scrollTop / range : 100;
        }
        const rect = article.getBoundingClientRect();
        const height = Math.max(article.scrollHeight, rect.height);
        return height > 0 ? 100 * (window.innerHeight - rect.top) / height : 0;
    }
    function measureDepth() {
        if (!article || !visible || depth === 100 || !canReport()) return;
        const percent = depthPercent();
        const next = thresholds.find(n => percent >= n) ?? 0;
        if (next > depth && !paused()) depth = next;
    }
    function reportDepth(name) {
        const props = { content_type: 'article', depth_bucket: depth ? String(depth) : '0-24' };
        // Keep the existing public article metadata, never arbitrary data attributes.
        for (const key of ['post_type', 'author', 'primary_category', 'categories', 'tags']) {
            const value = tracker.getAttribute('event-' + key);
            if (value) props[key] = value;
        }
        window.plausible(name, { props });
    }
    function tick() {
        if (!visible) return;
        const now = performance.now();
        const blocked = paused();
        if (!blocked) active += Math.max(0, Math.min(now, idleAt) - last);
        last = now;
        if (blocked) return;
        measureDepth();
        if (!read && active >= 15000 && depth >= 90 && canReport()) {
            read = true;
            reportDepth('Article Read');
        }
        while (active >= milestones[0] * 1000) {
            const seconds = milestones.shift();
            if (seconds <= 60) {
                reached = seconds;
                learn(seconds === 15 ? 1 : 2);
                window.dispatchEvent(new Event('hs-active-reading'));
            }
            if (!canReport()) continue;
            const props = { seconds: String(seconds), content_type: meta.readingKind };
            if (hero) props.hero_class = hero;
            if (mode) props.topic = mode;
            window.plausible('Active Reading', { props, interactive: false });
        }
        if (!milestones.length) clearInterval(timer);
    }
    function resume() {
        if (visible) return;
        last = performance.now();
        idleAt = last + 45000;
        visible = !document.hidden && !document.prerendering;
    }
    function suspend() {
        if (!visible) return;
        tick();
        visible = false;
        // One high-water mark per hide, and only if this visit reached a new bucket.
        if (depth > sentDepth && !paused() && canReport()) {
            sentDepth = depth;
            reportDepth('Scroll Depth');
        }
    }
    const timer = setInterval(tick, 5000);
    document.addEventListener('visibilitychange', () => document.hidden ? suspend() : resume());
    document.addEventListener('prerenderingchange', resume);
    window.addEventListener('pagehide', suspend);
    window.addEventListener('pageshow', resume);
    if (article) {
        window.addEventListener('scroll', measureDepth, { passive: true });
        window.addEventListener('resize', measureDepth, { passive: true });
    }
    for (const name of ['scroll', 'pointerdown', 'keydown']) {
        window.addEventListener(name, () => {
            const now = performance.now();
            if (now > idleAt) tick();
            idleAt = now + 45000;
        }, { passive: true });
    }
})();
