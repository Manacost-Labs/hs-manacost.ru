import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const port = readFileSync('.artifacts/integration/runtime.env', 'utf8').match(/^WP_TEST_PORT=(\d+)$/m)[1];
const base = 'http://127.0.0.1:' + port;
const url = base + '/streamers/';
const browser = await launchFixtureBrowser();
try {
    const page = await browser.newPage({ hasTouch: true, serviceWorkers: 'block' });
    page.setDefaultTimeout(5000);
    const errors = [];
    await page.context().grantPermissions(['clipboard-read', 'clipboard-write'], { origin: base });
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    const fits = async () => assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), page.url());
    const main = page.locator('#hs-streamers');
    for (const width of [320, 390, 600, 768, 1024, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        await page.goto(url);
        await fits();
        await main.getByRole('link', { name: /^Snow Ice/ }).first().tap();
        await page.waitForURL(url + 'snow_ice/');
        const pictures = main.getByRole('button', { name: 'Картинки', exact: true });
        if (width === 320) assert.equal(await pictures.getAttribute('aria-pressed'), 'true', 'Pictures open first');
        else await pictures.click();
        await main.getByRole('link', { name: 'Запись', exact: true }).filter({ visible: true }).waitFor();
        await fits();
        assert.equal(await main.locator('[data-chart="rank"] svg polyline').count(), 1, 'Missing rank chart polyline');
        assert.equal(await main.locator('[data-chart="classes"] li').count(), 2, 'Missing class results');
        await main.locator('.hs-stream-socials').getByRole('link', { name: 'YouTube', exact: true }).waitFor();
        await main.locator('.hs-stream-socials').getByRole('link', { name: 'Telegram', exact: true }).waitFor();
        if (width === 320) {
            await main.locator('.deck-card').getByRole('button', { name: /код/i }).filter({ visible: true }).first().click();
            await page.waitForFunction(async () => (await navigator.clipboard.readText()).startsWith('AAECAfHhBAqWggfDgweC'));
        }
        await main.getByRole('button', { name: 'Список', exact: true }).click();
        assert.equal(await main.getByRole('button', { name: 'Список', exact: true }).getAttribute('aria-pressed'), 'true');
        await fits();
        await main.getByRole('link', { name: 'Вольный', exact: true }).press('Enter');
        await main.getByText(/Ничего не найдено/).waitFor();
        await page.waitForURL(url + 'snow_ice/?format=wild');
        assert.equal(new URL(page.url()).searchParams.get('format'), 'wild');
        assert.equal(await main.locator('[data-chart="rank"] svg polyline').count(), 0, 'Filtered empty chart must not render polyline');
        await page.goBack();
        await main.locator('[data-chart="rank"] svg polyline').waitFor();
        // The chosen view stays.
        await main.locator('[data-view="list"][aria-pressed="true"]').waitFor();
    }
    // Check dark theme and 200% zoom on mobile/desktop without horizontal overflow.
    await page.setViewportSize({ width: 390, height: 900 });
    await page.addInitScript(() => { localStorage.setItem('hs-color-scheme', 'dark'); });
    await page.goto(url + 'snow_ice/');
    await fits();
    await page.setViewportSize({ width: 720, height: 900 });
    await page.goto(url + 'sparse_player/');
    await main.getByRole('heading', { name: 'Канал', exact: true }).waitFor();
    assert.equal(await main.locator('svg polyline').count(), 0, 'Sparse profile must not draw fake polyline');
    // Foreign hosts are blocked here, as Twitch may be for a reader: the letter stays, not a broken picture.
    const avatar = page.locator('.hs-cat-head .hs-avatar');
    await avatar.locator('img.is-broken').waitFor({ state: 'attached' });
    assert.equal(await avatar.locator('img').evaluate(img => getComputedStyle(img).visibility), 'hidden');
    assert.equal((await avatar.textContent()).trim(), 'S');
    await fits();
    await page.goto(url + 'single_day_pro/');
    await main.locator('.hs-stream-day').getByText('#15').waitFor();
    assert.equal(await main.locator('svg polyline').count(), 0, 'Single-day profile must not draw fake polyline');
    await fits();
    await page.goto(url + 'snow_ice/?format=wild');
    await main.getByText(/Ничего не найдено/).waitFor();
    await main.getByRole('link', { name: 'Стандарт', exact: true }).click();
    await main.getByRole('button', { name: /Скопировать код|^Код$/ }).first().waitFor();
    await main.getByRole('link', { name: 'Сбросить', exact: true }).click();
    await page.waitForURL(url + 'snow_ice/');
    await page.goto(url);
    await main.getByRole('searchbox').fill('pocketbacon tv');
    await main.locator('.hs-stream-search__list a[href$="/streamers/pocketbacon_tv/"]').waitFor();
    await main.getByRole('searchbox').press('ArrowDown');
    await main.getByRole('searchbox').press('Enter');
    await page.waitForURL(url + 'pocketbacon_tv/');
    await page.locator('.hs-stream-facts').getByText('2 из 163').waitFor();
    // The numbers stand under the name, as far from the bottom as the text of any other head, and do not stretch it.
    const size = page.viewportSize();
    for (const [width, height, space] of [[1280, 224, 20], [768, 224, 20], [390, 176, 12]]) {
        await page.setViewportSize({ width, height: 900 });
        const [head, name, facts] = await Promise.all(['.hs-cat-head', '.hs-cat-head__title', '.hs-stream-facts'].map(part => page.locator(part).boundingBox()));
        assert.equal(Math.round(head.height), height, `Head height at ${width}`);
        assert(facts.y >= name.y + name.height, `Numbers under the name at ${width}`);
        assert.equal(Math.round(head.y + head.height - facts.y - facts.height), space, `Space under the numbers at ${width}`);
    }
    await page.setViewportSize(size);
    await fits();
    await page.goto(url);
    await main.getByRole('searchbox').fill('Missing');
    await main.getByText(/не найден в каталоге/).waitFor();
    await main.getByRole('searchbox').press('Enter');
    await main.getByText(/Ничего не найдено/).waitFor();
    // A cached page hides a finished broadcast everywhere, and counts the days again.
    await page.route(url, async route => {
        const response = await route.fetch();
        const html = (await response.text()).replace(/data-expires="\d+"/, 'data-expires="1"').replace(/<time datetime="[^"]+" title="[^"]+">[^<]+/g, `<time datetime="${new Date(Date.now() - 864e5).toISOString()}" title="x">сегодня`);
        await route.fulfill({ response, body: html });
    });
    await page.goto(url);
    await main.locator('.hs-stream-card').first().waitFor();
    assert(await main.locator('[data-stream-live]').count() > 1, 'The fixture needs a broadcast');
    assert.equal(await main.locator('[data-stream-live]:visible').count(), 0, 'Finished broadcast still shown');
    assert.equal(await main.locator('time').first().textContent(), 'вчера');
    assert.deepEqual(errors, []);
} finally {
    await browser.close();
}
