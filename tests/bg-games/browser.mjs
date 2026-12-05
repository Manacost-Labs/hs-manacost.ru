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
check(await page.locator('h1').count() === 1 && (await page.locator('h1').textContent()).trim() === 'Игры на Полях сражений', 'One page heading');
check(!(await page.locator('body').getAttribute('class')).includes('error404'), 'No 404 body class');
const robots = await page.locator('meta[name="robots"]').getAttribute('content').catch(() => '');
check(!String(robots).includes('noindex'), 'First page is indexable');
const cards = page.locator('.hs-bgg-card');
check(await cards.count() === 10, 'Ten games on the first page');
const card = cards.first();
check(await card.locator('.hs-bgg-board .hs-bgg-m').count() === 7, 'Final board has seven minions');
check((await card.locator('.hs-bgg-card__name').textContent()).startsWith('Грибомант Флургл'), 'Hero name from the catalog');
check((await card.locator('.hs-bgg-tile__name').allTextContents()).join('|') === 'Хрономальный грибовед|Хрономальный склад доспехов|Хрономальный звездожабр', 'Chronomal cards are named');
check(await card.locator('.hs-bgg-tile__art').evaluateAll(images => images.every(i => i.getBoundingClientRect().width >= 50)), 'Chronomal art is large enough to see');
const layers = await card.locator('.hs-bgg-m').first().evaluate(el => ({
	taunt: getComputedStyle(el, '::before').backgroundImage,
	frame: getComputedStyle(el.querySelector('.hs-bgg-m__frame')).backgroundImage,
	radius: getComputedStyle(el.querySelector('.hs-bgg-m__art')).borderRadius,
	attack: el.querySelector('.hs-bgg-m__stat--atk').textContent,
	color: getComputedStyle(el.querySelector('.hs-bgg-m__stat--atk')).color,
	table: getComputedStyle(el.closest('.hs-bgg-table')).backgroundImage,
}));
check(layers.taunt.includes('taunt-golden.webp') && layers.frame.includes('frame-golden.webp'), 'Golden taunt layers');
check(layers.radius === '50%' && layers.attack === '1k' && layers.color === 'rgb(56, 244, 36)', 'Oval portrait and buffed attack');
check(layers.table.includes('radial-gradient'), 'Board sits on the dark table');
await card.screenshot({ path: `${shots}/feed-1440.png` });
for (const width of [320, 390, 768, 1024]) {
	await page.setViewportSize({ width, height: 900 });
	check(await overflow(page) <= 0, `Feed has no horizontal scroll at ${width}px`);
	check(await perRow(card.locator('.hs-bgg-board')) === (width <= 600 ? 4 : 7), `Feed board columns at ${width}px`);
	await card.screenshot({ path: `${shots}/feed-${width}.png` });
}

// The whole card opens the game page; keyboard reaches it through the hero link.
await page.setViewportSize({ width: 1440, height: 1000 });
const boardBox = await card.locator('.hs-bgg-board').boundingBox();
await page.mouse.click(boardBox.x + boardBox.width / 2, boardBox.y + boardBox.height / 2);
await page.waitForURL(/\/battleground\/games\/[0-9a-f]{8}\/$/);
check(page.url().endsWith(`/battleground/games/${fixture.first.slice(0, 8)}/`), 'Clicking the board opens the game page');
await page.goBack();
await page.locator('.hs-bgg-card__link').first().focus();
const focusRing = await page.locator('.hs-bgg-card').first().evaluate(el => getComputedStyle(el).outlineStyle);
check(focusRing !== 'none', 'Focused card shows a ring');
await page.keyboard.press('Enter');
await page.waitForURL(/\/battleground\/games\/[0-9a-f]{8}\/$/);

// Game page.
check((await page.title()).startsWith('Грибомант Флургл: путь к итоговому столу'), 'Game page title');
check((await page.locator('h1').textContent()).trim() === 'Грибомант Флургл: путь к итоговому столу', 'Game page heading');
const gameRobots = await page.locator('meta[name="robots"]').getAttribute('content');
check(gameRobots.includes('noindex') && gameRobots.includes('follow'), 'Game page is noindex, follow');
check(await page.locator('.hs-bgg-tier').count() === 6, 'Six tavern tiers');
check((await page.locator('.hs-bgg-tier').nth(5).textContent()).includes('ходы 8–14'), 'Last tier spans to the final turn');
check(await page.locator('.hs-bgg-cards__item img').count() === 3, 'Chronomal picks as rendered cards');
check(await page.locator('.hs-bgg-tier').nth(2).locator('.hs-bgg-tile__name').textContent() === 'Хрономальный грибовед', 'Pick shown on its tier');
check(await page.locator('.hs-bgg-game__replay a').getAttribute('rel') === 'nofollow noopener', 'Replay link is external and safe');
await page.locator('#hs-bg-games').screenshot({ path: `${shots}/game-1440.png` });
for (const width of [320, 390, 768, 1024]) {
	await page.setViewportSize({ width, height: 900 });
	check(await overflow(page) <= 0, `Game page has no horizontal scroll at ${width}px`);
	await page.locator('#hs-bg-games').screenshot({ path: `${shots}/game-${width}.png` });
}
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
