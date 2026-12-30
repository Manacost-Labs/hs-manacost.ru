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
    await main.getByRole('heading', {name:'Европа', exact:true}).waitFor();
    for (const width of [320,390,767,768,1018,1019,1024,1140,1141,1440]) {
        await page.setViewportSize({width,height:900});
        const heights = await main.locator('form :is(input:not([type=hidden]),select)').evaluateAll(elements => elements.map(el => el.offsetHeight));
        assert(Math.max(...heights) - Math.min(...heights) <= 1 && Math.min(...heights) >= 44, 'Uneven field heights ' + heights);
        assert(await main.evaluate(el => el.scrollWidth <= el.clientWidth + 1), 'Overflow at ' + width);
    }
    await main.getByRole('link', {name:'Alpha', exact:true}).press('Enter');
    await page.getByRole('heading', {name:'Alpha', level:1, exact:true}).waitFor();
    // Charts are open at once, the main numbers stand in the masthead.
    const chart = main.locator('.lb-daily');
    await chart.getByRole('img', {name:/^Декабрь 2026: с №5 до №1/}).waitFor();
    await page.locator('div[data-lb-facts]').getByText('№1').first().waitFor();
    const plot = chart.locator('[data-lb-panel]:not([hidden]) .lb-plot__box');
    await plot.hover({position:{x:3, y:100}});
    assert.match(await plot.locator('.lb-plot__tip').innerText(), /^26 .+ · №5$/, 'The nearest day answers the pointer');
    await chart.getByRole('button', {name:'Ноябрь 2026'}).click();
    await chart.getByRole('img', {name:/^Ноябрь 2026: с №9 до №4/}).waitFor();
    assert(!await chart.getByRole('img', {name:/^Декабрь 2026/}).isVisible(), 'One season at a time');
    await main.locator('.lb-near').getByRole('link', {name:'Bravo'}).waitFor();
    for (const width of [320,390,767,768,1018,1019,1140,1440]) {
        await page.setViewportSize({width,height:900});
        assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'Player page overflows at ' + width);
        const size = await plot.boundingBox();
        assert(size.width > 220 && size.height >= 200, 'The chart is too small at ' + width);
        // From a laptop up the months share the line of the heading without touching it or the row above.
        const boxes = await chart.evaluate(el => ['h2', '.lb-strip', '.lb-plot'].map(name => el.querySelector(name === '.lb-plot' ? '[data-lb-panel]:not([hidden]) .lb-plot' : name).getBoundingClientRect().toJSON()));
        const [title, months, drawing] = boxes;
        assert(months.bottom <= drawing.top && (width < 1020 ? months.top >= title.bottom : months.left > title.right), 'Months cover the chart or the heading at ' + width);
    }
    assert.equal(await main.locator('.lb-player button:not(.lb-decks *), .hs-bar button.lb-remember').evaluateAll(items => items.filter(item => item.offsetHeight < 44).length), 0, 'Small touch targets, the shared deck feed aside');
    await main.getByRole('button', {name:'Запомнить ник'}).click();
    const nick = main.getByRole('searchbox');
    await nick.focus();
    await nick.fill('');
    await main.getByRole('link', {name:'К таблице', exact:true}).focus();
    await nick.focus();
    assert.equal(await nick.inputValue(), '', 'Cleared nickname should not reappear on focus');
    await main.getByRole('button', {name:'Забыть ник'}).click();
    await page.evaluate(() => scrollTo(0, 400));
    await main.getByRole('link', {name:'К таблице', exact:true}).click();
    await page.waitForURL(url => !url.searchParams.has('player'));
    assert.equal(await page.evaluate(() => scrollY), 0, 'The table opens from the top');
    await main.getByRole('combobox', {name:'Сезон'}).selectOption('157');
    await main.getByRole('link', {name:'EarlyBird'}).waitFor();
    assert.equal(new URL(page.url()).search, '?region=EU&season=157', 'Form submit omits empty and default params');
    assert.equal(await main.locator('.lb-delta').count(), 0, 'Finalized archive omits daily change');
    await main.getByRole('link', {name:'Азия', exact:true}).click();
    await main.getByText('Для этого режима и региона пока нет данных.').waitFor();
    await page.waitForURL(url => url.searchParams.get('region') === 'AP');
    await page.goBack();
    await main.getByRole('link', {name:'EarlyBird'}).waitFor();
    await main.getByRole('link', {name:'Все регионы', exact:true}).press('Enter');
    await page.waitForURL(base + '/leaderboards/');
    await main.getByRole('searchbox').fill('Alpha');
    await main.getByRole('searchbox').press('Enter');
    await page.waitForURL(url => url.searchParams.get('q') === 'Alpha' && !url.searchParams.has('region'));
    await main.getByRole('heading', {name:'Европа', exact:true}).waitFor();
    await main.getByRole('link', {name:'Alpha', exact:true}).waitFor();
    for (const width of [320,390,768,1440]) {
        await page.setViewportSize({width,height:900});
        assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'Search results overflow at ' + width);
    }
    await main.getByRole('link', {name:'Европа', exact:true}).click();
    await page.waitForURL(url => url.searchParams.get('q') === 'Alpha' && url.searchParams.get('region') === 'EU');
    // Opened directly, a table has two text fields: Enter must work in both.
    for (const [field, value, param] of [['searchbox', 'Alpha', 'q'], ['spinbutton', '2', 'rank']]) {
        await page.goto(base + '/leaderboards/?region=EU');
        await main.getByRole(field).fill(value);
        await main.getByRole(field).press('Enter');
        await page.waitForURL(url => url.searchParams.get(param) === value);
    }
    // Long regional boards must not scroll the page down on load.
    await page.setViewportSize({width:1440,height:300});
    await page.goto(base + '/leaderboards/');
    await main.getByRole('link', {name:'Alpha', exact:true}).waitFor();
    assert.equal(await page.evaluate(() => new Promise(done => setTimeout(() => done(scrollY), 200))), 0, 'The overview opens at the top');
    // The table, the decks of the leaders, the player and the deck lead to each other.
    const deckLink = name => main.getByRole('link', {name});
    await page.setViewportSize({width:1440,height:900});
    await page.goto(base + '/leaderboards/?region=EU');
    // A deck link of any length leaves the daily change in its column.
    const gap = await main.locator('.lb-deck').first().evaluate(link => {
        const label = link.querySelector('span'), text = label.textContent;
        label.textContent = 'К';
        const room = link.parentElement.getBoundingClientRect().right - link.nextElementSibling.getBoundingClientRect().right;
        label.textContent = text;
        return room;
    });
    assert(gap <= 8, 'The daily change has left its column: ' + gap);
    await deckLink(/^Колода Альфы\s*, последняя колода игрока Alpha$/).click();
    await page.waitForURL(url => url.searchParams.get('player') === 'Alpha' && url.hash === '#lb-decks');
    await main.getByRole('heading', {name:'Колоды игрока'}).waitFor();
    await page.goto(base + '/leaderboards/');
    await deckLink(/^Колоды\s+игрока Alpha$/).waitFor();
    await main.getByRole('link', {name:'Колоды лидеров', exact:true}).click();
    await page.waitForURL(base + '/leaderboards/?view=decks');
    for (const width of [320,390,767,768,1018,1019,1140,1440]) {
        await page.setViewportSize({width,height:900});
        assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'Decks of the leaders overflow at ' + width);
    }
    assert.equal(await main.getByRole('link', {name:'Колоды лидеров', exact:true}).getAttribute('aria-current'), 'page');
    await main.getByRole('link', {name:'Азия', exact:true}).click();
    await main.getByText('Свежих колод игроков из этой таблицы пока нет.').waitFor();
    assert.equal(new URL(page.url()).searchParams.get('view'), 'decks', 'A region keeps the decks open');
    await page.goto(base + '/leaderboards/?view=decks');
    await main.getByRole('link', {name:/^№1\s+Alpha$/}).filter({visible:true}).first().click();
    await page.getByRole('heading', {name:'Alpha', level:1, exact:true}).waitFor();
    await page.locator('#lb-decks a[href*="/alpha-ladder-deck/"]').filter({visible:true}).first().click();
    await page.locator('.deck-profile a').click();
    await page.waitForURL(url => url.pathname === '/leaderboards/' && url.searchParams.get('player') === 'Alpha');
} finally {
    await browser.close();
}
