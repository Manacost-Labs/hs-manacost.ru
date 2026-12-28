import { frameBudget } from '../support/frame-budget.mjs';
import { clickForSwap, interactionFrames, waitForPaint } from '../support/interaction.mjs';
import assert from 'node:assert/strict';
import { readFileSync, writeFileSync } from 'node:fs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const port = readFileSync('.artifacts/integration/runtime.env', 'utf8').match(/^WP_TEST_PORT=(\d+)$/m)[1];
const base = 'http://127.0.0.1:' + port;
const url = base + '/matchups/';
const out = '.artifacts/matchups/';
const browser = await launchFixtureBrowser({ args: ['--disable-background-networking'] });
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, serviceWorkers: 'block' });
const local = route => new URL(route.request().url()).origin === base ? route.continue() : route.abort();
await context.route('**/*', local);
// The integration site has no uploads. Use the same local stand-in as the site-header suite.
await context.route(base + '/wp-content/uploads/2026/01/unnamed.png', route =>
    route.fulfill({ path: 'public/pwa-icons/icon-192.png', contentType: 'image/png' }));
const page = await context.newPage();
const errors = [];
page.on('pageerror', e => errors.push(e.message));
const nav = key => '[data-hs-swap-nav="' + key + '"]';
const rows = page.locator('#hs-matchups tbody tr');
const painted = () => waitForPaint(page, '[data-hs-swap="matchups"]');
const cd = await context.newCDPSession(page);
const RATE = Number(process.env.HS_PERF_CPU || 4);
const throttle = rate => cd.send('Emulation.setCPUThrottlingRate', { rate });
const snapshot = async name => {
    await page.locator('#hs-matchups').evaluate(el => el.scrollIntoView());
    await page.waitForTimeout(300);
    await page.screenshot({path: out + name + '.png'});
};
async function swap(selector) {
    await page.locator(selector).first().evaluate(clickForSwap, 6000);
    assert.equal(await page.evaluate(() => window.marker), 1);
}
const list = name => page.locator('#hs-matchups .hs-bar select[name="' + name + '"]');
// A list of the panel leads where a link with its choice would. Marks match the ones of a clicked link.
async function choose(name, value) {
    await list(name).evaluate((select, value) => new Promise((resolve, reject) => {
        const timer = setTimeout(() => reject(new Error('Missing hs-soft-nav:end after a choice')), 6000);
        new PerformanceObserver((entries, observer) => {
            if (!entries.getEntriesByName('hs-soft-nav:end').length) return;
            observer.disconnect();
            clearTimeout(timer);
            resolve();
        }).observe({ type: 'mark' });
        performance.mark('swap:start');
        select.value = value;
        select.dispatchEvent(new Event('change', { bubbles: true }));
    }), value);
    assert.equal(new URL(page.url()).searchParams.get(name) ?? '', value);
    assert.equal(await page.evaluate(() => window.marker), 1);
}
async function observeFrames() {
    assert(await page.evaluate(() => PerformanceObserver.supportedEntryTypes.includes('long-animation-frame')));
    await page.evaluate(() => {
        window.framesSeen = [];
        new PerformanceObserver(list => {
            for (const f of list.getEntries()) {
                const scripts = f.scripts.filter(s => /\/(?:hs-soft-nav\/soft-nav|hs-matchups\/matchups)\.js/.test(s.sourceURL));
                framesSeen.push({
                    start: f.startTime, end: f.startTime + f.duration, blocking: f.blockingDuration,
                    script: scripts.reduce((sum, s) => sum + s.duration, 0),
                    forced: scripts.reduce((sum, s) => sum + s.forcedStyleAndLayoutDuration, 0),
                    jobs: scripts.map(s => s.sourceFunctionName),
                    sources: f.scripts.map(s => [s.sourceURL.split('/').pop(), s.duration, s.forcedStyleAndLayoutDuration]),
                    render: f.renderStart, layout: f.styleAndLayoutStart,
                });
            }
        }).observe({ type: 'long-animation-frame' });
    });
}

async function readFrames(prefix) {
    await painted();
    const { start, end, frames } = await page.evaluate(key => {
        const start = performance.getEntriesByName(key === 'hover' ? 'hover:start' : 'swap:start').at(-1).startTime;
        const end = performance.getEntriesByName(key + ':end').at(-1).startTime;
        return { start, end, frames: framesSeen };
    }, prefix);
    return interactionFrames(frames, start).map(f => ({...f, delta: f.start - start, elapsed: end - start}));
}

async function hoverSweep(control = false) {
    await page.locator('.mu-wide').evaluate(box => box.scrollIntoView({block: 'start'}));
    await page.mouse.move(0, 0);
    await painted();
    const points = await rows.evaluateAll(trs => Array.from({length: 10}, (_, i) => {
        const rect = trs[i % 5].cells[i + 1].getBoundingClientRect();
        return [rect.x + rect.width / 2, rect.y + rect.height / 2];
    }));
    await page.evaluate(slow => {
        if (slow) window.slowHighlight = true;
        performance.mark('hover:start');
    }, control);
    for (const [x, y] of points) {
        await page.mouse.move(x, y);
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
    }
    await page.evaluate(() => performance.mark('hover:end'));
    assert.equal(await rows.nth(4).locator('td:hover').count(), 1);
    assert(await rows.nth(4).evaluate(tr => tr.classList.contains('mu-lit')));
    assert.equal(await page.locator('#hs-matchups col:nth-child(11).mu-lit').count(), 1);
    return readFrames('hover');
}

async function performanceGate() {
    // Delay the real highlight callback for one load, retaining the served script's source URL.
    await page.route(base + '/wp-content/mu-plugins/hs-matchups/matchups.js*', async route => {
        const response = await route.fetch();
        const body = (await response.text()).replace('pending = requestAnimationFrame(() => {', `$&
            if (window.slowHighlight) {
                window.slowHighlight = false;
                const end = performance.now() + 120;
                while (performance.now() < end) { /* deliberate */ }
            }`);
        await route.fulfill({response, body});
    }, {times: 1});
    await page.goto(url);
    await throttle(RATE);
    await observeFrames();
    const control = await hoverSweep(true);
    assert(control.some(f => f.blocking > 10 && f.script > 50 &&
        f.sources.some(([source, duration]) => source.startsWith('matchups.js') && duration > 50)),
        'LoAF must attribute the delayed highlight to matchups.js');
    console.log('Control', control);
    // Warm the format change once in the disposable control document. Each measured
    // navigation below still starts with a fresh document and an empty soft-nav cache.
    await page.mouse.move(0, 0);
    await page.evaluate(() => { window.marker = 1; });
    await swap(nav('format') + ' a:not([aria-current])');
    await painted();
    await frameBudget(async index => {
        await throttle(1);
        await page.mouse.move(0, 0);
        await page.goto(url);
        await page.evaluate(() => { window.marker = 1; });
        await throttle(RATE);
        await painted();
        await observeFrames();
        await swap(nav('rank') + ' a:not([aria-current])'); // Warm up the shared navigator.
        await painted();
        const results = [];
        for (const key of ['rank', 'group', 'rank', 'format', 'group', 'row_group', 'format', 'rank', 'hover']) {
            if (key === 'group') await choose(key, await list(key).inputValue() === '2' ? '' : '2');
            else if (key === 'row_group') await choose(key, '2');
            else if (key !== 'hover') await swap(nav(key) + ' a:not([aria-current])');
            const frames = key === 'hover' ? await hoverSweep() : await readFrames('hs-soft-nav');
            const count = await rows.count();
            assert.equal(count, 20);
            if (key === 'row_group') {
                assert.equal(await list('group').inputValue() + await list('row_group').inputValue(), '22');
                assert.equal(await rows.first().locator('a').textContent(), 'Контроль Воин 2');
                assert.equal(await page.locator('thead a').first().textContent(), 'Агро Охотник на демонов');
            }
            for (const frame of frames.filter(f => f.blocking > 10)) {
                console.log('Over budget', index, key, JSON.stringify(frame));
            }
            results.push({key, url: page.url(), rows: count, frames});
            console.log(key, count, 'rows, max script/forced/blocking (ms)', ...['script', 'forced', 'blocking'].map(metric => Math.max(0, ...frames.map(f => f[metric])).toFixed(1)));
        }
        await throttle(1);
        writeFileSync(out + (index === 1 ? 'frames.json' : 'frames-' + index + '.json'), JSON.stringify({control, results}, null, 2));
        const frames = results.flatMap(result => result.frames);
        return Object.fromEntries(['script', 'forced', 'blocking'].map(metric =>
            [metric, Math.max(0, ...frames.map(frame => frame[metric]))]));
    }, { script: 50, forced: 15, blocking: 10 }, 11, { stopOnMajority: true });
}

async function checkContrast() {
    const minimum = await page.evaluate(() => {
        const numbers = value => value.match(/[\d.]+/g).map(Number);
        const luminance = rgb => rgb.slice(0, 3).reduce((sum, channel, i) => {
            const v = channel / 255;
            return sum + [0.2126, 0.7152, 0.0722][i] * (v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4);
        }, 0);
        const paper = numbers(getComputedStyle(document.querySelector('#hs-matchups tbody th')).backgroundColor);
        return Math.min(...Array.from({ length: 7 }, (_, i) => {
            const style = getComputedStyle(document.querySelector('td.mu-t' + i));
            const bg = numbers(style.backgroundColor);
            const opacity = bg[3] ?? 1;
            const a = luminance(numbers(style.color));
            const b = luminance(paper.map((channel, k) => channel * (1 - opacity) + bg[k] * opacity));
            return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
        }));
    });
    console.log('Minimum contrast', minimum);
    assert(minimum >= 4.5);
}

async function checkServerView() {
    const response = await context.request.get(page.url());
    assert.equal(response.status(), 200);
    const [live, server] = await page.evaluate(html => {
        const view = root => Array.from(root.querySelectorAll('h1, #hs-matchups :is(a, small, td, li > span:not(.hs-swap-bar))'),
            el => [el.textContent, el.getAttribute('class'), el.getAttribute('href'), el.getAttribute('aria-current'),
                el.querySelector('.hs-arch-thumb img')?.getAttribute('src')]);
        return [view(document), view(new DOMParser().parseFromString(html, 'text/html'))];
    }, await response.text());
    live.forEach((part, i) => assert.deepEqual(part, server[i], 'Part ' + i + ' at ' + page.url()));
    assert.equal(live.length, server.length);
}

async function checkInterruptedSwaps() {
    const hrefs = await page.locator(nav('class') + ' a').evaluateAll(links => links.map(link => link.href));
    const [druid, hunter] = ['druid', 'hunter'].map(value => hrefs.find(href => href.includes('class=' + value)));
    const link = target => page.locator(nav('class') + ' a[href="' + target + '"]');
    const initial = await page.evaluate(() => history.length);
    // Hold each response until the second click. No dependency on host speed or the prefetch timer.
    const first = Promise.withResolvers();
    await page.route(druid, async route => { await first.promise; await route.continue(); }, {times: 1});
    await link(druid).dblclick();
    first.resolve();
    await page.waitForURL(druid);
    await checkServerView();
    assert.equal(await page.evaluate(() => history.length), initial + 1);

    const pending = Promise.withResolvers();
    await page.route(hunter, async route => { await pending.promise; await route.continue(); }, {times: 1});
    const aborted = page.waitForEvent('requestfailed', request => request.url() === hunter);
    // Native focus would prefetch before the click. Start this request directly from the click handler.
    await link(hunter).evaluate(target => target.click());
    await page.waitForSelector('[data-hs-swap="matchups"][aria-busy="true"]');
    await link(druid).click();
    pending.resolve();
    await aborted;
    assert.equal(page.url(), druid);
    assert.equal(await page.evaluate(() => history.length), initial + 1);
    assert.equal(await page.locator('.hs-swap[aria-busy], .hs-swap.is-loading').count(), 0);
    await checkServerView();
    assert.equal(hrefs[0], url);
    await swap(nav('class') + ' a');
    await checkServerView();
}

async function checkUpdates() {
    const format = await page.locator(nav('format')).elementHandle();
    const mage = await rows.first().locator('.hs-arch-thumb').elementHandle();
    await swap(nav('rank') + ' a:not([aria-current])');
    for (const key of ['format', 'rank', 'class']) {
        const active = page.locator(nav(key) + ' a[aria-current]');
        assert.equal(await page.locator(nav(key) + ' .hs-swap-bar:visible').count(), 0);
        assert(await active.evaluate(link => {
            const style = getComputedStyle(link);
            return style.backgroundColor !== 'rgba(0, 0, 0, 0)' && style.transitionDuration === '0s';
        }), 'The selected link paints its own highlight immediately');
    }
    assert(await format.evaluate(el => el.isConnected), 'Rank keeps the format switch in place');
    assert(await mage.evaluate(el => el.isConnected), 'Rank keeps the same archetype portrait');
    assert.equal(await rows.first().locator('small').textContent(), '18,0% · 53,0%');
    assert.match(await page.locator(nav('format') + ' [aria-current]').getAttribute('href'), /rank=diamond/);
    const opponent = await page.locator('thead a').first().elementHandle();
    const label = await page.locator('thead .mu-sr').first().elementHandle();
    await choose('group', '2');
    assert(await mage.evaluate(el => el.isConnected), 'Other opponents keep the portrait of the row');
    assert(await opponent.evaluate(el => el.isConnected), 'Keep the link when the opponent and portrait change');
    assert(await label.evaluate(el => el.isConnected), 'Keep the accessible label when popularity changes');
    assert.equal(await page.locator('thead a').first().textContent(), 'Агро Охотник на демонов');
    await checkServerView();
    await choose('group', '4');
    await choose('row_group', '2');
    assert.equal(await list('group').locator('option:checked').textContent(), 'Соперники 31–34 из 34');
    assert.equal(await list('row_group').locator('option:checked').textContent(), 'Ваш архетип 21–34 из 34');
    assert.equal(await rows.count(), 14);
    assert.equal(await rows.first().locator('td').count(), 4);
    await checkServerView();
    await swap(nav('format') + ' a:not([aria-current])');
    await checkServerView();
    await choose('group', '2');
    assert.equal(page.url(), url + 'wild/?group=2', 'A list keeps the format chosen before it');
    await checkServerView();
    await swap(nav('format') + ' a:not([aria-current])');
    await checkServerView();
}

// The whole window lies on the page: no inner scroll, the opponents stay in view while the page scrolls.
async function checkHeader() {
    for (const width of [1440, 1100, 1024]) {
        await page.setViewportSize({width, height: 900});
        const state = await page.evaluate(async () => {
            const table = document.querySelector('#hs-matchups table');
            const heads = [...table.tHead.rows[0].cells].slice(1);
            const box = (th, part) => th.querySelector(part).getBoundingClientRect();
            const even = values => Math.max(...values) - Math.min(...values) < 1;
            const names = new Set(heads.map(th => th.querySelector('a').getBoundingClientRect().height));
            const level = {
                names: names.size > 1,
                portraits: even(heads.map(th => box(th, '.hs-arch-thumb').top)),
                shares: even(heads.map(th => box(th, 'small').bottom)),
                clear: heads.every(th => box(th, 'a').bottom <= box(th, 'small').top + 1),
                fits: heads.every(th => th.scrollWidth <= th.clientWidth + 1),
            };
            let inner = table.parentElement;
            while (inner !== document.body && !/auto|scroll|hidden/.test(getComputedStyle(inner).overflowY)) inner = inner.parentElement;
            table.rows[10].scrollIntoView({block: 'start', behavior: 'instant'});
            await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
            const top = heads[0].getBoundingClientRect().top;
            scrollTo(0, 0);
            return {...level, inner: inner === document.body, top};
        });
        assert.deepEqual(state, {names: true, portraits: true, shares: true, clear: true, fits: true, inner: true, top: 0}, 'Column headings at ' + width);
    }
    await page.setViewportSize({width: 1440, height: 900});
}

// The search and the class narrow the archetypes of the reader, never the opponents.
async function checkOwnDeck() {
    const opponents = await page.locator('thead a').allTextContents();
    const search = page.locator('#hs-matchups .hs-bar input[type="search"]');
    await choose('row_group', '2');
    await search.fill('жрец');
    const answered = page.waitForURL(target => target.searchParams.get('q') === 'жрец');
    await search.press('Enter');
    await answered;
    assert.equal(new URL(page.url()).searchParams.get('row_group'), null, 'A search starts from its first rows');
    await page.waitForFunction(() => [...document.querySelectorAll('#hs-matchups tbody th a')].every(a => a.textContent.includes('Жрец')));
    assert(await rows.count() > 0);
    assert.deepEqual(await page.locator('thead a').allTextContents(), opponents);
    await checkServerView();
    await swap(nav('class') + ' a[href*="class=mage"]');
    assert.match(await page.locator('.mu-empty').textContent(), /Архетип не найден/);
    await swap('.mu-empty a');
    assert.equal(page.url(), url);
    assert.equal(await rows.count(), 20);
    assert.equal(await search.inputValue(), '');
}

async function functional() {
    assert.equal(await page.locator('h1').count(), 1);
    assert(await page.locator('.hs-hdr a[href="' + url + '"]').count() > 0);
    assert.equal(await page.locator('#hs-matchups a[href*="format="]').count(), 0);
    await checkUpdates();
    await checkInterruptedSwaps();
    await checkOwnDeck();
    // One fixture archetype has no class: the only place where a crest without a picture is right.
    for (const part of ['thead', 'tbody']) {
        const portraits = page.locator(part + ' .hs-arch-thumb');
        assert.equal(await portraits.count(), part === 'thead' ? 10 : 20);
        assert.equal(await page.locator(part + ' .hs-arch-thumb--crest').count(), 1);
        assert.equal(await page.locator(part + ' .hs-arch-thumb picture img').count(), part === 'thead' ? 9 : 19);
    }
    assert.equal(await page.locator('#hs-matchups small[aria-label]').count(), 0);
    assert.equal(await page.locator('#hs-matchups thead th').nth(1).locator('small').textContent(), 'Популярность 18,0%');
    assert.equal(await rows.first().locator('small').textContent(), '18,0% · 51,0%');
    assert.equal(await page.locator('.mu-own small').textContent(), 'Популярность 18,0% · Винрейт 51,0%');
    assert.equal(await page.locator('.mu-mobile ol').getAttribute('aria-label'), 'Винрейт по матчапам, 59 соперников');
    assert.equal(await rows.first().locator('a').textContent(), 'Фрост Маг');
    assert.equal(await rows.first().locator('a').getAttribute('href'), '/archetypes/frost-mage/');
    assert(await rows.first().locator('th').evaluate(async th => {
        const portrait = th.querySelector('.hs-arch-thumb');
        await portrait.querySelector('img').decode();
        const range = document.createRange();
        range.selectNode(th.querySelector('a').lastChild);
        return portrait.querySelector('img').naturalWidth > 0 && portrait.getBoundingClientRect().right <= range.getBoundingClientRect().left;
    }), 'The portrait must not cover the name');
    await checkContrast();
    const cell = rows.first().locator('td').nth(1);
    await cell.hover();
    await page.waitForSelector('col.mu-lit', {state:'attached'});
    assert(await rows.first().evaluate(row => row.classList.contains('mu-lit')));
    await cell.click();
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowRight');
    await page.waitForSelector('#hs-matchups thead th:nth-child(4).mu-lit');
    assert(await rows.nth(1).locator('td').nth(2).evaluate(td => td === document.activeElement));
    await checkHeader();
    for (const width of [1440, 1100, 1024, 1023, 768, 720, 600, 390, 350, 320]) {
        await page.setViewportSize({width, height: 900});
        assert.equal(await page.locator('.mu-wide').isVisible(), width >= 1024);
        assert.equal(await page.locator('.mu-mobile').isVisible(), width < 1024);
        assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'overflow at ' + width);
    }
    await choose('deck', 'shadow-priest');
    await page.waitForSelector('.mu-own a[href="/archetypes/shadow-priest/"]');
    assert.equal(await page.locator('.mu-mobile li').count(), 59);
    await checkServerView();
    await page.goBack();
    await page.waitForSelector('.mu-own a[href="/archetypes/frost-mage/"]');
    await checkServerView();
    assert.equal(await page.evaluate(() => window.marker), 1);
    await page.evaluate(() => localStorage.setItem('hs-color-scheme', 'dark'));
    await page.reload();
    await page.waitForSelector('html[data-hs-theme="dark"]');
    await snapshot('mobile-dark');
    await page.setViewportSize({width: 1440, height: 900});
    await snapshot('desktop-dark');
    await checkContrast();
    const plain = await browser.newContext({javaScriptEnabled: false, isMobile: true, hasTouch: true, viewport: {width: 390, height: 844}});
    await plain.route('**/*', local);
    const noJS = await plain.newPage();
    await noJS.goto(url, {waitUntil:'domcontentloaded'});
    await noJS.locator(nav('rank') + ' a').nth(1).click();
    assert.match(noJS.url(), /rank=diamond/);
    assert.equal(await noJS.locator('.mu-own small').textContent(), 'Популярность 18,0% · Винрейт 53,0%');
    await noJS.locator('#hs-matchups select[name="deck"]').selectOption('quest-rogue');
    await noJS.locator('#hs-matchups noscript button').tap();
    await noJS.waitForURL(target => target.searchParams.get('deck') === 'quest-rogue' &&
        target.searchParams.get('rank') === 'diamond', { waitUntil: 'domcontentloaded' });
    assert.equal(await noJS.locator('.mu-own a').textContent(), 'Квест Разбойник');
    await plain.close();
}

try {
    for (const [file, path] of [['standard', ''], ['wild', 'wild/'], ['filtered', '?rank=diamond']]) {
        const response = await context.request.get(url + path);
        assert.equal(response.status(), 200);
        const html = await response.text();
        writeFileSync(out + file + '.html', html);
        assert(!html.includes('hearthpulse.net'));
        assert(!html.includes('https://hs-manacost.ru/wp-content/'));
    }
    const filtered = await context.request.get(url + '?period=day&min_games=1000');
    const markup = (await filtered.text()).split('<main id="hs-matchups">')[1].split('</main>')[0];
    assert.equal((markup.match(/scope="row"/g) || []).length, 20);
    assert.doesNotMatch(markup, /min_games|period|Минимум игр|Игры архетипа|6 000/);
    assert.equal((await context.request.get(url + 'extra/', {maxRedirects: 0})).status(), 404);
    await page.goto(url);
    await page.evaluate(() => { window.marker = 1; });
    await snapshot('desktop');
    assert.equal(await rows.count(), 20);
    await functional();
    await page.goto(url);
    await page.waitForTimeout(500);
    await page.screenshot({path: out + 'header.png'});
    await page.evaluate(() => { window.marker = 1; });
    await performanceGate();
    assert.deepEqual(errors, []);
} finally {
    await browser.close();
}
