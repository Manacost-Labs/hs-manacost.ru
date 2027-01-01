// Battlegrounds games in a real browser: feed and game page routes, SEO tags, layers, widths, keyboard and pagination.
import { loginToAdmin } from '../support/integration-login.mjs';
import { reaches } from '../support/interaction.mjs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { headValue } from '../support/page-head.mjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/bg-games/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const shots = '.artifacts/bg-games/screenshots';
mkdirSync(shots, { recursive: true });
const report = { errors: [], checks: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
const overflow = page => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
const perRow = locator => locator.evaluate(board => {
	const tops = [...board.querySelectorAll('.hs-bgg-m')].map(m => Math.round(m.getBoundingClientRect().top));
	return tops.filter(top => top === tops[0]).length;
});

check(fixture.games === 12, 'Fixture has twelve games');
const browser = await launchFixtureBrowser({ headless: true, cardArt: true });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
const page = await context.newPage();
await page.route('https://api.hs-manacost.ru/v1/renders/**', route => route.fulfill({
	contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="256" height="388"/>'
}));
page.on('pageerror', e => report.errors.push(e.message));

// Feed.
const response = await page.goto(`${base}/battleground/games/`);
check(response.status() === 200, 'Feed answers 200');
check((await page.title()).startsWith('Сборки и финальные столы Полей сражений'), 'Feed title names builds and final boards');
// The SEO plugin hooks its head on template_redirect (priority 10), as IndexPilot does on production.
const head = () => page.evaluate(() => ({
	marker: document.head.innerHTML.includes('<!-- IndexPilot fixture -->'),
	canonical: [...document.querySelectorAll('link[rel="canonical"]')].map(l => l.href),
	description: document.querySelector('meta[name="description"]')?.content || '',
	ogTitle: document.querySelector('meta[property="og:title"]')?.content || '',
	ogDescription: document.querySelector('meta[property="og:description"]')?.content || '',
	twitterTitle: document.querySelector('meta[name="twitter:title"]')?.content || '',
}));
const feedHead = await head();
check(feedHead.marker && feedHead.canonical.length === 1 && feedHead.canonical[0] === `${base}/battleground/games/` && feedHead.description.startsWith('Финальные столы сильных игроков'), 'SEO plugin prints the feed canonical and description');
check(feedHead.ogTitle.startsWith('Сборки и финальные столы') && feedHead.twitterTitle === feedHead.ogTitle && feedHead.ogDescription.startsWith('Финальные столы сильных игроков'), 'Social title and description of the feed, not the home page');
check(await page.locator('h1').count() === 1 && (await page.locator('h1').textContent()).trim() === 'Сборки и финальные столы Полей сражений', 'One page heading');
const builds = await page.evaluate(() => ({ title: document.querySelector('#meta h2')?.textContent || '', rows: document.querySelectorAll('#meta .hs-bgg-builds__table tbody tr').length, links: [...document.querySelectorAll('#meta .hs-bgg-builds__table a')].map(a => a.getAttribute('href')), lead: document.querySelector('#meta .hs-bgg-builds__lead')?.textContent || '' }));
check(builds.title.startsWith('Сборки') && builds.rows === 2 && builds.lead.includes('Чаще всего встречаются сборки через Мурлоков'), 'The feed shows the builds counted from its final boards: ' + JSON.stringify(builds));
check(builds.links.length === 2 && builds.links.every(href => /\?type=(murloc|pirate)$/.test(href)), 'Each build with enough games links to its own page');
check(await page.locator('.hs-bgg-head__art').evaluate(i => i.complete && i.naturalWidth > 0) && (await page.locator('.hs-bgg-head__stats').textContent()).includes('12 партий в ленте'), 'Heading band with art and archive size');
check((await page.locator('.hs-bgg-head__crumbs').textContent()).replace(/\s+/g, ' ').includes('Главная') && !(await page.locator('.hs-bgg-head').textContent()).includes('средний рейтинг') && !(await page.locator('.hs-bgg-head').textContent()).includes('Наведите'), 'Heading band in the category style, without extra text');
const band = await page.locator('.hs-bgg-head').evaluate(el => { const r = el.getBoundingClientRect(); const c = document.querySelector('.td-main-content-wrap .td-container').getBoundingClientRect(); return { width: r.width, content: c.width, radius: getComputedStyle(el).borderTopLeftRadius }; });
check(band.width > band.content && band.radius === '0px', 'The band spans the page like the category pages: ' + JSON.stringify(band));
check(await page.locator('.hs-bgg-copy').count() === 10 && await page.locator('.hs-bgg-copy:visible').count() === 0, 'Shortcode buttons stay hidden for visitors');
check(await page.locator('.hs-bgg__source').count() === 0 && !(await page.locator('#hs-bg-games').textContent()).includes('Партии из архива Firestone'), 'No source line');
check(await page.locator('.hs-bgg-filter').count() === 3, 'Hero, type and rating filters');
// Heroes: a dropdown with portraits; Escape or a click elsewhere closes it.
const drop = page.locator('details.hs-bgg-drop');
check(await drop.locator('.hs-bgg-drop__list').isHidden(), 'Hero list is closed');
await drop.locator('summary').click();
check(await drop.locator('.hs-bgg-drop__list').isVisible() && await drop.locator('.hs-bgg-drop__list .hs-bgg-opt').count() === 3, 'Hero list opens with every hero');
await page.keyboard.press('Escape');
check(await drop.locator('.hs-bgg-drop__list').isHidden(), 'Escape closes the hero list');
await drop.locator('summary').click();
await page.locator('.hs-bgg-head__title').click();
check(await drop.locator('.hs-bgg-drop__list').isHidden(), 'A click elsewhere closes the hero list');
await drop.locator('summary').click();
await drop.locator('.hs-bgg-drop__list .hs-bgg-opt').nth(2).click();
await page.waitForURL(/\?hero=/);
check(await page.locator('.hs-bgg-card').count() > 0 && await page.locator('.hs-bgg-drop__toggle .hs-bgg-opt__art').count() === 1, 'Choosing a hero filters the feed and shows the hero in the toggle');
check(!(await page.locator('meta[name="robots"]').getAttribute('content')).includes('noindex') && (await head()).canonical.join().includes('?hero='), 'A named hero with enough games is an indexable self-canonical landing page');
check((await page.locator('h1').textContent()).includes('сборки и финальные столы') && (await page.locator('.hs-bgg-head').getAttribute('class')).includes('hs-bgg-head--hero') && (await page.locator('#meta h2').textContent()).includes('сборки в финальных столах'), 'Hero landing page updates band art, heading and builds section in place');
// Direct load of a hero landing page preloads its band art and has no horizontal scroll on desktop or mobile.
const heroLanding = await page.goto(`${base}/battleground/games/?hero=TB_BaconShop_HERO_55`);
check(heroLanding.status() === 200 && (await page.title()).startsWith('Грибомант Флургл на Полях сражений') && (await page.locator('link[rel="preload"][as="image"][href*="/512x/TB_BaconShop_HERO_55.webp"]').count()) === 1, 'Direct hero landing page preloads hero art and has its SEO title');
await page.screenshot({ path: `${shots}/hero-landing-1440.png` });
await page.setViewportSize({ width: 390, height: 844 });
check(await overflow(page) <= 0, 'Hero landing page has no horizontal scroll at 390px');
await page.screenshot({ path: `${shots}/hero-landing-390.png` });
await page.setViewportSize({ width: 1440, height: 1000 });
// XML sitemap lists feed, qualifying builds and qualifying heroes.
const sitemap = await context.request.get(`${base}/sitemap-bg-games.xml`);
const sitemapXml = await sitemap.text();
check(sitemap.status() === 200 && (sitemap.headers()['content-type'] || '').includes('application/xml') && (sitemap.headers()['x-robots-tag'] || '').includes('noindex') && sitemapXml.includes('/battleground/games/</loc>') && sitemapXml.includes('?type=murloc</loc>') && sitemapXml.includes('?type=pirate</loc>') && sitemapXml.includes('?hero=TB_BaconShop_HERO_55</loc>') && sitemapXml.includes('?hero=BG36_HERO_002</loc>'), 'XML sitemap lists feed, builds and heroes with proper headers');
await page.goto(`${base}/battleground/games/`);
check(!(await page.locator('body').getAttribute('class')).includes('error404'), 'No 404 body class');
const robots = await headValue(page, 'meta[name="robots"]');
check(!String(robots).includes('noindex'), 'First page is indexable');
const cards = page.locator('.hs-bgg-card');
check(await cards.count() === 10, 'Ten games on the first page');
const card = cards.first();
check(await card.locator('.hs-bgg-board .hs-bgg-m').count() === 7, 'Final board has seven minions');
check(await card.evaluate(node => {
	const board = node.querySelector('.hs-bgg-card__board').getBoundingClientRect();
	const picks = [...node.querySelectorAll('.hs-bgg-card__chrono .hs-bgg-tile')].map(tile => tile.getBoundingClientRect());
	return picks.every(pick => pick.top >= board.bottom && pick.top === picks[0].top);
}), 'Chronomal picks share a row below the board');
check(await page.locator('#meta .hs-bgg-builds__grid').evaluate(grid =>
	Math.abs(grid.getBoundingClientRect().right - grid.lastElementChild.getBoundingClientRect().right) <= 1
), 'Build lists use the entire row below the table');
check((await card.locator('.hs-bgg-card__name').textContent()).startsWith('Грибомант Флургл'), 'Hero name from the catalog');
check((await card.locator('.hs-bgg-tile__name').allTextContents()).join('|') === 'Хрономальный грибовед|Хрономальный склад доспехов|Хрономальный звездожабр', 'Chronomal cards are named');
check(await card.locator('.hs-bgg-tile .hs-bgg-tier-icon').count() === 0 && !(await card.locator('.hs-bgg-tiles').textContent()).includes('таверна'), 'Feed tiles show no tavern tier');
check(await card.locator('.hs-bgg-tile__art').evaluateAll(spans => spans.every(span => span.getBoundingClientRect().width >= 50 && getComputedStyle(span.querySelector('img')).transform !== 'none')), 'Chronomal art is large and cropped past white margins');
const badges = await card.locator('.hs-bgg-badge').evaluateAll(items => items.map(item => ({ text: item.textContent.trim(), mask: (style => style.maskImage || style.webkitMaskImage || '')(getComputedStyle(item.querySelector('.hs-bgg-badge__crown') || item)), art: item.querySelector('img')?.src || '', href: item.querySelector('a')?.getAttribute('href') || '' })));
check(badges.length === 2 && badges[0].text.includes('4') && badges[0].mask.includes('crown.webp'), 'Rating badge with the Battlegrounds crown');
check(badges[1].text.endsWith('Мурлоки') && badges[1].art.endsWith('/BGS_020.webp') && badges[1].href.endsWith('?type=murloc'), 'Minion type badge with its portrait links to its build landing page');
const layers = await card.locator('.hs-bgg-m').first().evaluate(el => ({
	taunt: getComputedStyle(el, '::before').backgroundImage,
	frame: getComputedStyle(el.querySelector('.hs-bgg-m__frame')).backgroundImage,
	radius: getComputedStyle(el.querySelector('.hs-bgg-m__art')).borderRadius,
	attack: el.querySelector('.hs-bgg-m__stat--atk').textContent,
	color: getComputedStyle(el.querySelector('.hs-bgg-m__stat--atk')).color,
	table: getComputedStyle(el.closest('.hs-bgg-table')).backgroundImage + getComputedStyle(el.closest('.hs-bgg-table')).backgroundColor,
}));
check(layers.taunt.includes('taunt-golden.webp') && layers.frame.includes('frame-golden.webp'), 'Golden taunt layers');
check(layers.radius === '50%' && layers.attack === '1k' && layers.color === 'rgb(56, 244, 36)', 'Oval portrait and buffed attack');
check(layers.table === 'nonergba(0, 0, 0, 0)', 'Board has a transparent background');

// Hover shows the rendered card; golden minions retain the replay ID when HQ exists.
const preview = page.locator('.hs-bgg-preview');
check(await preview.count() === 1 && await preview.isHidden(), 'Preview waits for a hover');
await card.locator('.hs-bgg-m__hit').first().hover();
await page.waitForFunction(() => document.querySelector('.hs-bgg-preview.is-ready:not([hidden])'), null, { timeout: 15000 });
check((await preview.locator('img').getAttribute('src')).match(/\/(?:bgs\/latest\/ruRU\/256x\/BG27_556\.png$|BG27_556_G\/golden_256\.webp\?v=)/), 'Hovered golden minion shows its card');
const previewBox = await preview.boundingBox();
check(previewBox.width > 150 && previewBox.y >= 0 && previewBox.x >= 0, 'Preview fits the viewport');
await card.locator('.hs-bgg-tile').first().hover();
await page.waitForFunction(() => (document.querySelector('.hs-bgg-preview img')?.getAttribute('src') || '').match(/\/(?:BG37_Giant_805\.png$|BG37_Giant_805\/normal_256\.webp\?v=)/));
check(true, 'Hovered chronomal card shows its card');
await page.mouse.move(5, 5);
await page.waitForFunction(() => document.querySelector('.hs-bgg-preview').hidden);
check(true, 'Moving away hides the card');
await card.screenshot({ path: `${shots}/feed-1440.png` });
await card.locator('.hs-bgg-m__hit').nth(2).hover();
await page.waitForFunction(() => document.querySelector('.hs-bgg-preview.is-ready:not([hidden])'), null, { timeout: 15000 });
await page.waitForTimeout(300);
await page.screenshot({ path: `${shots}/feed-hover-1440.png` });
await page.mouse.move(5, 5);
for (const width of [320, 390, 768, 1024]) {
	await page.setViewportSize({ width, height: 900 });
	check(await overflow(page) <= 0, `Feed has no horizontal scroll at ${width}px`);
	check(await page.locator('#meta .hs-bgg-builds__scroll').evaluate(box =>
		box.scrollWidth <= box.clientWidth + 1 && box.querySelector('tbody td:last-child').getBoundingClientRect().width > 0
	), `Key minions visible without scrolling sideways at ${width}px`);
	check(await perRow(card.locator('.hs-bgg-board')) === (width <= 600 ? 4 : 7), `Feed board columns at ${width}px`);
	const foot = await card.locator('.hs-bgg-card__foot .hs-bgg-button').evaluateAll(links => links.map(link => Math.round(link.getBoundingClientRect().top)));
	check(foot.length === 2 && foot[0] === foot[1], `Both card buttons share one line at ${width}px`);
	await card.screenshot({ path: `${shots}/feed-${width}.png` });
}

// A click opens the full card in the site lightbox; Escape closes it.
await page.setViewportSize({ width: 1440, height: 1000 });
await card.locator('.hs-bgg-m__hit').first().click();
await page.waitForFunction(() => (document.querySelector('dialog[open] .hs-lightbox__image')?.getAttribute('src') || '').match(/\/(?:512x\/BG27_556\.png$|BG27_556_G\/golden_512\.webp\?v=)/), null, { timeout: 15000 });
check(page.url().endsWith('/battleground/games/'), 'Clicking a minion opens its full card in the lightbox');
await page.keyboard.press('Escape');
await page.waitForFunction(() => !document.querySelector('dialog[open]'));
check(true, 'Escape closes the lightbox');

// The share picture: a download on the card, drawn on first request.
const shareUrl = `${base}/battleground/games/${fixture.first.slice(0, 8)}/share/`;
const [download] = await Promise.all([page.waitForEvent('download'), card.locator('.hs-bgg-button--quiet').click()]);
check(download.suggestedFilename() === `manacost-bg-${fixture.first.slice(0, 8)}.jpg`, 'Download offers the picture file');
let picture = await context.request.get(shareUrl);
for (let attempt = 0; attempt < 10 && picture.status() === 503; attempt++) {
	await page.waitForTimeout(1000);
	picture = await context.request.get(shareUrl);
}
check(picture.status() === 200 && picture.headers()['content-type'] === 'image/jpeg' && (await picture.body()).length > 20000, `Picture answers a JPEG: ${picture.status()} ${picture.headers()['content-type']} ${(await picture.body()).length}`);
const size = await page.evaluate(async (url) => { const image = new Image(); image.src = url; await image.decode(); return [image.naturalWidth, image.naturalHeight]; }, shareUrl);
check(size[0] === 1200 && size[1] === 630, 'Picture is 1200×630');
writeFileSync(`${shots}/share.jpg`, await picture.body());
check((await context.request.get(`${base}/battleground/games/deadbeef/share/`)).status() === 404, 'No picture for an unknown game');

// Filters: links narrow the feed and stay out of the index.
await page.evaluate(() => {
    window.hsBggSamePage = true;
    window.hsBggFilters = [];
    document.addEventListener('hs-bgg:content', e => { if (e.detail) window.hsBggFilters.push(e.detail); });
});
if (!await page.locator('.hs-bgg-types').evaluate(el => el.open)) await page.locator('.hs-bgg-types summary').click();
await page.locator('.hs-bgg-filter').nth(1).getByRole('link', { name: /Пираты/ }).click();
await page.waitForURL(/\?type=pirate$/);
check(await page.locator('.hs-bgg-card').count() === fixture.pirates && (await page.locator('.hs-bgg-card__name').first().textContent()).includes("Кит'икс"), 'Type filter narrows the feed');
check(!(await page.locator('meta[name="robots"]').getAttribute('content')).includes('noindex') && (await head()).canonical.join() === `${base}/battleground/games/?type=pirate`, 'A build with enough games is an indexable page with its own canonical');
check((await page.locator('h1').textContent()).trim() === 'Сборка через Пиратов: финальные столы' && (await page.title()).startsWith('Сборка через Пиратов на Полях сражений'), 'The build page has its own heading and title, also after an in-place swap');
check((await page.locator('#meta h2').textContent()).startsWith('Сборка через Пиратов'), 'The build page explains its build');
check(await page.locator('.hs-bgg-opt.is-current').count() === 3 && (await page.locator('.hs-bgg-filters__summary').textContent()).includes(`Найдено ${fixture.pirates}`), 'Current options and the result count');
await page.locator('.hs-bgg-filter').nth(2).getByRole('link', { name: /8\s000\+/ }).click();
await page.waitForURL(/type=pirate&rating=8000$/);
check(await page.locator('.hs-bgg-card').count() === fixture.pirates, 'Filters combine');
check((await page.locator('meta[name="robots"]').getAttribute('content')).includes('noindex') && (await head()).canonical.join() === `${base}/battleground/games/`, 'Combined selections are noindex and point their canonical at the feed');
check(await page.evaluate(() => window.hsBggSamePage === true), 'Filters change the feed without reloading the page');
const focused = await page.evaluate(() => ({ tag: document.activeElement?.tagName, href: document.activeElement?.getAttribute('href') || '', inFilters: Boolean(document.activeElement?.closest('.hs-bgg-filters')), url: location.href }));
check(focused.href.includes('rating=8000') && focused.inFilters, 'Focus stays on the chosen filter after the swap: ' + JSON.stringify(focused));
await page.goBack();
await page.waitForURL(/\?type=pirate$/);
await page.waitForFunction(() => !document.querySelector('.hs-bgg-body.is-loading') && document.querySelectorAll('.hs-bgg-opt.is-current').length === 3);
check(await page.evaluate(() => window.hsBggSamePage === true) && await page.locator('.hs-bgg-card').count() === fixture.pirates, 'Back returns to the previous selection in place');
await page.locator('.hs-bgg-filters__summary a').click();
await page.waitForURL(/\/battleground\/games\/$/);
check(await page.locator('.hs-bgg-card').count() === 10, 'Reset returns the whole feed');
assert.deepEqual(await page.evaluate(() => window.hsBggFilters), [
    { filter: 'type', found: fixture.pirates }, { filter: 'rating', found: fixture.pirates }, { filter: 'reset', found: 12 },
]);
await page.locator('.hs-bgg-head').scrollIntoViewIfNeeded();
await page.screenshot({ path: `${shots}/view-feed-1440.png` });

// Keyboard: Tab moves from the hero name through the clickable build badge to the first minion and shows its card.
await page.locator('.hs-bgg-card').first().locator('.hs-bgg-card__name a').focus();
await page.keyboard.press('Tab');
await page.waitForFunction(() => Boolean(document.activeElement?.closest('.hs-bgg-badge--tribe')));
check(true, 'Keyboard Tab reaches the clickable minion-type badge');
await page.keyboard.press('Tab');
await page.waitForFunction(() => document.activeElement?.classList.contains('hs-bgg-m__hit') && !document.querySelector('.hs-bgg-preview').hidden);
check(true, 'Keyboard focus on a minion shows its card');
await page.keyboard.press('Escape');
check(await preview.isHidden(), 'Escape hides the card');
const pathButton = page.locator('.hs-bgg-card').first().locator('.hs-bgg-button:not(.hs-bgg-button--quiet)');
check((await pathButton.getAttribute('target')) === '_blank' && (await pathButton.getAttribute('rel')) === 'noopener', 'The path button opens a new tab');
// The new tab itself is the browser's job (popup timing varies on CI runners); the link must point at the game.
check((await pathButton.getAttribute('href')) === `${base}/battleground/games/${fixture.first.slice(0, 8)}/` && page.url().endsWith('/battleground/games/'), 'The path button links to the game page');
await page.goto(`${base}/battleground/games/${fixture.first.slice(0, 8)}/`);
const gameHead = await head();
check(gameHead.marker && gameHead.canonical.length === 1 && gameHead.canonical[0] === `${base}/battleground/games/${fixture.first.slice(0, 8)}/` && gameHead.description.startsWith('Партия на Полях сражений'), 'SEO plugin prints the game canonical and description');
check(gameHead.ogTitle.startsWith('Грибомант Флургл') && gameHead.ogDescription.startsWith('Партия на Полях сражений'), 'Social title and description of the game page');
check((await page.locator('meta[property="og:image"]').getAttribute('content')) === `${base}/battleground/games/${fixture.first.slice(0, 8)}/share/`, 'Game page shares its picture');
check(await page.locator('.hs-bgg-toolbar .hs-bgg-actions a[download]').count() === 1, 'Game page offers the picture download');
check(await page.locator('.hs-bgg-head .hs-bgg-badge--hero a[href*="?hero=TB_BaconShop_HERO_55"]').count() === 1 && await page.locator('.hs-bgg-head .hs-bgg-badge--tribe a[href*="?type=murloc"]').count() === 1, 'Game page header links to the hero and build landing pages');
check(await page.locator('.hs-bgg-offered .hs-bgg-offer').count() === 4 && await page.locator('.hs-bgg-offer.is-chosen').count() === 1, 'Heroes offered at the start, the chosen one marked');
check(await page.locator('.hs-bgg-power').count() === 1 && (await page.locator('.hs-bgg-chart').filter({ hasText: 'Сила героя по ходам' }).locator('.hs-bgg-cols li').count()) === 14, 'Hero power chart with a column per turn');
check((await page.locator('.hs-bgg-figures').textContent()).includes('Тройки') && (await page.locator('.hs-bgg-figures').textContent()).includes('Убито существ соперников'), 'Triples and kills figures');
const compact = await page.locator('.hs-bgg-group--chrono .hs-bgg-tile').evaluateAll(tiles => tiles.map(tile => tile.getBoundingClientRect().width));
check(compact.length > 0 && compact.every(width => width <= 290), 'Chronomal tiles in the path are compact: ' + compact.join(','));

// A separate golden ID must retain the base card as its 256px preview backup.
const damageCard = page.locator('.hs-bgg-hbars li[data-card="BG21_025_G"]').first();
const goldenUrl = await damageCard.getAttribute('data-hq');
check(goldenUrl?.includes('/BG21_025_G/golden_256.webp'), 'Damage chart keeps the golden ID');
await page.route(goldenUrl, route => route.fulfill({ status: 404, body: '' }));
await page.route('**/256x/BG21_025.png', route => route.fulfill({
	contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="256" height="388"/>'
}));
await damageCard.hover();
await page.waitForFunction(() => document.querySelector('.hs-bgg-preview.is-ready img')?.src.endsWith('/256x/BG21_025.png'));
await page.unroute(goldenUrl);

// Game page.
check((await page.title()).startsWith('Грибомант Флургл: путь к итоговому столу'), 'Game page title');
check((await page.locator('h1').textContent()).trim() === 'Грибомант Флургл: путь к итоговому столу', 'Game page heading');
const gameRobots = await page.locator('meta[name="robots"]').getAttribute('content');
check(gameRobots.includes('noindex') && gameRobots.includes('follow'), 'Game page is noindex, follow');
check(await page.locator('.hs-bgg-tier').count() === 6, 'Six tavern tiers');
check(await page.locator('.hs-bgg-jump a').count() === 4, 'Jump links to every section');
check(await page.locator('.hs-bgg-figure').count() === 8 && (await page.locator('.hs-bgg-figures').textContent()).includes('+300 за игру'), 'Key figures with the rating change');
check(await page.locator('.hs-bgg-chart').count() === 5 && await page.locator('.hs-bgg-chart details table').count() === 5, 'Five charts, each with a table view');
const strength = page.locator('.hs-bgg-chart').first().locator('.hs-bgg-plot__area');
await strength.scrollIntoViewIfNeeded();
await page.waitForTimeout(200);
const strengthBox = await strength.boundingBox();
await page.mouse.move(strengthBox.x + strengthBox.width - 4, strengthBox.y + strengthBox.height / 2);
await page.waitForFunction(() => { const tip = document.querySelector('.hs-bgg-tip'); return tip && !tip.hidden && tip.textContent.startsWith('Ход 14'); });
check(await page.locator('.hs-bgg-chart').first().locator('.hs-bgg-plot__cross').isVisible(), 'Hovering the strength chart shows the turn and a crosshair');
await page.screenshot({ path: `${shots}/view-stats-1440.png` });
await page.mouse.move(5, 5);
await page.locator('.hs-bgg-cards__item a').first().click();
await page.waitForFunction(() => (document.querySelector('dialog[open] .hs-lightbox__image')?.getAttribute('src') || '').match(/\/(?:512x\/BG37_Giant_805\.png$|BG37_Giant_805\/normal_512\.webp\?v=)/), null, { timeout: 15000 });
check(await page.locator('dialog[open] .hs-lightbox__counter').textContent() === '1 из 3', 'Chronomal cards open as a gallery of three');
await page.keyboard.press('Escape');
await page.waitForFunction(() => !document.querySelector('dialog[open]'));
check(await page.locator('.hs-bgg-steps a').count() === 6 && await page.locator('.hs-bgg-steps img').evaluateAll(images => images.every(i => i.complete && i.naturalWidth > 0 && i.src.includes('/assets/tier'))), 'Tier shields from the game lead the path');
const shieldHeights = await page.locator('#hs-bg-games .hs-bgg-tier-icon').evaluateAll(images => [...new Set(images.map(i => Math.round(i.getBoundingClientRect().height)))].sort((a, b) => a - b));
check(shieldHeights.every(height => height >= 18 && height <= 56), 'Tier shields keep their sizes: ' + shieldHeights.join(','));
check((await page.locator('.hs-bgg-tier').nth(5).textContent()).includes('ходы 8–14'), 'Last tier spans to the final turn');
check(await page.locator('.hs-bgg-cards__item > a > img').count() === 3, 'Chronomal picks as rendered cards');
check(await page.locator('.hs-bgg-tier').nth(2).locator('.hs-bgg-tile__name').textContent() === 'Хрономальный грибовед', 'Pick shown on its tier');
check(await page.locator('.hs-bgg-tier').nth(5).locator('.hs-bgg-buy').count() > 10, 'Purchases are shown as portraits');
check(await page.locator('.hs-bgg-toolbar a[href*="replays.firestoneapp.com"]').getAttribute('rel') === 'nofollow noopener', 'Replay link is external and safe');
const gameBand = await page.locator('.hs-bgg-head--game').evaluate(el => ({ width: el.getBoundingClientRect().width, content: document.querySelector('.td-main-content-wrap .td-container').getBoundingClientRect().width, title: getComputedStyle(el.querySelector('.hs-bgg-head__title')).color, art: el.querySelector('.hs-bgg-head__art').naturalWidth > 0 }));
check(gameBand.width > gameBand.content && gameBand.title === 'rgb(255, 255, 255)' && gameBand.art, 'Game page opens with the heading band of the feed: ' + JSON.stringify(gameBand));
check(await page.locator('.hs-bgg-section--board .hs-bgg-table').evaluate(el => getComputedStyle(el).borderTopLeftRadius) === '16px', 'The final board sits on its own surface');
const motion = await page.evaluate(() => ({ deal: getComputedStyle(document.querySelector('.hs-bgg-section--board .hs-bgg-m')).animationName, preload: [...document.querySelectorAll('link[rel="preload"][as="image"]')].map(link => link.getAttribute('href')) }));
check(motion.deal === 'hs-bgg-deal' && motion.preload.some(href => href.includes('/512x/')), 'The final board is dealt in and the band art is preloaded: ' + JSON.stringify(motion));
await page.waitForTimeout(900);
await page.locator('.hs-bgg-section--board .hs-bgg-m__hit').first().hover();
check(await reaches(page, () => getComputedStyle(document.querySelector('.hs-bgg-section--board .hs-bgg-m')).transform.includes('-3')), 'A dealt minion still lifts on hover');
await page.mouse.move(5, 5);
await page.emulateMedia({ reducedMotion: 'reduce' });
check(await page.locator('.hs-bgg-section--board .hs-bgg-m').first().evaluate(el => getComputedStyle(el).animationName) === 'none', 'No dealing animation for reduced motion');
await page.emulateMedia({ reducedMotion: 'no-preference' });
await page.locator('.hs-bgg-steps a').nth(3).click();
await page.waitForFunction(() => location.hash === '#tier-4');
check(true, 'A tier shield jumps to its tier');
await page.locator('#path').scrollIntoViewIfNeeded();
await page.screenshot({ path: `${shots}/view-path-1440.png` });
await page.locator('.hs-bgg-tier').nth(5).locator('.hs-bgg-buy').first().hover();
await page.waitForFunction(() => document.querySelector('.hs-bgg-preview.is-ready:not([hidden])'), null, { timeout: 15000 });
check(true, 'Hovered purchase shows its card');
await page.mouse.move(5, 5);
await page.locator('#hs-bg-games').screenshot({ path: `${shots}/game-1440.png` });
for (const width of [320, 390, 768, 1024]) {
	await page.setViewportSize({ width, height: 900 });
	check(await overflow(page) <= 0, `Game page has no horizontal scroll at ${width}px`);
	await page.locator('#hs-bg-games').screenshot({ path: `${shots}/game-${width}.png` });
}

// Touch: a tap opens the full card in the lightbox and stays on the page.
const phone = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });
const touch = await phone.newPage();
touch.on('pageerror', e => report.errors.push(e.message));
await touch.goto(`${base}/battleground/games/`);
await touch.locator('.hs-bgg-card').first().locator('.hs-bgg-m__hit').first().tap();
await touch.waitForFunction(() => document.querySelector('dialog[open] .hs-lightbox__image'), null, { timeout: 15000 });
check(touch.url().endsWith('/battleground/games/'), 'Tapping a minion opens its card and stays on the feed');
await touch.locator('dialog[open] .hs-lightbox__close').tap();
await touch.waitForFunction(() => !document.querySelector('dialog[open]'));
check(true, 'The lightbox closes');
check(await overflow(touch) <= 0, 'Phone feed fits the viewport');
check(await touch.locator('.hs-bgg-rating .hs-bgg-opt').evaluateAll(options => options.length > 0 && options.every(el => {
	const rect = el.getBoundingClientRect();
	return rect.width > 0 && rect.left >= 0 && rect.right <= document.documentElement.clientWidth;
})), 'Every rating is visible without scrolling sideways');
await touch.locator('.hs-bgg-types summary').tap();
check(await overflow(touch) <= 0 && await touch.locator('.hs-bgg-types a').first().isVisible(), 'Type links fit after opening');
await touch.locator('.hs-bgg-types summary').tap();
await touch.locator('details.hs-bgg-drop summary').tap();
check(await overflow(touch) <= 0 && await touch.locator('.hs-bgg-drop__list').evaluate(el => el.getBoundingClientRect().right <= document.documentElement.clientWidth), 'The open hero list fits a phone');
await touch.locator('details.hs-bgg-drop summary').tap();
await touch.locator('.hs-bgg-head').scrollIntoViewIfNeeded();
await touch.screenshot({ path: `${shots}/view-feed-phone.png` });
await touch.goto(`${base}/battleground/games/${fixture.first.slice(0, 8)}/`);
check(await overflow(touch) <= 0, 'Game page fits a phone');
check(await touch.locator('.hs-bgg-head__crumbs').evaluate(el => el.getBoundingClientRect().height <= 26 && el.scrollWidth >= el.clientWidth), 'Band crumbs stay on one line on a phone (no shift when the web font arrives)');
await touch.locator('#stats').scrollIntoViewIfNeeded();
await touch.screenshot({ path: `${shots}/view-stats-phone.png` });
await touch.locator('#path').scrollIntoViewIfNeeded();
await touch.screenshot({ path: `${shots}/view-path-phone.png` });
await phone.close();
await page.setViewportSize({ width: 1440, height: 1000 });
await page.locator('.hs-bgg-head__crumbs a[href$="/battleground/games/"]').click();
await page.waitForURL(/\/battleground\/games\/$/);
check(true, 'Back link returns to the feed');

// Pagination and unknown routes.
const second = await page.goto(`${base}/battleground/games/page/2/`);
check(second.status() === 200 && await page.locator('.hs-bgg-card').count() === 2, 'Second page has the rest');
const deepRobots = await page.locator('meta[name="robots"]').getAttribute('content');
check(deepRobots.includes('noindex') && deepRobots.includes('follow'), 'Deeper page is noindex, follow');
check(await page.locator('.hs-bgg-pager [aria-current="page"]').textContent() === '2', 'Pager marks the page');
check((await page.goto(`${base}/battleground/games/page/3/`)).status() === 404, 'Past the last page is 404');
check((await page.goto(`${base}/battleground/games/deadbeef/`)).status() === 404, 'Unknown game is 404');
const missingClass = await page.locator('body').getAttribute('class');
const missingCss = await page.evaluate(() => [...document.styleSheets].some(s => (s.href || '').includes('/hs-bg-games/games.css')));
check(missingClass.includes('error404') && !missingCss, 'A 404 answer stays a theme 404 without the feed styles');
const other = await page.goto(`${base}/battleground/`);
check(other.status() === 404 || other.url().endsWith('/battlegrounds/'), 'Parent path is not taken over');
const injected = await page.goto(`${base}/?hs_bg_games=1&hs_bg_game=0`);
check(injected.status() === 200 && await page.locator('#hs-bg-games').count() === 0, 'Query parameters cannot open the feed on other URLs');
for (const [from, to] of [['/battleground/games', '/battleground/games/'], ['/battleground/games/page/1/', '/battleground/games/'], [`/battleground/games/${fixture.first.slice(0, 8)}`, `/battleground/games/${fixture.first.slice(0, 8)}/`]]) {
	const redirect = await context.request.get(`${base}${from}`, { maxRedirects: 0 });
	check(redirect.status() === 301 && new URL(redirect.headers().location, base).pathname === to, `${from} redirects to ${to}`);
}

// Article embed and the editor tools.
const article = await page.goto(fixture.article);
check(article.status() === 200 && await page.locator('.hs-bgg-embed .hs-bgg-card').count() === 1 && await page.locator('.hs-bgg-embed .hs-bgg-m').count() === 7, 'An article shows the embedded game card');
await page.setViewportSize({ width: 768, height: 1000 });
const compactCard = await page.locator('.hs-bgg-embed .hs-bgg-card').evaluate(el => ({
	width: Math.round(el.getBoundingClientRect().width),
	buttons: [...el.querySelectorAll('.hs-bgg-card__foot .hs-bgg-button')].map(link => Math.round(link.getBoundingClientRect().top)),
	tiles: [...el.querySelectorAll('.hs-bgg-card__chrono .hs-bgg-tile')].map(tile => Math.round(tile.getBoundingClientRect().top)),
	// Every word of a tile name sits on one line (soft wraps do not show in innerText).
	words: [...el.querySelectorAll('.hs-bgg-tile__name')].every(name => {
		const text = name.firstChild;
		let start = 0;
		return text.textContent.split(' ').every(word => {
			const range = document.createRange();
			range.setStart(text, start);
			range.setEnd(text, start + word.length);
			start += word.length + 1;
			return new Set([...range.getClientRects()].map(rect => Math.round(rect.top))).size <= 1;
		});
	}),
	zoom: getComputedStyle(el.querySelector('.hs-bgg-tile__art img')).transform,
}));
check(compactCard.buttons.length === 2 && compactCard.buttons[0] === compactCard.buttons[1] && new Set(compactCard.tiles).size <= 2, 'In an article column the picks are compact and both buttons share one line: ' + JSON.stringify(compactCard));
check(compactCard.words && compactCard.zoom.startsWith('matrix(1.5'), 'Tile names do not break inside words; timewarped art is cropped past its white margins');
await page.setViewportSize({ width: 390, height: 900 });
const iconButton = await page.locator('.hs-bgg-embed .hs-bgg-button--quiet').boundingBox();
check(iconButton.width >= 44 && iconButton.height >= 44, 'The icon download button is a 44px target: ' + JSON.stringify(iconButton));
await page.locator('.hs-bgg-embed').screenshot({ path: `${shots}/embed-768.png` });
await page.setViewportSize({ width: 1440, height: 1000 });
const embedStyle = await page.locator('.hs-bgg-embed .hs-bgg-card').evaluate(el => ({ radius: getComputedStyle(el).borderTopLeftRadius, list: getComputedStyle(el.querySelector('.hs-bgg-board')).listStyleType, name: el.querySelector('.hs-bgg-card__name').tagName }));
check(embedStyle.radius === '14px' && embedStyle.list === 'none' && embedStyle.name === 'H3', 'The embed keeps its styles inside article content: ' + JSON.stringify(embedStyle));
await page.locator('.hs-bgg-embed .hs-bgg-m__hit').first().hover();
await page.waitForFunction(() => !document.querySelector('.hs-bgg-preview').hidden);
check(true, 'Card preview works in the article');
check(await overflow(page) <= 0, 'The embed fits the article');
await page.locator('.hs-bgg-embed').screenshot({ path: `${shots}/embed-1440.png` });
const editor = await browser.newContext({ viewport: { width: 1440, height: 1000 }, permissions: ['clipboard-read', 'clipboard-write'] });
const admin = await editor.newPage();
admin.on('pageerror', e => report.errors.push(e.message));
await loginToAdmin(admin, base, env.WP_TEST_ADMIN_USER, env.WP_TEST_ADMIN_PASSWORD);
await admin.goto(`${base}/battleground/games/`);
await admin.waitForFunction(() => document.querySelectorAll('.hs-bgg-copy:not([hidden])').length === 10);
check(true, 'Editors see the shortcode buttons');
await admin.locator('.hs-bgg-copy').first().click();
await admin.waitForFunction(() => document.querySelector('.hs-bgg-copy .hs-bgg-copy__text').textContent === 'Скопировано');
check((await admin.evaluate(() => navigator.clipboard.readText())) === `[hs_bg_game id="${fixture.first.slice(0, 8)}"]`, 'The button copies the shortcode');
await admin.locator('.hs-bgg-card').first().screenshot({ path: `${shots}/feed-editor-1440.png` });
await editor.close();

const authorContext = await browser.newContext({ viewport: { width: 390, height: 900 }, permissions: ['clipboard-read', 'clipboard-write'] });
const author = await authorContext.newPage();
await loginToAdmin(author, base, 'bg-games-author', fixture.author_password);
const permission = await author.request.post(`${base}/wp-admin/admin-ajax.php`, { form: { action: 'hs_bg_games_editor' } });
check((await permission.json()).editor === true, 'An author without edit_posts may copy the public game shortcode');
check((await author.request.get(`${base}/wp-admin/options-general.php`, { maxRedirects: 0 })).status() === 403, 'Copy access leaves management denied');
await author.goto(`${base}/battleground/games/`);
const authorCopy = author.locator('.hs-bgg-copy:visible').first();
await authorCopy.focus();
await author.keyboard.press('Enter');
await authorCopy.getByText('Скопировано').waitFor();
check((await author.evaluate(() => navigator.clipboard.readText())) === `[hs_bg_game id="${fixture.first.slice(0, 8)}"]`, 'Author can copy a game shortcode with the keyboard');
await authorContext.close();

check(report.errors.length === 0, 'No page errors: ' + report.errors.join('; '));
writeFileSync('.artifacts/bg-games/report.json', JSON.stringify(report, null, 2));
await browser.close();
console.log(`bg-games browser: ${report.checks.length} checks passed`);
