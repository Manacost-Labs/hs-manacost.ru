// Battlegrounds timewarp tier list in a real browser: route, SEO tags, filters, table, details, lightbox, slices and widths.
import { chromium } from 'playwright';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/bg-timewarp/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const url = `${base}/battleground/timewarp/`;
const shots = '.artifacts/bg-timewarp/screenshots';
mkdirSync(shots, { recursive: true });
const report = { errors: [], checks: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
const overflow = page => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
const visibleCards = page => page.locator('[data-hs-bgt-group]:not([hidden]) .hs-bgt-card:not([hidden])');

check(fixture.cards > 150 && fixture.minor > 60 && fixture.major > 60, 'Fixture has both timewarps');
const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
const page = await context.newPage();
page.on('pageerror', e => report.errors.push(e.message));

// Page, heading and SEO head printed by an IndexPilot-like plugin.
const response = await page.goto(url);
check(response.status() === 200, 'Page answers 200');
check((await page.title()).startsWith('Хрономальные карты на Полях сражений'), 'Page title');
const head = () => page.evaluate(() => ({
	marker: document.head.innerHTML.includes('<!-- IndexPilot fixture -->'),
	canonical: [...document.querySelectorAll('link[rel="canonical"]')].map(l => l.href),
	description: document.querySelector('meta[name="description"]')?.content || '',
	ogTitle: document.querySelector('meta[property="og:title"]')?.content || '',
	ogDescription: document.querySelector('meta[property="og:description"]')?.content || '',
	robots: document.querySelector('meta[name="robots"]')?.content || '',
}));
const pageHead = await head();
check(pageHead.marker && pageHead.canonical.length === 1 && pageHead.canonical[0] === url, 'Canonical of the page');
check(pageHead.description.startsWith('Тир-лист хрономальных карт') && pageHead.ogTitle.startsWith('Хрономальные карты') && pageHead.ogDescription.startsWith('Тир-лист'), 'Description and social tags describe the page');
check(!pageHead.robots.includes('noindex'), 'Default slice is indexable');
check(await page.locator('h1').count() === 1 && (await page.locator('h1').textContent()).trim() === 'Хрономальные карты: тир-лист', 'One page heading');
check(!(await page.locator('body').getAttribute('class')).includes('error404'), 'No 404 body class');
check((await page.locator('.hs-bgt-hero__stats').textContent()).includes(`хрономальных карт${fixture.cards}`), 'Heading counts the cards');
check(await page.locator('.hs-bgt-hero__card img').evaluateAll(images => images.length === 3 && images.every(image => image.complete && image.naturalWidth > 0)), 'Fan of the three best cards');

// Enhanced tools: minor timewarps first, tiers from S to F.
check(await page.locator('[data-hs-bgt-tools]').isVisible(), 'Filters appear with the script');
check(await page.locator('[data-hs-bgt-group="minor"]').isVisible() && await page.locator('[data-hs-bgt-group="major"]').isHidden(), 'Minor timewarps are shown first');
check(await visibleCards(page).count() === fixture.minor && (await page.locator('[data-hs-bgt-found]').textContent()).includes(String(fixture.minor)), 'Every minor card is shown and counted');
const tiers = await page.locator('[data-hs-bgt-group="minor"] [data-hs-bgt-tier]').evaluateAll(items => items.map(item => item.getAttribute('data-hs-bgt-tier')).join(''));
check(tiers === 'SABCDF', 'Tiers run from S to F');
const avgs = await page.locator('[data-hs-bgt-group="minor"] [data-hs-bgt-tier="S"] .hs-bgt-card').evaluateAll(items => items.map(item => parseFloat(item.getAttribute('data-avg'))));
check(avgs.every((value, index) => index === 0 || value >= avgs[index - 1]), 'Best average place first inside a tier');
check(await page.locator('.hs-bgt-card__art img').first().evaluate(image => image.complete && image.naturalWidth > 0 && image.src.endsWith('.webp')) && (await page.locator('.hs-bgt-card__name').first().textContent()).length > 3, 'Card art loads with names');
const artBox = await page.locator('.hs-bgt-card__art').first().boundingBox();
check(artBox.width >= 80 && Math.abs(artBox.width - artBox.height) < 1, 'Square portraits');
await page.locator('.hs-bgt-hero').screenshot({ path: `${shots}/hero-1440.png` });
await page.screenshot({ path: `${shots}/page-1440.png` });

// Filters combine and keep their state in the address.
await page.locator('[data-hs-bgt-type="spell"]').click();
check(await visibleCards(page).count() === fixture.spells && await visibleCards(page).evaluateAll(cards => cards.every(card => card.dataset.type === 'spell')), 'Card type filter');
check(page.url().endsWith('#type=spell'), 'Filter state is in the address');
await page.locator('[data-hs-bgt-type=""]').click();
await page.locator('[data-hs-bgt-cost="2"]').click();
check(await visibleCards(page).evaluateAll(cards => cards.length > 0 && cards.every(card => card.dataset.cost === '2')), 'Cost filter');
await page.locator('[data-hs-bgt-cost=""]').click();
await page.locator('[data-hs-bgt-tribe="ABERRATION"]').click();
check(await visibleCards(page).evaluateAll(cards => cards.length > 0 && cards.every(card => card.dataset.tribes.split(' ').includes('ABERRATION'))), 'Minion type filter');
check(await page.locator('[data-hs-bgt-group="minor"] [data-hs-bgt-tier][hidden]').count() > 0 || await visibleCards(page).count() < fixture.minor, 'Empty tiers hide');
await page.locator('[data-hs-bgt-tribe=""]').click();
await page.locator('[data-hs-bgt-search]').fill('ГНИЛЬ');
check(await visibleCards(page).count() === 1, 'Search ignores case');
await page.locator('[data-hs-bgt-search]').fill('несуществующая карта');
check(await page.locator('[data-hs-bgt-none]').isVisible(), 'Nothing found says so');
await page.locator('[data-hs-bgt-reset]').click();
check(await visibleCards(page).count() === fixture.minor && await page.locator('[data-hs-bgt-search]').evaluate(input => input === document.activeElement && input.value === ''), 'Reset restores the list and returns focus to search');
await page.locator('[data-hs-bgt-warp="major"]').click();
check(await page.locator('[data-hs-bgt-group="major"]').isVisible() && await visibleCards(page).count() === fixture.major, 'Major timewarps');
await page.reload();
check(await page.locator('[data-hs-bgt-group="major"]').isVisible() && await page.locator('[data-hs-bgt-warp="major"]').getAttribute('aria-pressed') === 'true', 'State survives a reload');
await page.locator('[data-hs-bgt-warp="minor"]').click();

// Details on hover and keyboard focus.
const firstCard = page.locator('[data-hs-bgt-group="minor"] .hs-bgt-card').first();
await firstCard.locator('.hs-bgt-card__art').hover();
const tip = page.locator('#hs-bgt-tip');
await tip.waitFor({ state: 'visible' });
check((await tip.textContent()).includes('Среднее место') && await tip.locator('svg rect').count() === 8, 'Hover shows statistics and places');
const firstId = await firstCard.getAttribute('data-card');
check((await tip.locator('img.hs-bgt-tip__card').getAttribute('src')).endsWith(`/bgs/latest/ruRU/256x/${firstId}.png`), 'Hover shows the full card');
const tipBox = await tip.boundingBox();
check(tipBox.x >= 0 && tipBox.x + tipBox.width <= 1440, 'Details fit the viewport');
await page.mouse.move(5, 5);
await page.locator('[data-hs-bgt-group="minor"] .hs-bgt-card__link').nth(1).focus();
await tip.waitFor({ state: 'visible' });
check(await page.locator('[data-hs-bgt-group="minor"] .hs-bgt-card__link').nth(1).getAttribute('aria-describedby') === 'hs-bgt-tip', 'Focus shows the details and describes the link');
await page.keyboard.press('Escape');
check(await tip.isHidden(), 'Escape hides the details');
await page.locator('[data-hs-bgt-group="minor"] .hs-bgt-card').nth(2).locator('.hs-bgt-card__art').hover();
await tip.waitFor({ state: 'visible' });
await page.waitForTimeout(200);
await page.screenshot({ path: `${shots}/details-1440.png` });
await page.mouse.move(5, 5);

// A click opens the full card in the site lightbox.
await firstCard.locator('.hs-bgt-card__link').click();
await page.waitForFunction(() => /\/512x\/[A-Za-z0-9_]+\.png$/.test(document.querySelector('dialog[open] .hs-lightbox__image')?.getAttribute('src') || ''), null, { timeout: 15000 });
check(page.url().startsWith(url), 'Clicking a card opens it in the lightbox');
await page.keyboard.press('Escape');
await page.waitForFunction(() => !document.querySelector('dialog[open]'));
check(true, 'Escape closes the lightbox');

// Table built on demand and sorted by any column.
check(await page.locator('table').count() === 0, 'No table before it is asked for');
await page.locator('[data-hs-bgt-view="table"]').click();
const table = page.locator('[data-hs-bgt-group="minor"] table');
await table.waitFor();
check(await table.locator('tbody tr').count() === fixture.minor && await page.locator('[data-hs-bgt-group="minor"] [data-hs-bgt-tiers]').isHidden(), 'Table replaces the tier list');
check(await table.locator('thead th[aria-sort="ascending"]').textContent() === 'Ср. место', 'Sorted by average place');
await table.locator('[data-hs-bgt-sort="games"]').click();
const games = await table.locator('tbody tr td[data-sort-games]').evaluateAll(cells => cells.map(cell => Number(cell.dataset.sortGames)));
check(games.every((value, index) => index === 0 || value <= games[index - 1]) && await table.locator('thead th[aria-sort="descending"]').textContent() === 'Игр', 'Sort by games, most first');
await table.locator('[data-hs-bgt-sort="games"]').click();
check(await table.locator('thead th[aria-sort="ascending"]').textContent() === 'Игр', 'A second click reverses the order');
await page.locator('[data-hs-bgt-type="spell"]').click();
check(await table.locator('tbody tr:not([hidden])').count() === fixture.spells, 'Filters apply to the table');
await page.locator('[data-hs-bgt-type=""]').click();
check(await table.locator('tbody tr').first().locator('img').evaluate(image => image.src.startsWith('https://art.hearthstonejson.com/v1/256x/')), 'Table rows show card art');
await page.screenshot({ path: `${shots}/table-1440.png` });
for (const width of [320, 390, 768, 1024]) {
	await page.setViewportSize({ width, height: 900 });
	check(await overflow(page) <= 0, `Table view has no page scroll at ${width}px`);
}
await page.setViewportSize({ width: 1440, height: 1000 });
await page.locator('[data-hs-bgt-view="tiers"]').click();

// Widths: no horizontal page scroll, touch-size controls.
for (const width of [320, 390, 768, 1024, 1440]) {
	await page.setViewportSize({ width, height: 900 });
	await page.waitForTimeout(100);
	check(await overflow(page) <= 0, `No horizontal scroll at ${width}px`);
	await page.screenshot({ path: `${shots}/page-${width}.png` });
}
await page.setViewportSize({ width: 390, height: 900 });
const chipHeights = await page.locator('[data-hs-bgt-tools] .hs-bgt-chip').evaluateAll(chips => chips.map(chip => chip.getBoundingClientRect().height));
check(chipHeights.every(height => height >= 40), 'Filter buttons are large enough to tap');
await page.locator('[data-hs-bgt-tier="S"]').first().screenshot({ path: `${shots}/tier-390.png` });
await page.setViewportSize({ width: 1440, height: 1000 });

// Other slices: plain links, noindex, canonical on the default slice; a missing slice says so.
await page.locator('.hs-bgt-switch').getByRole('link', { name: 'Топ-20%' }).click();
await page.waitForURL(/\?mmr=top20/);
check(await page.locator('.hs-bgt-switch [aria-current="true"]').allTextContents().then(items => items.join('|')) === 'Топ-20%|7 дней', 'Chosen slice is marked');
const sliceHead = await head();
check(sliceHead.robots.includes('noindex') && sliceHead.robots.includes('follow') && sliceHead.canonical.join() === url, 'Other slices are noindex with the canonical on the default one');
const missing = await page.goto(`${url}?mmr=all&period=patch`);
check(missing.status() === 200 && (await page.locator('.hs-bgt-empty').first().textContent()).includes('Для этой выборки статистики пока нет') && await page.locator('.hs-bgt-card').count() === 0, 'Missing slice says so');
check(await page.locator('.hs-bgt-switch a.is-empty').count() === 0 && await page.locator('.hs-bgt-switch .is-active').count() === 2, 'Switch still offers every slice');

// Routing edges.
const redirect = await context.request.get(`${base}/battleground/timewarp?mmr=top20`, { maxRedirects: 0 });
check(redirect.status() === 301 && redirect.headers().location.endsWith('/battleground/timewarp/?mmr=top20'), 'Path without the slash redirects with its slice');
check((await page.goto(`${base}/battleground/timewarp/extra/`)).status() === 404, 'Deeper paths are not the page');
const injected = await page.goto(`${base}/?hs_bg_timewarp=1`);
check(injected.status() === 200 && await page.locator('#hs-bg-timewarp').count() === 0, 'Query parameters cannot open the page on other URLs');
const feed = await page.goto(`${base}/battleground/games/`);
check(feed.status() === 200 && await page.locator('#hs-bg-timewarp').count() === 0, 'Games feed is untouched');

check(report.errors.length === 0, 'No page errors: ' + report.errors.join('; '));
writeFileSync('.artifacts/bg-timewarp/report.json', JSON.stringify(report, null, 2));
await browser.close();
console.log(`bg-timewarp browser: ${report.checks.length} checks passed`);
