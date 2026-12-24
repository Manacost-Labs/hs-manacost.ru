// Card library in a real browser: modes, redirects, the old-attachment trap, SEO head, filters, search, table,
// card pages, Battlegrounds kinds, keyboard, widths 320–1440, dark theme. Saves page HTML for the port audit.
import { chooseWithKeyboard } from '../support/mode-contrast.mjs';
import { expect } from '@playwright/test';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { art, stubArt } from './support.mjs';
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
// Picture filters are links: a class crest, a mana crystal, a rarity gem ('' is «all»).
const pick = (p, key, value) => p.locator(value === '' ? `.hscl-icons--${key} a.hscl-icons__all` : `.hscl-icons--${key} a[href*="${key}=${value}"]`);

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
const browser = await launchFixtureBrowser({ headless: true });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
await stubArt(context, base);
const fetches = [];
async function desktopPage({ grid = false } = {}) {
	const tab = await context.newPage();
	tab.on('pageerror', e => report.errors.push(e.message));
	if (grid) {
		tab.on('request', r => { if (r.resourceType() === 'fetch' && r.url().includes('/library/')) fetches.push(r.url()); });
		await tab.addInitScript(() => {
			window.hsclShift = 0;
			new PerformanceObserver(list => { for (const e of list.getEntries()) if (!e.hadRecentInput) window.hsclShift += e.value; }).observe({ type: 'layout-shift', buffered: true });
		});
	}
	return tab;
}
let page = await desktopPage({ grid: true });
const settled = () => page.waitForFunction(() => !document.documentElement.hasAttribute('data-hscl-busy') && !document.querySelector('#hs-card-library.hscl-loading, #hs-card-library .hscl-enter'));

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
check(await page.locator('.hscl-grid img').first().evaluate(img => img.complete && img.naturalWidth > 0 && (img.srcset ? img.currentSrc.includes('_256.webp') : img.naturalWidth === 404) && img.loading === 'eager' && img.fetchPriority === 'auto'), 'First card loads eagerly at normal priority');
check(await page.locator('.hs-cat-head__art').getAttribute('fetchpriority') === 'high', 'Masthead gets high priority');
check(await page.locator('.hscl-grid img').nth(10).getAttribute('loading') === 'lazy', 'Later art is lazy');
check(await page.evaluate(() => [...document.querySelectorAll('img')].every(img => !img.src.includes('/wp-json/') && !img.src.includes('image-proxy'))), 'Art never goes through the image proxy');
check(await page.locator('a[rel="next"]').count() > 0, 'Pagination links onwards');
const schema = await page.evaluate(() => [...document.querySelectorAll('script[type="application/ld+json"]')].map(s => s.textContent).join(''));
report.schema = schema.length;
const graph = JSON.parse(schema)['@graph'];
check(graph.some(n => n['@type'] === 'BreadcrumbList' && n.itemListElement.length === 2) && graph.some(n => n['@type'] === 'ItemList' && n.numberOfItems === 10 && n.itemListElement[0].url.includes('/library/')), 'Schema: breadcrumbs and the card list');
check(graph.some(n => String(n['@id']).endsWith('#webpage') && local(n.url) === '/library/' && n.breadcrumb), 'Schema: the web page is the library, not the home page');
await page.screenshot({ path: `${shots}/standard-desktop.png`, animations: 'disabled' });
for (const width of [1280, 1024, 768, 375]) {
	await page.setViewportSize({ width, height: 900 });
	await page.screenshot({ path: `${shots}/grid-${width}.png`, animations: 'disabled' });
}
await page.setViewportSize({ width: 1440, height: 1000 });
check(await page.locator('.hscl-grid img').first().evaluate(img => /^https:\/\/api\.(?:hs-manacost\.ru\/v1\/renders\/\w+\/normal_256\.webp\?v=[0-9a-f]{12}(?:#frame404)?|[^?]+\.png\?v=[0-9a-f]{10})$/.test(img.currentSrc || img.src)), 'Grid art carries a stable version key');
await save(page, 'library');

await chooseWithKeyboard(page, page.locator('.hscl-modes a', { hasText: 'Вольный' }), '.hscl-modes .hscl-tabbar');
await page.waitForURL(`${base}/library/wild/`);
await settled();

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
const marked = () => page.evaluate(() => window.hsclMarker === 1);
const freshTitle = async url => { const other = await context.newPage(); await other.goto(url); const t = await other.title(); await other.close(); return t; };
// A foreground tab may stop receiving animation frames. Results still have to arrive.
{
	const paused = await context.newPage();
	await paused.goto(`${base}/library/`);
	await paused.evaluate(() => {
		window.requestAnimationFrame = () => 0;
		const select = document.querySelector('select[name="sort"]');
		select.value = 'winrate';
		select.dispatchEvent(new Event('change', { bubbles: true }));
	});
	await paused.waitForFunction(() => location.search.includes('sort=winrate') &&
		!document.documentElement.hasAttribute('data-hscl-busy'), null, { polling: 50, timeout: 5000 });
	check(await paused.locator('.hscl-grid .hscl-card').count() === 48, 'A stalled animation frame cannot block the sorted grid');
	await paused.close();
	await page.bringToFront();
}
await page.goto(`${base}/library/`);
await page.waitForLoadState('load');
await page.evaluate(() => { window.hsclMarker = 1; });
check(await page.locator('.hscl-filters .hscl-button').isHidden(), 'With the script the filters need no button');
fetches.length = 0;
await page.locator('select[name="type"]').focus();
await page.keyboard.press('ArrowDown');
await page.keyboard.press('ArrowDown');
await page.waitForTimeout(300);
check(page.url() === `${base}/library/` && fetches.length === 0 && await page.locator('select[name="type"]').inputValue() !== '', 'Arrow keys in a select send no request per key (WCAG 3.2.2)');
await page.waitForURL(/type=/);
await settled();
check(fetches.length === 1 && await marked(), 'One request after the keyboard pause, without a reload: ' + fetches.length);
await page.locator('select[name="type"]').selectOption('');
await page.waitForURL(`${base}/library/`);
await settled();
await page.evaluate(() => { window.hsclShift = 0; });
fetches.length = 0;
const before = await page.locator('.hscl-card__name').first().textContent();
await pick(page, 'class', 'mage').evaluate(link => { window.focusedCrest = link; });
await pick(page, 'class', 'mage').click();
await page.waitForURL(`${base}/library/?class=mage`);
await settled();
check(await marked() && fetches.length === 1, 'A class crest applies at once, without a reload');
check(await page.evaluate(() => document.activeElement === window.focusedCrest), 'Updating a class keeps the focused crest node');
check(new URL(page.url()).search === '?class=mage', 'Class filter keeps a clean address: ' + page.url());
check(await page.locator('.hscl-icons--class a[aria-current] img').getAttribute('alt') === 'Маг' && await page.locator('.hscl-card').count() > 0 && await page.locator('.hscl-card__name').first().textContent() !== before, 'The chosen crest is current and the cards change');
check(await page.title() === await freshTitle(page.url()), 'The title follows the address: ' + await page.title());
await page.waitForTimeout(400);
check(await page.evaluate(() => window.hsclShift) < 0.01, 'Nothing shifts when the list is swapped: ' + await page.evaluate(() => window.hsclShift));
await page.goto(`${base}/library/?class=mage`);
tags = await head(page);
check(tags.robots.includes('noindex') && tags.robots.includes('follow') && local(tags.canonical[0]) === '/library/', 'Filtered list is noindex, follow with the clean canonical');
await page.evaluate(() => { window.hsclMarker = 1; });
await pick(page, 'cost', '7').focus();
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
check(page.url() === `${base}/library/?class=mage` && await page.locator('.hscl-icons--cost a[aria-current]').textContent() === 'Все', 'Back again restores the mana filter');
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
const period = page.locator('select[name="period"]');
check(await page.locator('.hscl-constructed .hscl-field :is(input, select)').evaluateAll(fields => {
	const boxes = fields.map(field => field.getBoundingClientRect());
	return boxes.length === 5 && boxes.every(box => Math.abs(box.bottom - boxes[0].bottom) < 1 && box.height === boxes[0].height);
}), 'Constructed filter fields align');
check(await period.inputValue() === 'patch', 'Start on the current patch');
for (const value of ['1', '3', '7', 'patch']) {
	await period.selectOption(value);
	await page.waitForURL(url => (url.searchParams.get('period') || 'patch') === value);
	await settled();
	check(await marked() && await period.inputValue() === value, 'Change period without a reload: ' + value);
}
const search = page.locator('input[name="q"]');
fetches.length = 0;
await search.pressSequentially(fixture.card.name.slice(0, 5), { delay: 40 });
await page.waitForURL(/q=/);
await settled();
check(await page.locator('.hscl-card__name', { hasText: fixture.card.name }).count() === 1 && await marked(), 'Search applies while typing and finds the card');
check(fetches.length <= 2, 'Typing sends one request after a pause, not one per key: ' + fetches.length);
check(await page.evaluate(() => document.activeElement?.getAttribute('name')) === 'q' && await search.inputValue() === fixture.card.name.slice(0, 5), 'The search field keeps the focus and text');
check(!/[?&](sort|rank|view|class)=/.test(page.url()), 'Search sends only the query: ' + page.url());
await page.locator('.hscl-card__name', { hasText: fixture.card.name }).evaluate(name => {
	window.previousCard = name.closest('.hscl-card');
	window.previousGrid = window.previousCard.parentElement;
});
await search.fill(fixture.card.name);
await page.waitForURL(url => url.searchParams.get('q') === fixture.card.name);
await settled();
check(await page.evaluate(() => window.previousGrid.isConnected &&
	window.previousCard.isConnected), 'Search preserves the existing grid and matching card nodes');
await page.goto(`${base}/library/?q=zzzzzzzzzz`);
check(await page.locator('.hscl-grid').count() === 0 && (await page.locator('#hs-card-library').textContent()).includes('Таких карт нет'), 'Empty result shows a message, not an empty grid');
await page.goto(`${base}/library/?view=table`);
check(await page.locator('table.hscl-table tbody tr').count() === 48 && await page.locator('table.hscl-table caption').count() === 1, 'Table view');
check(await overflow(page) <= 0, 'Table view does not widen the page');
// The table fits its box on every desktop width (nothing scrolls sideways there), its rows are deck-list tiles with shared art.
for (const width of [1440, 1280, 1024, 768]) {
	await page.setViewportSize({ width, height: 900 });
	await page.goto(`${base}/library/wild/?view=table`);
	const tileWidth = (await page.locator('.hscl-table .hs-alg-tile').first().boundingBox()).width;
	check(tileWidth <= 360 && await page.locator('.hscl-table tbody td').last().evaluate(td => Number(getComputedStyle(td).fontWeight) >= 600), 'Compact tile and distinct numbers at ' + width);
	const fit = await page.locator('.hscl-table-wrap').evaluate(el => [el.scrollWidth - el.clientWidth, el.scrollLeft, getComputedStyle(el).overflowX]);
	check(fit[0] <= 0 && fit[1] === 0 && await overflow(page) <= 0, `The card table fits at ${width}px without scrolling: ` + fit.join(','));
	check(!(await page.locator('.hscl-table-wrap').evaluate(el => el.hasAttribute('tabindex'))), `A table that does not scroll is no focus stop at ${width}px`);
	await page.screenshot({ path: `${shots}/table-${width}.png`, animations: 'disabled' });
}
check(await page.locator('.hscl-table tbody th a.hs-alg-tile').count() === 48 && await page.locator('.hscl-table img.hscl-crest').count() === 0, 'Table rows are tiles without class crests');
check(await page.locator('.hscl-table .hscl-order').count() === 6, 'All six headings sort the filtered catalog');
check(!await page.locator('.hscl-table thead button').count() &&
	await page.locator('.hscl-order').evaluateAll(nodes => nodes.every(a => a.title && a.getAttribute('aria-label').includes(a.title))), 'Column help is on sortable links');
check(await page.locator('.hscl-table .hs-alg-tile__art').evaluateAll(images => {
	const widths = new Set(images.map(img => img.offsetWidth));
	return images.length === 48 && widths.size === 1 && images.every(img => {
		const style = getComputedStyle(img);
		return /\/v1\/tiles\/|\/hs-card-library\/art\/u\//.test(img.src) && img.dataset.fallback &&
			style.objectFit === 'cover' && style.clipPath === 'none' && style.right === '0px' &&
			img.offsetHeight === 26 && img.offsetWidth > 100;
	});
}), 'All 48 rows use one aligned art strip, including legendary cards');
const tile = await page.locator('.hscl-table a.hs-alg-tile').first().evaluate(a => { const s = getComputedStyle(a); const c = getComputedStyle(a.querySelector('.hs-alg-tile__cost')); return [Math.round(a.getBoundingClientRect().height), s.backgroundColor, c.color, a.hasAttribute('data-hs-lightbox'), new URL(a.href).pathname]; });
check(tile[0] === 28 && tile[1] !== 'rgba(0, 0, 0, 0)' && tile[2] === 'rgb(255, 255, 255)' && !tile[3] && /^\/library\/[a-z0-9-]+\/$/.test(tile[4]), 'A tile is a compact dark deck-list row that leads to the card page: ' + tile.join(' '));
await page.goto(`${base}/library/wild/?view=table&class=mage`);
check(await page.locator('.hscl-table__class').count() === 0, 'With a class chosen the class column is gone');
await page.setViewportSize({ width: 375, height: 800 });
await page.goto(`${base}/library/wild/?view=table`);
check(await overflow(page) <= 0 && await page.locator('.hscl-table tbody th').first().evaluate(th => getComputedStyle(th).position === 'sticky'), 'On a phone the table scrolls in its box with the card column held');
check(await page.locator('.hscl-table-wrap').evaluate(el => el.getAttribute('tabindex') === '0'), 'On a phone the scrolling table box takes the keyboard focus');
await page.locator('.hscl-table-wrap').evaluate(el => { el.scrollLeft = 200; });
check(await page.locator('.hscl-table tbody th').first().evaluate(th => Math.round(th.getBoundingClientRect().left) === Math.round(th.closest('.hscl-table-wrap').getBoundingClientRect().left)), 'The card column stays in place while the statistics scroll');
await page.locator('.hscl-table-wrap .hscl-order').nth(1).focus();
check(await page.locator('.hscl-table-wrap .hscl-order').nth(1).evaluate(el => {
	const wrap = el.closest('.hscl-table-wrap');
	const rect = el.getBoundingClientRect();
	return rect.left >= wrap.querySelector('thead th:first-child').getBoundingClientRect().right - 1 && rect.right <= wrap.getBoundingClientRect().right + 1;
}), 'Focused sort link scrolls clear of the sticky card column');
await page.locator('.hscl-table-wrap').evaluate(el => { el.scrollLeft = 0; });
await page.screenshot({ path: `${shots}/table-375.png`, animations: 'disabled' });
// Cards of one row stand on one line: the same picture box, the card at its bottom, the names level.
await page.setViewportSize({ width: 1280, height: 900 });
await page.goto(`${base}/library/`);
const row = await page.evaluate(() => {
	const cards = [...document.querySelectorAll('.hscl-grid .hscl-card')];
	const top = cards[0].getBoundingClientRect().top;
	const first = cards.filter(c => Math.abs(c.getBoundingClientRect().top - top) < 2);
	return first.map(c => {
		const image = c.querySelector('.hscl-card__link img').getBoundingClientRect();
		const bottom = image.bottom;
		return [bottom, c.querySelector('.hscl-card__name').getBoundingClientRect().top, ...Array.from(c.querySelectorAll('.hscl-card__stats span'), el => el.getBoundingClientRect().top)];
	});
});
check(row.length >= 5 && row.every(([bottom, name]) => Math.abs(bottom - row[0][0]) < 1 && Math.abs(name - row[0][1]) < 1), 'Cards and names of a row line up: ' + JSON.stringify(row));
check(row.every(coords => coords.slice(2).every((top, k) => Math.abs(top - row[0][k + 2]) < 1)), 'First row metrics align');
// The whole grid card leads to the card page; the site lightbox lives on the card page itself.
check(await page.locator('.hscl-grid .hscl-card__zoom, .hscl-grid [data-hs-lightbox]').count() === 0, 'Constructed grid has no lightbox triggers');
const responsive = page.locator('.hscl-grid img[src*="/v1/renders/"][src*="_256.webp"]');
check(await responsive.evaluateAll(imgs => imgs.every(img => img.srcset.includes('256w') && img.srcset.includes('512w') && img.sizes && img.decoding === 'async')), 'Grid offers both responsive WebP candidates without requesting full');
const firstCardHref = await page.locator('.hscl-grid .hscl-card__link').first().getAttribute('href');
await Promise.all([page.waitForURL(firstCardHref), page.locator('.hscl-grid .hscl-card img').first().click()]);
check(!(await page.locator('dialog.hs-lightbox[open]').count()), 'Clicking a card image in the grid opens the card page, not the lightbox');
const zoom = page.locator('.hscl-detail__card .hscl-card__zoom').first();
const full = await zoom.getAttribute('href');
await zoom.click();
await page.waitForSelector('dialog.hs-lightbox[open]');
check(await page.locator('dialog.hs-lightbox .hs-lightbox__image').evaluate((img, href) => img.getAttribute('src') === href, full) && page.url() === firstCardHref, 'The card page picture opens full size in the lightbox: ' + full);
await page.keyboard.press('Escape');
await page.waitForSelector('dialog.hs-lightbox[open]', { state: 'detached', timeout: 3000 }).catch(() => {});
check(!(await page.locator('dialog.hs-lightbox[open]').count()), 'Escape closes the lightbox');
await page.setViewportSize({ width: 1280, height: 900 });
await zoom.click();
const enlarged = page.locator('dialog[open] .hs-lightbox__image.is-ready');
await enlarged.waitFor();
// Decoding marks the image ready while the opening zoom can still move it.
// Wait for the preview's animation to finish on the full image before hit testing.
await expect.poll(() => enlarged.evaluate(image => image.getAnimations().length)).toBe(0);
await enlarged.click();
check(await enlarged.isVisible(), 'Clicking card art keeps it open');
const artBox = await enlarged.boundingBox();
const frameBox = await page.locator('dialog[open] .hs-lightbox__figure').boundingBox();
check(artBox.x > frameBox.x + 24, 'A vertical image does not occupy the side margin');
await page.mouse.click(artBox.x - 20, artBox.y + artBox.height / 2);
await page.locator('dialog.hs-lightbox[open]').waitFor({ state: 'hidden', timeout: 3000 });
await page.goto(`${base}/library/`);
// The picture filters: crests, crystals, gems and set logos.
check(await page.locator('.hscl-icons--class img').count() === 12 && await page.locator('.hscl-icons--cost img').count() === 8 && await page.locator('.hscl-icons--rarity img').count() === 4, 'Class crests, mana crystals and rarity gems');
await page.locator('.hscl-setpick summary').click();
check(await page.locator('.hscl-setpick ul img').count() > 5 && await page.locator('.hscl-setpick ul').isVisible(), 'The set list opens with set logos');
await page.screenshot({ path: `${shots}/filters-1280.png`, animations: 'disabled' });
await page.keyboard.press('Escape');
check(!(await page.locator('.hscl-setpick[open]').count()) && await page.evaluate(() => document.activeElement?.tagName === 'SUMMARY'), 'Escape closes the set list and keeps the focus on it');
// The header's second row (archetypes and the library) is checked in tests/fixtures/site_header.php: this stack
// does not switch the new header on.
// The integration stack enables all three optional sections. The two feed links live in the footer only.
const expectedTiles = [
	['/standard/assemble/', 'Сборка: что выбрать', 'arcane-intellect-700.webp'],
	['/expansions/', 'Все дополнения', 'deathwing-700.webp'],
	['/archetypes/', 'Архетипы', 'kelthuzad-700.webp'],
	['/library/battlegrounds/', 'Библиотека Полей сражений', 'battlegrounds-820.webp'],
];
const relatedTiles = page.locator('.hscl-related li');
check(await relatedTiles.count() === expectedTiles.length, 'Exactly the four related sections');
for (const [path, label, file] of expectedTiles) {
	const tile = relatedTiles.locator(`a[href="${base}${path}"]`);
	check(await tile.count() === 1 && await tile.locator('.hscl-related__name').innerText() === label, 'Unique section: ' + path);
	const image = tile.locator('.hscl-related__art img');
	check(await image.count() === 1, 'One picture per section: ' + path);
	await image.scrollIntoViewIfNeeded();
	check(await image.evaluate(async (img, src) => {
		await img.decode();
		return img.currentSrc === src && img.naturalWidth > 0 && img.naturalHeight > 0;
	}, `${base}/wp-content/mu-plugins/hs-manacost-category-archive/art/${file}`), 'Section picture loads: ' + file);
}
for (const path of ['/hearthstone-top-decks/', '/category/meta-game/']) {
	check(await page.locator(`.hs-footer a[href="${base}${path}"]`).count() === 1 &&
		await page.locator(`.hscl-related a[href="${base}${path}"]`).count() === 0, 'Feed link stays in the footer: ' + path);
}
// Both icons still point at the old list until the first response arrives.
await page.evaluate(() => {
	document.querySelector('.hscl-icons--class a[href*="class=mage"]').click();
	document.querySelector('.hscl-icons--cost a[href*="cost=3"]').click();
});
await page.waitForURL(url => url.searchParams.get('class') === 'mage' && url.searchParams.get('cost') === '3');
await page.waitForFunction(() => !document.documentElement.hasAttribute('data-hscl-busy'));
check(await page.locator('.hscl-icons--class a[aria-current] img').getAttribute('alt') === 'Маг' &&
	await page.locator('.hscl-icons--cost a[aria-current] .hscl-icons__on').textContent() === '3', 'Rapid class and mana filters compose');
await page.goto(`${base}/library/`);
// A picture that fails twice leaves a quiet placeholder, never a broken-image icon.
const broken = await browser.newContext({ viewport: { width: 1280, height: 900 } });
await broken.route(/^https:\/\/(api\.kolodahearthstone\.com|art\.hearthstonejson\.com)\//, route => route.fulfill({ status: 404, body: '' }));
await broken.route(/hs_tooltip_img=/, route => route.fulfill({ status: 429, body: '' }));
await broken.route(url => !url.href.startsWith(base) && !/kolodahearthstone|hearthstonejson/.test(url.href), route => route.abort());
const failing = await broken.newPage();
await failing.goto(`${base}/library/`);
await failing.waitForFunction(() => document.querySelector('.hscl-grid img')?.classList.contains('is-broken'), null, { timeout: 5000 }).catch(() => {});
check(await failing.locator('.hscl-grid img').first().evaluate(img => img.classList.contains('is-broken') && getComputedStyle(img).opacity === '0' && getComputedStyle(img.parentElement).backgroundColor !== 'rgba(0, 0, 0, 0)'), 'A card that cannot load shows a placeholder');
await failing.goto(`${base}/library/?view=table`);
await failing.waitForTimeout(800);
check(await failing.locator('.hs-alg-tile__art').first().evaluate(img => getComputedStyle(img).visibility === 'hidden' || !img.complete || img.naturalWidth > 0), 'A tile without art keeps its dark row');
await failing.screenshot({ path: `${shots}/broken-art.png`, animations: 'disabled' });
await broken.close();

// Repeated and reverted input while an answer is slow.
await page.close();
page = await desktopPage({ grid: true });
await page.goto(`${base}/library/?rank=diamond&period=7`);
const week = page.locator('select[name="period"]');
check(await week.inputValue() === '7' && await week.getAttribute('data-default') === '' && await page.locator('select[name="rank"]').inputValue() === 'diamond', 'Explicit week and rank are retained in the form');
await page.locator('select[name="rank"]').selectOption('legend');
await page.waitForURL(url => !url.searchParams.has('rank') && url.searchParams.get('period') === '7');
await settled();
check(await week.inputValue() === '7', 'Explicit week survives a rank change');
const slowly = async route => { await new Promise(r => setTimeout(r, 900)); await route.continue().catch(() => {}); };
await page.goto(`${base}/library/?view=table`);
const mageTable = url => url.searchParams.get('class') === 'mage' && url.searchParams.get('view') === 'table' && !url.searchParams.has('sort');
await page.route(mageTable, slowly);
await Promise.all([page.waitForRequest(request => mageTable(new URL(request.url()))), pick(page, 'class', 'mage').evaluate(a => a.click())]);
await page.locator('.hscl-order[href*="sort=copies"]').evaluate(a => a.click());
await page.waitForURL(url => url.searchParams.get('sort') === 'copies');
await settled();
check(new URL(page.url()).searchParams.get('class') === 'mage' && await page.locator('.hscl-table').count() === 1, 'Heading keeps pending class filter');
await page.unroute(mageTable);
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
await pick(page, 'class', 'mage').click();
await page.waitForTimeout(150);
await pick(page, 'class', '').click();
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
await pick(page, 'class', 'mage').click();
await page.waitForURL(/class=mage$/);
await page.route(/\/library\/\?class=priest$/, slowly);
await pick(page, 'class', 'priest').click();
await page.waitForTimeout(150);
await pick(page, 'class', 'mage').click();
await page.waitForTimeout(1400);
check(/class=mage$/.test(page.url()) && await page.locator('.hscl-card').count() === await fullCount(`${base}/library/?class=mage`) && await marked(), 'A list interrupted while appending stays whole when the newer choice is reverted');
await page.unroute(/\/library\/\?class=priest$/);
// Back then Forward while the earlier list is still loading: Forward lands on the list on screen and the
// pending answer is dropped. The memory cache is aged past its ten minutes so Back has to load.
await page.goto(`${base}/library/`);
await page.waitForLoadState('load');
await page.evaluate(() => { window.hsclMarker = 1; });
await pick(page, 'class', 'hunter').click();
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
			document.querySelector('.hscl-icons--class a[href*="class=priest"]').click();
			document.querySelector('.hscl-icons--class a[href*="class=mage"]').click();
		}
	}).observe(document.getElementById('hscl-root'), { childList: true, subtree: true });
}, allFirst);
await pick(page, 'class', 'mage').click();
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
await pick(page, 'class', 'mage').click();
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

// Type again between saving the old scroll position and pushing the first search.
// Queue the input timer ahead of the pending push without relying on network timing.
{
	const race = await context.newPage();
	await race.goto(`${base}/library/`);
	const before = await race.evaluate(() => {
		const replace = history.replaceState.bind(history);
		replace({ ...history.state, y: -1, hsclOrder: { marker: 42 } }, '', location.href);
		const type = value => {
			const field = document.querySelector('.hscl-filters input[name="q"]');
			field.value = value;
			field.dispatchEvent(new Event('input', { bubbles: true }));
		};
		history.replaceState = (...args) => {
			replace(...args);
			if (location.search || !args[0]?.hscl) return;
			history.replaceState = replace;
			const timer = window.setTimeout;
			window.setTimeout = callback => timer(callback, 0);
			try { type('ab'); } finally { window.setTimeout = timer; }
		};
		type('a');
		return history.length;
	});
	await race.waitForURL(/q=ab/);
	check(await race.evaluate(() => history.length) === before + 1, 'Interrupted search keeps a separate history entry');
	await race.goBack();
	await race.waitForURL(`${base}/library/`);
	check(await race.evaluate(() => history.state?.hsclOrder?.marker === 42 && history.state.y >= 0), 'Back restores the original library order and position');
	await race.close();
	await page.bringToFront();
}

// Back from a card page returns to the filtered list where it was scrolled (the browser restores scroll).
await page.goto(`${base}/library/`);
await pick(page, 'class', 'mage').click();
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
tags = await head(page);
check(tags.canonical.join() === base + '/library/?page=2' && (await page.title()).includes('страница 2'), 'The head follows the list page: ' + tags.canonical.join());
check(await page.waitForFunction(() => Math.abs(document.getElementById('hscl-results').getBoundingClientRect().top - 84) <= 2, null, { timeout: 3000 }).then(() => true, () => false), 'The new page starts at the top of the list');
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
const wildTab = page.locator('.hscl-modes a', { hasText: 'Вольный' });
await wildTab.hover();
// The colour transition and the pointer-intent fetch finish independently.
const hoverCheck = 'Hover keeps white text on a dark mode';
await expect.poll(() => wildTab.evaluate(link => {
	const style = getComputedStyle(link);
	return {
		hovered: link.matches(':hover:not([aria-current])'),
		moving: link.getAnimations().some(animation => ['color', 'background-color'].includes(animation.transitionProperty)),
		background: style.backgroundColor,
		color: style.color,
	};
}), { message: hoverCheck, timeout: 3000 }).toEqual({
	hovered: true, moving: false, background: 'rgb(36, 83, 108)', color: 'rgb(255, 255, 255)',
});
report.checks.push(hoverCheck);
const prefetchCheck = 'Hovering a tab prefetches it';
await expect.poll(() => fetches.some(u => u.endsWith('/library/wild/')), { message: prefetchCheck, timeout: 3000 }).toBe(true);
report.checks.push(prefetchCheck);
const prefetched = fetches.length;
await wildTab.click();
await page.waitForURL(`${base}/library/wild/`);
await settled();
check(fetches.length === prefetched && await marked(), 'The prefetched tab opens without another request or a reload: ' + JSON.stringify(fetches));
check((await page.locator('h1').textContent()).includes('Вольного') && await page.locator('.hscl-modes [aria-current="page"]').textContent() === 'Вольный', 'Wild tab shows the Wild list');
check(await page.title() === await freshTitle(`${base}/library/wild/`), 'Tab title follows');
await page.waitForTimeout(300);
const bar = await page.evaluate(() => { const b = document.querySelector('.hscl-modes .hscl-tabbar').getBoundingClientRect(); const a = document.querySelector('.hscl-modes a[aria-current]').getBoundingClientRect(); return [Math.abs(b.left - a.left), Math.abs(b.width - a.width), Math.abs(b.height - a.height), Math.abs(b.bottom - a.bottom)]; });
check(bar.every(d => d < 1.5), 'The selection fills the current tab: ' + bar.join(','));
await page.screenshot({ path: `${shots}/wild-after-tab.png`, animations: 'disabled' });
// Slow answers show the loading state over the old list.
await page.route(/\/library\/wild\/\?class=hunter/, async route => { await new Promise(r => setTimeout(r, 900)); await route.continue(); });
await pick(page, 'class', 'hunter').click();
await page.waitForSelector('#hs-card-library.hscl-loading[aria-busy="true"]');
check(await page.locator('.hscl-results .hscl-card').first().evaluate(card => getComputedStyle(card, '::before').content !== 'none'), 'Slow responses paint a skeleton in the existing card grid');
await page.screenshot({ path: `${shots}/wild-loading.png` });
await page.waitForURL(/class=hunter/);
await settled();
check(await page.locator('#hs-card-library[aria-busy]').count() === 0 && await marked(), 'Loading state while a slow answer comes, then the list');
await page.unroute(/\/library\/wild\/\?class=hunter/);
await page.waitForFunction(() => document.getElementById('hscl-live')?.textContent.includes('Найдено'), null, { timeout: 2000 }).catch(() => {});
check((await page.locator('#hscl-live').textContent()).includes('Найдено'), 'A status tells screen readers what the list shows: ' + await page.locator('#hscl-live').textContent());
// The newest choice wins over a slower earlier answer, with one history entry, and nothing shifts meanwhile.
await page.route(url => url.pathname === '/library/wild/' && url.search === '?class=druid', async route => { await new Promise(r => setTimeout(r, 1200)); await route.continue().catch(() => {}); });
const entries = await page.evaluate(() => history.length);
await page.evaluate(() => { window.hsclShift = 0; });
await pick(page, 'class', 'druid').click();
await page.waitForTimeout(150);
await page.locator('select[name="type"]').selectOption({ index: 1 });
await page.waitForURL(url => /class=druid/.test(url) && /type=/.test(url));
await settled();
await page.waitForTimeout(1500);
check(/class=druid/.test(page.url()) && /type=/.test(page.url()) && await page.locator('select[name="type"]').inputValue() !== '' && await marked(), 'A slow earlier answer never replaces the newer choice: ' + page.url());
check(await page.evaluate(() => history.length) === entries + 1, 'The superseded request adds no history entry');
check(await page.evaluate(() => window.hsclShift) < 0.01, 'Nothing shifts with a slow answer: ' + await page.evaluate(() => window.hsclShift));
await page.unroute(/\/library\/wild\/\?class=druid$/);
// The frame budget of a swap is measured in a container of its own: tests/card-library/perf.mjs.

// Keyboard: the mode switch and filters are reachable and show focus.
await page.goto(`${base}/library/`);
await page.locator('.hscl-modes a').first().focus();
await page.keyboard.press('Tab');
check(await page.evaluate(() => document.activeElement?.textContent) === 'Вольный', 'Tab moves along the mode switch');
check(await page.evaluate(() => { const s = getComputedStyle(document.activeElement); return s.outlineStyle !== 'none' && parseFloat(s.outlineWidth) >= 2; }), 'Focus is visible');
await page.locator('input[name="q"]').focus();
await page.keyboard.press('Tab');
check(await page.evaluate(() => document.activeElement?.getAttribute('name')) === 'type', 'Tab reaches the type filter after search');

// Drop the grid's navigation history and decoded images before the card and lightbox scenarios.
// The same context preserves the origin's storage and art routes within the 1 GiB browser limit.
await page.evaluate(() => localStorage.removeItem('hs-decks-view'));
await page.close();

// Card page.
const metadata = 'https://api.hs-manacost.ru/v1/cards/' + fixture.card.id;
const prefix = 'https://api.hs-manacost.ru/v1/renders/' + fixture.card.id + '/';
const variant = kind => ({
	512: { url: prefix + kind + '_512.webp?v=abcd' },
	full: { url: prefix + kind + '.webp?v=abcd' },
});
// A late API response must not push the details below the fold on phones.
for (const kinds of [['normal', 'golden'], ['normal', 'golden', 'diamond', 'signature']]) {
	const delayed = await context.newPage();
	await delayed.setViewportSize({ width: 390, height: 844 });
	let release;
	const gate = new Promise(resolve => { release = resolve; });
	await delayed.route(metadata, async route => {
		await gate;
		const renders = Object.fromEntries(kinds.map(kind => [kind, variant(kind)]));
		await route.fulfill({ headers: { 'Access-Control-Allow-Origin': '*' }, json: { data: { id: fixture.card.id, renders } } });
	});
	await delayed.route(variant('normal')[512].url, route => route.abort());
	await delayed.goto(base + fixture.card.path);
	await delayed.evaluate(() => document.fonts.ready.then(() => true));
	const details = delayed.locator('.hscl-detail__info');
	const top = await details.evaluate(el => el.getBoundingClientRect().top + scrollY);
	check(!await delayed.locator('.hscl-versions').count(), 'Metadata is still pending');
	release();
	await delayed.locator('.hscl-versions [role="status"]').waitFor({ state: 'visible' });
	const pressed = await delayed.locator('.hscl-versions [data-kind]').evaluateAll(nodes =>
		nodes.map(node => node.getAttribute('aria-pressed')));
	assert.deepEqual(pressed, kinds.map(kind => String(kind === 'normal')));
	check(Math.abs(await details.evaluate(el => el.getBoundingClientRect().top + scrollY) - top) < 1,
		'Delayed metadata and failed normal probe keep details stable at 390px for ' + kinds.length + ' finishes');
	await delayed.close();
}
// A fast first click must keep the original bitmap through both network and decode.
{
	const cold = await context.newPage();
	const golden = variant('golden')[512].url;
	await cold.route(metadata, route => route.fulfill({
		headers: { 'Access-Control-Allow-Origin': '*' },
		json: { data: { id: fixture.card.id, renders: { normal: variant('normal'), golden: variant('golden') } } },
	}));
	let release, requests = 0;
	const gate = new Promise(resolve => { release = resolve; });
	await cold.route(golden, async route => {
		requests++;
		await gate;
		await route.fallback();
	});
	await cold.addInitScript(url => {
		const decode = HTMLImageElement.prototype.decode;
		HTMLImageElement.prototype.decode = function () {
			if (this.src !== url || window.rejectGold) return decode.call(this);
			return new Promise((resolve, reject) => { window.rejectGold = reject; });
		};
	}, golden);
	await cold.addInitScript(() => localStorage.setItem('hscl-decks-view', 'cards'));
	await cold.goto(base + fixture.card.path, { waitUntil: 'domcontentloaded' });
	check(await cold.locator('.hscl-decks.hs-view-deckview').count() === 1, 'Default card feed is Deckview');
	const figure = cold.locator('[data-render-id]');
	const gold = figure.locator('[data-kind="golden"]');
	await cold.waitForFunction(url => document.querySelector('[data-render-id] a')?.dataset.zoomMedium === url,
		variant('normal')[512].url);
	const displayed = () => figure.evaluate(el => {
		const img = el.querySelector('img');
		return [img.currentSrc, img.complete && img.naturalWidth > 0, el.querySelector('a').href,
			el.querySelector('[aria-pressed="true"]')?.dataset.kind];
	});
	const original = await displayed();
	check(original[1] && original[3] === 'normal', 'Normal finish is visible before a cold switch');
	await gold.click();
	assert.deepEqual(await displayed(), original);
	release();
	await cold.waitForFunction(() => !!window.rejectGold);
	assert.deepEqual(await displayed(), original);
	await cold.evaluate(() => window.rejectGold(new Error('decode failed')));
	await figure.locator('[role="status"]').waitFor({ state: 'visible' });
	assert.deepEqual(await displayed(), original);
	await gold.click();
	await cold.waitForSelector('[data-kind="golden"][aria-pressed="true"]');
	assert.deepEqual(await displayed(), [golden, true, variant('golden').full.url, 'golden']);
	check(requests <= 2, 'Retry mounts decoded gold without another request');
	await cold.close();
}
page = await desktopPage();
const child = 'CATA_190t14';
const childUrl = 'https://api.hs-manacost.ru/v1/cards/' + child;
const childBase = 'https://api.hs-manacost.ru/v1/renders/' + child + '/normal';
await page.route('https://api.hs-manacost.ru/v1/cards/JAIL_EVENT_100t', route => route.fulfill({
	headers: { 'Access-Control-Allow-Origin': '*' },
	json: { data: { id: 'JAIL_EVENT_100t', collectible: false, name: { ru: 'Мргл?..' }, renders: {} } },
}));
await page.route(childUrl, route => route.fulfill({
	headers: { 'Access-Control-Allow-Origin': '*' },
	json: { data: { id: child, collectible: false, name: { ru: 'Отпрыск Смертокрыла' }, renders: {
		normal: { 256: { url: childBase + '_256.webp?v=abcd' }, 512: { url: childBase + '_512.webp?v=abcd' } }
	} } },
}));
await page.route(metadata, route => route.fulfill({
	headers: { 'Access-Control-Allow-Origin': '*' },
	json: { data: { id: fixture.card.id, token_ids: [child, 'JAIL_EVENT_100t', child, '../bad'], renders: { normal: variant('normal'), signature: variant('signature'), golden: null } } },
}));
let renders = 0;
const stylesRequested = new Set();
let extraDeckRequests = 0;
let uploadedDeckRequests = 0;
await page.route('https://api.decks.hs-manacost.ru/render**', route => {
	renders++;
	stylesRequested.add(new URL(route.request().url()).searchParams.get('image_style'));
	if (route.request().url().includes('AAECAwQFBgcJ')) extraDeckRequests++;
	if (route.request().url().includes('AAECAwQFBgcK')) uploadedDeckRequests++;
	return route.fulfill({ headers: { 'Access-Control-Allow-Origin': '*' }, json: {
		success: true, image_style: 'parchment', image_url: 'https://api.decks.hs-manacost.ru/static/generated/test.jpg'
	} });
});
await page.route('https://api.decks.hs-manacost.ru/static/generated/test.jpg', route => route.fulfill({
	contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="600" height="1800"/>'
}));
// A standalone article shortcode below the fold has no switch or feed wrapper.
const articlePath = `${base}/deckview-article-test/`;
await page.route(articlePath, async route => {
	const source = await route.fetch({ url: base + fixture.card.path });
	const html = (await source.text()).replace(/<body[^>]*>/i, match => match +
		'<script>delete window.IntersectionObserver;</script>' +
		'<div class="hs-decks-container hs-decks-container-random"><div id="decks-grid" class="hs-decks-grid hs-decks-grid-random" data-per-page="1">' +
		'<div class="deck-card"><div class="deck-header">Случайная колода</div><div class="deck-image"><img src="https://api.decks.hs-manacost.ru/static/generated/test.jpg" alt=""></div></div>' +
		'<div class="deck-card">Другая страница</div></div></div>' +
		'<div class="tagdiv-type"><div class="hs-single-deck-container" id="uploaded-deck" style="max-width:600px">' +
		'<div class="deck-card deck-single"><div class="deck-header"><h3 class="deck-title">Колода с картинкой редактора</h3></div>' +
		'<div class="deck-image"><img src="https://api.decks.hs-manacost.ru/static/generated/test.jpg" width="600" height="1800" alt=""></div>' +
		'<div class="deck-actions"><button class="copy-code-btn" data-code="AAECAwQFBgcK">Код</button></div></div></div></div>' +
		'<div class="hs-single-deck-container" id="bare-deck" style="margin-top:300vh;max-width:600px">' +
		'<div class="deck-card deck-single"><div class="deck-header"><h3 class="deck-title">Колода в статье</h3></div><div class="deck-image">Fallback</div>' +
		'<div class="deck-actions"><button class="copy-code-btn" data-code="AAECAwQFBgcI">Код</button></div><div class="deck-list-row">List</div></div></div>' +
		'<div class="hs-single-deck-container"><div class="deck-card deck-single"><input class="deck-code-input" value="AAECAwQFBgcJ"></div></div>');
	await route.fulfill({ response: source, body: html });
});
await page.goto(articlePath);
await page.locator('.hs-single-deck-container .hs-deckview img').first().waitFor();
// The picture the editor uploaded with the deck is never swapped for Deckview.
const uploaded = page.locator('#uploaded-deck .deck-single');
check(await uploaded.locator('.deck-image img').isVisible() && await uploaded.locator('.hs-deckview').count() === 0 &&
	uploadedDeckRequests === 0, 'An article keeps the uploaded deck picture');
check(await uploaded.evaluate(card => {
	const box = card.querySelector('.deck-image');
	const image = box.querySelector('img');
	return Math.abs(image.clientWidth - card.clientWidth) <= 1 && Math.abs(box.clientHeight - image.clientHeight) <= 1 &&
		Math.abs(image.clientHeight / image.clientWidth - image.naturalHeight / image.naturalWidth) < 0.02 &&
		card.scrollHeight <= card.clientHeight;
}), 'An article block takes the full size of the uploaded picture without bands around it');
const single = page.locator('#bare-deck .deck-single');
await single.locator('.hs-deckview img').waitFor();
const random = page.locator('.hs-decks-grid-random .deck-card');
await expect(random.last()).toBeHidden();
check(await random.first().evaluate(card => card.offsetHeight <= innerHeight && card.querySelector('.deck-image').clientHeight > 0),
	'Pagination keeps the random deck image visible and fitted');
check(extraDeckRequests === 0, 'Without IntersectionObserver only the first deck is requested');
check(await page.evaluate(() => scrollY === 0) && !await single.locator('.deck-image').isVisible(), 'Article Deckview starts before scrolling without a switch');
check(await single.evaluate(card => card.offsetHeight <= innerHeight && card.scrollHeight <= card.clientHeight &&
	card.querySelector('.hs-deckview img').height > 0 && card.querySelector('.copy-code-btn').getBoundingClientRect().bottom <= card.getBoundingClientRect().bottom),
	'Article Deckview fits with its copy button');
// A feed card has extra rows below the preview. Exercise that markup outside the library.
await page.setViewportSize({ width: 1024, height: 768 });
check(await single.evaluate(card => {
	const feed = document.createElement('div');
	feed.className = 'hs-decks-container-server hs-view-deckview';
	feed.innerHTML = '<div class="hs-decks-grid"></div>';
	const grid = feed.firstElementChild;
	const item = card.cloneNode(true);
	item.classList.remove('deck-single');
	item.insertAdjacentHTML('beforeend', '<div class="deck-stats deck-stats-modern">30 игр</div><a class="deck-archetype-link" href="#">Об архетипе</a>');
	for (let i = 0; i < 4; i++) grid.append(item.cloneNode(true));
	document.body.append(feed);
	const [first, , third, fourth] = grid.children;
	const link = first.querySelector('.deck-archetype-link');
	const fits = first.offsetTop === third.offsetTop && fourth.offsetTop >= first.offsetTop + first.offsetHeight &&
		first.offsetHeight <= innerHeight && first.querySelector('.hs-deckview img').height > 0 &&
		link.getBoundingClientRect().bottom <= first.getBoundingClientRect().bottom;
	const header = first.querySelector('.deck-header');
	const title = header.querySelector('.deck-title');
	title.style.fontSize = '200%';
	title.textContent = 'Длинное название колоды Рыцаря Смерти '.repeat(5);
	const readable = header.scrollHeight <= header.clientHeight &&
		header.getBoundingClientRect().bottom <= first.querySelector('.hs-deckview').getBoundingClientRect().top;
	first.scrollTop = first.scrollHeight;
	const reachable = link.getBoundingClientRect().bottom <= first.getBoundingClientRect().bottom &&
		(first.scrollHeight <= first.clientHeight || getComputedStyle(first).overflowY === 'auto');
	feed.remove();
	return fits && readable && reachable;
}), 'Feed fits three decks across and keeps actions reachable with enlarged text');
await page.setViewportSize({ width: 1440, height: 1000 });
const preview = single.locator('.hs-deckview img');
await preview.evaluate(async image => {
	image.src = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="720" height="556"/>');
	await image.decode();
});
check(await single.evaluate(card => card.offsetHeight < innerHeight - 200 &&
	card.querySelector('.hs-deckview img').height <= card.querySelector('.hs-deckview').clientWidth),
	'A landscape Deckview does not stretch to fill the screen');
// A deck without its own picture shows Deckview: the feed view saved by the reader does not apply in articles.
for (const saved of ['list', 'cards']) {
	await page.evaluate(view => localStorage.setItem('hs-decks-view', view), saved);
	await page.reload();
	await single.locator('.hs-deckview img').waitFor();
	check(!await single.locator('.deck-list-row').isVisible() && await page.evaluate(() => localStorage.getItem('hs-decks-view')) === saved,
		'Article keeps Deckview with the saved ' + saved + ' feed view');
}
// The main feed already has a saved parchment. Pictures shows individual cards instead.
const feedPath = base + '/deckview-feed-test/';
let brokenFeedPreview = false;
await page.route(feedPath, async route => {
	const source = await route.fetch({ url: base + fixture.card.path });
	const html = (await source.text()).replace(/<body[^>]*>/i, match => match +
		'<div class="hs-decks-container hs-decks-container-server hs-view-deckview">' +
		'<div class="hs-view-toggle"><button class="hs-view-btn" data-view="deckview">Deckview</button>' +
		'<button class="hs-view-btn" data-view="cards">Картинки</button><button class="hs-view-btn" data-view="list">Список</button></div>' +
		'<div class="hs-decks-grid" id="decks-grid" data-server-feed="1"><div class="deck-card">' +
		'<div class="deck-header">Колода</div><div class="deck-image deck-feed-preview"><img src="https://api.decks.hs-manacost.ru/static/generated/test.jpg" alt="Колода"></div>' +
		'<div class="deck-image deck-image--cards"><a class="hs-alg-tile" href="/library/">Озарение</a></div>' +
		'<button class="copy-code-btn" data-code="AAECAwQFBgcJ">Код</button><div class="deck-list-row">Список</div></div></div></div>');
	const body = brokenFeedPreview ? html.replace('<img src="https://api.decks.hs-manacost.ru/static/generated/test.jpg" alt="Колода"',
		'<img class="deck-img-clickable" src="data:image/png,invalid" srcset="data:image/png,invalid 1x" data-fallback="https://api.decks.hs-manacost.ru/static/generated/test.jpg" alt="Колода"') : html;
	await route.fulfill({ response: source, body });
});
await page.evaluate(() => localStorage.setItem('hs-decks-feed-view', 'cards'));
await page.goto(feedPath);
const feedButton = view => page.locator('.hs-view-toggle [data-view="' + view + '"]');
const storedImage = page.locator('#decks-grid .deck-feed-preview');
const cardTiles = page.locator('#decks-grid .deck-image--cards');
await expect(feedButton('deckview')).toHaveAttribute('aria-pressed', 'true');
await expect(storedImage).toBeVisible();
await expect(cardTiles).toBeHidden();
await feedButton('cards').press('Enter');
await expect(cardTiles).toBeVisible();
await expect(storedImage).toBeHidden();
await page.reload();
await expect(feedButton('cards')).toHaveAttribute('aria-pressed', 'true');
await expect(cardTiles).toBeVisible();
await feedButton('list').press('Enter');
await expect(page.locator('#decks-grid .deck-list-row')).toBeVisible();
await expect(cardTiles).toBeHidden();
await feedButton('deckview').press('Enter');
await expect(storedImage).toBeVisible();
brokenFeedPreview = true;
await page.reload();
await expect.poll(() => storedImage.locator('img').evaluate(image => image.naturalWidth)).toBe(600);
check(extraDeckRequests === 0, 'Saved feed previews require no duplicate Deckview request');
// A saved feed choice should not switch the card library away from its default.
await page.goto(base + fixture.card.path);
await expect(page.locator('.hscl-builds [data-view="deckview"]')).toHaveAttribute('aria-pressed', 'true');
await expect(page.locator('.hscl-decks .hs-deckview img')).toBeVisible();
await page.locator('.hscl-builds [data-view="cards"]').press('Enter');
// The card page below counts its own Deckview requests.
renders = 0;
await page.evaluate(() => localStorage.setItem('hs-decks-view-v2', 'list'));
response = await page.goto(`${base}${fixture.card.path}`);
const versions = page.locator('.hscl-versions [data-kind]');
await versions.first().waitFor();
check(await versions.count() === 2, 'Only available finishes appear');
check(!await page.locator('[data-render-id] video, .hscl-versions button:not([data-kind])').count(), 'Finishes have no playback controls');
await page.waitForFunction(url => performance.getEntriesByName(url).length > 0, variant('signature')[512].url);
const createdCards = page.locator('.hscl-created .hs-card-tooltip');
await createdCards.waitFor();
const otherRank = page.locator('[aria-labelledby="hscl-rank"] a:not([aria-current])').first();
await otherRank.press('Enter');
await page.waitForURL(/\?rank=/);
await settled();
check(await versions.count() === 2 && await createdCards.count() === 1, 'Card finishes and the cards it creates survive a rank change');
await page.goBack();
await settled();
check(await versions.count() === 2 && await createdCards.count() === 1, 'Back restores the card finishes and the cards it creates');
await versions.last().press('Enter');
await page.waitForSelector('.hscl-versions [data-kind="signature"][aria-pressed="true"]');
check(await versions.first().evaluate(button => {
	button.click();
	const normal = button.getAttribute('aria-pressed') === 'true';
	button.nextElementSibling.click();
	return normal && button.nextElementSibling.getAttribute('aria-pressed') === 'true';
}), 'Warm switches commit synchronously in both directions');
check(await page.locator('[data-render-id] a').getAttribute('href') === prefix + 'signature.webp?v=abcd', 'Zoom follows the selected finish');
// A thumbnail error must not consume the independent lightbox retries.
const detailZoom = page.locator('[data-render-id] a').first();
const thumbnail = detailZoom.locator('img');
const missing = prefix + 'missing_256.webp?v=abcd';
const failImage = route => route.fulfill({ status: 404, body: '' });
await page.route(missing, failImage);
const legacy = await detailZoom.getAttribute('data-zoom-legacy');
await thumbnail.evaluate((img, args) => {
	img.removeAttribute('srcset');
	img.dataset.fallback = args.legacy;
	img.src = args.missing;
}, { missing, legacy });
await page.waitForFunction(url => {
	const img = document.querySelector('[data-render-id] img');
	return img.src === url && img.complete && img.naturalWidth > 0;
}, legacy);
check(await detailZoom.getAttribute('href') === variant('signature').full.url, '404 thumbnail preserves full zoom');
const medium = variant('signature')[512].url;
check(await detailZoom.getAttribute('data-zoom-medium') === medium, 'Zoom medium follows signature');
// The probe has already decoded medium. Use a fresh cache key to force a real second 404.
const missingMedium = medium.replace('v=abcd', 'v=dead');
await page.route(variant('signature').full.url, failImage);
for (const expected of [medium, legacy]) {
	if (expected === legacy) {
		await page.route(missingMedium, failImage);
		await detailZoom.evaluate((a, src) => { a.dataset.zoomMedium = src; }, missingMedium);
	}
	await detailZoom.press('Enter');
	await page.waitForSelector('dialog.hs-lightbox[open] .hs-lightbox__image.is-ready');
	const actual = await page.locator('dialog.hs-lightbox[open] .hs-lightbox__image').evaluate(img => img.src);
	assert.equal(actual, new URL(expected, base).href, '404 zoom retries ' + expected);
	check(await page.locator('dialog[open] .hs-lightbox__original').getAttribute('href') === actual, 'Original link tracks retry');
	await page.keyboard.press('Escape');
	await page.locator('dialog.hs-lightbox[open]').waitFor({ state: 'hidden' });
}
await page.unroute(missingMedium);
await page.unroute(variant('signature').full.url);
await page.unroute(missing);
const created = page.locator('.hscl-created .hs-card-tooltip');
await created.waitFor();
check(await page.locator('#hs-card-library :is([data-token-id="JAIL_EVENT_100t"], [src*="JAIL_EVENT_100t"], [srcset*="JAIL_EVENT_100t"], [href*="JAIL_EVENT_100t"], [data-image*="JAIL_EVENT_100t"])').count() === 0, 'No thumbnail or lightbox for the artless token');
check(await created.count() === 1 && await created.getAttribute('data-image') === childBase + '_256.webp?v=abcd', 'One published token with tooltip');
const childThumb = childBase + '_256.webp?v=abcd';
const childMedium = childBase + '_512.webp?v=abcd';
await page.route(childThumb, failImage);
await page.reload();
await created.locator('img').scrollIntoViewIfNeeded();
await page.waitForFunction(url => {
	const img = document.querySelector('.hscl-created img');
	return img?.src === url && img.naturalWidth > 0;
}, childMedium);
// A server-generated token also appears in token_ids, with a newer version.
await page.evaluate(id => sessionStorage.removeItem('hscl:metadata:' + id), child);
await page.route(childUrl, async route => {
	await page.locator('.hscl-media .hscl-token').first().evaluate((box, { child, childBase }) => {
		box.dataset.tokenId = child;
		const img = box.querySelector('img');
		img.sizes = '256px';
		img.srcset = childBase + '_256.webp?v=dead 256w, ' + childBase + '_512.webp?v=dead 512w';
	}, { child, childBase });
	await route.fallback();
}, { times: 1 });
const retry404 = page.waitForResponse(res => res.url() === childThumb && res.status() === 404);
await page.reload();
const reused = page.locator(`[data-token-id="${child}"] img`);
await reused.scrollIntoViewIfNeeded();
await retry404;
await page.waitForFunction(({ child, childMedium }) => {
	const img = document.querySelector(`[data-token-id="${child}"] img`);
	return img?.currentSrc === childMedium && img.complete && img.naturalWidth > 0;
}, { child, childMedium });
check(await reused.count() === 1 && !await reused.evaluate(img => img.hasAttribute('sizes') || img.hasAttribute('srcset')), 'Existing token uses fresh 512 after 256 fails');
let releaseMedium;
const holdMedium = new Promise(resolve => { releaseMedium = resolve; });
await page.route(childMedium, async route => {
	await holdMedium;
	await failImage(route);
});
await page.reload({ waitUntil: 'domcontentloaded' });
await created.locator('img').scrollIntoViewIfNeeded();
releaseMedium();
await page.locator('.hscl-created').waitFor({ state: 'detached' });
await page.unroute(childThumb);
await page.unroute(childMedium);
await page.unroute(childUrl);
await page.unroute(metadata);
check(response.status() === 200 && (await page.locator('h1').textContent()).trim() === fixture.card.name, 'Card page heading');
check(await page.locator('.hscl-related img').evaluateAll(images => images.length > 1 && new Set(images.map(image => image.src)).size === images.length), 'Detail banners use different artwork');
check(await page.locator('.hscl-detail img').first().evaluate(img => img.complete && img.naturalWidth > 0), 'Card art loads');
check((await page.locator('#hs-card-library').textContent()).includes('Статистика в колодах'), 'Card statistics');
check(await page.locator('.hscl-media .hscl-gallery').count() === 1 && await page.locator('.hscl-media .hscl-gallery .hscl-token').count() === 2, 'Illustrations and tokens share one gallery');
check(await page.locator('.hscl-media .hscl-gallery').evaluate(gallery => {
	const [art, token] = [gallery.querySelector('figure'), gallery.querySelector('.hscl-token')];
	return Math.abs(art.getBoundingClientRect().top - token.getBoundingClientRect().top) < 2 && !gallery.textContent.includes('EX1_');
}), 'The token starts beside the art with no technical codes');
const illustration = page.locator('.hscl-gallery .hscl-illustration img').first();
await illustration.press('Enter');
await page.waitForSelector('dialog.hs-lightbox[open]');
check(await page.locator('dialog.hs-lightbox .hs-lightbox__image').getAttribute('src') === await illustration.getAttribute('src'), 'Illustration opens from keyboard without a provider link');
{
	const viewer = page.locator('dialog.hs-lightbox[open]');
	const original = viewer.locator('.hs-lightbox__original');
	const first = await original.getAttribute('href');
	check(await viewer.locator('.hs-lightbox__next').isVisible(), 'Card gallery offers navigation');
	await page.keyboard.press('ArrowRight');
	const second = await original.getAttribute('href');
	check(second !== first && await page.locator('.hscl-media .hscl-gallery').evaluate((gallery, url) =>
		Array.from(gallery.querySelectorAll('img')).some(img => (img.closest('a')?.href || img.currentSrc || img.src) === url), second),
		'Right arrow stays in the same card gallery');
	await page.keyboard.press('ArrowLeft');
	check(await original.getAttribute('href') === first, 'Left arrow returns to the card illustration');
}
await page.keyboard.press('Escape');
await page.locator('dialog.hs-lightbox[open]').waitFor({ state: 'hidden' });
tags = await head(page);
check(local(tags.canonical[0]) === fixture.card.path && !tags.robots.includes('noindex') && tags.description.length >= 70, 'Card page is indexable with its own canonical');
check(renders === 0, 'Saved pictures view skips Deckview');
const deck = page.locator('.hscl-decks[data-hs-decks-embed]');
check(await deck.locator('.deck-image--cards .hs-alg-tile').first().isVisible(), 'The card page embeds feed cards with tiles');
const deckArt = deck.locator('.hs-arch-tiles .hs-alg-tile__art').first();
check(await deckArt.evaluate(img => /\/v1\/tiles\/|\/hs-card-library\/art\/u\//.test(img.src) && !!img.dataset.fallback),
	'Deck rows use framed portraits with a backup crop');
await deckArt.evaluate(img => img.dispatchEvent(new Event('error')));
await expect.poll(() => deckArt.evaluate(img => !img.dataset.fallback && img.complete && img.naturalWidth > 0 && getComputedStyle(img).visibility !== 'hidden')).toBe(true);
await page.locator('.hscl-builds [data-view="list"]').press('Enter');
check(await deck.locator('.deck-list-row').isVisible() && !await deck.locator('.deck-image--cards').isVisible(), 'Keyboard switches to feed rows');
check(await deck.locator('.deck-list-card-art[data-cost="8"] img').isVisible() && await deck.locator('.deck-list-curve').isVisible(), 'The imported list retains card art and the mana curve');
check(await deck.locator('.deck-list-sideboard img[alt="Хранительница тайн"]').isVisible(), 'The imported list retains sideboard cards outside the curve');
check(await deck.locator('.deck-list-card-art img').first().evaluate(img => {
	const frame = img.parentNode.getBoundingClientRect();
	const art = img.getBoundingClientRect();
	return art.left < frame.left && art.right > frame.right && art.bottom > frame.bottom && art.top < frame.top;
}), 'Portrait covers all circle edges even under theme size limits');
check(await deck.locator('.hs-arch-tiles li[data-image] a[href*="/library/"]').count() > 0, 'Deck tiles link to cards and expose a preview');
check(await deck.locator('.deck-code-input, .deck-code-field-label').count() === 0 &&
	await deck.locator('.deck-code-field .copy-code-btn[data-code]').count() === 1, 'Only the copy button exposes the deck code');
await deck.locator('.deck-image').evaluate(node => node.remove());
await page.locator('.hscl-builds [data-view="deckview"]').click();
await deck.locator('.hs-deckview img').first().waitFor();
check(await deck.locator('.deck-header + .hs-deckview').count() === 1, 'No original thumbnail needed');
// The fixture has one deck. Exercise a full row with a long title and tall render.
const grid = deck.locator('.hs-decks-grid');
await grid.evaluate(node => {
	const card = node.querySelector('.deck-card');
	for (let i = 0; i < 3; i++) node.append(card.cloneNode(true));
	node.children[2].querySelector('.deck-title > *').textContent = 'Стегодон Геренн Рыцарь Смерти';
});
for (const [width, height, columns] of [[1440, 900, 3], [1024, 768, 3], [1019, 768, 2], [768, 1024, 2], [540, 720, 2], [539, 720, 1], [390, 844, 1], [320, 640, 1]]) {
	await page.setViewportSize({ width, height });
	const layout = await grid.evaluate(node => {
		const decks = [...node.querySelectorAll('.deck-card')];
		const cards = decks.map(card => card.getBoundingClientRect());
		const row = cards.filter(card => card.top === cards[0].top);
		const bottom = Math.max(...row.map(card => card.bottom));
		return {
			columns: row.length,
			wrapped: cards.length === 4 && cards[row.length]?.top >= bottom,
			bottom: bottom - node.closest('.hscl-builds').getBoundingClientRect().top,
			overflow: node.scrollWidth - node.clientWidth,
			visible: decks.every(card => {
				const link = card.querySelector('.hs-deckview');
				const image = link.querySelector('img');
				return image.height > 0 && image.height <= link.clientHeight &&
					link.getBoundingClientRect().top >= card.querySelector('.deck-meta').getBoundingClientRect().bottom;
			}),
		};
	});
	check(layout.columns === columns && layout.wrapped && layout.overflow === 0 && layout.visible, 'Deck layout at ' + width);
	if (columns === 3) check(layout.bottom <= height, 'Full Deckview row fits at ' + width);
}
await grid.evaluate(node => node.querySelectorAll('.deck-card ~ .deck-card').forEach(card => card.remove()));
await page.setViewportSize({ width: 1440, height: 1000 });
check(stylesRequested.size === 1 && stylesRequested.has('parchment'), 'Only request the Deckview parchment template');
await deck.locator('.deck-header').evaluate(header => Promise.all(header.getAnimations().map(a => a.finished)));
check(await deck.evaluate(card => card.querySelector('.hs-deckview').getBoundingClientRect().top -
	card.querySelector('.deck-header').getBoundingClientRect().bottom >= 12), 'Gap between chips and parchment');
check(renders === 1 && await page.evaluate(() => localStorage.getItem('hscl-decks-view-v2') === 'deckview' && localStorage.getItem('hs-decks-view-v2') === 'list'), 'Deckview loads on demand and persists independently');
await page.locator('.hscl-builds [data-view="list"]').click();
// Simulate two decoders that never finish and shorten only their watchdogs.
await page.evaluate(() => {
	const host = document.createElement('div');
	host.id = 'deck-timeout-test';
	host.className = 'hs-view-deckview';
	host.style.cssText = 'position:fixed;top:0;left:0;width:90px;z-index:1000';
	const decode = HTMLImageElement.prototype.decode;
	const timeout = window.setTimeout;
	let stalls = 2;
	HTMLImageElement.prototype.decode = function () {
		if (this.src.endsWith('/generated/test.jpg') && stalls-- > 0) return new Promise(() => {});
		return decode.call(this);
	};
	window.setTimeout = (fn, delay, ...args) => timeout(fn, delay === 10000 ? 150 : delay, ...args);
	window.restoreDeckTest = () => {
		HTMLImageElement.prototype.decode = decode;
		window.setTimeout = timeout;
		host.remove();
	};
	const code = document.querySelector('.hscl-builds .copy-code-btn[data-code]').dataset.code;
	for (let i = 0; i < 3; i++) {
		const item = document.createElement('div');
		item.className = 'deck-card';
		item.style.cssText = 'height:20px;overflow:hidden';
		item.innerHTML = '<input class="deck-code-input">';
		item.firstChild.value = code;
		host.append(item);
	}
	document.body.append(host);
	host.dispatchEvent(new Event('hs:deckview', { bubbles: true }));
});
await page.waitForSelector('#deck-timeout-test .deck-card:last-child .hs-deckview', { state: 'attached' });
check(await page.locator('#deck-timeout-test .hs-deckview').count() === 1, 'Two stalled pictures release both queue slots');
await page.evaluate(() => window.restoreDeckTest());
const formatPicker = page.locator('.hscl-stat-controls button');
const deckStatsStack = page.locator('.hscl-stat-stack');
check(await formatPicker.count() >= 1 && await deckStatsStack.locator('.hscl-metrics:visible').count() === 1 &&
	!await deckStatsStack.locator('meter:visible').count(), 'One constructed format without visible meters');
if (await formatPicker.count() > 1) {
	const height = (await deckStatsStack.boundingBox()).height;
	await formatPicker.last().press('Space');
	check(await formatPicker.last().getAttribute('aria-pressed') === 'true' &&
		await deckStatsStack.locator('.hscl-metrics:visible').count() === 1 &&
		(await deckStatsStack.boundingBox()).height === height, 'Keyboard changes format without shifting the next section');
	await formatPicker.first().click();
}
const rankLink = page.locator('[aria-labelledby="hscl-rank"] a:not([aria-current])').first();
check(await rankLink.count() === 1, 'The card page offers another rank');
{
	await page.evaluate(() => { window.hsclMarker = 1; });
	const rankName = (await rankLink.textContent()).trim();
	await page.evaluate(() => {
		window.rankFrames = [];
		function sampleRank() {
			const rank = document.querySelector('#hscl-rank');
			const section = rank?.closest('section');
			const tables = [...(section?.querySelectorAll('.hscl-metrics') || [])];
			window.rankFrames.push([!!rank?.closest('.hscl-stat-controls'), tables.filter(t => getComputedStyle(t).visibility === 'visible').length]);
			window.rankFrameId = requestAnimationFrame(sampleRank);
		}
		sampleRank();
	});
	await rankLink.click();
	await page.waitForURL(/\?rank=/);
	await settled();
	const frames = await page.evaluate(() => {
		cancelAnimationFrame(window.rankFrameId);
		return window.rankFrames;
	});
	check(frames.length > 1 && frames.every(([ready, count]) => ready && count === 1), 'Only one format is visible in every rank frame: ' + JSON.stringify(frames));
	check(await marked() && (await page.locator('[aria-labelledby="hscl-rank"] a[aria-current]').textContent()).trim() === rankName, 'The rank switch on a card page applies without a reload');
	check(await page.locator('.hscl-builds [data-view="list"]').isVisible() && await deck.locator('.deck-list-row').isVisible(), 'The current view and controls survive a rank change');
	await page.goBack();
	await settled();
	check(page.url() === `${base}${fixture.card.path}` && await marked(), 'Back returns to the default rank');
	check(await deck.locator('.deck-list-row').isVisible() && await page.locator('.hscl-builds [data-view="list"]').getAttribute('aria-pressed') === 'true', 'Back restores the chosen deck view');
	await page.locator('.hscl-builds [data-view="cards"]').click();
	check(await deck.locator('.deck-image--cards').isVisible() && await page.evaluate(() => localStorage.getItem('hscl-decks-view-v2') === 'cards' && localStorage.getItem('hs-decks-view-v2') === 'list'), 'The card page remembers its own view');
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
check(await page.locator('#hscl-results .hscl-overview li').count() >= 5, 'Overview of every kind');
await save(page, 'battlegrounds');
await page.screenshot({ path: `${shots}/battlegrounds-desktop.png`, animations: 'disabled' });
const overviewLinks = () => page.locator('.hscl-section .hscl-card__link').evaluateAll(links => links.map(link => link.href));
const directOverview = await overviewLinks();
await page.goto(base + '/library/');
await page.evaluate(() => {
	const previousResults = document.getElementById('hscl-results');
	const previousHeight = previousResults.getBoundingClientRect().height;
	const observer = new MutationObserver(() => {
		if (previousResults.isConnected && document.querySelector('.hscl-modes a[href$="/battlegrounds/"][aria-current]') && !document.querySelector('.hscl-filters')) {
			window.overviewControlsFirst = true;
			window.heldGrid = previousResults.style.contentVisibility === 'hidden' &&
				Math.abs(parseFloat(previousResults.style.minHeight) - previousHeight) < 1;
		}
		if (!document.querySelector('.hscl-overview')) return;
		window.firstOverviewCards = document.querySelectorAll('.hscl-section .hscl-card__link').length;
		observer.disconnect();
	});
	observer.observe(document.querySelector('#hs-card-library'), { childList: true, subtree: true });
});
await pick(page, 'class', 'mage').focus();
await page.locator('.hscl-modes a[href$="/battlegrounds/"]').evaluate(link => link.click());
await page.waitForURL(base + '/library/battlegrounds/');
await settled();
check(await page.evaluate(() => document.activeElement.matches('.hscl-modes a[aria-current]')), 'Focus moves from the removed class filter to the selected mode');
check(await page.evaluate(() => window.overviewControlsFirst), 'The overview controls update before the card grid is replaced');
check(await page.evaluate(() => window.heldGrid && getComputedStyle(document.getElementById('hscl-results')).contentVisibility !== 'hidden'),
	'The outgoing grid keeps its height without repainting and the new results are visible');
const firstCards = await page.evaluate(() => window.firstOverviewCards);
check(firstCards > 0 && firstCards <= 4 && directOverview.length > firstCards, 'Overview sections share the first tab batch');
assert.deepEqual(await overviewLinks(), directOverview, 'Batched overview preserves every card and its order');
await Promise.all([page.waitForURL(`${base}/library/battlegrounds/minions/`), page.locator('.hscl-overview a').first().click()]);
await settled();
check(page.url() === `${base}/library/battlegrounds/minions/`, 'Overview leads to minions');
check((await head(page)).canonical.join() === page.url(), 'The canonical follows the overview link');
check(await page.getByRole('heading', { name: 'Уровень таверны 1', exact: true }).count() === 1, 'Minions grouped by tavern tier');
await save(page, 'battlegrounds-minions');
await page.setViewportSize({ width: 1280, height: 800 });
const minion = page.locator('[data-minion]').first();
const comparison = page.locator('#hscl-compare');
check(!await page.locator('.hscl-card__stats, #hscl-compare').count(), 'No inline stats or eager panels');
async function addPinnedMenu(view) {
	await view.evaluate(() => {
		const menu = document.createElement('header');
		menu.className = 'hs-hdr';
		menu.style.cssText = 'position:fixed;inset:0 0 auto;height:96px;z-index:2000';
		document.body.append(menu);
	});
}
await addPinnedMenu(page);
for (const position of ['under header', 'second row']) {
	await page.mouse.move(10, 10);
	await minion.evaluate((link, position) => {
		const rect = link.getBoundingClientRect();
		const top = position === 'under header' ? 100 : (innerHeight - rect.height) / 2 + 12;
		window.scrollBy({ top: rect.top - top, behavior: 'instant' });
	}, position);
	await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
	await minion.hover();
	await comparison.waitFor();
	const box = await comparison.boundingBox();
	const card = await minion.boundingBox();
	check(box.y >= 104 && box.y + box.height <= 793 && box.y > card.y,
		'Comparison opens below the card and clears the pinned menu at 1280: ' + position);
	await page.keyboard.press('Escape');
}
await page.mouse.move(10, 10);
await page.locator('.hs-hdr').evaluate(el => el.remove());
await minion.scrollIntoViewIfNeeded();
const minionBox = await minion.boundingBox();
await minion.hover();
await comparison.waitFor();
check((await minion.boundingBox()).y === minionBox.y && await comparison.isVisible(), 'Hover does not move the grid');
check(await comparison.evaluate(el => getComputedStyle(el).backgroundColor === 'rgb(255, 255, 255)' &&
	getComputedStyle(el).backgroundImage === 'none' && getComputedStyle(el.querySelector('.hscl-compare__info')).backgroundColor === 'rgba(0, 0, 0, 0)'), 'One plain surface under the cards and the numbers');
await page.keyboard.press('Escape');
check(!await comparison.count(), 'Escape dismisses comparison');
await minion.evaluate(link => {
	const url = link.querySelector('img').currentSrc;
	link.dataset.minion = JSON.stringify({
		normal: {url, available: true, winrate: 53.1, impact: -0.02, popularity: 0},
		golden: {url, available: false}, tokens: [{url, name: 'Домашняя кошка'}]
	});
});
await minion.press('Space');
check(await comparison.locator('img').count() === 3 && await comparison.locator('.hscl-compare__stats td').first().textContent() === '53,1%' && !await comparison.locator('.is-up').count() &&
	await comparison.locator('.is-down').textContent() === '−' && await comparison.locator('td').nth(1).textContent() === '−0,02' && (await comparison.textContent()).includes('Недостаточно данных'), 'Keyboard shows separate variants, token and missing data');
const goldButton = comparison.locator('.hscl-compare__gold');
const front = () => goldButton.evaluate(button => Number(getComputedStyle(button).zIndex) > Number(getComputedStyle(button.nextElementSibling).zIndex));
check(await goldButton.evaluate(button => button === document.activeElement) && await front(), 'Space focuses and raises golden card');
await page.keyboard.press('Tab');
check(!await front(), 'Leaving keyboard focus restores normal card');
await page.keyboard.press('Shift+Tab');
await page.keyboard.press('Enter');
await page.keyboard.press('Tab');
check(await goldButton.getAttribute('aria-pressed') === 'true' && await front(), 'Enter pins gold after Tab');
await page.keyboard.press('Shift+Tab');
await page.keyboard.press('Space');
await page.keyboard.press('Tab');
check(await goldButton.getAttribute('aria-pressed') === 'false' && !await front(), 'Space unpins gold after Tab');
await comparison.evaluate(el => Promise.all(Array.from(el.querySelectorAll('img'), img => img.decode().catch(() => {}))));
const fanBox = await comparison.locator('.hscl-compare__fan').boundingBox();
await page.mouse.move(fanBox.x + fanBox.width * .971, fanBox.y + fanBox.height * .05);
await page.waitForTimeout(260);
check(await front() && await goldButton.evaluate(el => el.matches(':hover')), 'Upper corner stays active after rotation');
await page.mouse.move(fanBox.x + fanBox.width * .88, fanBox.y + fanBox.height / 2);
await page.waitForSelector('.hscl-compare__gold.is-hover');
check(await front(), 'Hover raises the golden card');
await page.waitForTimeout(230);
check(await comparison.evaluate(el => {
	const blocks = el.querySelectorAll('tbody tr');
	const cards = [...el.querySelectorAll('img')].map(img => img.getBoundingClientRect()).sort((a, b) => a.x - b.x);
	const style = getComputedStyle(el.querySelector('td'));
	if (cards[0].right > cards[1].left || cards[1].right > cards[2].left + 4 || cards.some(r => r.width < 170)) return false;
	if (el.offsetHeight > 320 || style.fontSize !== '18px' || style.fontWeight !== '600') return false;
	if (Array.from(el.querySelectorAll('thead th'), th => th.textContent).join('|') !== 'Версия|Доля побед|Влияние|Популярность') return false;
	return blocks[0].offsetHeight === blocks[1].offsetHeight &&
		[el, el.querySelector('.hscl-compare__art')].every(node => node.scrollHeight <= node.clientHeight);
}), 'Compact stats and three adjacent cards without vertical scrolling at 1280 with token and raised golden card');
await comparison.locator('a').hover();
check(!await front() && (await minion.boundingBox()).y === minionBox.y, 'Leaving the fan restores normal card without moving the grid');
await page.keyboard.press('Escape');
await minion.evaluate(link => {
	const data = JSON.parse(link.dataset.minion);
	link.dataset.minion = JSON.stringify({ normal: data.golden, golden: data.normal, tokens: [] });
});
await minion.press('Space');
check((await comparison.locator('tbody tr').last().textContent()).includes('Золотая') &&
	await comparison.locator('tbody tr').last().locator('td').first().textContent() === '53,1%', 'Golden-only statistics are retained');
await page.keyboard.press('Escape');
const hints = page.getByRole('switch', { name: 'Подсказки при наведении' });
check(await hints.getAttribute('aria-checked') === 'true', 'Hover hints default to on');
await hints.press('Space');
await page.reload();
await minion.hover();
check(await hints.getAttribute('aria-checked') === 'false' && !await comparison.count(), 'Preference survives reload and suppresses mouse previews');
const minionHref = await minion.evaluate(a => a.href);
await minion.click();
await page.waitForURL(minionHref);
await page.goto(base + '/library/battlegrounds/minions/');
await hints.click();
check(await hints.getAttribute('aria-checked') === 'true', 'Restore mouse previews');
await minion.scrollIntoViewIfNeeded();
await minion.hover();
await comparison.waitFor();
check(await minion.getAttribute('aria-describedby') === 'hscl-compare' && await comparison.isVisible(), 'Hover opens the panel again after re-enabling hints');
await page.keyboard.press('Escape');
await page.evaluate(() => { window.hsclMarker = 1; });
await page.locator('select[name="sort"]').selectOption('impact');
await page.waitForURL(/sort=impact/);
await settled();
check(await marked() && await page.locator('.hscl-card').count() > 0, 'Battlegrounds sort applies without a reload');
check((await head(page)).robots.includes('noindex'), 'The sorted list updates robots in place');
await page.evaluate(() => { document.documentElement.dataset.hsTheme = 'dark'; });
await chooseWithKeyboard(page, page.locator('.hscl-kinds a', { hasText: 'Заклинания таверны' }), '.hscl-kinds .hscl-tabbar');
await page.evaluate(() => { delete document.documentElement.dataset.hsTheme; });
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
check(await page.locator('.hscl-metrics dd').count() === 3 && await page.locator('.hscl-detail__text small').count() > 0 && await page.locator('.hscl-metrics meter').count() === 0 && await page.locator('#hs-card-library table').count() === 0 && await overflow(page) <= 0, 'Minion statistics fit without a table');
check(await page.locator('.hscl-detail img').first().evaluate(img => img.complete && img.naturalWidth > 0 && img.srcset.includes('_512.webp')), 'Minion art with a 2x source');
check(!await page.locator('.hscl-media figcaption', { hasText: 'Золотая карта' }).count(), 'No duplicate golden minion in related media');
check(await page.locator('.hscl-gallery a[data-hs-lightbox][href*="BG_ICC_026t"]').count() === 1, 'Related card opens at full size');
await page.locator('.hscl-detail__card a[data-hs-lightbox]').press('Enter');
await page.waitForSelector('dialog.hs-lightbox[open]');
await page.keyboard.press('Escape');
await save(page, 'battlegrounds-card');
{
	const id = await page.locator('[data-render-id]').first().getAttribute('data-render-id');
	const endpoint = 'https://api.hs-manacost.ru/v1/cards/' + id;
	const fallback = page.locator('.hscl-gold-fallback:has(img[src*="/golden/test.png"]) summary');
	await page.evaluate(id => sessionStorage.removeItem('hscl:metadata:' + id), id);
	await page.route(endpoint, route => route.fulfill({ status: 503, headers: { 'Access-Control-Allow-Origin': '*' }, body: '{}' }), { times: 1 });
	await page.reload();
	check(await fallback.isVisible(), 'Gold disclosure remains outside the gallery on API failure');
	await page.evaluate(id => {
		const normal = { 512: { url: 'https://api.hs-manacost.ru/v1/renders/' + id + '/normal_512.webp?v=aaa' } };
		sessionStorage.setItem('hscl:metadata:' + id, JSON.stringify({ data: { id, renders: { normal } }, expires: Date.now() + 60000 }));
	}, id);
	await page.reload();
	await page.locator('.hscl-versions').waitFor({ state: 'attached' });
	check(await fallback.isVisible(), 'Normal-only metadata retains gold disclosure');

	const golden = 'https://api.hs-manacost.ru/v1/renders/' + id + '/golden_512.webp?v=bbb';
	await page.evaluate(({ id, golden }) => {
		const key = 'hscl:metadata:' + id;
		const cached = JSON.parse(sessionStorage.getItem(key));
		cached.data.renders.golden = { 512: { url: golden } };
		sessionStorage.setItem(key, JSON.stringify(cached));
	}, { id, golden });
	let release;
	const gate = new Promise(resolve => { release = resolve; });
	// Deliver differently proportioned fallback art only after measuring the open disclosure.
	await page.route('https://api.kolodahearthstone.com/uploads/golden/test.png', async route => {
		await gate;
		await route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="404" height="558"/>' });
	}, { times: 1 });
	await page.route(golden, async route => {
		await gate;
		await route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="256" height="388"/>' });
	}, { times: 1 });
	const requested = page.waitForRequest(golden);
	await page.reload({ waitUntil: 'domcontentloaded' });
	await requested;
	const disclosure = page.locator('.hscl-gold-fallback');
	const nextTop = () => disclosure.evaluate(el => el.nextElementSibling.getBoundingClientRect().top + scrollY);
	let top;
	try {
		await fallback.press('Enter');
		await page.waitForSelector('.hscl-gold-fallback[open]');
		await disclosure.evaluate(el => {
			if (!el.nextElementSibling) el.after(document.createElement('div'));
		});
		top = await nextTop();
	} finally {
		release();
	}
	await disclosure.locator('img').evaluate(img => {
		img.loading = 'eager';
		return img.decode();
	});
	// Select without moving focus so aria-pressed signals that decode has finished.
	const gold = page.locator('.hscl-versions [data-kind="golden"]');
	await gold.evaluate(button => button.click());
	await page.waitForSelector('.hscl-versions [data-kind="golden"][aria-pressed="true"]');
	check(await fallback.evaluate(el => el === document.activeElement && el.parentElement.open) &&
		Math.abs(await nextTop() - top) < 1, 'Gold decode preserves the open disclosure, focus and following content');
	await page.keyboard.press('Enter');
	await page.waitForSelector('.hscl-gold-fallback:not([open])');
	check(await fallback.evaluate(el => el === document.activeElement), 'Closed gold summary stays while focused');
	await page.keyboard.press('Shift+Tab');
	await disclosure.waitFor({ state: 'detached' });
}

// Timewarped minions: tab, filters and search keep the same document. Save clean pages for the SEO audit.
const warpPath = '/library/battlegrounds/timewarped-minions/';
const warpCard = warpPath + 'timewarped-mount-136405/';
await page.goto(base + '/library/battlegrounds/minions/');
await page.evaluate(() => { window.hsclMarker = 1; });
await page.locator('.hscl-kinds a', { hasText: 'Хрономальные существа' }).click();
await page.waitForURL(base + warpPath);
await settled();
check(await marked() && await page.locator('.hscl-card__name').first().textContent() === 'Хрономальный компаньон', 'Timewarped tab opens with the top pick first without a reload');
await pick(page, 'tribe', 'dragon').click();
await page.waitForURL(/tribe=dragon/);
await settled();
await pick(page, 'tier', '5').click();
await page.waitForURL(/tier=5/);
await settled();
await page.locator('input[name="q"]').fill('компаньон');
await page.waitForURL(/q=/);
await settled();
check(await marked() && page.url().includes('tribe=dragon') && page.url().includes('tier=5') && await page.locator('.hscl-card').count() === 1, 'Timewarped tribe, tier and search combine in place');
await page.goto(base + warpPath);
await save(page, 'battlegrounds-timewarped');
check(!await page.locator('.hscl-grid [data-hs-lightbox], .hscl-grid .hscl-card__zoom, .hscl-open-card').count(), 'A timewarped card has one action: its page');
await page.evaluate(() => { window.hsclMarker = 1; });
await page.locator('.hscl-card__link img').first().click();
await page.waitForURL(base + warpCard);
await settled();
check(await marked(), 'A timewarped card opens in place');
await page.locator('.hscl-detail__card .hscl-card__zoom').click();
await page.waitForSelector('dialog.hs-lightbox[open]');
check((await page.locator('dialog.hs-lightbox .hs-lightbox__image').getAttribute('src')).includes('/BG37_Giant_400/normal.webp?v='), 'The timewarped lightbox uses full BG art');
await page.keyboard.press('Escape');
await page.locator('dialog.hs-lightbox[open]').waitFor({ state: 'hidden', timeout: 3000 });
check((await page.locator('h1').textContent()).trim() === 'Хрономальный компаньон', 'Timewarped name leads to the card page');
await page.evaluate(() => {
	const id = 'BG37_Giant_400';
	const path = 'https://api.hs-manacost.ru/v1/renders/' + id + '/';
	const renders = { normal: { 512: { url: path + 'normal_512.webp?v=aaa' } },
		golden: { 512: { url: path + 'golden_512.webp?v=bbb' }, animation: { url: path + 'golden.webm?v=bbb' } } };
	sessionStorage.setItem('hscl:metadata:' + id, JSON.stringify({ data: { id, renders }, expires: Date.now() + 60000 }));
});
await page.route('**/renders/BG37_Giant_400/*_512.webp*', route => route.fulfill({
	contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="256" height="' + (route.request().url().includes('golden') ? 320 : 388) + '"/>'
}));
await page.goto(base + warpCard);
const bgFrame = page.locator('[data-bg-card] .hscl-card__zoom');
await page.waitForSelector('[data-bg-card] [data-kind="normal"][aria-pressed="true"]');
const normalBox = await bgFrame.boundingBox();
await page.locator('[data-bg-card] [data-kind="golden"]').click();
await page.waitForSelector('[data-bg-card] [data-kind="golden"][aria-pressed="true"]');
check(!await page.locator('.hscl-gold-fallback').count(), 'Decoded golden version replaces fallback disclosure');
const goldBox = await bgFrame.boundingBox();
check(normalBox.height === goldBox.height && normalBox.width === goldBox.width &&
	await page.locator('[data-bg-card] video, [data-bg-card] button:not([data-kind])').count() === 0, 'BG variants keep the same box without playback controls');
await save(page, 'battlegrounds-timewarped-card');

// The preceding scenarios accumulate many history entries. Release their renderer before the width matrix.
await context.close();
const sizes = await browser.newContext();
await stubArt(sizes, base);
const viewport = await sizes.newPage();
viewport.on('pageerror', e => report.errors.push(e.message));
// Widths: nothing wider than the screen.
const expectedFacts = {
	[fixture.card.path]: { 1024: 2, 1199: 2, 1200: 2, 1280: 2, 1440: 2 }, // Nine facts next to a tall card.
};
for (const path of ['/library/', fixture.card.path, '/library/battlegrounds/', '/library/battlegrounds/minions/', fixture.minion.path, warpPath, warpCard, '/library/?view=table']) {
	const widths = path === fixture.card.path ? [320, 390, 768, 1024, 1199, 1200, 1280, 1440] : [320, 390, 768, 1024, 1280, 1440];
	for (const width of widths) {
		await viewport.setViewportSize({ width, height: 900 });
		await viewport.goto(`${base}${path}`);
		if (path === '/library/' && width <= 390) {
			check(await viewport.locator('.hscl-modes').evaluate(nav => {
				const cached = nav.cloneNode(true);
				cached.removeAttribute('data-hs-modes');
				cached.querySelectorAll('[data-hs-mode]').forEach(item => item.removeAttribute('data-hs-mode'));
				nav.after(cached);
				const fits = [...cached.querySelectorAll('li > a')].every(link => {
					const box = link.getBoundingClientRect();
					const column = link.parentElement.getBoundingClientRect();
					return box.left >= column.left - 1 && box.right <= column.right + 1 &&
						link.scrollWidth <= link.clientWidth + 1 && box.height >= 44;
				});
				cached.remove();
				return fits;
			}), 'Cached format labels fit their columns at ' + width);
		}
		if (path === '/library/' && width === 390) {
			// The narrow masthead must not rewrap the period when the web font replaces Arial.
			const cyrillic = readFileSync('wordpress/mu-plugins/manacost-performance-optimizer/fonts/open-sans-400-cyrillic-v44.woff2');
			await viewport.locator('.hs-cat-head__stats').evaluate(async (el, bytes) => {
				const face = new FontFace('Fixture Open Sans', new Uint8Array(bytes));
				document.fonts.add(await face.load());
				el.style.fontFamily = '"Fixture Open Sans", Arial, sans-serif';
				await document.fonts.ready;
			}, [...cyrillic]);
			const facts = viewport.locator('.hs-cat-head__stats li');
			check(await facts.count() === 4, 'Format, count, scope and update time');
			const factRows = () => facts.evaluateAll(items => items.map(item => item.offsetTop - items[0].offsetTop));
			const loadedRows = await factRows();
			await viewport.locator('.hs-cat-head__stats').evaluate(el => el.style.fontFamily = 'Arial, sans-serif');
			const fallbackRows = await factRows();
			await viewport.locator('.hs-cat-head__stats').evaluate(el => el.style.removeProperty('font-family'));
			check(loadedRows[1] === 0 && loadedRows[2] > 0 && loadedRows[3] > loadedRows[2], 'Stable rows for the two long facts');
			assert.deepEqual(fallbackRows, loadedRows, 'Font swap keeps library stats in the same rows');
		}
		if (path === '/library/battlegrounds/' && width <= 390) {
			check(await viewport.locator('.hscl-overview a').first().evaluate(link => link.offsetHeight <= 90), 'Compact category links at ' + width);
		}
		if (width < 768 && await viewport.locator('.hscl-filter-toggle').count()) {
			const disclosure = viewport.locator('.hscl-filter-toggle');
			check(await disclosure.getAttribute('aria-expanded') === 'false' && await viewport.locator('.hscl-field select:visible, .hscl-links:visible').count() === 0, 'Extra filters collapsed at ' + width);
			await disclosure.press('Enter');
			check(await disclosure.getAttribute('aria-expanded') === 'true', 'Keyboard opens filters at ' + width);
		}
		if (path === '/library/battlegrounds/minions/' && [390, 1280].includes(width)) {
			const pool = viewport.locator('[aria-labelledby="hscl-pool"] a');
			for (const theme of ['light', 'dark']) {
				await viewport.evaluate(value => { document.documentElement.dataset.hsTheme = value; }, theme);
				await pool.first().focus();
				await viewport.keyboard.press('Tab');
				check(await pool.last().evaluate(a => {
					const css = getComputedStyle(a);
					return a.matches(':focus-visible') && css.outlineWidth === '2px' && css.outlineOffset === '2px';
				}), 'Archive keeps keyboard focus at ' + width + ' in ' + theme);
			}
			await viewport.evaluate(() => { delete document.documentElement.dataset.hsTheme; document.activeElement.blur(); });
		}
		if (path === warpPath && width === 320) {
			check(await viewport.locator('.hscl-field select[name="sort"]').evaluate(el => el.clientWidth >= 170), 'Room for the selected Battlegrounds sort');
		}
		if (path === '/library/' && width <= 390) {
			check(await viewport.locator('.hscl-icons--class a, .hscl-icons--cost a').evaluateAll(links =>
				links.length > 0 && links.every(link => link.offsetWidth >= 44 && link.offsetHeight >= 44)
			), 'Class and mana touch targets at ' + width);
		}
		if (path === fixture.card.path) {
			check(await viewport.locator('.hscl-detail').evaluate(el => {
				const card = el.querySelector('figure').getBoundingClientRect();
				const img = el.querySelector('figure img');
				const art = img.getBoundingClientRect();
				// The new canvas expands around its center. Its layout box stays top-aligned.
				const scale = img.src.endsWith('#frame404') ? 450 / 404 : 1;
				const height = parseFloat(getComputedStyle(img).height);
				const top = art.top + (art.height - height) / 2;
				return el.querySelector('.hscl-extra').open && Math.abs(top - card.top) < 1 &&
					Math.abs(art.height - scale * height) < 1 &&
					Math.abs(art.left + art.right - card.left - card.right) < 2;
			}), 'Top aligned centered card and visible details at ' + width);
			const factsGeo = await viewport.locator('.hscl-detail--card').evaluate(el => {
				const facts = el.querySelector('.hscl-facts');
				const cols = getComputedStyle(facts).gridTemplateColumns.trim().split(/\s+/).length;
				const n = facts.querySelectorAll(':scope > div').length;
				const card = Math.round(el.querySelector('.hscl-detail__card').getBoundingClientRect().bottom);
				const info = Math.round(el.querySelector('.hscl-detail__info').getBoundingClientRect().bottom);
				return { cols, n, card, info, delta: info - card };
			});
			const expectedCols = width >= 1024 ? expectedFacts[path][width] : 2;
			check(
				factsGeo.cols === expectedCols && (width !== 1280 || Math.abs(factsGeo.delta) <= 60),
				`Card facts grid columns and height balance at ${width}: ${JSON.stringify(factsGeo)}`
			);
		}
		if (path === fixture.minion.path) {
			const cols = await viewport.locator('.hscl-detail__info .hscl-facts').evaluate(facts => getComputedStyle(facts).gridTemplateColumns.trim().split(/\s+/).length);
			check(cols === (width >= 1200 ? 3 : 2), 'Minion facts use ' + cols + ' columns at ' + width);
		}
		if (path === '/library/') {
			check(await viewport.locator('.hscl-icons ul').evaluateAll(rows => rows.length === 3 && rows.every(row =>
				[...row.children].every(li => li.getBoundingClientRect().top < row.getBoundingClientRect().top + 10))), 'Single-line filter groups at ' + width);
			await viewport.locator('.hscl-setpick summary').click();
			check(await viewport.locator('.hscl-setpick ul').evaluate(menu => {
				const rect = menu.getBoundingClientRect();
				return rect.left >= 0 && rect.right <= document.documentElement.clientWidth && menu.scrollWidth <= menu.clientWidth;
			}), 'Set menu fits at ' + width);
		}
		check(await overflow(viewport) <= 0, `No horizontal scroll at ${width}px on ${path}`);
	}
}
await sizes.close();

// Phone.
const phone = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 });
await stubArt(phone, base);
const handset = await phone.newPage();
handset.on('pageerror', e => report.errors.push(e.message));
await handset.addInitScript(() => {
	window.hsclShift = 0;
	new PerformanceObserver(list => { for (const e of list.getEntries()) if (!e.hadRecentInput && e.sources.some(s => (s.node?.nodeType === 1 ? s.node : s.node?.parentElement)?.closest?.('#hs-card-library'))) window.hsclShift += e.value; }).observe({ type: 'layout-shift', buffered: true });
});
await handset.goto(`${base}/library/`);
await handset.waitForLoadState('load');
check(await handset.locator('.hscl-card__name').first().evaluate(el => el.getBoundingClientRect().bottom <= innerHeight), 'First card caption fits on the phone');
await handset.locator('.hscl-filter-toggle').tap();
await pick(handset, 'class', 'mage').tap();
await handset.waitForURL(/class=mage/);
await handset.locator('.hscl-filter-toggle').tap();
check(await handset.locator('.hscl-clear').first().isVisible() && await handset.locator('.hscl-filter-toggle').textContent() === 'Фильтры (1)', 'Selected filter stays visible');
await handset.goto(`${base}/library/`);
const columns = await handset.locator('.hscl-grid').evaluate(grid => getComputedStyle(grid).gridTemplateColumns.split(' ').length);
check(columns === 2, 'Phones show two readable cards in a row: ' + columns);
check(await handset.evaluate(() => window.hsclShift) < 0.05, 'Nothing moves while the list loads: ' + await handset.evaluate(() => window.hsclShift));
const target = await handset.locator('.hscl-modes a').first().boundingBox();
check(target.height >= 24, 'Mode links are large enough to tap');
await handset.screenshot({ path: `${shots}/standard-phone.png`, animations: 'disabled' });
await handset.goto(`${base}${fixture.card.path}`);
await handset.screenshot({ path: `${shots}/card-phone.png`, fullPage: true, animations: 'disabled' });
await handset.goto(`${base}/library/battlegrounds/minions/`);
check(await handset.locator('.hscl-kinds a').evaluateAll(links => links.every(a => { const r = a.getBoundingClientRect(); return r.left >= 0 && r.right <= window.innerWidth; })), 'Every kind tab is visible on a phone');
await handset.screenshot({ path: `${shots}/battlegrounds-phone.png`, animations: 'disabled' });
await handset.setViewportSize({ width: 360, height: 780 });
await handset.locator('[data-minion]').first().evaluate(link => {
	const data = JSON.parse(link.dataset.minion);
	data.golden.url = link.querySelector('img').src;
	link.dataset.minion = JSON.stringify(data);
});
await handset.locator('[data-minion]').first().tap();
const mobilePanel = handset.locator('#hscl-compare');
await mobilePanel.waitFor();
check(await mobilePanel.evaluate(el => {
	const r = el.getBoundingClientRect();
	return r.left >= 0 && r.top >= 0 && r.right <= innerWidth && Math.abs(r.bottom - innerHeight) < 1;
}), 'Comparison docks to the bottom of the phone');
const closeSheet = mobilePanel.getByRole('button', { name: 'Закрыть сравнение' });
check(await closeSheet.evaluate(button => button === document.activeElement), 'Pinned sheet focuses close');
const phoneFan = await mobilePanel.locator('.hscl-compare__fan').boundingBox();
await handset.touchscreen.tap(phoneFan.x + phoneFan.width * .88, phoneFan.y + phoneFan.height / 2);
check(await mobilePanel.locator('.hscl-compare__gold').getAttribute('aria-pressed') === 'true', 'Tap raises golden card');
await closeSheet.tap();
check(!await mobilePanel.count() && await handset.locator('[data-minion]').first().evaluate(el => el === document.activeElement), 'Close restores minion focus');
await handset.keyboard.press('Space');
await closeSheet.waitFor();
await handset.keyboard.press('Escape');
check(!await mobilePanel.count(), 'Escape dismisses the sheet');
await handset.locator('[data-minion]').first().tap();
await handset.touchscreen.tap(2, 2);
check(!await mobilePanel.count(), 'Outside tap closes comparison');
await handset.setViewportSize({ width: 390, height: 844 });
await handset.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
await addPinnedMenu(handset);
await handset.locator('[data-minion]').first().evaluate(el => el.scrollIntoView({ block: 'center' }));
await handset.locator('[data-minion]').first().tap();
await mobilePanel.waitFor();
check(await mobilePanel.evaluate(el => {
	const box = el.getBoundingClientRect();
	const table = el.querySelector('table').getBoundingClientRect();
	return box.left >= 0 && box.right <= innerWidth && box.bottom <= innerHeight && box.top >= 104 &&
		table.left >= 0 && table.right <= innerWidth && el.scrollWidth <= el.clientWidth;
}), 'At 390 the comparison and its stats fit the viewport');
await closeSheet.tap();
await handset.goto(base + warpPath);
await handset.locator('.hscl-card__link img').first().tap();
await handset.waitForURL(base + warpCard);
check(!await mobilePanel.count(), 'Timewarped image opens the card on the first tap');
await handset.goto(base + '/library/battlegrounds/minions/?sort=impact');
const impactPaths = await handset.locator('#hscl-results [data-minion]').evaluateAll(links => links.map(a => a.pathname));
await handset.locator('#hscl-results [data-minion]').nth(1).tap();
await mobilePanel.locator('a').tap();
await handset.waitForURL(base + impactPaths[1]);
await handset.waitForFunction(paths => history.state?.hsclOrder?.order.cards.join() === paths.join(), impactPaths);
for (const [rel, expected] of [['prev', impactPaths[0]], ['next', impactPaths[2]]]) {
	await handset.waitForFunction(([rel, expected]) => document.querySelector('.hscl-neighbours a[rel="' + rel + '"]')?.pathname === expected, [rel, expected]);
}
await handset.setViewportSize({ width: 390, height: 844 });
await phone.close();

// Dark theme: the site switch repaints the library with translucent fills.
const dark = await browser.newContext({ viewport: { width: 1024, height: 900 } });
await stubArt(dark, base);
await dark.addInitScript(() => { try { localStorage.setItem('hs-color-scheme', 'dark'); } catch (e) {} });
const night = await dark.newPage();
await night.goto(`${base}/library/`);
const themed = await night.evaluate(() => document.documentElement.getAttribute('data-hs-theme'));
report.darkTheme = themed;
if (themed === 'dark') {
	check(await night.locator('.hscl-modes [aria-current]').evaluate(a => getComputedStyle(a).backgroundColor === 'rgb(14, 74, 102)' && getComputedStyle(a).color === 'rgb(255, 255, 255)'), 'Dark mode keeps the selected label white');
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
await stubArt(calm, base);
const still = await calm.newPage();
still.on('pageerror', e => report.errors.push(e.message));
await still.goto(`${base}/library/`);
check(await still.locator('.hscl-modes .hscl-tabbar').evaluate(el => getComputedStyle(el).transitionDuration === '0s'), 'Reduced motion: the tab bar does not slide');
await still.evaluate(() => { window.hsclMarker = 1; window.hsclFaded = 0; new MutationObserver(m => { for (const r of m) if (r.target.classList?.contains('hscl-enter')) window.hsclFaded++; }).observe(document.body, { attributes: true, subtree: true, attributeFilter: ['class'] }); });
await pick(still, 'class', 'mage').click();
await still.waitForURL(/class=mage/);
await still.waitForTimeout(300);
check(await still.evaluate(() => window.hsclMarker === 1 && window.hsclFaded === 0 && !document.querySelector('.hscl-fade, .hscl-enter')), 'Reduced motion: filters apply without fading');
await calm.close();

// Without the script: the button submits the GET form and links are plain links.
const plain = await browser.newContext({ viewport: { width: 1280, height: 900 }, javaScriptEnabled: false });
await stubArt(plain, base);
const bare = await plain.newPage();
await bare.goto(`${base}/library/`);
check(await bare.locator('.hscl-filters .hscl-button').isVisible(), 'Without the script the button is shown');
await bare.locator('select[name="type"]').selectOption({ index: 1 });
await bare.waitForTimeout(300);
check(bare.url() === `${base}/library/`, 'Without the script a select waits for the button');
await Promise.all([bare.waitForURL(/type=/), bare.locator('.hscl-filters .hscl-button').click()]);
check(await bare.locator('select[name="type"]').inputValue() !== '' && await bare.locator('.hscl-card').count() > 0, 'Without the script the form filters on the server: ' + bare.url());
await Promise.all([bare.waitForURL(/class=mage/), pick(bare, 'class', 'mage').click()]);
check(/type=/.test(bare.url()) && await bare.locator('.hscl-icons--class a[aria-current] img').getAttribute('alt') === 'Маг', 'Without the script a crest is a link that keeps the other filters: ' + bare.url());
await Promise.all([bare.waitForURL(`${base}/library/wild/`), bare.locator('.hscl-modes a', { hasText: 'Вольный' }).click()]);
check((await bare.locator('h1').textContent()).includes('Вольного'), 'Without the script the tabs are links');
await plain.close();

check(art.requests > 0, 'Card art was requested from the art hosts');
check(report.errors.length === 0, 'No page errors: ' + report.errors.join('; '));
await browser.close();

// WebKit can report decoded images even when the horizontal scroller paints a blank tile.
const safari = await launchFixtureBrowser({ headless: true, engine: 'webkit' });
try {
	const mobile = await safari.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 1 });
	await stubArt(mobile, base);
	const view = await mobile.newPage();
	await view.goto(base + '/library/battlegrounds/minions/');
	const owner = view.locator('[data-minion]').first();
	await owner.evaluate(link => {
		const url = 'https://api.hs-manacost.ru/v1/renders/fixture/';
		link.dataset.minion = JSON.stringify({
			normal: { url: url + 'normal_512.webp' }, golden: { url: url + 'golden_512.webp' },
			tokens: [{ url: url + 'token_512.webp', name: 'Жетон' }]
		});
	});
	await owner.tap();
	const sheet = view.locator('#hscl-compare');
	await sheet.waitFor();
	check(await sheet.getAttribute('popover') === null, 'WebKit 390 uses a fixed sheet outside the popover layer');
	check(await sheet.evaluate(el => getComputedStyle(el).animationName === 'none'), 'WebKit 390 opens without fading the image container');
	await sheet.evaluate(el => Promise.all([...el.querySelectorAll('img')].map(img => img.decode())));
	for (const raised of [false, true]) {
		const golden = sheet.locator('.hscl-compare__gold');
		if (raised) await golden.tap();
		check(await golden.getAttribute('aria-pressed') === String(raised), 'WebKit 390 golden selection, raised=' + raised);
		await sheet.evaluate(el => Promise.all(el.getAnimations({ subtree: true }).map(animation => animation.finished)));
		const shot = await view.screenshot({ path: shots + '/webkit-390-' + (raised ? 'gold' : 'normal') + '.png' });
		const visible = await sheet.evaluate(async (el, png) => {
			const image = new Image();
			image.src = 'data:image/png;base64,' + png;
			await image.decode();
			const canvas = document.createElement('canvas');
			canvas.width = innerWidth;
			canvas.height = innerHeight;
			const ctx = canvas.getContext('2d');
			ctx.drawImage(image, 0, 0, innerWidth, innerHeight);
			return ['.hscl-compare__fan > img', '.hscl-compare__gold img', '.hscl-compare__art > img'].every(selector => {
				const card = el.querySelector(selector);
				const r = card.getBoundingClientRect();
				const x = r.left + r.width / 2, y = r.top + r.height / 2;
				// Sample the inner half of each fixture, excluding the focus ring and transparent margins.
				let painted = 0;
				for (let i = -2; i <= 2; i++) {
					for (let j = -2; j <= 2; j++) {
						const [red, green, blue] = ctx.getImageData(x + i * r.width / 8, y + j * r.height / 8, 1, 1).data;
						if (Math.abs(red - 120) <= 5 && Math.abs(green - 96) <= 5 && Math.abs(blue - 60) <= 5) painted++;
					}
				}
				return card.naturalWidth > 0 && r.left >= 0 && r.right <= innerWidth && r.top >= 0 && r.bottom <= innerHeight &&
					document.elementFromPoint(x, y) === (card.closest('button') || card) && painted === 25;
			});
		}, shot.toString('base64'));
		check(visible, 'WebKit 390 paints normal, golden and token without overlap, raised=' + raised);
	}
} finally {
	await safari.close();
}

writeFileSync(`${out}/report.json`, JSON.stringify(report, null, 2));
console.log(`card-library browser: ${report.checks.length} checks passed`);
