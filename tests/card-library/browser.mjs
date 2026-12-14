// Card library in a real browser: modes, redirects, the old-attachment trap, SEO head, filters, search, table,
// card pages, Battlegrounds kinds, keyboard, widths 320–1440, dark theme. Saves page HTML for the port audit.
import { chromium } from 'playwright';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { deflateSync } from 'node:zlib';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/card-library/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const out = '.artifacts/card-library';
const shots = `${out}/screenshots`;
mkdirSync(shots, { recursive: true });
mkdirSync(`${out}/html`, { recursive: true });
const report = { errors: [], checks: [], html: {} };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
const overflow = page => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
const local = url => url.replace(/^https?:\/\/[^/]+/, '');

// Card art comes from two hosts; the test answers with flat PNGs of the real shapes (404×558 renders, 256×388
// Battlegrounds renders, 256×59 tiles), so lazy loading and aspect ratios behave like production without network.
const crcTable = Array.from({ length: 256 }, (_, n) => { let c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1; return c >>> 0; });
const crc32 = bytes => { let c = 0xffffffff; for (const b of bytes) c = crcTable[(c ^ b) & 255] ^ (c >>> 8); return (c ^ 0xffffffff) >>> 0; };
const chunk = (type, data) => {
	const head = Buffer.alloc(8); head.writeUInt32BE(data.length, 0); head.write(type, 4, 'ascii');
	const crc = Buffer.alloc(4); crc.writeUInt32BE(crc32(Buffer.concat([Buffer.from(type, 'ascii'), data])), 0);
	return Buffer.concat([head, data, crc]);
};
const png = (width, height) => {
	const ihdr = Buffer.alloc(13); ihdr.writeUInt32BE(width, 0); ihdr.writeUInt32BE(height, 4); ihdr[8] = 8; ihdr[9] = 2;
	const row = Buffer.alloc(1 + width * 3); for (let x = 0; x < width; x++) row.set([120, 96, 60], 1 + x * 3);
	return Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', ihdr), chunk('IDAT', deflateSync(Buffer.concat(Array(height).fill(row)))), chunk('IEND', Buffer.alloc(0))]);
};
const art = { card: png(404, 558), bg: png(256, 388), bg2: png(512, 776), tile: png(256, 59) };
let artRequests = 0;
const stubArt = async context => {
	await context.route(/^https:\/\/(api\.kolodahearthstone\.com\/uploads|art\.hearthstonejson\.com)\//, route => {
		artRequests++;
		const url = route.request().url();
		const body = url.includes('/tiles/') ? art.tile : url.includes('/bgs/') ? (url.includes('/512x/') ? art.bg2 : art.bg) : art.card;
		return route.fulfill({ status: 200, contentType: 'image/png', body });
	});
	// Nothing else leaves the test site: fonts, ads and counters are not ours.
	await context.route(url => !url.href.startsWith(base) && !/^https:\/\/(api\.kolodahearthstone\.com\/uploads|art\.hearthstonejson\.com)\//.test(url.href), route => route.abort());
};
const head = page => page.evaluate(() => ({
	marker: document.head.innerHTML.includes('<!-- IndexPilot fixture -->'),
	canonical: [...document.querySelectorAll('link[rel="canonical"]')].map(l => l.href),
	description: document.querySelector('meta[name="description"]')?.content || '',
	robots: [...document.querySelectorAll('meta[name="robots"]')].map(m => m.content).join(' '),
	ogTitle: [...document.querySelectorAll('meta[property="og:title"]')].map(m => m.content),
	ogUrl: [...document.querySelectorAll('meta[property="og:url"]')].map(m => m.content),
}));
const save = async (page, name) => {
	const file = `${out}/html/${name}.html`;
	writeFileSync(file, await page.content());
	report.html[name] = { file, url: page.url() };
};

check(fixture.cards >= 1000 && fixture.standard >= 300 && fixture.minions >= 20, 'The import stored a whole catalog');
const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
await stubArt(context);
const page = await context.newPage();
page.on('pageerror', e => report.errors.push(e.message));

// Standard landing.
let response = await page.goto(`${base}/library/`);
check(response.status() === 200, '/library/ answers 200');
check((await page.title()).startsWith('Все карты Hearthstone Стандарта'), 'Standard title: ' + await page.title());
let tags = await head(page);
check(tags.marker && tags.canonical.length === 1 && local(tags.canonical[0]) === '/library/', 'One canonical to the clean landing');
check(tags.description.length >= 70 && !tags.robots.includes('noindex'), 'Landing has a description and is indexable');
check(tags.ogTitle.length === 1 && tags.ogTitle[0].startsWith('Все карты') && tags.ogUrl.every(u => local(u) === '/library/'), 'Social tags describe the landing, once: ' + tags.ogTitle.join(' | '));
check(await page.locator('h1').count() === 1, 'One heading');
check(!(await page.locator('body').getAttribute('class')).includes('error404'), 'No 404 body class');
check(await page.locator('.hscl-modes [aria-current="page"]').textContent() === 'Стандарт', 'Standard mode is current');
check(await page.locator('.hscl-grid .hscl-card').count() === 48, '48 cards on a page');
check(await page.locator('.hscl-grid img').first().evaluate(img => img.complete && img.naturalWidth === 404 && img.getAttribute('fetchpriority') === 'high'), 'First art loads eagerly with priority');
check(await page.locator('.hscl-grid img').nth(10).getAttribute('loading') === 'lazy', 'Later art is lazy');
check(await page.evaluate(() => [...document.querySelectorAll('img')].every(img => !img.src.includes('/wp-json/') && !img.src.includes('image-proxy'))), 'Art never goes through the image proxy');
check(await page.locator('a[rel="next"]').count() > 0, 'Pagination links onwards');
const schema = await page.evaluate(() => [...document.querySelectorAll('script[type="application/ld+json"]')].map(s => s.textContent).join(''));
report.schema = schema.length;
const graph = JSON.parse(schema)['@graph'];
check(graph.some(n => n['@type'] === 'BreadcrumbList' && n.itemListElement.length === 2) && graph.some(n => n['@type'] === 'ItemList' && n.numberOfItems === 10 && n.itemListElement[0].url.includes('/library/')), 'Schema: breadcrumbs and the card list');
check(graph.some(n => String(n['@id']).endsWith('#webpage') && local(n.url) === '/library/' && n.breadcrumb), 'Schema: the web page is the library, not the home page');
await page.screenshot({ path: `${shots}/standard-desktop.png`, animations: 'disabled' });
check(await page.locator('.hscl-grid img').first().evaluate(img => /^https:\/\/api\.[^?]+\.png\?v=[0-9a-f]{10}$/.test(img.currentSrc || img.src)), 'Grid art carries a stable version key');
await save(page, 'library');

// Trap: /library/wild/ resolves to an old attachment in WordPress; the library answers instead.
response = await page.goto(`${base}/library/wild/`);
check(response.status() === 200 && page.url() === `${base}/library/wild/`, '/library/wild/ answers 200 despite the attachment');
check(await page.locator('.hscl-modes [aria-current="page"]').textContent() === 'Вольный', 'Wild mode is current');
check((await page.locator('h1').textContent()).includes('Вольного'), 'Wild heading');
await save(page, 'library-wild');
response = await page.goto(`${base}/library/standard/`);
check(page.url() === `${base}/library/` && response.request().redirectedFrom()?.response() && (await response.request().redirectedFrom().response()).status() === 301, '/library/standard/ moves to /library/ with 301');
response = await page.goto(`${base}/library/standard/?class=mage`);
check(page.url() === `${base}/library/?class=mage`, 'Redirects keep the filters');

// Filters: arrow keys in a select never reload the page (WCAG 3.2.2); the button submits and leaves defaults out.
await page.goto(`${base}/library/`);
await page.locator('select[name="class"]').focus();
await page.keyboard.press('ArrowDown');
await page.keyboard.press('ArrowDown');
await page.waitForTimeout(400);
check(page.url() === `${base}/library/` && await page.locator('select[name="class"]').inputValue() !== '', 'Keyboard changes in a select do not submit the form');
await page.locator('select[name="class"]').selectOption('mage');
await page.waitForTimeout(200);
check(page.url() === `${base}/library/`, 'A changed select waits for the button');
await Promise.all([page.waitForURL(/class=/), page.locator('.hscl-filters button[type="submit"]').click()]);
check(new URL(page.url()).search === '?class=mage', 'Class filter keeps a clean address: ' + page.url());
tags = await head(page);
check(tags.robots.includes('noindex') && tags.robots.includes('follow') && local(tags.canonical[0]) === '/library/', 'Filtered list is noindex, follow with the clean canonical');
check(await page.locator('.hscl-filters select[name="class"]').inputValue() === 'mage' && await page.locator('.hscl-card').count() > 0, 'Selected class stays selected and finds cards');
await Promise.all([page.waitForURL(/cost=7/), page.locator('.hscl-links a', { hasText: /^7\+?$/ }).first().click()]);
check(/class=mage/.test(page.url()) && /cost=7/.test(page.url()), 'Mana link keeps the class');
await Promise.all([page.waitForURL(`${base}/library/`), page.locator('.hscl-summary a', { hasText: 'сбросить' }).first().click()]);
check(new URL(page.url()).search === '', 'Reset leads to the clean list');
await page.goto(`${base}/library/`);
const search = page.locator('input[name="q"]');
await search.fill(fixture.card.name.slice(0, 5));
await Promise.all([page.waitForURL(/q=/), search.press('Enter')]);
check(await page.locator('.hscl-card__name', { hasText: fixture.card.name }).count() === 1, 'Search finds the card by name');
check(!/[?&](sort|rank|view|class)=/.test(page.url()), 'Search sends only the query: ' + page.url());
await page.goto(`${base}/library/?q=zzzzzzzzzz`);
check(await page.locator('.hscl-grid').count() === 0 && (await page.locator('#hs-card-library').textContent()).includes('Таких карт нет'), 'Empty result shows a message, not an empty grid');
await page.goto(`${base}/library/?view=table`);
check(await page.locator('table.hscl-table tbody tr').count() === 48 && await page.locator('table.hscl-table caption').count() === 1, 'Table view');
check(await overflow(page) <= 0, 'Table view does not widen the page');

// Keyboard: the mode switch and filters are reachable and show focus.
await page.goto(`${base}/library/`);
await page.locator('.hscl-modes a').first().focus();
await page.keyboard.press('Tab');
check(await page.evaluate(() => document.activeElement?.textContent) === 'Вольный', 'Tab moves along the mode switch');
check(await page.evaluate(() => { const s = getComputedStyle(document.activeElement); return s.outlineStyle !== 'none' && parseFloat(s.outlineWidth) >= 2; }), 'Focus is visible');
await search.focus();
await page.keyboard.press('Tab');
check(await page.evaluate(() => document.activeElement?.getAttribute('name')) === 'class', 'Tab reaches the class filter after search');

// Card page.
response = await page.goto(`${base}${fixture.card.path}`);
check(response.status() === 200 && (await page.locator('h1').textContent()).trim() === fixture.card.name, 'Card page heading');
check(await page.locator('.hscl-detail img').first().evaluate(img => img.complete && img.naturalWidth > 0), 'Card art loads');
check((await page.locator('#hs-card-library').textContent()).includes('Статистика в колодах'), 'Card statistics');
tags = await head(page);
check(local(tags.canonical[0]) === fixture.card.path && !tags.robots.includes('noindex') && tags.description.length >= 70, 'Card page is indexable with its own canonical');
check((await page.locator('.hs-cat-head__crumbs').textContent()).includes('Библиотека карт'), 'Breadcrumbs lead to the library');
await page.screenshot({ path: `${shots}/card-desktop.png`, animations: 'disabled' });
await save(page, 'card');
await page.goto(`${base}/library/${fixture.card.id}/`);
check(page.url() === `${base}${fixture.card.path}`, 'Game id moves to the card page');
await page.goto(`${base}/library/wild${fixture.wild.path.slice('/library'.length)}`);
check(page.url() === `${base}${fixture.wild.path}`, 'Wild alias moves to the single card page');
response = await page.goto(`${base}/library/no-such-card-1/`);
check(response.status() === 404, 'Unknown card answers 404');

// Battlegrounds.
response = await page.goto(`${base}/library/battlegrounds/`);
check(response.status() === 200 && await page.locator('.hscl-modes [aria-current="page"]').textContent() === 'Поля сражений', 'Battlegrounds landing');
check(await page.locator('.hscl-overview li').count() >= 5, 'Overview of every kind');
await save(page, 'battlegrounds');
await page.screenshot({ path: `${shots}/battlegrounds-desktop.png`, animations: 'disabled' });
await Promise.all([page.waitForURL(`${base}/library/battlegrounds/minions/`), page.locator('.hscl-overview a').first().click()]);
check(page.url() === `${base}/library/battlegrounds/minions/`, 'Overview leads to minions');
check(await page.locator('h3.hscl-h3', { hasText: 'Таверна 1' }).count() === 1, 'Minions grouped by tavern tier');
await save(page, 'battlegrounds-minions');
await page.locator('select[name="sort"]').selectOption('impact');
await Promise.all([page.waitForURL(/sort=impact/), page.locator('.hscl-filters button[type="submit"]').click()]);
check((await head(page)).robots.includes('noindex'), 'Sorted list is noindex');
await page.goto(`${base}/library/battlegrounds/minions/?pool=archive`);
check(await page.locator('.hscl-card').count() > 0, 'Archive lists removed minions');
response = await page.goto(`${base}${fixture.minion.path}`);
check(response.status() === 200 && (await page.locator('h1').textContent()).trim() === fixture.minion.name, 'Battlegrounds card page');
check((await page.locator('#hs-card-library').textContent()).includes('Среднее место'), 'Minion statistics');
check(await page.locator('.hscl-detail img').first().evaluate(img => img.complete && img.naturalWidth > 0 && img.srcset.includes('512x')), 'Minion art with a 2x source');
await save(page, 'battlegrounds-card');

// Widths: nothing wider than the screen.
for (const path of ['/library/', fixture.card.path, '/library/battlegrounds/minions/', fixture.minion.path, '/library/?view=table']) {
	for (const width of [320, 390, 768, 1024, 1440]) {
		await page.setViewportSize({ width, height: 900 });
		await page.goto(`${base}${path}`);
		check(await overflow(page) <= 0, `No horizontal scroll at ${width}px on ${path}`);
	}
}

// Phone.
const phone = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 });
await stubArt(phone);
const handset = await phone.newPage();
handset.on('pageerror', e => report.errors.push(e.message));
await handset.addInitScript(() => {
	window.hsclShift = 0;
	new PerformanceObserver(list => { for (const e of list.getEntries()) if (!e.hadRecentInput && e.sources.some(s => (s.node?.nodeType === 1 ? s.node : s.node?.parentElement)?.closest?.('#hs-card-library'))) window.hsclShift += e.value; }).observe({ type: 'layout-shift', buffered: true });
});
await handset.goto(`${base}/library/`);
await handset.waitForLoadState('load');
const columns = await handset.locator('.hscl-grid').evaluate(grid => getComputedStyle(grid).gridTemplateColumns.split(' ').length);
check(columns >= 3, 'Phones show at least three cards in a row: ' + columns);
check(await handset.evaluate(() => window.hsclShift) < 0.05, 'Nothing moves while the list loads: ' + await handset.evaluate(() => window.hsclShift));
const target = await handset.locator('.hscl-modes a').first().boundingBox();
check(target.height >= 24, 'Mode links are large enough to tap');
await handset.screenshot({ path: `${shots}/standard-phone.png`, animations: 'disabled' });
await handset.goto(`${base}${fixture.card.path}`);
await handset.screenshot({ path: `${shots}/card-phone.png`, fullPage: true, animations: 'disabled' });
await handset.goto(`${base}/library/battlegrounds/minions/`);
check(await handset.locator('.hscl-kinds a').evaluateAll(links => links.every(a => { const r = a.getBoundingClientRect(); return r.left >= 0 && r.right <= window.innerWidth; })), 'Every kind tab is visible on a phone');
await handset.screenshot({ path: `${shots}/battlegrounds-phone.png`, animations: 'disabled' });
await phone.close();

// Dark theme: the site switch repaints the library with translucent fills.
const dark = await browser.newContext({ viewport: { width: 1024, height: 900 } });
await stubArt(dark);
await dark.addInitScript(() => { try { localStorage.setItem('hs-color-scheme', 'dark'); } catch (e) {} });
const night = await dark.newPage();
await night.goto(`${base}/library/`);
const themed = await night.evaluate(() => document.documentElement.getAttribute('data-hs-theme'));
report.darkTheme = themed;
if (themed === 'dark') {
	const fills = await night.evaluate(() => [...document.querySelectorAll('#hs-card-library select, #hs-card-library input, #hs-card-library .hscl-card, #hs-card-library .hscl-filters')].map(el => getComputedStyle(el).backgroundColor));
	check(fills.every(fill => !/^rgb\(255, 255, 255\)$/.test(fill)), 'No white fills in the dark theme: ' + [...new Set(fills)].join(' '));
	check(await night.locator('#hs-card-library [data-hs-light-style], #hs-card-library [style*="--hs-dark-surface"]').count() === 0, 'The dark theme script repaints nothing inside the library');
	check(await night.locator('.hscl-button').evaluate(el => getComputedStyle(el).backgroundColor) === 'rgb(214, 160, 58)', 'The button stays flat gold in the dark theme');
	const text = await night.locator('.hscl-card__name').first().evaluate(el => getComputedStyle(el).color);
	check(!/^rgb\((?:[0-5]?\d), (?:[0-5]?\d), (?:[0-9]?\d)\)$/.test(text), 'Card names are light in the dark theme: ' + text);
	await night.screenshot({ path: `${shots}/standard-dark.png`, animations: 'disabled' });
	await night.goto(`${base}${fixture.card.path}`);
	await night.screenshot({ path: `${shots}/card-dark.png`, animations: 'disabled' });
}
await dark.close();

check(artRequests > 0, 'Card art was requested from the art hosts');
check(report.errors.length === 0, 'No page errors: ' + report.errors.join('; '));
writeFileSync(`${out}/report.json`, JSON.stringify(report, null, 2));
await browser.close();
console.log(`card-library browser: ${report.checks.length} checks passed`);
