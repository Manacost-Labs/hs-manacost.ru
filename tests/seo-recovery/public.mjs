// Guest checks against a disposable local site populated with the three posts and the deck feed.
import { strict as assert } from 'node:assert';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { mkdirSync } from 'node:fs';

const port = Number(process.env.WP_TEST_PORT);
assert(Number.isInteger(port) && port > 1023 && port < 65536, 'Set WP_TEST_PORT to the disposable WordPress port.');
const origin = 'http://127.0.0.1:' + port;
const feed = '/hearthstone-top-decks/';
const pairs = [
    ['/top-kolody/', ''],
    ['/top-kolody-rycarya-smerti/', 'death-knight/'],
    ...Object.entries({
        'kolody-zhreca': 'zhrec', 'kolody-maga': 'mag', 'koloda-druida': 'druid',
        'kolody-razbojnika': 'razbojnik', 'kolody-voina': 'voin', 'kolody-oxotnika': 'oxotnik',
        'kolody-oxotnik-na-demonov': 'oxotnik-na-demonov', 'kolody-paladina': 'paladin',
        'kolody-shamana': 'shaman', 'kolody-chernoknizhnika': 'chernoknizhnik',
    }).map(([legacy, slug]) => ['/top-kolody/top-' + legacy + '/', slug + '/']),
];
const posts = [
    '/5-absolyutno-novyh-silnyh-strategij-polej-srazhenij/',
    '/luchshie-i-xudshie-geroi-polej-srazhenij/',
    '/10-strategij-iz-rannego-dostupa-15-go-sezona-polej-srazhenij/',
];
const browser = await launchFixtureBrowser({ executablePath: process.env.CHROMIUM || undefined });
const dir = '.artifacts/seo-recovery';
mkdirSync(dir, { recursive: true });
try {
    const context = await browser.newContext({ baseURL: origin, serviceWorkers: 'block' });
    context.setDefaultTimeout(7500);
    await context.route('**/*', route =>
        new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
    const html = await browser.newPage({ javaScriptEnabled: false });
    await html.route('**/*', route => route.abort());
    const get = path => context.request.get(path, { maxRedirects: 0 });
    for (const [old, suffix] of pairs) {
        const target = origin + feed + suffix;
        const redirect = await get(old);
        assert.equal(redirect.status(), 301, old);
        assert.equal(redirect.headers().location, target, old);
        const response = await get(target);
        assert.equal(response.status(), 200, target);
        await html.setContent(await response.text());
        assert.equal(await html.locator('.hs-decks-picks').count(), 0, target);
        assert.equal(await html.locator('.hs-decks-ad-card').count(), 0, target);
        assert.deepEqual(await html.locator('link[rel="canonical"]').evaluateAll(els => els.map(el => el.href)), [target]);
        assert.equal(await html.locator('h1').count(), 1, target);
        assert.match((await html.locator('h1').textContent()).trim(), /^Топ колоды (игроков Легенды|.+ в Легенде)$/);
        if (!suffix) {
            // The full-width banner with the only h1 is lifted out of the content, above the partner ad if any.
            assert.equal(await html.locator('.hs-decks-top h1').count(), 1, target);
            assert.ok(await html.evaluate(() => {
                const top = document.querySelector('.hs-decks-top');
                const after = document.querySelector('aside.site-partnership, .td-main-content-wrap');
                return Boolean(top && after && !after.contains(top)
                    && top.compareDocumentPosition(after) & Node.DOCUMENT_POSITION_FOLLOWING);
            }), target);
        }
        assert.equal(await html.locator('.hs-decks-class-nav').count(), 0, target);
        assert.equal(await html.locator('.hs-decks-class-header[data-class-headings]').count(), 1, target);
        assert.ok(await html.locator('#decks-grid [data-deck-id]').count(), target);
        assert.equal(await html.locator('script[src*="/mca/script.js"], script[src*="hs-manacost-seo-audit/events.js"]').count(), 0);
    }
    assert.equal((await get(feed + 'unknown-class/')).status(), 404);
    for (const url of [feed + '?hs_class=mag', '/deck_class/mag/', '/rejting-top-kolod/vse/']) {
        const response = await get(url);
        assert.equal(response.status(), 301);
        assert.equal(response.headers().location, origin + feed + (url.includes('mag') ? 'mag/' : ''));
    }
    const combined = await get(feed + '?hs_class=mag&hs_mode=standart');
    assert.equal(combined.status(), 200);
    await html.setContent(await combined.text());
    assert.equal(await html.locator('input[name=hs_class][value=mag][checked]').count(), 1);
    assert.equal(await html.locator('input[name=hs_mode][value=standart][checked]').count(), 1);
    assert.equal(await html.locator('.hs-decks-picks').count(), 0);
    for (const [value, heading] of [['zhrec', 'Топ колоды Жреца в Легенде'], ['', 'Топ колоды игроков Легенды']]) {
        await html.setContent(await (await get(feed + 'mag/?hs_class=' + value)).text());
        assert.equal((await html.locator('h1').textContent()).trim(), heading);
        assert.equal(await html.locator('.hs-decks-picks').count(), 0);
    }
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    for (const [index, path] of [feed, ...posts].entries()) {
        const response = await page.goto(path);
        assert.equal(response.status(), 200);
        assert.equal(await page.locator('h1').count(), 1, path);
        if (index) {
            const links = page.locator('.hs-season-note a');
            assert.equal(await page.locator('.hs-season-note').count(), 1);
            const tools = ['games', 'heroes'];
            if (index !== 2) tools.push('strategies');
            assert.deepEqual((await links.evaluateAll(els => els.map(el => el.href))).sort(),
                tools.map(tool => origin + '/battleground/' + tool + '/'));
            await links.first().focus();
            for (let i = 1; i < tools.length; i++) {
                await page.keyboard.press('Tab');
                assert.ok(await links.nth(i).evaluate(a => document.activeElement === a));
            }
        }
        for (const width of [320, 360, 390, 600, 768, 920, 1024, 1280, 1440]) {
            await page.setViewportSize({ width, height: 900 });
            await page.evaluate(() => document.fonts.ready);
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth), 0, path + width);
            if (!index) {
                // No theme 48px band between the full-width banner and the content.
                const gap = await page.evaluate(() => parseFloat(getComputedStyle(document.querySelector('body.hs-decks-feed .td-main-content-wrap')).paddingTop));
                assert.equal(gap, width < 768 ? 12 : 20, path + width + ' gap under the banner');
            }
            if ([390, 1440].includes(width)) {
                await page.screenshot({path: dir + '/' + index + '-' + width + '.png'});
            }
        }
    }
    await page.goto(feed);
    // Emulate the first-party POST without sending an analytics request to a server.
    let referer = '';
    await page.route('**/mca/event', async route => {
        referer = await route.request().headerValue('referer');
        await route.fulfill({ status: 202, body: '' });
    });
    await page.evaluate(async () => {
        const path = location.pathname;
        history.replaceState({}, '', path + '?hs_search=PRIVATE');
        await fetch('/mca/event', { method: 'POST', body: 'test' });
        history.replaceState({}, '', path);
    });
    assert.equal(referer, origin + '/');
    assert.equal(await page.locator('.hs-decks-picks').count(), 0);
    assert.equal(await page.locator('.hs-decks-ad-card').count(), 0);
    for (const [slug, name] of [['mag', 'Мага в Легенде'], ['zhrec', 'Жреца в Легенде'], ['', 'игроков Легенды']]) {
        await page.locator('input[name=hs_class][value="' + slug + '"]').evaluate(el => el.click());
        await page.waitForFunction(text => document.querySelector('h1')?.innerText.trim() === text,
            'Топ колоды ' + name);
        assert.equal(await page.locator('h1').count(), 1);
        assert.equal(new URL(page.url()).pathname, feed + (slug ? slug + '/' : ''));
        assert.equal(await page.locator('.hs-decks-picks').count(), 0);
    }
    await page.goto(feed + 'mag/');
    await page.goBack();
    assert.equal(await page.locator('h1').count(), 1);
    assert.deepEqual(errors, []);
    console.log('PASS 12 routes, 3 archive notices, keyboard, 9 widths, AJAX and back.');
} finally {
    await browser.close();
}
