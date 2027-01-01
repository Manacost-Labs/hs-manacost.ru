// The list of legendary groups in portions: links without JavaScript, «Показать ещё» in place, filters over
// every group, level rows. The fixture stores 53 groups (portions-setup.php).
import { columns, unevenRows } from '../support/even-rows.mjs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { headValue } from '../support/page-head.mjs';
import { readFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/arena-legendaries/portions.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const path = '/arena/legendary-groups/';
const shots = '.artifacts/arena-legendaries/screenshots';
mkdirSync(shots, { recursive: true });
let passed = 0;
const check = (ok, name) => { assert.ok(ok, name); passed++; };
const same = (actual, expected, name) => { assert.deepEqual(actual, expected, name); passed++; };
const PIXEL = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');
const stubArt = context => context.route(/^https:\/\/(?:art\.hearthstonejson\.com|api\.hs-manacost\.ru\/v1\/renders)\//, route => route.fulfill({ status: 200, contentType: 'image/png', body: PIXEL }));
const errors = [];
const names = page => page.locator('.hs-alg-grid .hs-alg-group__name').allTextContents();
const next = page => page.locator('.hs-alg-more__btn');
const shown = page => page.locator('[data-shown]');
const ready = page => page.waitForFunction(() => document.getElementById('hs-arena-legendaries').classList.contains('is-enhanced'));

const browser = await launchFixtureBrowser({ headless: true });

// Without JavaScript the links lead through every group, a portion at an address of its own.
const plain = await browser.newContext({ viewport: { width: 1440, height: 1000 }, javaScriptEnabled: false });
await stubArt(plain);
const plainPage = await plain.newPage();
await plainPage.goto(`${base}${path}`);
const walked = [];
for (const [number, size] of [[1, 24], [2, 24], [3, 5]]) {
	check(plainPage.url() === `${base}${path}${number > 1 ? `?page=${number}` : ''}`, `Portion ${number} has its own address: ${plainPage.url()}`);
	const own = await names(plainPage);
	check(own.length === size, `Portion ${number} shows ${size} groups without JavaScript: ${own.length}`);
	walked.push(...own);
	const canonical = await headValue(plainPage, 'link[rel="canonical"]', 'href');
	check(!canonical || canonical === plainPage.url(), `Portion ${number} is canonical for itself: ${canonical}`);
	check(!String(await headValue(plainPage, 'meta[name="robots"]')).includes('noindex'), `Portion ${number} is open for search engines`);
	check(number === 1 || (await plainPage.title()).includes(`страница ${number}`), `Portion ${number} has its own title`);
	check(await plainPage.locator('.hs-alg-more [aria-current="page"]').textContent() === String(number), `Portion ${number} is the current number`);
	if (number < 3) {
		await next(plainPage).click();
		await plainPage.waitForURL(`**${path}?page=${number + 1}`);
	}
}
same(walked, fixture.names, 'The links show every group exactly once, in order');
check(await next(plainPage).count() === 0, 'The last portion has no further link');
await plainPage.locator('.hs-alg-more a', { hasText: '1' }).click();
await plainPage.waitForURL(`${base}${path}`);
check((await names(plainPage))[0] === fixture.names[0], 'The numbers lead back to the first portion');
await plainPage.goto(`${base}${path}?page=99`);
same(await names(plainPage), fixture.names.slice(0, 24), 'A portion the list does not have shows the first one');
await plain.close();

// With JavaScript the next portion appears in place.
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, reducedMotion: 'reduce' });
await stubArt(context);
const page = await context.newPage();
page.on('pageerror', error => errors.push(error.message));
await page.goto(`${base}${path}`);
await ready(page);
await page.evaluate(() => { window.sameDocument = true; });
check(await page.evaluate(() => document.images.length < 24 * 5 + 40), 'Waiting groups are no images of the page yet');
await next(page).click();
same(await names(page), fixture.names.slice(0, 48), '«Показать ещё» adds the next portion below the first');
check(await page.evaluate(() => window.sameDocument === true && location.search === ''), 'without loading a page');
check(await page.evaluate(() => document.activeElement === document.querySelectorAll('.hs-alg-group__card')[24]), 'The keyboard goes on from the first new group');
check(await shown(page).textContent() === 'Показано 48 из 53' && !await page.locator('[data-pages]').isVisible(), 'The page says how many groups it shows');
check(await next(page).getAttribute('href') === `${path}?page=3`, 'The link follows: a new tab opens the portion after the shown ones');
await page.locator('.hs-alg-group').nth(30).scrollIntoViewIfNeeded();
await page.waitForFunction(() => [...document.querySelectorAll('.hs-alg-group')][30].querySelector('.hs-alg-group__card img').naturalWidth > 0);
await page.locator('.hs-alg-group').nth(30).locator('.hs-alg-group__card').click();
await page.locator('dialog.hs-lightbox[open]').waitFor();
check(true, 'A card of an added group opens in the lightbox');
await page.keyboard.press('Escape');
await page.waitForFunction(() => !document.querySelector('dialog.hs-lightbox[open]'));
await next(page).click();
check((await names(page)).length === 53 && !await next(page).isVisible() && !await shown(page).isVisible(), 'With the whole list shown there is nothing more to press');

// Filters, search and sorting work over every group, not only the ones on the page.
await page.goto(`${base}${path}`);
await ready(page);
await page.locator('input[data-query]').fill('последняя находка');
await page.waitForFunction(() => document.querySelectorAll('.hs-alg-group').length === 1);
same(await names(page), [fixture.names[52]], 'Search finds a group of the last portion');
check(!await next(page).isVisible() && !await page.locator('[data-pages]').isVisible(), 'One found group needs no portions');
await page.locator('[data-clear]').click();
await page.waitForFunction(() => document.querySelectorAll('.hs-alg-group').length === 24);
check(await page.locator('[data-pages]').isVisible(), 'The numbers return with the whole list');
await page.locator('.hs-alg-class[data-class="paladin"]').click();
same(await names(page), fixture.paladin.slice(0, 24), 'A class filter takes the groups of every portion');
check(fixture.paladin.slice(0, 24).some(name => fixture.names.indexOf(name) >= 24), 'some of them from further portions');
await page.locator('.hs-alg-class--all').click();
await page.locator('select[data-sort]').selectOption('winrate');
same(await names(page), [...fixture.names].reverse().slice(0, 24), 'Sorting puts the best win rate of the whole list first');
await next(page).click();
same(await names(page), [...fixture.names].reverse().slice(0, 48), '«Показать ещё» goes on in the chosen order');
check(new URL(await next(page).getAttribute('href'), base).hash === '#sort=winrate', 'and its address keeps the choice');

// A portion opened by its address: more groups go below it, a filter starts from the top of the list.
await page.goto(`${base}${path}?page=2`);
await ready(page);
same(await names(page), fixture.names.slice(24, 48), 'The address opens its portion');
check(await shown(page).textContent() === 'Показаны 25–48 из 53' && await page.locator('.hs-alg-grid').evaluate(list => list.start) === 25, 'and says which groups these are');
await next(page).click();
same(await names(page), fixture.names.slice(24, 53), '«Показать ещё» goes on from there');
await page.locator('[data-order="asc"]').click();
same(await names(page), [...fixture.names].reverse().slice(0, 24), 'Sorting starts from the top of the whole list');
check(await page.evaluate(() => location.search + location.hash) === '#order=asc', 'and the number of the portion leaves the address');
await page.goto('about:blank');
await page.goto(`${base}${path}?page=3#q=${encodeURIComponent('группа 1')}`);
await page.waitForFunction(() => document.querySelector('.hs-alg-grid').children.length !== 5);
check((await names(page)).includes('Группа 1') && await page.evaluate(() => location.search) === '', 'A shared filter works on the address of any portion');

// Rows are level whatever the names and the number of cards.
await page.goto(`${base}${path}`);
await ready(page);
for (const [width, count] of [[320, 1], [390, 1], [768, 2], [1024, 3], [1440, 3]]) {
	await page.setViewportSize({ width, height: 900 });
	check(await columns(page, '.hs-alg-grid') === count, `${count} groups to a row at ${width}px`);
	const rows = await unevenRows(page, '.hs-alg-group', { name: '.hs-alg-group__name', card: '.hs-alg-group__card', cards: '.hs-alg-group__panel', winrate: '[data-metric="winrate"]', pick: '[data-metric="pick"]' });
	check((count === 1 || rows.compared >= 40) && rows.uneven.length === 0, `Rows are level at ${width}px (${rows.compared} compared): ${rows.uneven.slice(0, 3).join('; ')}`);
	check(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth), `No horizontal scroll at ${width}px`);
	check(await page.locator('.hs-alg-group').first().evaluate(group => [...group.querySelectorAll('.hs-alg-stat > *')].every(node => node.scrollWidth <= node.clientWidth + 1 && node.getBoundingClientRect().right <= group.getBoundingClientRect().right - 7)), `Both figures fit into the group at ${width}px`);
	check(await page.locator('.hs-alg-group__name').evaluateAll(all => all.every(name => name.scrollWidth <= name.clientWidth)), `No name is cut at ${width}px`);
	const targets = await page.locator('.hs-alg-more :is(a, span)').evaluateAll(all => all.map(node => node.getBoundingClientRect()).filter(box => box.width).every(box => box.width >= 44 && box.height >= 44));
	check(targets, `Links to the portions are easy to press at ${width}px`);
	const small = await page.locator('.hs-alg-class, [data-order], select[data-sort]').evaluateAll(all => all.map(node => [node.textContent.trim().slice(0, 12) || node.getAttribute('aria-label'), node.getBoundingClientRect()]).filter(([, box]) => box.width < 44 || box.height < 44).map(([name, box]) => `${name} ${box.width}x${box.height}`));
	same(small, [], `Classes and the order are easy to press at ${width}px`);
	await page.locator('.hs-alg-more').scrollIntoViewIfNeeded();
	await page.screenshot({ path: `${shots}/portions-${width}.png` });
}

// A card that arrives while its group is off the page loses its placeholder too: nobody tells the page about it.
const slow = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
let arrive;
const late = new Promise(resolve => { arrive = resolve; });
await slow.route(/^https:\/\/(?:art\.hearthstonejson\.com|api\.hs-manacost\.ru\/v1\/renders)\//, async route => { await late; await route.fulfill({ status: 200, contentType: 'image/png', body: PIXEL }); });
const slowPage = await slow.newPage();
await slowPage.goto(`${base}${path}`, { waitUntil: 'domcontentloaded' });
await ready(slowPage);
await slowPage.evaluate(() => { window.before = [...document.querySelectorAll('.hs-alg-group__card img')].filter(image => image.loading !== 'lazy'); });
await slowPage.locator('input[data-query]').fill('последняя находка');
await slowPage.waitForFunction(() => document.querySelectorAll('.hs-alg-group').length === 1);
check(await slowPage.evaluate(() => before.length > 0 && before.every(image => !image.isConnected && image.dataset.hsSkeleton === 'card')), 'The first cards are on their way and off the page');
arrive();
await slowPage.waitForFunction(() => before.every(image => image.complete && image.naturalWidth));
await slowPage.locator('[data-clear]').click();
await slowPage.waitForFunction(() => before.every(image => image.isConnected));
check(await slowPage.evaluate(() => before.every(image => !image.hasAttribute('data-hs-skeleton'))), 'Back on the page they show the card, not the placeholder');
await slow.close();

// A page cached before the portions gets the new script: its filters keep the whole list.
await page.route(`${base}${path}`, async route => {
	const response = await route.fetch();
	await route.fulfill({ response, body: (await response.text()).replace(/ data-portion="\d+"/, '') });
});
await page.goto('about:blank');
await page.goto(`${base}${path}`);
await ready(page);
await page.locator('[data-order="asc"]').click();
check((await names(page)).length === 53, 'A page without the size of a portion shows every group after sorting');
assert.deepEqual(errors, [], 'No page errors');
await browser.close();
console.log(`arena-legendaries portions: ${passed} checks passed`);
