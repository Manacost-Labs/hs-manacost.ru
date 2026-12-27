import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const port = readFileSync('.artifacts/integration/runtime.env', 'utf8').match(/^WP_TEST_PORT=(\d+)$/m)[1];
const base = 'http://127.0.0.1:' + port;
const url = base + '/fun-decks/';
const browser = await launchFixtureBrowser();
try {
    const page = await browser.newPage({ hasTouch: true, serviceWorkers: 'block' });
    page.setDefaultTimeout(5000);
    const errors = [];
    await page.context().grantPermissions(['clipboard-read', 'clipboard-write'], { origin: base });
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    const fits = async () => assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), page.url());
    const main = page.locator('#hs-fun-decks');
    for (const width of [320, 390, 600, 768, 1024, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        await page.goto(url);
        await fits();
        await main.getByRole('button', {name: /Скопировать код/}).first().click();
        await page.waitForFunction(async () => await navigator.clipboard.readText() === 'AAECAQQBBgAA');
        const list = main.getByRole('button', { name: 'Список', exact: true });
        await list.click();
        assert.equal(await list.getAttribute('aria-pressed'), 'true');
        await main.locator('[data-hs-decks-embed].hs-view-list').waitFor();
        await main.locator('[data-hs-mode="wild"]').tap();
        await main.locator('.deck-list-title').filter({ hasText: /^Тест Wild$/ }).first().waitFor();
        await fits();
        await main.getByRole('link', {name:'Маг',exact:true}).press('Enter');
        await page.waitForURL(link => link.searchParams.get('hero') === 'mage');
        await main.locator('[data-hs-decks-embed].hs-view-list').waitFor();
        await main.locator('[data-hs-arch-view="deckview"]').click();
        await main.locator('[data-hs-decks-embed].hs-view-deckview').waitFor();
        await page.goBack();
        await page.waitForURL(link => !link.searchParams.has('hero'));
    }
    assert.deepEqual(errors, []);
} finally {
    await browser.close();
}
