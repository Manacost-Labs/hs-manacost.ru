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
        await main.getByRole('link', { name: 'Snow Ice', exact: true }).tap();
        await page.waitForURL(url + 'snow_ice/');
        await main.getByRole('link', { name: /Запись/ }).waitFor();
        await fits();
        if (width === 320) {
            await main.getByRole('button', { name: /Скопировать код/ }).click();
            await page.waitForFunction(async () => (await navigator.clipboard.readText()).startsWith('AAECAfHhBAqWggfDgweC'));
        }
        await main.getByRole('button', { name: 'Список', exact: true }).click();
        assert.equal(await main.getByRole('button', { name: 'Список', exact: true }).getAttribute('aria-pressed'), 'true');
        await fits();
        await main.getByRole('link', { name: 'Вольный', exact: true }).press('Enter');
        await main.getByText(/Ничего не найдено/).waitFor();
        await page.waitForURL(url + 'snow_ice/?format=wild');
        assert.equal(new URL(page.url()).searchParams.get('format'), 'wild');
        await page.goBack();
        await main.getByRole('link', { name: /Запись/ }).waitFor();
    }
    await page.goto(url + 'snow_ice/?format=wild');
    await main.getByRole('link', { name: 'Стандарт', exact: true }).click();
    await main.getByRole('button', { name: /Скопировать код/ }).waitFor();
    await page.goto(url);
    await main.getByRole('searchbox').fill('Missing');
    await main.getByRole('searchbox').press('Enter');
    await main.getByText(/Ничего не найдено/).waitFor();
    assert.deepEqual(errors, []);
} finally {
    await browser.close();
}
