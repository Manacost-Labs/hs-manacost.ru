// Card library in a real browser: modes, redirects, the old-attachment trap, SEO head, filters, search, table,
// the lightbox and the set list. The other parts of the suite are the scripts next to this one that
// ops/integration/card-library.sh starts. Together they save the page HTML for the port audit.
import { reaches } from '../support/interaction.mjs';
import { chooseWithKeyboard } from '../support/mode-contrast.mjs';
import { expect } from '@playwright/test';
import { base, browser, check, context, desktopPage, fetches, finish, fixture, freshTitle, head, isMarked, isSettled, local, overflow, pick, report, save, shots } from './suite.mjs';

check(fixture.cards >= 1000 && fixture.standard >= 300 && fixture.minions >= 20, 'The import stored a whole catalog');
const page = await desktopPage({ grid: true });
const settled = () => isSettled(page);
const marked = () => isMarked(page);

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
check(await page.locator('.hscl-grid img').evaluateAll(images => images.slice(0, 2).every(img =>
	img.complete && img.naturalWidth > 0 && (img.srcset ? img.currentSrc.includes('_256.webp') : img.naturalWidth === 404)
	&& img.loading === 'eager' && img.fetchPriority === 'high'
) && images[2].fetchPriority === 'auto'), 'First two cards load eagerly at high priority, then normal priority resumes');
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
await reaches(page, y => Math.abs(scrollY - y) < 40, deep);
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
await reaches(page, y => Math.abs(scrollY - y) < 40, deepPhone);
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

await finish();
