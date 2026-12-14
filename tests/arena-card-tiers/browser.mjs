// Arena card tier list in a real browser: routes, SEO tags, class switch, filters, search, sorting,
// shared links, card preview and lightbox, keyboard, no-script form, dark theme and widths.
import { chromium } from 'playwright';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/arena-card-tiers/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const path = '/arena/card-tier-list/';
const out = '.artifacts/arena-card-tiers';
const shots = `${out}/screenshots`;
mkdirSync(shots, { recursive: true });
const report = { errors: [], checks: [], notes: [], art: 0, api: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
const overflow = page => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
// A 256×59 grey PNG stands in for every card image (the tile shape), so the test never
// depends on the art host and no box changes shape when its image arrives.
const TILE = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAQAAAAA7CAYAAACUuFS8AAAAo0lEQVR42u3UMQEAMAjEwFI1798guGDhTkKGVJJ+wElfAjAAwAAAAwAMADAAwAAAAwAMADAAwAAAAwAMADAAwAAAAwAMADAAwAAAAwAMADAAwAAAAwAMADAAwAAAAwAMADAAwAAAAwAMADAAwAAAAwAMAAwAMADAAAADAAwAMADAAAADAAwAMADAAAADAAwAMADAAAADAAwAMADAAAADAAwAWDV61AHtHtAldAAAAABJRU5ErkJggg==', 'base64');
const stubArt = async context => {
	await context.route(/^https:\/\/art\.hearthstonejson\.com\//, route => {
		report.art += 1;
		return route.fulfill({ status: 200, contentType: 'image/png', body: TILE });
	});
	await context.route(/^https:\/\/api\.kolodahearthstone\.com\//, route => { report.api.push(route.request().url()); return route.abort(); });
};

check(fixture.stats.cards === 264 && fixture.stats.changed === true && fixture.stats.error === '', 'Hourly job stored the cards through the real client');
check(JSON.stringify(fixture.requests) === JSON.stringify(['https://api.kolodahearthstone.com/demo/view/hsreplay_arena_cards_advanced']), 'One request, to the view only');
check(fixture.stats.unknown === 0, 'Every card of the view has a known class');
check(fixture.counts.mage === 80 && fixture.counts.neutral === 60 && fixture.counts.warrior === 80 && fixture.counts.all > 0, 'Card counts of the pages: class, its dual-class and neutral cards');
const MAGE = fixture.counts.mage;

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
await stubArt(context);
await context.addInitScript(() => {
	window.__ctlShift = 0;
	new PerformanceObserver(list => {
		for (const entry of list.getEntries()) {
			if (!entry.hadRecentInput && entry.sources.some(source => source.node && source.node.closest && source.node.closest('#hs-arena-card-tiers'))) {
				window.__ctlShift += entry.value;
			}
		}
	}).observe({ type: 'layout-shift', buffered: true });
});
const page = await context.newPage();
page.on('pageerror', e => report.errors.push(e.message));
const rows = page.locator('[data-rows] tr:not([hidden])');
const count = () => page.locator('[data-count]').textContent();
const enhanced = () => page.waitForFunction(() => document.getElementById('hs-arena-card-tiers').classList.contains('is-enhanced'));

// ---------- Overview ----------
let response = await page.goto(`${base}${path}`);
check(response.status() === 200, 'Overview answers 200');
check((await page.title()).startsWith('Тир-лист карт Арены Hearthstone: лучшие карты'), 'Overview title');
check(await page.locator('h1').count() === 1 && (await page.locator('h1').textContent()).trim() === 'Тир-лист карт Арены Hearthstone', 'One page heading');
const bodyClass = await page.locator('body').getAttribute('class');
check(!bodyClass.includes('error404') && bodyClass.includes('hs-arena-card-tiers-page'), 'Body class of the page, not a 404');
const robots = await page.locator('meta[name="robots"]').getAttribute('content').catch(() => '');
check(!String(robots).includes('noindex'), 'Overview with cards is indexable');
check(await page.locator('link[rel="preconnect"][href="https://art.hearthstonejson.com"]').count() >= 1, 'Early connection to the card art host');
check(await page.locator('link[rel="preload"][as="image"][fetchpriority="high"]').count() === 1, 'The heading art is preloaded');
check(await page.locator('header.td-header-wrap, .td-header-template-wrap, #td-outer-wrap header, .td-header-desktop-wrap').count() + await page.locator('footer, .td-footer-wrap, .td-footer-template-wrap').count() > 0, 'Theme header and footer around the page');
check(await rows.count() === fixture.counts.all, 'Overview lists the best tiers');
check(await page.locator('[data-rows] tr').evaluateAll(items => items.every(item => ['S', 'A'].includes(item.dataset.t))), 'Only tiers S and A on the overview');
check(await page.locator('.hs-ctl-class').count() === 12, 'Class overview: eleven classes and neutral cards');
const switcher = page.locator('.hs-ctl-switch a');
check(await switcher.count() === 13 && await page.locator('.hs-ctl-switch a[aria-current="page"]').getAttribute('href') === path, 'Switcher: thirteen links, the overview current');
await enhanced();
check(await page.evaluate(() => window.__ctlShift) < 0.01, 'No layout shift in the page block while it loads');
writeFileSync(`${out}/overview.html`, await page.content());
await page.screenshot({ path: `${shots}/overview-1440.png`, fullPage: false });

// ---------- Class switch ----------
await page.locator('.hs-ctl-switch a[href="/arena/card-tier-list/mage/"]').click();
await page.waitForURL(`${base}${path}mage/`);
await enhanced();
check((await page.locator('h1').textContent()).trim() === 'Тир-лист карт Мага на Арене', 'Class page heading');
check((await page.title()).startsWith('Тир-лист карт Мага на Арене'), 'Class page title');
check(await rows.count() === MAGE && (await count()).trim() === `Показано: ${MAGE} из ${MAGE}`, 'Class and neutral cards of the class');
const dual = page.locator('[data-rows] tr', { has: page.locator('a[href$="/END_022.png"]') });
check(await dual.count() === 1 && await dual.locator('.hs-ctl-crest').count() === 2 && await dual.getAttribute('data-k') === 'c', 'Dual-class card: on its class page with both crests, as a class card');
check(await page.locator('.hs-ctl-switch a[aria-current="page"]').getAttribute('href') === `${path}mage/`, 'Switcher marks the class');
check(await page.locator('.hs-ctl-band__crumbs [aria-current="page"]').textContent() === 'Маг', 'Crumbs end with the class');
writeFileSync(`${out}/mage.html`, await page.content());
await page.screenshot({ path: `${shots}/mage-1440.png`, fullPage: false });

// ---------- Filters ----------
await page.locator('select[name="rarity"]').selectOption('epic');
await page.waitForFunction(() => new URL(location.href).searchParams.get('rarity') === 'epic');
const epic = await rows.evaluateAll(items => items.map(item => item.dataset.r));
check(epic.length > 0 && epic.every(rarity => rarity === 'epic'), 'Rarity filter keeps epic cards only');
check((await count()).includes(`Показано: ${epic.length} из ${MAGE}`), 'Count follows the filter');
await page.locator('select[name="rarity"]').selectOption('');
await page.locator('fieldset[data-field="cost"] label', { hasText: '7+' }).click();
const costs = await rows.evaluateAll(items => items.map(item => Number(item.dataset.c)));
check(costs.length > 0 && costs.every(cost => cost >= 7), 'Mana 7+ keeps the expensive cards');
await page.locator('fieldset[data-field="cost"] label', { hasText: 'Все' }).click();
await page.locator('fieldset[data-field="cards"] label', { hasText: 'Классовые' }).click();
const kinds = await rows.evaluateAll(items => items.map(item => item.dataset.k));
check(kinds.length === MAGE - fixture.counts.neutral && kinds.every(kind => kind === 'c'), 'Class cards only');
await page.locator('fieldset[data-field="cards"] label', { hasText: 'Все' }).click();
await page.locator('fieldset[data-field="tier"] label', { hasText: 'B' }).click();
check(await rows.evaluateAll(items => items.length > 0 && items.every(item => item.dataset.t === 'B')), 'Tier filter');
await page.locator('fieldset[data-field="tier"] label', { hasText: 'Все' }).click();
const firstName = (await page.locator('[data-rows] tr:not([hidden]) .hs-ctl-tile > span').first().evaluate(span => span.firstChild.textContent)).trim();
const fragment = firstName.slice(0, 6).toUpperCase().replace(/Е/g, 'Ё');
await page.locator('input[name="q"]').fill(fragment);
await page.waitForFunction(text => new URL(location.href).searchParams.get('q') === text, fragment);
const found = await rows.evaluateAll(items => items.map(item => item.querySelector('.hs-ctl-tile > span').firstChild.textContent.toLowerCase().replace(/ё/g, 'е')));
check(found.length > 0 && found.every(name => name.includes(firstName.slice(0, 6).toLowerCase().replace(/ё/g, 'е'))), 'Search ignores case and «ё»: ' + fragment);
await page.locator('input[name="q"]').fill('нет такой карты');
await page.waitForFunction(() => !document.querySelector('[data-empty]').hidden);
check(await rows.count() === 0 && await page.locator('[data-empty]').isVisible(), 'Empty result says so, with a reset link');
await page.locator('[data-empty] [data-reset]').click();
check(await rows.count() === MAGE && new URL(page.url()).search === '', 'Reset clears filters and the address');

// ---------- Sorting ----------
await page.locator('thead [data-sort="pick"]').click();
await page.waitForFunction(() => new URL(location.href).searchParams.get('sort') === 'pick');
const parse = text => Number(text.replace(/[\s %]/g, '').replace(',', '.'));
const picks = (await rows.evaluateAll(items => items.map(item => item.cells[3].textContent))).map(parse).filter(Number.isFinite);
check(picks.length > 40 && picks.every((value, index) => index === 0 || picks[index - 1] >= value), 'Sorted by pick rate, highest first');
check(await page.locator('thead th[aria-sort="descending"] [data-sort="pick"]').count() === 1 && await page.locator('select[name="sort"]').inputValue() === 'pick', 'Sort shown on the column and in the select');
await page.locator('thead [data-sort="pick"]').click();
const ascending = (await rows.evaluateAll(items => items.map(item => item.cells[3].textContent))).map(parse).filter(Number.isFinite);
check(ascending.every((value, index) => index === 0 || ascending[index - 1] <= value) && new URL(page.url()).searchParams.get('order') === 'asc', 'A second click reverses the order');
await page.locator('thead [data-sort="name"]').click();
const names = await rows.evaluateAll(items => items.map(item => item.querySelector('.hs-ctl-tile > span').firstChild.textContent.trim()));
check(names.every((name, index) => index === 0 || names[index - 1].localeCompare(name, 'ru') <= 0), 'Sorted by name');

// A shared filtered address opens filtered from the server and is not indexed.
await page.goto(`${base}${path}mage/?rarity=common&sort=wr&order=asc`);
await enhanced();
const shared = await page.evaluate(() => [...document.querySelectorAll('[data-rows] tr')].filter(row => !row.hidden).map(row => row.dataset.r));
check(shared.length > 0 && shared.every(rarity => rarity === 'common') && await page.locator('select[name="rarity"]').inputValue() === 'common', 'Shared filtered link restores the filter');
const filteredRobots = await page.locator('meta[name="robots"]').getAttribute('content').catch(() => '');
check(String(filteredRobots).includes('noindex') && String(filteredRobots).includes('follow'), 'Filtered address is noindex, follow: ' + filteredRobots);
await page.goto(`${base}${path}mage/`);
await enhanced();

// ---------- Keyboard ----------
await page.locator('body').press('/');
check(await page.evaluate(() => document.activeElement && document.activeElement.name === 'q'), 'Slash focuses the search');
await page.locator('fieldset[data-field="tier"] input[value=""]').focus();
await page.keyboard.press('ArrowRight');
const tierChosen = await page.locator('fieldset[data-field="tier"] input:checked').inputValue();
check(tierChosen === 'S' && await rows.evaluateAll(items => items.every(item => item.dataset.t === 'S')), 'Tier chosen with the arrow keys');
check(await page.evaluate(() => getComputedStyle(document.activeElement.nextElementSibling).outlineStyle) === 'solid', 'Visible focus on the segment');
await page.keyboard.press('ArrowLeft');
await page.locator('thead [data-sort="wr"]').focus();
check(await page.evaluate(() => getComputedStyle(document.activeElement).outlineStyle) === 'solid', 'Visible focus on a column header');

// ---------- Preview and lightbox ----------
const tile = page.locator('[data-rows] tr:not([hidden]) .hs-ctl-tile').first();
await tile.hover();
const preview = page.locator('.hs-ctl-preview');
await preview.waitFor({ state: 'visible' });
check(/^https:\/\/art\.hearthstonejson\.com\/v1\/render\/latest\/ruRU\/256x\/[A-Za-z0-9_]+\.png$/.test(await preview.locator('img').getAttribute('src')), 'Hover shows the rendered card');
await page.keyboard.press('Escape');
check(!(await preview.isVisible()), 'Escape hides the preview');
await tile.click();
const lightbox = page.locator('dialog.hs-lightbox[open]');
await lightbox.waitFor();
check(true, 'A click opens the card full size in the site lightbox');
await page.keyboard.press('Escape');
await lightbox.waitFor({ state: 'detached' }).catch(() => lightbox.waitFor({ state: 'hidden' }));

// ---------- Widths ----------
for (const [route, name] of [[path, 'overview'], [`${path}mage/`, 'mage']]) {
	await page.goto(`${base}${route}`);
	await enhanced();
	for (const width of [320, 390, 768, 1024, 1440]) {
		await page.setViewportSize({ width, height: 900 });
		check(await overflow(page) <= 0, `No horizontal page scroll on ${name} at ${width}px`);
		const first = await page.locator('[data-rows] tr').first().evaluate(row => {
			const tier = row.cells[0].getBoundingClientRect();
			const card = row.cells[1].getBoundingClientRect();
			const wr = row.cells[2].getBoundingClientRect();
			return { tier: tier.width > 0, card: card.right <= document.documentElement.clientWidth, wr: wr.left < document.documentElement.clientWidth };
		});
		check(first.tier && first.card && first.wr, `Tier, card and deck win rate visible without scrolling on ${name} at ${width}px`);
		if (name === 'mage' && [390, 1440].includes(width) || name === 'overview' && width === 390) {
			await page.screenshot({ path: `${shots}/${name}-${width}.png`, fullPage: false });
		}
	}
	await page.setViewportSize({ width: 1440, height: 1000 });
}
// The figures scroll inside the table at 390px; tier and card stay pinned.
await page.setViewportSize({ width: 390, height: 900 });
const pinned = await page.evaluate(() => {
	const scroll = document.querySelector('.hs-ctl-scroll');
	const card = document.querySelector('[data-rows] tr th');
	const before = card.getBoundingClientRect().left;
	scroll.scrollLeft = 300;
	const after = card.getBoundingClientRect().left;
	scroll.scrollLeft = 0;
	return { scrolls: scroll.scrollWidth > scroll.clientWidth, before, after };
});
check(pinned.scrolls && Math.abs(pinned.before - pinned.after) < 1, 'Figures scroll inside the table, the card column stays');
await page.setViewportSize({ width: 1440, height: 1000 });

// ---------- Dark theme ----------
await page.evaluate(() => { try { localStorage.setItem('hs-color-scheme', 'dark'); } catch { /* private mode */ } });
for (const [route, name] of [[`${path}mage/`, 'mage'], [path, 'overview']]) {
	await page.goto(`${base}${route}`);
	await enhanced();
	const dark = await page.evaluate(() => ({
		theme: document.documentElement.dataset.hsTheme || '',
		cell: getComputedStyle(document.querySelector('[data-rows] td')).backgroundColor,
		ink: getComputedStyle(document.querySelector('[data-rows] td:nth-child(4)')).color,
		filters: getComputedStyle(document.querySelector('.hs-ctl-filters')).backgroundColor,
	}));
	check(dark.theme === 'dark', 'Dark theme applied from the saved choice');
	check(!/rgb\(2[3-5]\d, 2[3-5]\d, 2[3-5]\d\)/.test(dark.cell) && !/rgb\(2[3-5]\d, 2[3-5]\d, 2[3-5]\d\)/.test(dark.filters), `Dark theme keeps the table and filters dark on ${name}: ${JSON.stringify(dark)}`);
	check(/rgb\((2[0-5]\d|1[5-9]\d), /.test(dark.ink), 'Light figures in the dark theme: ' + dark.ink);
	await page.screenshot({ path: `${shots}/${name}-dark-1440.png`, fullPage: false });
	await page.setViewportSize({ width: 390, height: 900 });
	await page.screenshot({ path: `${shots}/${name}-dark-390.png`, fullPage: false });
	await page.setViewportSize({ width: 1440, height: 1000 });
}
await page.evaluate(() => { try { localStorage.removeItem('hs-color-scheme'); } catch { /* private mode */ } });

// ---------- Without JavaScript ----------
const plain = await browser.newContext({ viewport: { width: 1440, height: 1000 }, javaScriptEnabled: false });
await stubArt(plain);
const plainPage = await plain.newPage();
await plainPage.goto(`${base}${path}mage/`);
check(await plainPage.locator('.hs-ctl-apply').isVisible() && await plainPage.locator('[data-rows] tr').count() === MAGE, 'Without JavaScript: the whole table and a submit button');
await plainPage.locator('fieldset[data-field="tier"] label', { hasText: 'A' }).click();
await plainPage.locator('.hs-ctl-apply').click();
await plainPage.waitForURL(/tier=A/);
check(await plainPage.locator('[data-rows] tr:not([hidden])').evaluateAll(items => items.length > 0 && items.every(item => item.dataset.t === 'A')), 'Without JavaScript the form filters on the server');
await plainPage.locator('thead [data-sort="games"]').click();
await plainPage.waitForURL(/sort=games/);
const games = (await plainPage.locator('[data-rows] tr').evaluateAll(items => items.map(item => item.cells[9].textContent))).map(parse).filter(Number.isFinite);
check(games.every((value, index) => index === 0 || games[index - 1] >= value), 'Without JavaScript the headers sort on the server');
await plain.close();

// ---------- Routes ----------
const redirect = await context.request.get(`${base}/arena/card-tier-list/mage?rarity=epic`, { maxRedirects: 0 });
check(redirect.status() === 301 && redirect.headers().location.endsWith('/arena/card-tier-list/mage/?rarity=epic'), 'Path without the slash redirects with its filters');
response = await page.goto(`${base}/arena/card-tier-list/pirate/`);
check(response.status() === 404 && await page.locator('#hs-arena-card-tiers').count() === 0, 'Unknown class is a 404');
response = await page.goto(`${base}/?hs_arena_card_tiers=all`);
check(await page.locator('#hs-arena-card-tiers').count() === 0, 'A query parameter cannot open the page elsewhere');
for (const key of ['death-knight', 'demon-hunter', 'druid', 'hunter', 'paladin', 'priest', 'rogue', 'shaman', 'warlock', 'warrior', 'neutral']) {
	const answer = await context.request.get(`${base}${path}${key}/`);
	const html = await answer.text();
	check(answer.status() === 200 && (html.match(/<h1/g) || []).length === 1, `Class page ${key} answers with one heading`);
}

check(report.api.length === 0, 'The browser never calls the Data API');
check(report.art > 0, 'Card art requested from the art host');
check(report.errors.length === 0, 'No page errors: ' + report.errors.join('; '));
writeFileSync(`${out}/report.json`, JSON.stringify(report, null, 2));
await browser.close();
console.log(`arena-card-tiers browser: ${report.checks.length} checks passed`);
