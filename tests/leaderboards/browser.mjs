import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const port = readFileSync('.artifacts/integration/runtime.env', 'utf8').match(/^WP_TEST_PORT=(\d+)$/m)[1];
const base = 'http://127.0.0.1:' + port;
const browser = await launchFixtureBrowser();
try {
    const page = await browser.newPage({ serviceWorkers: 'block' });
    await page.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    await page.goto(base + '/leaderboards/');
    const main = page.locator('#hs-leaderboards');
    await main.getByRole('link', {name:'Alpha', exact:true}).waitFor();
    const initialSearch = main.getByRole('searchbox');
    await initialSearch.focus();
    assert.equal(await initialSearch.inputValue(), '', 'Default placeholder must not auto-fill search input on focus');
    const players = main.getByRole('navigation', {name:'Игроки', exact:true});
    const streamers = players.getByRole('link', {name:'Стримеры'});
    assert.equal(await streamers.getAttribute('href'), '/streamers/');
    for (const width of [320,390,767,768,1018,1019,1024,1140,1141,1440]) {
        await page.setViewportSize({width,height:900});
        const heights = await main.locator('form :is(input:not([type=hidden]),select,button)').evaluateAll(elements => elements.map(el => el.offsetHeight));
        assert(Math.max(...heights) - Math.min(...heights) <= 1, 'Uneven field heights ' + heights);
        assert(await main.evaluate(el => el.scrollWidth <= el.clientWidth + 1), 'Overflow at ' + width);
    }
    await main.getByRole('link', {name:'Alpha', exact:true}).press('Enter');
    await main.getByRole('heading', {name:'Alpha · EU'}).waitFor();
    await main.getByText('Стандарт · сезон 158 · место 1').click();
    await main.getByText('2026-12-27 · №1').waitFor();
    await main.getByRole('img', {name:'Динамика места'}).waitFor();
    await main.getByRole('button', {name:'Запомнить ник'}).click();
    const nick = main.getByRole('searchbox');
    await nick.focus();
    await nick.fill('');
    await main.getByRole('combobox').focus();
    await nick.focus();
    assert.equal(await nick.inputValue(), '', 'Cleared nickname should not reappear on focus');
    await main.getByRole('button', {name:'Забыть ник'}).click();
    await main.getByRole('link', {name:'К таблице', exact:true}).click();
    await page.waitForURL(url => !url.searchParams.has('player'));
    await main.getByRole('combobox', {name:'Сезон'}).selectOption('157');
    await main.getByRole('button', {name:'Показать'}).click();
    await main.getByRole('link', {name:'EarlyBird'}).waitFor();
    assert.equal(new URL(page.url()).search, '?season=157', 'Form submit omits empty and default params');
    assert.equal(await main.locator('th:has-text("За сутки")').count(), 0, 'Finalized archive omits daily change column');
    await main.getByRole('link', {name:'Азия', exact:true}).click();
    await main.getByText('Для этого режима и региона пока нет данных.').waitFor();
    await page.waitForURL(url => url.searchParams.get('region') === 'AP');
    await page.goBack();
    await main.getByRole('link', {name:'EarlyBird'}).waitFor();
    await streamers.click();
    const directory = page.locator('#hs-streamers');
    await directory.waitFor({ timeout: 5000 });
    const back = directory.getByRole('navigation', { name:'Игроки', exact:true }).getByRole('link', { name:'Таблица лидеров' });
    await back.press('Enter', { timeout: 5000 });
    await main.getByRole('link', { name:'Alpha', exact:true }).waitFor();
} finally {
    await browser.close();
}
