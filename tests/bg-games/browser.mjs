// Battlegrounds games in a real browser: feed and game page routes, SEO tags, layers, widths, keyboard and pagination.
import { chromium } from 'playwright';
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
const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
const page = await context.newPage();
page.on('pageerror', e => report.errors.push(e.message));

// Feed.
const response = await page.goto(`${base}/battleground/games/`);
check(response.status() === 200, 'Feed answers 200');
check((await page.title()).startsWith('Игры на Полях сражений'), 'Feed title');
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
check(feedHead.marker && feedHead.canonical.length === 1 && feedHead.canonical[0] === `${base}/battleground/games/` && feedHead.description.startsWith('Лента свежих партий'), 'SEO plugin prints the feed canonical and description');
check(feedHead.ogTitle.startsWith('Игры на Полях сражений') && feedHead.twitterTitle === feedHead.ogTitle && feedHead.ogDescription.startsWith('Лента свежих партий'), 'Social title and description of the feed, not the home page');
check(await page.locator('h1').count() === 1 && (await page.locator('h1').textContent()).trim() === 'Игры на Полях сражений', 'One page heading');
check(await page.locator('.hs-bgg-masthead__art').evaluate(i => i.complete && i.naturalWidth > 0) && (await page.locator('.hs-bgg-masthead__stats').textContent()).includes('партий в ленте12'), 'Masthead with art and archive size');
check(await page.locator('.hs-bgg__source').count() === 0 && !(await page.locator('#hs-bg-games').textContent()).includes('Партии из архива Firestone'), 'No source line');
check(await page.locator('.hs-bgg-filter').count() === 3, 'Hero, type and rating filters');
check(!(await page.locator('body').getAttribute('class')).includes('error404'), 'No 404 body class');
const robots = await page.locator('meta[name="robots"]').getAttribute('content').catch(() => '');
check(!String(robots).includes('noindex'), 'First page is indexable');
const cards = page.locator('.hs-bgg-card');
check(await cards.count() === 10, 'Ten games on the first page');
const card = cards.first();
check(await card.locator('.hs-bgg-board .hs-bgg-m').count() === 7, 'Final board has seven minions');
check((await card.locator('.hs-bgg-card__name').textContent()).startsWith('Грибомант Флургл'), 'Hero name from the catalog');
check((await card.locator('.hs-bgg-tile__name').allTextContents()).join('|') === 'Хрономальный грибовед|Хрономальный склад доспехов|Хрономальный звездожабр', 'Chronomal cards are named');
check(await card.locator('.hs-bgg-tile .hs-bgg-tier-icon').count() === 0 && !(await card.locator('.hs-bgg-tiles').textContent()).includes('таверна'), 'Feed tiles show no tavern tier');
check(await card.locator('.hs-bgg-tile__art').evaluateAll(spans => spans.every(span => span.getBoundingClientRect().width >= 50 && getComputedStyle(span.querySelector('img')).transform !== 'none')), 'Chronomal art is large and cropped past white margins');
const badges = await card.locator('.hs-bgg-badge').evaluateAll(items => items.map(item => ({ text: item.textContent.trim(), mask: (style => style.maskImage || style.webkitMaskImage || '')(getComputedStyle(item.querySelector('.hs-bgg-badge__crown') || item)), art: item.querySelector('img')?.src || '' })));
check(badges.length === 2 && badges[0].text.includes('4') && badges[0].mask.includes('crown.webp'), 'Rating badge with the Battlegrounds crown');
check(badges[1].text.endsWith('Мурлоки') && badges[1].art.endsWith('/BGS_020.webp'), 'Minion type badge with its portrait');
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

// Hover shows the rendered card; golden minions show their normal card.
const preview = page.locator('.hs-bgg-preview');
check(await preview.count() === 1 && await preview.isHidden(), 'Preview waits for a hover');
await card.locator('.hs-bgg-m__hit').first().hover();
await page.waitForFunction(() => document.querySelector('.hs-bgg-preview.is-ready:not([hidden])'), null, { timeout: 15000 });
check((await preview.locator('img').getAttribute('src')).endsWith('/bgs/latest/ruRU/256x/BG27_556.png'), 'Hovered golden minion shows its card');
const previewBox = await preview.boundingBox();
check(previewBox.width > 150 && previewBox.y >= 0 && previewBox.x >= 0, 'Preview fits the viewport');
await card.locator('.hs-bgg-tile').first().hover();
await page.waitForFunction(() => (document.querySelector('.hs-bgg-preview img')?.getAttribute('src') || '').endsWith('/BG37_Giant_805.png'));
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
	check(await perRow(card.locator('.hs-bgg-board')) === (width <= 600 ? 4 : 7), `Feed board columns at ${width}px`);
	await card.screenshot({ path: `${shots}/feed-${width}.png` });
}

// A click opens the full card in the site lightbox; Escape closes it.
await page.setViewportSize({ width: 1440, height: 1000 });
await card.locator('.hs-bgg-m__hit').first().click();
await page.waitForFunction(() => (document.querySelector('dialog[open] .hs-lightbox__image')?.getAttribute('src') || '').endsWith('/512x/BG27_556.png'), null, { timeout: 15000 });
check(page.url().endsWith('/battleground/games/'), 'Clicking a minion opens its full card in the lightbox');
await page.keyboard.press('Escape');
await page.waitForFunction(() => !document.querySelector('dialog[open]'));
check(true, 'Escape closes the lightbox');

// Filters: links narrow the feed and stay out of the index.
await page.locator('.hs-bgg-filter').nth(1).getByRole('link', { name: /Пираты/ }).click();
await page.waitForURL(/\?type=pirate$/);
check(await page.locator('.hs-bgg-card').count() === fixture.pirates && (await page.locator('.hs-bgg-card__name').first().textContent()).includes("Кит'икс"), 'Type filter narrows the feed');
check((await page.locator('meta[name="robots"]').getAttribute('content')).includes('noindex'), 'Filtered selection is noindex');
check((await head()).canonical.join() === `${base}/battleground/games/`, 'Filtered selection points its canonical at the feed');
check(await page.locator('.hs-bgg-opt.is-current').count() === 3 && (await page.locator('.hs-bgg-filters__summary').textContent()).includes(`Найдено ${fixture.pirates}`), 'Current options and the result count');
await page.locator('.hs-bgg-filter').nth(2).getByRole('link', { name: /8\s000\+/ }).click();
await page.waitForURL(/type=pirate&rating=8000$/);
check(await page.locator('.hs-bgg-card').count() === fixture.pirates, 'Filters combine');
await page.locator('.hs-bgg-filters__summary a').click();
await page.waitForURL(/\/battleground\/games\/$/);
check(await page.locator('.hs-bgg-card').count() === 10, 'Reset returns the whole feed');
await page.locator('.hs-bgg-masthead').scrollIntoViewIfNeeded();
await page.screenshot({ path: `${shots}/view-feed-1440.png` });

// Keyboard: a focused minion shows its card; the button opens the game page.
await page.locator('.hs-bgg-card').first().locator('.hs-bgg-card__name a').focus();
await page.keyboard.press('Tab');
await page.waitForFunction(() => document.activeElement?.classList.contains('hs-bgg-m__hit') && !document.querySelector('.hs-bgg-preview').hidden);
check(true, 'Keyboard focus on a minion shows its card');
await page.keyboard.press('Escape');
check(await preview.isHidden(), 'Escape hides the card');
await page.locator('.hs-bgg-card').first().locator('.hs-bgg-button').click();
await page.waitForURL(/\/battleground\/games\/[0-9a-f]{8}\/$/);
check(page.url().endsWith(`/battleground/games/${fixture.first.slice(0, 8)}/`), 'Button opens the game page');
const gameHead = await head();
check(gameHead.marker && gameHead.canonical.length === 1 && gameHead.canonical[0] === `${base}/battleground/games/${fixture.first.slice(0, 8)}/` && gameHead.description.startsWith('Партия на Полях сражений'), 'SEO plugin prints the game canonical and description');
check(gameHead.ogTitle.startsWith('Грибомант Флургл') && gameHead.ogDescription.startsWith('Партия на Полях сражений'), 'Social title and description of the game page');

// Game page.
check((await page.title()).startsWith('Грибомант Флургл: путь к итоговому столу'), 'Game page title');
check((await page.locator('h1').textContent()).trim() === 'Грибомант Флургл: путь к итоговому столу', 'Game page heading');
const gameRobots = await page.locator('meta[name="robots"]').getAttribute('content');
check(gameRobots.includes('noindex') && gameRobots.includes('follow'), 'Game page is noindex, follow');
check(await page.locator('.hs-bgg-tier').count() === 6, 'Six tavern tiers');
check(await page.locator('.hs-bgg-jump a').count() === 4, 'Jump links to every section');
check(await page.locator('.hs-bgg-figure').count() === 5 && (await page.locator('.hs-bgg-figures').textContent()).includes('+300 за игру'), 'Key figures with the rating change');
check(await page.locator('.hs-bgg-chart').count() === 4 && await page.locator('.hs-bgg-chart details table').count() === 4, 'Four charts, each with a table view');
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
await page.waitForFunction(() => (document.querySelector('dialog[open] .hs-lightbox__image')?.getAttribute('src') || '').endsWith('/512x/BG37_Giant_805.png'), null, { timeout: 15000 });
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
check(await page.locator('.hs-bgg-replay a').getAttribute('rel') === 'nofollow noopener', 'Replay link is external and safe');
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
check(await overflow(touch) <= 0 && await touch.locator('.hs-bgg-filter__options').first().evaluate(el => el.scrollWidth >= el.clientWidth), 'Filters scroll inside their rows on a phone');
await touch.locator('.hs-bgg-masthead').scrollIntoViewIfNeeded();
await touch.screenshot({ path: `${shots}/view-feed-phone.png` });
await touch.goto(`${base}/battleground/games/${fixture.first.slice(0, 8)}/`);
check(await overflow(touch) <= 0, 'Game page fits a phone');
await touch.locator('#stats').scrollIntoViewIfNeeded();
await touch.screenshot({ path: `${shots}/view-stats-phone.png` });
await touch.locator('#path').scrollIntoViewIfNeeded();
await touch.screenshot({ path: `${shots}/view-path-phone.png` });
await phone.close();
await page.setViewportSize({ width: 1440, height: 1000 });
await page.locator('.hs-bgg-back a').click();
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

check(report.errors.length === 0, 'No page errors: ' + report.errors.join('; '));
writeFileSync('.artifacts/bg-games/report.json', JSON.stringify(report, null, 2));
await browser.close();
console.log(`bg-games browser: ${report.checks.length} checks passed`);
