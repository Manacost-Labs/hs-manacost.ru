import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const port = readFileSync('.artifacts/integration/runtime.env', 'utf8').match(/^WP_TEST_PORT=(\d+)$/m)[1];
const base = 'http://127.0.0.1:' + port;
const browser = await launchFixtureBrowser();
try {
    for (const width of [320, 390, 768, 1024, 1440]) {
        const page = await browser.newPage({ viewport: { width, height: 900 }, hasTouch: width < 768 });
        await page.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
        await page.route('https://api.kolodahearthstone.com/uploads/*.png', route =>
            route.fulfill({ path: 'public/pwa-icons/icon-192.png', contentType: 'image/png' }));
        if (width === 390) await page.addInitScript(() => localStorage.setItem('hs-color-scheme', 'dark'));
        const fit = async () => assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), page.url() + ' at ' + width);
        await page.goto(base + '/cosmetics/');
        await fit();
        const main = page.getByRole('main');
        await main.getByRole('searchbox').fill('джай');
        await main.getByRole('searchbox').press('Enter');
        await page.waitForURL(/\?q=/);
        await main.getByRole('link', {name:/Джайна/}).waitFor();
        assert.equal(await main.getByRole('link', {name:/Медив/}).count(), 0);
        await main.getByRole('link', {name:/Джайна/}).click();
        await main.getByRole('button', {name:'Приветствие'}).waitFor();
        await main.locator('img[alt="Джайна"]').click();
        await page.locator('.hs-lightbox__close').waitFor();
        await page.keyboard.press('Escape');
        await fit();
        await main.getByRole('link', {name:'Монеты',exact:true}).click();
        await main.getByText('Карты, которые дают монетку').click();
        await main.getByText('Торговец').waitFor();
        await fit();
        await main.getByRole('link', {name:'Питомцы',exact:true}).click();
        await main.getByRole('link', {name:/Вариант 1/}).click();
        await main.getByRole('link', {name:/Вариант 2/}).waitFor();
        await fit();
        await page.close();
    }
} finally {
    await browser.close();
}
