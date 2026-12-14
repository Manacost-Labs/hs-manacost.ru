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

// Filters apply without a reload: the page keeps its window state, the address and title follow, history works.
const fetches = [];
page.on('request', r => { if (r.resourceType() === 'fetch' && r.url().includes('/library/')) fetches.push(r.url()); });
const marked = () => page.evaluate(() => window.hsclMarker === 1);
const settled = () => page.waitForFunction(() => !document.documentElement.hasAttribute('data-hscl-busy') && !document.querySelector('#hs-card-library.hscl-loading, #hs-card-library .hscl-enter'));
const freshTitle = async url => { const other = await context.newPage(); await other.goto(url); const t = await other.title(); await other.close(); return t; };
await page.addInitScript(() => {
	window.hsclShift = 0;
	new PerformanceObserver(list => { for (const e of list.getEntries()) if (!e.hadRecentInput) window.hsclShift += e.value; }).observe({ type: 'layout-shift', buffered: true });
	// Long tasks with their start, and the windows in which the library navigates (busy flag set to removed).
	window.hsclLong = [];
	new PerformanceObserver(list => { for (const e of list.getEntries()) window.hsclLong.push([Math.round(e.startTime), Math.round(e.duration)]); }).observe({ type: 'longtask', buffered: true });

});
await page.goto(`${base}/library/`);
await page.waitForLoadState('load');
await page.evaluate(() => { window.hsclMarker = 1; });
check(await page.locator('.hscl-filters .hscl-button').isHidden(), 'With the script the filters need no button');
fetches.length = 0;
await page.locator('select[name="class"]').focus();
await page.keyboard.press('ArrowDown');
await page.keyboard.press('ArrowDown');
await page.waitForTimeout(300);
check(page.url() === `${base}/library/` && fetches.length === 0 && await page.locator('select[name="class"]').inputValue() !== '', 'Arrow keys in a select send no request per key (WCAG 3.2.2)');
await page.waitForURL(/class=/);
await settled();
check(fetches.length === 1 && await marked(), 'One request after the keyboard pause, without a reload: ' + fetches.length);
await page.evaluate(() => { window.hsclShift = 0; window.hsclLong = []; });
fetches.length = 0;
const before = await page.locator('.hscl-card__name').first().textContent();
await page.locator('select[name="class"]').selectOption('mage');
await page.waitForURL(`${base}/library/?class=mage`);
await settled();
check(await marked() && fetches.length === 1, 'A select chosen with the mouse applies at once, without a reload');
check(new URL(page.url()).search === '?class=mage', 'Class filter keeps a clean address: ' + page.url());
check(await page.locator('.hscl-filters select[name="class"]').inputValue() === 'mage' && await page.locator('.hscl-card').count() > 0 && await page.locator('.hscl-card__name').first().textContent() !== before, 'Selected class stays selected and the cards change');
check(await page.title() === await freshTitle(page.url()), 'The title follows the address: ' + await page.title());
await page.waitForTimeout(400);
check(await page.evaluate(() => window.hsclShift) < 0.01, 'Nothing shifts when the list is swapped: ' + await page.evaluate(() => window.hsclShift));
await page.goto(`${base}/library/?class=mage`);
tags = await head(page);
check(tags.robots.includes('noindex') && tags.robots.includes('follow') && local(tags.canonical[0]) === '/library/', 'Filtered list is noindex, follow with the clean canonical');
await page.evaluate(() => { window.hsclMarker = 1; });
await page.locator('.hscl-links a', { hasText: /^7\+?$/ }).first().focus();
await page.keyboard.press('Enter');
await page.waitForURL(/cost=7/);
await settled();
check(/class=mage/.test(page.url()) && await marked(), 'Mana link keeps the class, without a reload');
check(await page.evaluate(() => document.activeElement?.getAttribute('aria-current') === 'true' && /^7/.test(document.activeElement.textContent)), 'Focus stays on the chosen mana link');
await page.locator('select[name="type"]').selectOption({ index: 1 });
await page.waitForURL(/type=/);
await settled();
check(/class=mage/.test(page.url()) && /cost=7/.test(page.url()), 'The form keeps the mana chosen by a link: ' + page.url());
fetches.length = 0;
await page.goBack();
await settled();
check(/cost=7/.test(page.url()) && !/type=/.test(page.url()) && await page.locator('select[name="type"]').inputValue() === '' && await marked(), 'Back restores the previous list without a reload');
check(fetches.length === 0, 'Back is served from memory');
await page.goBack();
await settled();
check(page.url() === `${base}/library/?class=mage` && await page.locator('.hscl-links a[aria-current]').first().textContent() === 'Все', 'Back again restores the mana filter');
await page.goForward();
await settled();
check(/cost=7/.test(page.url()) && await marked(), 'Forward works too');
await page.locator('.hscl-summary a', { hasText: 'сбросить' }).first().click();
await page.waitForURL(`${base}/library/`);
await settled();
check(new URL(page.url()).search === '' && await marked(), 'Reset leads to the clean list');
// Back to a list scrolled far down: the whole list is in place before the position is restored.
await page.locator('a[rel="next"]').last().scrollIntoViewIfNeeded();
await page.waitForTimeout(300);
const deep = await page.evaluate(() => Math.round(window.scrollY));
await page.locator('a[rel="next"]').last().click();
await page.waitForURL(/page=2/);
await settled();
await page.goBack();
await settled();
await page.waitForTimeout(300);
check(deep > 2000 && Math.abs(await page.evaluate(() => window.scrollY) - deep) < 40 && await marked(), 'Back restores a list scrolled far down: ' + deep + ' → ' + await page.evaluate(() => Math.round(window.scrollY)));
// The same on a phone-sized window, where cards are shorter.
await page.setViewportSize({ width: 375, height: 800 });
await page.goto(`${base}/library/`);
await page.waitForLoadState('load');
await page.evaluate(() => { window.hsclMarker = 1; });
await page.locator('a[rel="next"]').last().scrollIntoViewIfNeeded();
await page.waitForTimeout(300);
const deepPhone = await page.evaluate(() => Math.round(window.scrollY));
await page.locator('a[rel="next"]').last().click();
await page.waitForURL(/page=2/);
await settled();
await page.goBack();
await settled();
await page.waitForTimeout(300);
check(deepPhone > 2000 && Math.abs(await page.evaluate(() => window.scrollY) - deepPhone) < 40 && await marked(), 'Back restores a list scrolled far down at 375 px: ' + deepPhone + ' → ' + await page.evaluate(() => Math.round(window.scrollY)));
await page.setViewportSize({ width: 1440, height: 1000 });
const search = page.locator('input[name="q"]');
fetches.length = 0;
await search.pressSequentially(fixture.card.name.slice(0, 5), { delay: 40 });
await page.waitForURL(/q=/);
await settled();
check(await page.locator('.hscl-card__name', { hasText: fixture.card.name }).count() === 1 && await marked(), 'Search applies while typing and finds the card');
check(fetches.length <= 2, 'Typing sends one request after a pause, not one per key: ' + fetches.length);
check(await page.evaluate(() => document.activeElement?.getAttribute('name')) === 'q' && await search.inputValue() === fixture.card.name.slice(0, 5), 'The search field keeps the focus and text');
check(!/[?&](sort|rank|view|class)=/.test(page.url()), 'Search sends only the query: ' + page.url());
await page.goto(`${base}/library/?q=zzzzzzzzzz`);
check(await page.locator('.hscl-grid').count() === 0 && (await page.locator('#hs-card-library').textContent()).includes('Таких карт нет'), 'Empty result shows a message, not an empty grid');
await page.goto(`${base}/library/?view=table`);
check(await page.locator('table.hscl-table tbody tr').count() === 48 && await page.locator('table.hscl-table caption').count() === 1, 'Table view');
check(await overflow(page) <= 0, 'Table view does not widen the page');

// Repeated and reverted input while an answer is slow.
const slowly = async route => { await new Promise(r => setTimeout(r, 900)); await route.continue().catch(() => {}); };
await page.goto(`${base}/library/`);
await page.waitForLoadState('load');
await page.evaluate(() => { window.hsclMarker = 1; });
let start = await page.evaluate(() => history.length);
const page1 = await page.locator('.hscl-card__name').first().textContent();
await page.route(/\/library\/\?page=2$/, slowly);
await page.locator('a[rel="next"]').first().dblclick();
await page.waitForURL(/page=2/);
await settled();
check(await marked() && await page.locator('.hscl-card__name').first().textContent() !== page1 && await page.evaluate(() => history.length) === start + 1, 'A double click on a page link during a slow answer swaps the list once');
const fullCount = async url => { const other = await context.newPage(); await other.goto(url); const n = await other.locator('.hscl-card').count(); await other.close(); return n; };
check(await page.locator('.hscl-card').count() === await fullCount(`${base}/library/?page=2`), 'The swapped page has every card, appended after the first screen');
await page.unroute(/\/library\/\?page=2$/);
await page.goto(`${base}/library/`);
await page.waitForLoadState('load');
await page.evaluate(() => { window.hsclMarker = 1; });
start = await page.evaluate(() => history.length);
await page.route(/\/library\/\?class=mage$/, slowly);
await page.locator('select[name="class"]').selectOption('mage');
await page.waitForTimeout(150);
await page.locator('select[name="class"]').selectOption('');
await page.waitForTimeout(1400);
check(page.url() === `${base}/library/` && await page.locator('.hscl-card__name').first().textContent() === page1 && await marked(), 'Choosing a class and going back to all during a slow answer keeps the full list');
check(await page.evaluate(() => !document.documentElement.hasAttribute('data-hscl-busy') && !document.querySelector('#hs-card-library.hscl-loading') && history.length) === start, 'The dropped request leaves no loading state or history entry');
await page.unroute(/\/library\/\?class=mage$/);
await page.route(/\/library\/\?q=ab$/, slowly);
await page.locator('input[name="q"]').pressSequentially('ab', { delay: 30 });
await page.waitForTimeout(400);
await page.locator('input[name="q"]').fill('');
await page.waitForTimeout(1400);
check(page.url() === `${base}/library/` && await page.locator('.hscl-card__name').first().textContent() === page1 && await page.evaluate(() => !document.documentElement.hasAttribute('data-hscl-busy')), 'Typing and clearing the search during a slow answer keeps the full list');
await page.unroute(/\/library\/\?q=ab$/);
// A list still being appended stays whole when a newer choice is reverted.
await page.locator('select[name="class"]').selectOption('mage');
await page.waitForURL(/class=mage$/);
await page.route(/\/library\/\?class=priest$/, slowly);
await page.locator('select[name="class"]').selectOption('priest');
await page.waitForTimeout(150);
await page.locator('select[name="class"]').selectOption('mage');
await page.waitForTimeout(1400);
check(/class=mage$/.test(page.url()) && await page.locator('.hscl-card').count() === await fullCount(`${base}/library/?class=mage`) && await marked(), 'A list interrupted while appending stays whole when the newer choice is reverted');
await page.unroute(/\/library\/\?class=priest$/);
// Back then Forward while the earlier list is still loading: Forward lands on the list on screen and the
// pending answer is dropped. The memory cache is aged past its ten minutes so Back has to load.
await page.goto(`${base}/library/`);
await page.waitForLoadState('load');
await page.evaluate(() => { window.hsclMarker = 1; });
await page.locator('select[name="class"]').selectOption('hunter');
await page.waitForURL(/class=hunter$/);
await settled();
const hunterFirst = await page.locator('.hscl-card__name').first().textContent();
await page.evaluate(() => { const now = Date.now; Date.now = () => now() + 11 * 60 * 1000; });
await page.route(/\/library\/$/, slowly);
await page.goBack();
await page.waitForTimeout(150);
await page.goForward();
await page.waitForTimeout(1400);
check(/class=hunter$/.test(page.url()) && await page.locator('.hscl-card__name').first().textContent() === hunterFirst && await page.evaluate(() => !document.documentElement.hasAttribute('data-hscl-busy')) && await marked(), 'Back then Forward during a slow answer keeps the list on screen');
await page.unroute(/\/library\/$/);
// A newer choice made and taken back before the new list's first frame: the list on screen still gets its
// address and its history entry.
await page.goto(`${base}/library/`);
await page.waitForLoadState('load');
await page.evaluate(() => { window.hsclMarker = 1; });
start = await page.evaluate(() => history.length);
const allFirst = await page.locator('.hscl-card__name').first().textContent();
await page.route(/\/library\/\?class=priest$/, slowly);
await page.evaluate(first => {
	new MutationObserver((records, observer) => {
		const name = document.querySelector('.hscl-card__name');
		if (name && name.textContent !== first) {
			observer.disconnect();
			const select = document.querySelector('select[name="class"]');
			select.value = 'priest';
			select.dispatchEvent(new Event('change', { bubbles: true }));
			select.value = 'mage';
			select.dispatchEvent(new Event('change', { bubbles: true }));
		}
	}).observe(document.getElementById('hscl-root'), { childList: true, subtree: true });
}, allFirst);
await page.locator('select[name="class"]').selectOption('mage');
await page.waitForTimeout(1500);
check(/class=mage$/.test(page.url()) && await page.evaluate(() => history.length) === start + 1 && await page.locator('.hscl-card').count() === await fullCount(`${base}/library/?class=mage`) && await page.evaluate(() => !document.documentElement.hasAttribute('data-hscl-busy')) && await marked(), 'A choice taken back before the first frame leaves the address and history of the list on screen: ' + page.url());
await page.unroute(/\/library\/\?class=priest$/);
// A paginated swap with a slow answer: the page links appear after the last card, nothing on screen shifts
// (a tall window keeps the end of the first cards and the page links on screen).
await page.setViewportSize({ width: 1440, height: 2200 });
await page.goto(`${base}/library/`);
await page.waitForLoadState('load');
await page.evaluate(() => { window.hsclMarker = 1; window.hsclShift = 0; });
await page.route(/\/library\/\?class=mage$/, slowly);
await page.locator('select[name="class"]').selectOption('mage');
await page.waitForURL(/class=mage$/);
await settled();
await page.waitForTimeout(400);
check(await page.locator('#hscl-results .hscl-pages').count() > 0 && await page.evaluate(() => window.hsclShift) < 0.01 && await marked(), 'A paginated swap after a slow answer shifts nothing: ' + await page.evaluate(() => window.hsclShift));
await page.unroute(/\/library\/\?class=mage$/);
await page.setViewportSize({ width: 1440, height: 1000 });
// One history entry per search: typing more replaces it.
start = await page.evaluate(() => history.length);
await page.locator('input[name="q"]').pressSequentially('Уче', { delay: 30 });
await page.waitForURL(/q=/);
await settled();
await page.waitForTimeout(100);
await page.locator('input[name="q"]').pressSequentially('бная', { delay: 30 });
await page.waitForURL(/q=%D0%A3%D1%87%D0%B5%D0%B1/i);
await settled();
check(await page.evaluate(() => history.length) === start + 1, 'A search typed in steps adds one history entry');

// Back from a card page returns to the filtered list where it was scrolled (the browser restores scroll).
await page.goto(`${base}/library/`);
await page.locator('select[name="class"]').selectOption('mage');
await page.waitForURL(/class=mage/);
await settled();
await page.evaluate(() => window.scrollTo(0, 900));
await page.waitForTimeout(300);
// The card shown in the middle of the screen, and where it is.
const onScreen = () => page.evaluate(() => { const card = [...document.querySelectorAll('.hscl-card')].find(c => c.getBoundingClientRect().top >= 0); return card ? [card.querySelector('.hscl-card__name').textContent, Math.round(card.getBoundingClientRect().top)] : null; });
const cardLink = page.locator('.hscl-card__link').nth(20);
await cardLink.scrollIntoViewIfNeeded();
await page.waitForTimeout(300);
const seen = await onScreen();
await Promise.all([page.waitForURL(/\/library\/[a-z0-9-]+-\d+\/$/), cardLink.click()]);
await page.goBack();
await page.waitForLoadState('load');
await page.waitForTimeout(500);
const back = await onScreen();
check(/class=mage/.test(page.url()) && seen && back && seen[0] === back[0] && Math.abs(seen[1] - back[1]) < 40, 'Back from a card page restores the list where it was: ' + JSON.stringify([seen, back]));

// Pages and tabs.
await page.goto(`${base}/library/`);
await page.evaluate(() => { window.hsclMarker = 1; });
const firstPage = await page.locator('.hscl-card__name').first().textContent();
await page.locator('a[rel="next"]').first().click();
await page.waitForURL(/page=2/);
await settled();
check(await marked() && await page.locator('.hscl-card__name').first().textContent() !== firstPage, 'Next page swaps the cards without a reload');
check(await page.waitForFunction(() => Math.abs(document.getElementById('hscl-results').getBoundingClientRect().top) <= 2, null, { timeout: 3000 }).then(() => true, () => false), 'The new page starts at the top of the list');
check(await page.waitForFunction(() => /страница 2$/.test(document.getElementById('hscl-live')?.textContent || ''), null, { timeout: 2000 }).then(() => true, () => false), 'Screen readers hear the page number of an unfiltered list: ' + await page.locator('#hscl-live').textContent());
// The focus was in the page links: it lands on the current page in the new ones.
await page.goto(`${base}/library/`);
await page.waitForLoadState('load');
await page.evaluate(() => { window.hsclMarker = 1; });
await page.locator('a[rel="next"]').last().focus();
await page.keyboard.press('Enter');
await page.waitForURL(/page=2/);
await settled();
check(await page.evaluate(() => { const el = document.activeElement; return !!el && el.matches('.hscl-pages [aria-current="page"]') && el.textContent.trim() === '2'; }), 'With the focus in the page links, it lands on the current page: ' + await page.evaluate(() => document.activeElement?.outerHTML.slice(0, 80)));
fetches.length = 0;
await page.locator('.hscl-modes a', { hasText: 'Вольный' }).hover();
await page.waitForTimeout(400);
check(fetches.some(u => u.endsWith('/library/wild/')), 'Hovering a tab prefetches it');
const prefetched = fetches.length;
await page.locator('.hscl-modes a', { hasText: 'Вольный' }).click();
await page.waitForURL(`${base}/library/wild/`);
await settled();
check(fetches.length === prefetched && await marked(), 'The prefetched tab opens without another request or a reload: ' + JSON.stringify(fetches));
check((await page.locator('h1').textContent()).includes('Вольного') && await page.locator('.hscl-modes [aria-current="page"]').textContent() === 'Вольный', 'Wild tab shows the Wild list');
check(await page.title() === await freshTitle(`${base}/library/wild/`), 'Tab title follows');
await page.waitForTimeout(300);
const bar = await page.evaluate(() => { const b = document.querySelector('.hscl-modes .hscl-tabbar').getBoundingClientRect(); const a = document.querySelector('.hscl-modes a[aria-current]').getBoundingClientRect(); return [Math.abs(b.left - a.left), Math.abs(b.width - a.width), Math.abs(b.bottom - a.bottom)]; });
check(bar.every(d => d < 1.5), 'The tab bar sits under the current tab: ' + bar.join(','));
await page.screenshot({ path: `${shots}/wild-after-tab.png`, animations: 'disabled' });
// Slow answers show the loading state over the old list.
await page.route(/\/library\/wild\/\?class=hunter/, async route => { await new Promise(r => setTimeout(r, 900)); await route.continue(); });
await page.locator('select[name="class"]').selectOption('hunter');
await page.waitForSelector('#hs-card-library.hscl-loading[aria-busy="true"]');
await page.screenshot({ path: `${shots}/wild-loading.png` });
await page.waitForURL(/class=hunter/);
await settled();
check(await page.locator('#hs-card-library[aria-busy]').count() === 0 && await marked(), 'Loading state while a slow answer comes, then the list');
await page.unroute(/\/library\/wild\/\?class=hunter/);
await page.waitForFunction(() => document.getElementById('hscl-live')?.textContent.includes('Найдено'), null, { timeout: 2000 }).catch(() => {});
check((await page.locator('#hscl-live').textContent()).includes('Найдено'), 'A status tells screen readers what the list shows: ' + await page.locator('#hscl-live').textContent());
// The newest choice wins over a slower earlier answer, with one history entry, and nothing shifts meanwhile.
await page.route(/\/library\/wild\/\?class=druid$/, async route => { await new Promise(r => setTimeout(r, 1200)); await route.continue().catch(() => {}); });
const entries = await page.evaluate(() => history.length);
await page.evaluate(() => { window.hsclShift = 0; });
await page.locator('select[name="class"]').selectOption('druid');
await page.waitForTimeout(150);
await page.locator('select[name="type"]').selectOption({ index: 1 });
await page.waitForURL(/class=druid&type=/);
await settled();
await page.waitForTimeout(1500);
check(/class=druid&type=/.test(page.url()) && await page.locator('select[name="type"]').inputValue() !== '' && await marked(), 'A slow earlier answer never replaces the newer choice: ' + page.url());
check(await page.evaluate(() => history.length) === entries + 1, 'The superseded request adds no history entry');
check(await page.evaluate(() => window.hsclShift) < 0.01, 'Nothing shifts with a slow answer: ' + await page.evaluate(() => window.hsclShift));
await page.unroute(/\/library\/wild\/\?class=druid$/);
// A swap costs at most 50 ms of the library's script time on a four times slower processor, forces at most
// 15 ms of style and layout, and no frame of it blocks input for more than 10 ms beyond the 50 ms a long
// animation frame already discounts (so no frame over about 60 ms, rendering included). Long animation frames
// attribute script time to its source; raw long tasks are reported, not gated.
check(await page.evaluate(() => PerformanceObserver.supportedEntryTypes.includes('long-animation-frame')), 'The browser reports long animation frames');
const cdp = await context.newCDPSession(page);
await cdp.send('Emulation.setCPUThrottlingRate', { rate: 4 });
await page.evaluate(() => {
	window.hsclLong = [];
	window.hsclFrames = [];
	window.hsclSwaps = [];
	new PerformanceObserver(list => {
		for (const entry of list.getEntries()) {
			window.hsclFrames.push({
				start: Math.round(entry.startTime),
				duration: Math.round(entry.duration),
				blocking: Math.round(entry.blockingDuration),
				render: Math.round(entry.duration - (entry.renderStart ? entry.renderStart - entry.startTime : entry.duration)),
				scripts: entry.scripts.map(script => ({
					ours: (script.sourceURL || '').includes('/hs-card-library/library.js'),
					duration: Math.round(script.duration),
					forced: Math.round(script.forcedStyleAndLayoutDuration),
					invoker: script.invoker,
					fn: script.sourceFunctionName,
					at: script.sourceCharPosition,
					source: (script.sourceURL || '').split('/').slice(-2).join('/').split('?')[0],
				})),
			});
		}
	}).observe({ type: 'long-animation-frame' });
	new MutationObserver(() => {
		if (document.documentElement.hasAttribute('data-hscl-busy')) window.hsclSwaps.push([performance.now(), Infinity]);
		else if (window.hsclSwaps.length) window.hsclSwaps[window.hsclSwaps.length - 1][1] = performance.now();
	}).observe(document.documentElement, { attributes: true, attributeFilter: ['data-hscl-busy'] });
});
for (const [name, value] of [['class', 'mage'], ['class', 'priest'], ['class', 'mage']]) {
	await page.locator(`select[name="${name}"]`).selectOption(value);
	await page.waitForURL(new RegExp(`class=${value}`));
	await settled();
}
await page.waitForTimeout(200);
const timing = await page.evaluate(() => ({ long: window.hsclLong, frames: window.hsclFrames, swaps: window.hsclSwaps.map(([a, b]) => [Math.round(a), Math.round(b)]) }));
await cdp.send('Emulation.setCPUThrottlingRate', { rate: 1 });
// Frames that begin inside a swap (from the request to 50 ms after the last appended items, which covers the
// rendering of that batch, and before the next swap begins) are the swap's; each frame counts once.
const perSwap = timing.swaps.map(([from, to], index) => {
	const until = Math.min(to + 50, index + 1 < timing.swaps.length ? timing.swaps[index + 1][0] : Infinity);
	const frames = timing.frames.filter(frame => frame.start >= from && frame.start < until);
	const ours = frames.flatMap(frame => frame.scripts.filter(script => script.ours));
	return { script: ours.reduce((sum, item) => sum + item.duration, 0), forced: ours.reduce((sum, item) => sum + item.forced, 0), blocking: Math.max(0, ...frames.map(frame => frame.blocking)), frames };
});
const worst = perSwap.flatMap(swap => swap.frames).sort((x, y) => y.duration - x.duration)[0] || null;
report.longTasks = { raw: timing.long, swaps: timing.swaps, script: perSwap.map(swap => swap.script), forced: perSwap.map(swap => swap.forced), blocking: perSwap.map(swap => swap.blocking), ours: perSwap.map(swap => swap.frames.flatMap(frame => frame.scripts.filter(script => script.ours).map(script => [frame.start, script.invoker, script.duration, script.forced, script.at]))), worstFrame: worst };
console.log('card-library swaps at 4×: script ' + JSON.stringify(report.longTasks.script) + ' ms, forced ' + JSON.stringify(report.longTasks.forced) + ' ms, blocking ' + JSON.stringify(report.longTasks.blocking) + ' ms, raw long tasks ' + JSON.stringify(timing.long) + ', worst frame ' + JSON.stringify(worst));
check(timing.swaps.length === 3, 'Every swap was timed: ' + timing.swaps.length);
check(Math.max(...report.longTasks.script) <= 50, 'A swap runs at most 50 ms of library script at 4× CPU slowdown: ' + JSON.stringify(report.longTasks));
check(Math.max(...report.longTasks.forced) <= 15, 'A swap forces at most 15 ms of style and layout at 4× CPU slowdown: ' + JSON.stringify(report.longTasks));
check(Math.max(...report.longTasks.blocking) <= 10, 'No frame of a swap blocks for more than 10 ms past the long-frame threshold at 4× CPU slowdown: ' + JSON.stringify(report.longTasks));
// Control: at a twenty times slower processor a swap does make long frames, and they are attributed to the
// library's script, so the gate above cannot pass for want of data.
await page.evaluate(() => { window.hsclFrames = []; });
await cdp.send('Emulation.setCPUThrottlingRate', { rate: 20 });
await page.locator('select[name="class"]').selectOption('hunter');
await page.waitForURL(/class=hunter/);
await settled();
await page.waitForTimeout(300);
await cdp.send('Emulation.setCPUThrottlingRate', { rate: 1 });
check(await page.evaluate(() => window.hsclFrames.some(frame => frame.scripts.some(script => script.ours))), 'Long frames of a swap are attributed to library.js');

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
const rankLink = page.locator('[aria-labelledby="hscl-rank"] a:not([aria-current])').first();
check(await rankLink.count() === 1, 'The card page offers another rank');
{
	await page.evaluate(() => { window.hsclMarker = 1; });
	const rankName = (await rankLink.textContent()).trim();
	await rankLink.click();
	await page.waitForURL(/\?rank=/);
	await settled();
	check(await marked() && (await page.locator('[aria-labelledby="hscl-rank"] a[aria-current]').textContent()).trim() === rankName, 'The rank switch on a card page applies without a reload');
	await page.goBack();
	await settled();
	check(page.url() === `${base}${fixture.card.path}` && await marked(), 'Back returns to the default rank');
}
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
await page.evaluate(() => { window.hsclMarker = 1; });
await page.locator('select[name="sort"]').selectOption('impact');
await page.waitForURL(/sort=impact/);
await settled();
check(await marked() && await page.locator('.hscl-card').count() > 0, 'Battlegrounds sort applies without a reload');
await page.locator('.hscl-kinds a', { hasText: 'Заклинания таверны' }).click();
await page.waitForURL(/\/battlegrounds\/spells\//);
await settled();
check(await marked() && await page.locator('.hscl-kinds [aria-current="page"]').textContent() === 'Заклинания таверны', 'Battlegrounds kind tabs switch without a reload');
await page.goBack();
await settled();
check(/minions\/\?sort=impact/.test(page.url()) && await page.locator('select[name="sort"]').inputValue() === 'impact', 'Back returns to the sorted minions');
await page.goto(`${base}/library/battlegrounds/minions/?sort=impact`);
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

// Reduced motion: the same swaps without animation.
const calm = await browser.newContext({ viewport: { width: 1280, height: 900 }, reducedMotion: 'reduce' });
await stubArt(calm);
const still = await calm.newPage();
still.on('pageerror', e => report.errors.push(e.message));
await still.goto(`${base}/library/`);
check(await still.locator('.hscl-modes .hscl-tabbar').evaluate(el => getComputedStyle(el).transitionDuration === '0s'), 'Reduced motion: the tab bar does not slide');
await still.evaluate(() => { window.hsclMarker = 1; window.hsclFaded = 0; new MutationObserver(m => { for (const r of m) if (r.target.classList?.contains('hscl-enter')) window.hsclFaded++; }).observe(document.body, { attributes: true, subtree: true, attributeFilter: ['class'] }); });
await still.locator('select[name="class"]').selectOption('mage');
await still.waitForURL(/class=mage/);
await still.waitForTimeout(300);
check(await still.evaluate(() => window.hsclMarker === 1 && window.hsclFaded === 0 && !document.querySelector('.hscl-fade, .hscl-enter')), 'Reduced motion: filters apply without fading');
await calm.close();

// Without the script: the button submits the GET form and links are plain links.
const plain = await browser.newContext({ viewport: { width: 1280, height: 900 }, javaScriptEnabled: false });
await stubArt(plain);
const bare = await plain.newPage();
await bare.goto(`${base}/library/`);
check(await bare.locator('.hscl-filters .hscl-button').isVisible(), 'Without the script the button is shown');
await bare.locator('select[name="class"]').selectOption('mage');
await bare.waitForTimeout(300);
check(bare.url() === `${base}/library/`, 'Without the script a select waits for the button');
await Promise.all([bare.waitForURL(/class=mage/), bare.locator('.hscl-filters .hscl-button').click()]);
check(await bare.locator('select[name="class"]').inputValue() === 'mage' && await bare.locator('.hscl-card').count() > 0, 'Without the script the form filters on the server: ' + bare.url());
await Promise.all([bare.waitForURL(`${base}/library/wild/`), bare.locator('.hscl-modes a', { hasText: 'Вольный' }).click()]);
check((await bare.locator('h1').textContent()).includes('Вольного'), 'Without the script the tabs are links');
await plain.close();

check(artRequests > 0, 'Card art was requested from the art hosts');
check(report.errors.length === 0, 'No page errors: ' + report.errors.join('; '));
writeFileSync(`${out}/report.json`, JSON.stringify(report, null, 2));
await browser.close();
console.log(`card-library browser: ${report.checks.length} checks passed`);
