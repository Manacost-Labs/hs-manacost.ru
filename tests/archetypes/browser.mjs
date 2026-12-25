// Archetype statistics in a real browser: routes, SEO head, format and slice switches, class filter, sorting,
// detail navigation, deck code copy, keyboard, widths from 320 to 1440 px, dark theme, 404s and legacy redirects.
import { judgesTime } from '../support/frame-budget.mjs';
import { chooseWithKeyboard } from '../support/mode-contrast.mjs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/archetypes/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const out = '.artifacts/archetypes';
const shots = `${out}/screenshots`;
mkdirSync(shots, { recursive: true });
mkdirSync(`${out}/html`, { recursive: true });
const report = { errors: [], checks: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
const overflow = page => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
const sourceNames = /hearthpulse|hsguru|hsreplay|firestone|d0nkey|vicious\s*syndicate/i;
const head = page => page.evaluate(() => ({
	canonical: [...document.querySelectorAll('link[rel="canonical"]')].map(l => l.href),
	description: document.querySelector('meta[name="description"]')?.content || '',
	robots: [...document.querySelectorAll('meta[name="robots"]')].map(m => m.content).join(','),
	ogTitle: document.querySelector('meta[property="og:title"]')?.content || '',
	ogUrl: [...document.querySelectorAll('meta[property="og:url"]')].map(m => m.content),
	schema: [...document.querySelectorAll('script[type="application/ld+json"]')].map(s => s.textContent).join('\n'),
}));
const swapsOf = p => p.evaluate(() => Number(document.getElementById('hs-archetypes').getAttribute('data-hs-arch-swaps') || 0));
const afterSwap = (p, n) => p.waitForFunction(n => Number(document.getElementById('hs-archetypes').getAttribute('data-hs-arch-swaps') || 0) > n, n);
const rows = page => page.locator('#hs-archetypes .hs-arch-table[data-hs-arch-sortable] tbody tr');
const values = (page, column) => rows(page).evaluateAll((list, index) => list.map(row => parseFloat(row.children[index].getAttribute('data-value'))), column);

if (fixture.locale === 'ru_RU') {
	const dated = await (await fetch(`${base}/archetypes/${fixture.top.slug}/`)).text();
	check(/\d{1,2} (?:января|февраля|марта|апреля|мая|июня|июля|августа|сентября|октября|ноября|декабря), \d{2}:\d{2}/.test(dated) && !/\d (?:January|February|March|April|May|June|July|August|September|October|November|December)\b/.test(dated), 'Dates are Russian');
}
check(fixture.standard >= 10 && fixture.wild >= 5 && fixture.top.slug === 'c-thun-druid', 'The import filled both formats');
// A fresh import may finish in one run (the site card dictionary names most cards without requests);
// either way the last run leaves no work and every archetype got its detail.
const last = fixture.runs.at(-1);
const detailed = fixture.runs.reduce((sum, run) => sum + run.details, 0);
check(last.backlog === false && last.art_left === false && (fixture.runs[0].updated === 0 || detailed >= fixture.standard + fixture.wild) && fixture.art > 0,
	'Follow-up runs finish the details, card names and art: ' + JSON.stringify(fixture.runs.map(run => [run.updated, run.details, run.cards, run.art, run.backlog, run.art_left, run.elapsed])));

const browser = await launchFixtureBrowser({ headless: true });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
await context.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: base });
const page = await context.newPage();
page.on('pageerror', e => report.errors.push(e.message));
page.on('console', message => { if (message.type() === 'error' && !/favicon|Failed to load resource/.test(message.text())) report.errors.push(message.text()); });

// Raw HTML of the three audited pages, as the server sends it.
for (const [name, path] of [['standard', '/archetypes/'], ['wild', '/archetypes/wild/'], ['detail', `/archetypes/${fixture.top.slug}/`]]) {
	const answer = await context.request.get(base + path, { maxRedirects: 0 });
	check(answer.status() === 200, `${path} answers 200`);
	const html = await answer.text();
	writeFileSync(`${out}/html/${name}.html`, html);
	if (name === 'detail') {
		check(html.includes('hs-view-deckview hs-arch-builds') && html.includes('data-hs-arch-view="deckview" aria-pressed="true"'),
			'Deckview is selected in the server markup, before scripts run');
	}
	const main = html.slice(html.indexOf('<main id="hs-archetypes"'), html.indexOf('</main>', html.indexOf('<main id="hs-archetypes"')));
	check(main.length > 1000 && !sourceNames.test(main), `${path} names no data source`);
}

// Standard list: one heading, SEO head, table, class strip.
let response = await page.goto(`${base}/archetypes/`);
check(response.status() === 200 && !(await page.locator('body').getAttribute('class')).includes('error404'), 'Standard list answers 200 without the 404 template');
check((await page.title()).startsWith('Архетипы Hearthstone'), 'List title');
let meta = await head(page);
check(meta.canonical.length === 1 && meta.canonical[0].endsWith('/archetypes/'), 'Canonical of the list: ' + meta.canonical);
check(meta.description.length >= 70 && meta.description.length <= 170, 'List description length');
check(!meta.robots.includes('noindex'), 'Default list is indexable');
check(meta.schema.includes('"BreadcrumbList"') && meta.schema.includes('"ItemList"') && meta.schema.includes('"CollectionPage"'), 'Breadcrumbs, item list and collection page in the schema graph');
check(meta.ogUrl.length === 1 && meta.ogUrl[0] === meta.canonical[0] && meta.ogTitle.startsWith('Архетипы'), 'Social tags describe the page, not the home page');
check(await page.locator('h1').count() === 1 && (await page.locator('h1').textContent()).includes('Архетипы'), 'One page heading');
check(await rows(page).count() === fixture.standard, 'Every Standard archetype has a row');
check((await rows(page).first().textContent()).includes(fixture.top.name), 'Most played archetype first, with its Russian name');
check(await page.locator('#hs-archetypes .hs-arch-table').first().evaluate(table =>
	getComputedStyle(table.querySelector('thead th')).backgroundColor === 'rgb(18, 56, 78)' &&
	Number(getComputedStyle(table.querySelector('td.hs-arch-table__num')).fontWeight) >= 600), 'Contrasting header and stronger numeric columns');
const popularity = await values(page, 3);
check(popularity.every((value, index) => index === 0 || value <= popularity[index - 1]), 'Sorted by popularity by default');
check(await page.locator('#hs-archetypes .hs-arch-classes a').count() >= 4, 'Class strip');
check(await page.locator('.hs-arch-classes__all').evaluate(el =>
	getComputedStyle(el, '::before').maskImage.includes('svg') && el.parentNode.querySelector('.hs-arch-classes__share').textContent.trim().length > 0 && el.closest('a').title === 'Все классы'), 'All classes has a grid icon and count and an accessible name');
// Owner rule: the body carries data, labels and real empty states only, no explanatory paragraphs.
check(await page.locator('#hs-archetypes > p, #hs-archetypes .hs-arch-intro, #hs-archetypes .hs-arch-lead').count() === 0, 'No explanatory paragraphs in the list body');
await page.screenshot({ path: `${shots}/list-1440.png`, fullPage: true });

// Sorting in place: winrate column, aria-sort, URL kept in step, numbers renumbered.
await page.locator('#hs-archetypes thead [data-hs-arch-sort]', { hasText: 'Винрейт' }).click();
const winrates = await values(page, 2);
check(winrates.every((value, index) => index === 0 || value <= winrates[index - 1]), 'Winrate sort is descending');
check(await page.locator('#hs-archetypes thead th[aria-sort="descending"]').textContent() === 'Винрейт', 'aria-sort follows the sort');
check(page.url().includes('sort=winrate'), 'The URL keeps the sort');
check((await rows(page).first().locator('.hs-arch-table__n').textContent()).trim() === '1', 'Rows are renumbered');
// Keyboard: the name column header sorts from the keyboard.
// Reached with Tab from the # header, so the browser treats it as keyboard focus.
await page.locator('#hs-archetypes thead [data-hs-arch-sort]', { hasText: 'Архетип' }).focus();
await page.keyboard.press('Shift+Tab');
await page.keyboard.press('Tab');
check(await page.evaluate(() => document.activeElement.textContent.trim() === 'Архетип'), 'Tab reaches the name sort control');
check(await page.evaluate(() => getComputedStyle(document.activeElement).outlineStyle !== 'none'), 'Focused sort control shows a focus ring');
await page.keyboard.press('Enter');
const names = await rows(page).evaluateAll(list => list.map(row => row.children[1].getAttribute('data-value')));
check(names.every((value, index) => index === 0 || names[index - 1].localeCompare(value, 'ru') <= 0), 'Enter sorts by name');

// Slices: rank and period are plain links; filtered views are noindex and canonical to the list.
await page.goto(`${base}/archetypes/`);
await page.evaluate(() => { window.hsMarker = 'kept'; });
let swaps = await swapsOf(page);
await page.locator('#hs-archetypes .hs-arch-switch').getByRole('link', { name: 'Легенда', exact: true }).click();
await afterSwap(page, swaps);
check(/rank=legend/.test(page.url()) && await page.evaluate(() => window.hsMarker) === 'kept', 'A rank link updates the URL without a page load');
check((await page.locator('#hs-archetypes .hs-arch-switch__group').first().locator('[aria-current]').textContent()) === 'Легенда' && await rows(page).count() > 0, 'Legend slice');
// The head (robots, canonical, schema) is the server's: read it from a fresh load of the same address.
await page.goto(page.url());
meta = await head(page);
check(meta.robots.includes('noindex') && meta.canonical[0].endsWith('/archetypes/'), 'Slices are noindex, canonical to the list');
check(!meta.schema.includes('"ItemList"'), 'A filtered list has no top-10 item list in the schema');

// Class filter.
await page.goto(`${base}/archetypes/`);
await page.evaluate(() => { window.hsMarker = 'kept'; });
const asked = [];
const listen = request => { if (request.url().includes('/archetypes/')) asked.push(request.url()); };
page.on('request', listen);
swaps = await swapsOf(page);
await page.locator('#hs-archetypes .hs-arch-classes a').filter({ has: page.locator('.hs-arch-classes__name', { hasText: /^Друид$/ }) }).click();
await afterSwap(page, swaps);
await page.waitForTimeout(250);
page.off('request', listen);
check(/class=druid/.test(page.url()) && await page.evaluate(() => window.hsMarker) === 'kept' && asked.length === 0, 'The class filter runs in place without a request: ' + asked.join(', '));
check(await page.locator('#hs-archetypes .hs-arch-switch a').evaluateAll(links => links.every(link => link.href.includes('class=druid'))), 'Rank and period links keep the chosen class');
const druidRows = page.locator('#hs-archetypes .hs-arch-table tbody tr:not([hidden])');
check((await druidRows.first().locator('.hs-arch-table__n').textContent()).trim() === '1', 'Visible rows are renumbered');
const crests = await druidRows.evaluateAll(list => list.map(row => row.querySelector('.hs-arch-thumb__crest, .hs-arch-crest')?.getAttribute('src') || ''));
check(crests.length > 0 && crests.every(src => src.includes('/druid.')), 'Class filter keeps only Druid archetypes');
check((await page.locator('#hs-archetypes .hs-arch-classes a[aria-current] .hs-arch-classes__name').textContent()) === 'Друид', 'Current class is marked');

check(await page.locator('.hs-arch-formats a').evaluate(a => new URL(a.href).searchParams.get('class') === 'druid'), 'The other format keeps the selected class');
check(await page.locator('.hs-arch-tools').evaluate(panel => {
	const current = panel.querySelector('[aria-current]');
	const input = panel.querySelector('input[type="search"]');
	return getComputedStyle(current).backgroundColor === 'rgb(9, 56, 79)' &&
		Math.abs(current.getBoundingClientRect().top - input.getBoundingClientRect().top) < 6;
}), 'Format and search share one desktop row with a navy selection');
// The slider reaches an unselected link before a slow keyboard navigation finishes.
await page.goto(`${base}/archetypes/`);
swaps = await swapsOf(page);
const wildLink = page.locator('#hs-archetypes .hs-arch-formats').getByRole('link', { name: 'Вольный', exact: true });
await chooseWithKeyboard(page, wildLink, '.hs-arch-formats .hs-arch-ind');
await afterSwap(page, swaps);
check(page.url() === `${base}/archetypes/wild/` && await rows(page).count() === fixture.wild && (await page.locator('h1').textContent()).includes('Вольного'), 'Wild list with its own masthead');
check((await page.title()).startsWith('Архетипы Вольного формата'), 'The document title follows the swap');
await page.waitForTimeout(600);
check(await page.locator('.hs-arch-head .hs-cat-head__art').evaluate(img => getComputedStyle(img).opacity === '1'), 'The new masthead art fades in fully');
await page.goto(page.url());
meta = await head(page);
check(meta.canonical[0].endsWith('/archetypes/wild/') && !meta.robots.includes('noindex'), 'Wild list is its own indexable page');
await page.screenshot({ path: `${shots}/wild-1440.png`, fullPage: true });

// In-place filters: history, sliding bar, loading state, aborted and cached requests, no layout shift, short tasks.
await page.addInitScript(() => {
	window.hsShifts = [];
	new PerformanceObserver(list => { for (const entry of list.getEntries()) if (!entry.hadRecentInput) window.hsShifts.push(entry.value); }).observe({ type: 'layout-shift', buffered: true });
	window.hsLoaf = [];
	window.hsLoafSupported = PerformanceObserver.supportedEntryTypes.includes('long-animation-frame');
	if (window.hsLoafSupported) {
		new PerformanceObserver(list => {
			for (const entry of list.getEntries()) {
				window.hsLoaf.push({
					start: entry.startTime,
					duration: Math.round(entry.duration),
					blocking: Math.round(entry.blockingDuration),
					render: entry.renderStart ? Math.round(entry.renderStart - entry.startTime) : null,
					layout: entry.styleAndLayoutStart ? Math.round(entry.styleAndLayoutStart - entry.startTime) : null,
					scripts: entry.scripts.map(script => ({ src: (script.sourceURL || '').split('/').pop().split('?')[0], invoker: script.invoker, duration: Math.round(script.duration), forced: Math.round(script.forcedStyleAndLayoutDuration) })),
				});
			}
		}).observe({ type: 'long-animation-frame', buffered: true });
	}
});
await page.goto(`${base}/archetypes/`);
await page.waitForTimeout(400);
await page.evaluate(() => { window.hsMarker = 'kept'; window.hsShifts = []; });
const period = name => page.locator('#hs-archetypes .hs-arch-switch').getByRole('link', { name, exact: true });
swaps = await swapsOf(page);
await period('Неделя').click();
await afterSwap(page, swaps);
check(/period=week/.test(page.url()) && (await page.locator('#hs-archetypes .hs-arch-switch__group').nth(1).locator('[aria-current]').textContent()) === 'Неделя', 'Period link swaps the view');
await page.waitForTimeout(300);
const barFit = await page.evaluate(() => [...document.querySelectorAll('#hs-archetypes .hs-arch-formats, #hs-archetypes .hs-arch-switch__group')].map(group => {
	const current = group.querySelector('[aria-current]').getBoundingClientRect();
	const line = group.querySelector('.hs-arch-ind').getBoundingClientRect();
	return [line.left - current.left, line.width - current.width, line.height - current.height, line.bottom - current.bottom].map(Math.round);
}));
check(barFit.every(gaps => gaps.every(gap => Math.abs(gap) < 2)), 'The selection fills the current option of every group: ' + JSON.stringify(barFit));
check(await page.locator('#hs-archetypes .hs-arch-switch__group').nth(1).locator('.hs-arch-ind').evaluate(line => getComputedStyle(line).transitionDuration !== '0s'), 'The bar slides');
swaps = await swapsOf(page);
await page.goBack();
await afterSwap(page, swaps);
const backState = [page.url(), await page.locator('#hs-archetypes .hs-arch-switch__group').nth(1).locator('[aria-current]').textContent(), await page.evaluate(() => window.hsMarker)];
check(!/period=/.test(backState[0]) && backState[1] === 'Текущий патч' && backState[2] === 'kept', 'Back restores the previous view in place: ' + backState.join(' | '));
swaps = await swapsOf(page);
await page.goForward();
await afterSwap(page, swaps);
check(/period=week/.test(page.url()), 'Forward restores the next view');
// A cached view needs no second request.
swaps = await swapsOf(page);
await page.goBack();
await afterSwap(page, swaps);
const again = [];
const listenAgain = request => { if (request.url().includes('period=week')) again.push(request.url()); };
page.on('request', listenAgain);
swaps = await swapsOf(page);
await period('Неделя').click();
await afterSwap(page, swaps);
page.off('request', listenAgain);
check(again.length === 0, 'A view read once is served from memory');
// A slow answer shows the loading state; a second click aborts it and the late answer is never shown.
await page.goBack();
await page.waitForURL(url => !url.search.includes('period='));
await page.route(/period=day/, async route => { await new Promise(resolve => setTimeout(resolve, 900)); await route.continue().catch(() => {}); });
let aborted = false;
page.on('requestfailed', request => { if (request.url().includes('period=day')) aborted = true; });
await period('Сутки').click();
await page.waitForSelector('#hs-archetypes .hs-arch-view.is-loading[aria-busy="true"]', { timeout: 800 });
check(true, 'A slow answer dims the view');
swaps = await swapsOf(page);
await page.locator('#hs-archetypes .hs-arch-switch').getByRole('link', { name: 'Топ легенды', exact: true }).click();
await afterSwap(page, swaps);
await page.waitForTimeout(1200);
check(/rank=top/.test(page.url()) && (await page.locator('#hs-archetypes .hs-arch-switch__group').nth(1).locator('[aria-current]').textContent()) === 'Текущий патч' && aborted, 'A second click aborts the first request and wins');
check(await page.locator('#hs-archetypes .hs-arch-view.is-loading').count() === 0, 'No loading state is left behind');
await page.unroute(/period=day/);
const shift = await page.evaluate(() => window.hsShifts.reduce((sum, value) => sum + value, 0));
check(shift < 0.01, `No unexpected layout shift on swaps: ${shift}`);
// A class chosen while a slow rank answer is pending wins: the rank request is aborted, one history entry.
await page.goto(`${base}/archetypes/`);
await page.waitForTimeout(300);
await page.route(/rank=legend/, async route => { await new Promise(resolve => setTimeout(resolve, 900)); await route.continue().catch(() => {}); });
const depth = await page.evaluate(() => history.length);
await page.locator('#hs-archetypes .hs-arch-switch').getByRole('link', { name: 'Легенда', exact: true }).click();
await page.waitForTimeout(200);
swaps = await swapsOf(page);
await page.locator('#hs-archetypes .hs-arch-classes a').filter({ has: page.locator('.hs-arch-classes__name', { hasText: /^Друид$/ }) }).click();
await afterSwap(page, swaps);
await page.waitForTimeout(1300);
await page.unroute(/rank=legend/);
const race = await page.evaluate(() => ({
	url: location.search,
	depth: history.length,
	rank: document.querySelector('#hs-archetypes .hs-arch-switch__group [aria-current]').textContent,
	klass: document.querySelector('#hs-archetypes .hs-arch-classes a[aria-current] .hs-arch-classes__name')?.textContent,
	live: document.querySelector('#hs-archetypes > [role="status"]').textContent,
}));
check(race.url === '?class=druid' && race.rank === 'Все ранги' && race.klass === 'Друид' && race.depth === depth + 1, 'A class chosen during a slow rank request wins with one history entry: ' + JSON.stringify(race) + ' from ' + depth);
const raceBar = await page.evaluate(() => { const group = document.querySelector('#hs-archetypes .hs-arch-switch__group'); const a = group.querySelector('[aria-current]').getBoundingClientRect(); const b = group.querySelector('.hs-arch-ind').getBoundingClientRect(); return Math.abs(a.left - b.left) < 2 && Math.abs(a.width - b.width) < 2; });
check(raceBar, 'The rank bar slides back to the rank on screen');
check(race.live.toLowerCase().includes('друид'), 'Screen readers hear the class chosen in place: ' + race.live);
// A slow answer (over the 500 ms input window) shifts nothing.
await page.goto(`${base}/archetypes/`);
await page.waitForTimeout(300);
await page.evaluate(() => { window.hsShifts = []; });
await page.route(/rank=diamond/, async route => { await new Promise(resolve => setTimeout(resolve, 800)); await route.continue().catch(() => {}); });
swaps = await swapsOf(page);
await page.locator('#hs-archetypes .hs-arch-switch').getByRole('link', { name: 'Алмаз 4 – Легенда', exact: true }).click();
await page.waitForSelector('#hs-archetypes .hs-arch-view.is-loading[aria-busy="true"]', { timeout: 5000 });
await afterSwap(page, swaps);
check(await page.locator('#hs-archetypes .hs-arch-view').evaluate(view => !view.classList.contains('is-loading') && view.getAttribute('aria-busy') !== 'true'), 'A slow answer uncovers the table');
await page.waitForTimeout(600);
await page.unroute(/rank=diamond/);
const slowShift = await page.evaluate(() => window.hsShifts.reduce((sum, value) => sum + value, 0));
check(slowShift < 0.01, `No layout shift after a slow answer: ${slowShift}`);
// A #fragment change and its back step keep the view and send nothing.
const quiet = [];
const listenQuiet = request => { if (request.url().includes('/archetypes/')) quiet.push(request.url()); };
swaps = await swapsOf(page);
page.on('request', listenQuiet);
await page.evaluate(() => { location.hash = 'hs-arch-top'; });
await page.waitForTimeout(100);
await page.goBack();
await page.waitForTimeout(400);
page.off('request', listenQuiet);
check(await swapsOf(page) === swaps && quiet.length === 0 && /rank=diamond/.test(page.url()), 'A hash change and back keep the view');
// Yandex Metrika, when loaded, gets a virtual page view per new history entry; GA4 counts history
// changes itself, so the script never calls gtag.
await page.evaluate(() => {
	window.hsHits = [];
	window.gtag = (...args) => window.hsHits.push(['gtag', ...args]);
	window.ym = (...args) => window.hsHits.push(['ym', args[0], args[1], args[2]]);
	window.Ya = { Metrika2: { counters: () => [{ id: 4242 }] } };
});
swaps = await swapsOf(page);
await page.locator('#hs-archetypes .hs-arch-switch').getByRole('link', { name: 'Неделя', exact: true }).click();
await afterSwap(page, swaps);
const hits = await page.evaluate(() => window.hsHits);
check(hits.length === 1 && hits[0][0] === 'ym' && hits[0][1] === 4242 && hits[0][2] === 'hit' && /period=week/.test(hits[0][3]), 'Metrika gets one page view per swap, gtag none: ' + JSON.stringify(hits));
swaps = await swapsOf(page);
await page.goBack();
await afterSwap(page, swaps);
check((await page.evaluate(() => window.hsHits)).length === 1, 'Back sends no page view');
// Back pressed while a swap is still queued: that swap adds no history entry and no page view.
await page.goto(`${base}/archetypes/`);
swaps = await swapsOf(page);
await period('Неделя').click();
await afterSwap(page, swaps);
await period('Сутки').hover();
await page.waitForTimeout(500);
const held = await page.evaluate(() => {
	window.hsHits = [];
	window.ym = (...args) => window.hsHits.push(['ym', ...args]);
	window.Ya = { Metrika2: { counters: () => [{ id: 4242 }] } };
	window.hsHeld = [];
	window.hsRaf = window.requestAnimationFrame;
	window.hsCaf = window.cancelAnimationFrame;
	window.requestAnimationFrame = callback => window.hsHeld.push(callback) + 100000;
	window.cancelAnimationFrame = id => { if (id > 100000) window.hsHeld[id - 100001] = null; else window.hsCaf(id); };
	const depth = history.length;
	[...document.querySelectorAll('#hs-archetypes .hs-arch-switch a')].find(link => link.textContent === 'Сутки').click();
	return depth;
});
await page.waitForTimeout(100);
swaps = await swapsOf(page);
await page.evaluate(() => history.back());
await page.waitForURL(url => !url.search.includes('period='));
await page.waitForTimeout(100);
await page.evaluate(() => {
	window.requestAnimationFrame = window.hsRaf;
	window.cancelAnimationFrame = window.hsCaf;
	window.hsHeld.filter(Boolean).forEach(callback => window.requestAnimationFrame(callback));
});
// The queued swap had not touched the page yet, so it is dropped whole; only the earlier view swaps in.
await page.waitForFunction(n => Number(document.getElementById('hs-archetypes').getAttribute('data-hs-arch-swaps') || 0) >= n + 1, swaps);
await page.waitForTimeout(300);
const popped = await page.evaluate(() => ({ swaps: Number(document.getElementById('hs-archetypes').getAttribute('data-hs-arch-swaps')), depth: history.length, search: location.search, period: document.querySelectorAll('#hs-archetypes .hs-arch-switch__group')[1].querySelector('[aria-current]').textContent, hits: window.hsHits.length }));
check(popped.depth === held && popped.search === '' && popped.period === 'Текущий патч' && popped.hits === 0 && popped.swaps === swaps + 1, 'Back during a queued swap drops it: no history entry, no hit, the earlier view: ' + JSON.stringify(popped) + ' from ' + held);
await page.goForward();
await page.waitForURL(/period=week/);
check(true, 'Forward still leads to the next entry');
// Back while a newer view is on its way wins over it. History ['', ?rank=legend]: «Все ранги» is half
// done when «Алмаз» (slow) is chosen, so the first swap finishes without its entry and the view on screen
// is the one of the entry before; Back to it must still stop the diamond answer from pushing over.
await page.goto(`${base}/archetypes/`);
swaps = await swapsOf(page);
await page.locator('#hs-archetypes .hs-arch-switch').getByRole('link', { name: 'Легенда', exact: true }).click();
await afterSwap(page, swaps);
await page.locator('#hs-archetypes .hs-arch-switch').getByRole('link', { name: 'Все ранги', exact: true }).hover();
await page.waitForTimeout(500);
await page.route(/rank=diamond/, async route => { await new Promise(resolve => setTimeout(resolve, 800)); await route.continue().catch(() => {}); });
const backDepth = await page.evaluate(() => {
	window.hsHeld = [];
	window.hsRaf = window.requestAnimationFrame;
	window.hsCaf = window.cancelAnimationFrame;
	let frames = 0;
	window.requestAnimationFrame = callback => { frames += 1; return frames <= 2 ? window.hsRaf(callback) : window.hsHeld.push(callback) + 100000; };
	window.cancelAnimationFrame = id => { if (id > 100000) window.hsHeld[id - 100001] = null; else window.hsCaf(id); };
	[...document.querySelectorAll('#hs-archetypes .hs-arch-switch a')].find(link => link.textContent === 'Все ранги').click();
	return history.length;
});
await page.waitForTimeout(200);
await page.evaluate(() => {
	window.requestAnimationFrame = window.hsRaf;
	window.cancelAnimationFrame = window.hsCaf;
	[...document.querySelectorAll('#hs-archetypes .hs-arch-switch a')].find(link => link.textContent === 'Алмаз 4 – Легенда').click();
});
await page.waitForTimeout(50);
await page.evaluate(() => history.back());
await page.waitForTimeout(1500);
await page.unroute(/rank=diamond/);
const backWins = await page.evaluate(() => ({ search: location.search, depth: history.length, rank: document.querySelector('#hs-archetypes .hs-arch-switch__group [aria-current]').textContent, busy: !!document.querySelector('#hs-archetypes .hs-arch-view.is-loading') }));
check(backWins.search === '' && backWins.depth === backDepth && backWins.rank === 'Все ранги' && !backWins.busy, 'Back during a slow newer choice wins: no entry pushed over, the view of the address: ' + JSON.stringify(backWins) + ' from ' + backDepth);
await page.goForward();
await page.waitForURL(/rank=legend/);
await page.waitForTimeout(400);
check(await page.evaluate(() => document.querySelector('#hs-archetypes .hs-arch-switch__group [aria-current]').textContent) === 'Легенда', 'Forward after it still leads to the entry kept');
// Long animation frames of a swap at a slow phone's CPU (4x, HS_PERF_CPU sets another rate): one warm-up swap, then two or three measured swaps to every view. A frame
// is the swap's when one of its scripts is archetypes.js or a job mark of the script falls inside it.
const cdp = await context.newCDPSession(page);
await page.goto(`${base}/archetypes/`);
await page.waitForTimeout(500);
const RATE = Number(process.env.HS_PERF_CPU || 4);
await cdp.send('Emulation.setCPUThrottlingRate', { rate: RATE });
const longest = [];
const blamed = [];
check(await page.evaluate(() => window.hsLoafSupported), 'The browser reports long animation frames');
// The long animation frames since a moment, each with the swap's measures inside it and whether it is ours:
// archetypes.js ran in it, a job mark falls inside it, or it is a frame without scripts (rendering only)
// that starts after the moment and within 50 ms of the last job mark.
const framesSince = since => page.evaluate(since => {
	const marks = performance.getEntriesByName('hs-arch:job').map(entry => entry.startTime).filter(time => time >= since);
	const measures = performance.getEntriesByType('measure').filter(entry => entry.name.startsWith('hs-arch:') && entry.startTime >= since).map(entry => entry.name.slice(8));
	const frames = window.hsLoaf.filter(frame => frame.start >= since - 20).map(frame => ({
		...frame,
		afterClick: Math.round(frame.start - since),
		jobs: performance.getEntriesByType('measure').filter(entry => entry.name.startsWith('hs-arch:') && entry.startTime >= frame.start && entry.startTime <= frame.start + frame.duration).map(entry => entry.name.slice(8) + ' ' + Math.round(entry.duration)),
		nearestMark: marks.length ? Math.round(Math.min(...marks.map(time => Math.abs(time - frame.start)))) : null,
		ours: frame.scripts.some(script => script.src === 'archetypes.js')
			|| marks.some(time => time >= frame.start - 17 && time <= frame.start + frame.duration)
			|| (frame.scripts.length === 0 && marks.length > 0 && frame.start >= since && frame.start <= Math.max(...marks) + 50),
	}));
	return { marks: marks.length, measures, frames };
}, since);
// Positive control: a frame that marks a job and then runs 120 ms must be seen and counted as ours, so
// an empty list below means short frames, not a blind gate. It stays out of the swap figures.
const controlSince = await page.evaluate(() => new Promise(resolve => {
	const since = performance.now();
	window.requestAnimationFrame(() => {
		performance.mark('hs-arch:job');
		const until = performance.now() + 120;
		while (performance.now() < until) {
			// Busy on purpose.
		}
		resolve(since);
	});
}));
await page.waitForTimeout(400);
const control = await framesSince(controlSince);
const controlFrame = control.frames.find(frame => frame.ours && frame.blocking > 10);
check(Boolean(controlFrame), 'The gate sees a 120 ms frame of a job as ours: ' + JSON.stringify(control.frames.map(frame => [frame.blocking, frame.ours])));
report.loafControl = controlFrame ? { blocking: controlFrame.blocking, duration: controlFrame.duration } : null;
const cycle = ['Легенда', 'Алмаз 4 – Легенда', 'Все ранги', 'Легенда', 'Топ легенды', 'Все ранги', 'Легенда',
	'Алмаз 4 – Легенда', 'Топ легенды'];
// The click is dispatched on the link itself (no pointer move, no scroll), so tasks of the site's own
// scroll and hover handlers stay out of the measurement: what is left is the swap.
// A fetched swap marks its click and at least its parse, masthead, switches, bars, history and plan frames.
const JOB_MARKS = 7;
const measured = [];
for (const [index, name] of cycle.entries()) {
	await page.waitForTimeout(300);
	swaps = await swapsOf(page);
	const since = await page.locator('#hs-archetypes .hs-arch-switch').getByRole('link', { name, exact: true }).evaluate(link => { const now = performance.now(); link.click(); return now; });
	await afterSwap(page, swaps);
	await page.waitForTimeout(400);
	const seen = await framesSince(since);
	const frames = seen.frames.filter(frame => frame.start > controlSince + 200);
	if (index > 0) {
		measured.push({ swap: name, marks: seen.marks, parse: seen.measures.includes('parse'), history: seen.measures.includes('history') });
		const ours = frames.filter(frame => frame.ours);
		longest.push(Math.max(0, ...ours.map(frame => frame.blocking)));
		blamed.push(...ours.map(frame => ({ swap: name, ...frame, start: Math.round(frame.start) })));
		report.otherFrames = (report.otherFrames || []).concat(frames.filter(frame => !frame.ours).map(frame => ({ swap: name, ...frame, start: Math.round(frame.start) })));
	}
}
await cdp.send('Emulation.setCPUThrottlingRate', { rate: 1 });
report.longTasks = longest;
report.swapFrames = blamed;
report.swapMarks = measured;
report.otherFrames = report.otherFrames || [];
console.log(`LoAF control at ${RATE}x CPU`, JSON.stringify(report.loafControl));
console.log(`LoAF of swaps at ${RATE}x CPU: ${blamed.length} swap frames, ${report.otherFrames.length} other frames`, JSON.stringify(blamed));
console.log('Job marks per swap', JSON.stringify(measured));
check(measured.length === cycle.length - 1 && measured.every(swap => swap.marks >= JOB_MARKS && swap.parse && swap.history), `Every measured swap ran its jobs in frames of their own (at least ${JOB_MARKS} marks, parse and history measures): ${JSON.stringify(measured)}`);
// blockingDuration already leaves out the first 50 ms of each task: at most 10 ms means no task of a swap
// frame, rendering included, runs longer than about 60 ms. Every view is measured twice and fails only when both
// swaps are slow: a single slow frame is the runner's. Pull requests record the time without judging it.
const best = {};
measured.forEach(({ swap }, index) => { (best[swap] = best[swap] || []).push(longest[index]); });
check(Object.values(best).every(times => times.length >= 2), 'Every view is measured at least twice');
check(!judgesTime() || Object.values(best).every(times => Math.min(...times) <= 10), `No view blocks a frame over 10 ms on every swap at ${RATE}x CPU: ${JSON.stringify(best)}, ${blamed.length} long frames`);
// Back from an archetype page returns to the scrolled list position.
await page.setViewportSize({ width: 1440, height: 600 });
await page.goto(`${base}/archetypes/`);
await page.evaluate(() => window.scrollTo(0, 700));
await page.waitForTimeout(200);
const scrolled = await page.evaluate(() => window.scrollY);
check(await page.evaluate(() => history.scrollRestoration) === 'auto', 'The browser keeps its own scroll restoration');
await rows(page).nth(3).locator('a.hs-arch-name').click();
await page.waitForURL(/\/archetypes\/[a-z0-9-]+\/$/);
await page.goBack();
await page.waitForURL(`${base}/archetypes/`);
await page.waitForTimeout(400);
const restored = await page.evaluate(() => window.scrollY);
check(scrolled > 300 && Math.abs(restored - scrolled) < 40, `Back from an archetype page restores the list scroll: ${scrolled} -> ${restored}`);
// In-page back after a swap restores the scroll of that entry.
swaps = await swapsOf(page);
await page.locator('#hs-archetypes .hs-arch-switch').getByRole('link', { name: 'Неделя', exact: true }).click({ noWaitAfter: true });
await afterSwap(page, swaps);
const listY = await page.evaluate(() => history.state && history.state.y);
const before = await page.evaluate(() => window.scrollY);
await page.evaluate(() => window.scrollTo(0, 0));
swaps = await swapsOf(page);
await page.goBack();
await afterSwap(page, swaps);
await page.waitForTimeout(200);
const inPage = await page.evaluate(() => window.scrollY);
check(before > 100 && Math.abs(inPage - before) < 40, `In-page back restores the scroll of its entry: ${before} -> ${inPage} (state ${listY})`);
await page.setViewportSize({ width: 1440, height: 1000 });

// The fixture is offline. Supply a portrait at its native size for the geometry check.
// The touch scenario below still exercises an unavailable strip.
await page.route(/art\.hearthstonejson\.com\/v1\/tiles\//, route => route.fulfill({
	contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="256" height="59"><rect width="256" height="59" fill="#758"/></svg>',
}));
// A stale Pictures choice must not override the new default.
await page.evaluate(() => localStorage.setItem('hs-decks-view', 'cards'));
await page.goto(`${base}/archetypes/`);
await rows(page).first().locator('a.hs-arch-name').click();
await page.waitForURL(`${base}/archetypes/${fixture.top.slug}/`);
check((await page.locator('h1').textContent()).includes(fixture.top.name), 'Detail heading');
for (const id of ['hs-arch-ranks', 'hs-arch-decks', 'hs-arch-mulligan', 'hs-arch-matchups', 'hs-arch-history']) {
	check(await page.locator(`#${id}`).count() === 1, `Detail section ${id}`);
}
check(await page.locator('#hs-archetypes .hs-arch-section:empty, #hs-archetypes .hs-arch-table tbody:empty').count() === 0, 'No empty sections');
meta = await head(page);
check(meta.canonical[0].endsWith(`/archetypes/${fixture.top.slug}/`) && !meta.robots.includes('noindex'), 'Detail canonical and indexable');
check((await page.title()).includes(fixture.top.name) && (await page.locator('.hs-cat-head__crumbs').textContent()).includes('Архетипы') && meta.schema.includes('"BreadcrumbList"') && meta.schema.includes('"about"'), 'Detail title, breadcrumbs and schema');
check(await page.locator('#hs-arch-site, a[href="#hs-arch-site"]').count() === 0 && await page.locator('#hs-archetypes a[href*="/deck-archetype/"]').count() === 0, 'Decks are embedded without duplicate archive links');
check(await page.locator(`#hs-archetypes a[href="${fixture.deck}"]`).count() === 0, 'Matching local posts do not replace imported builds');
// Table of contents jumps to a section.
await page.locator('#hs-archetypes .hs-arch-toc a[href="#hs-arch-matchups"]').click();
check(page.url().endsWith('#hs-arch-matchups'), 'Table of contents jumps to the section');
// Without a rendered Deckview image, the original linked card tiles remain available.
const builds = page.locator('#hs-arch-decks .hs-arch-builds .deck-card');
check(await page.locator('#hs-arch-decks .hs-arch-builds[data-hs-decks-embed]:not(.hs-view-list)').count() === 1 && await builds.count() >= 2, 'Builds open as feed cards by default, as the feed does');
check(await builds.first().evaluate(card => card.closest('.hs-view-deckview') &&
	getComputedStyle(card.parentElement).gridTemplateColumns.split(' ').length === 3), 'Desktop Deckview has three columns on archetype pages');
check(await builds.first().locator('.deck-image--cards .hs-alg-tiles .hs-alg-tile').count() >= 10 && await builds.first().locator('.deck-image--cards .hs-alg-tile').first().isVisible(), 'A build card lists its cards as card tiles');
check(await page.locator('#hs-archetypes .hs-alg-tile__cost:empty').count() === 0, 'Every card tile shows its mana cost');
check(await builds.first().locator('.deck-image--cards .hs-alg-tile').first().evaluate(row => {
	const art = row.querySelector('.hs-alg-tile__art');
	const name = row.querySelector('.hs-alg-tile__name');
	const share = art.offsetWidth / row.clientWidth;
	return art.src.includes('/v1/tiles/') && share >= .58 && share <= .66 &&
		art.offsetHeight === row.clientHeight && getComputedStyle(art).objectFit === 'cover' &&
		name.clientHeight >= name.scrollHeight && name.getBoundingClientRect().right <= row.getBoundingClientRect().right;
}), 'Compact deck rows preserve the panoramic portrait and keep the label inside the row');
check((await builds.first().locator('.deck-title').textContent()).includes('Самая популярная сборка') && /С картой «|Сборка \d/.test(await builds.nth(1).locator('.deck-title').textContent()), 'Builds are named');
check(await builds.first().locator('.deck-meta .deck-mode').textContent() === 'Стандарт' && /%/.test(await builds.first().locator('.deck-stat-winrate-value').textContent()), 'Build cards show the format and winrate');
const viewSwitch = page.getByRole('group', { name: 'Вид колод', exact: true });
check((await viewSwitch.getByRole('button').allTextContents()).join('|') === 'Deckview|Картинки|Список', 'The view switch has the feed order and labels');
// The full feed can temporarily load without the common palette during deployment.
check(await viewSwitch.evaluate(group => {
	return [group.className, 'hs-view-toggle'].every(classes => {
		const copy = group.cloneNode(true);
		copy.className = classes;
		copy.style.setProperty('--hs-filter-current', 'initial');
		group.after(copy);
		const selected = getComputedStyle(copy.querySelector('[aria-pressed="true"]'));
		const other = getComputedStyle(copy.querySelector('[aria-pressed="false"]'));
		const readable = selected.backgroundColor !== 'rgba(0, 0, 0, 0)' &&
			selected.backgroundColor !== selected.color && selected.backgroundColor !== other.backgroundColor;
		copy.remove();
		return readable;
	});
}), 'Selected view stays legible when the shared colour is unavailable');
await page.locator('#hs-arch-decks .deck-code-field .copy-code-btn').first().click();
await page.locator('#hs-arch-decks .copy-code-btn.copy-success').first().waitFor();
check((await page.evaluate(() => navigator.clipboard.readText())).startsWith('AAE'), 'Deck code is on the clipboard');
// The frame budget of the view switch and the lightbox is measured in a container of its own: tests/archetypes/perf.mjs.
const listButton = viewSwitch.getByRole('button', { name: 'Список' });
await listButton.press('Enter');
check(await listButton.evaluate(button => button === document.activeElement && button.getAttribute('aria-pressed') === 'true'
	&& getComputedStyle(button).outlineStyle !== 'none'), 'Keyboard selection remains focused and visibly pressed');
// The cards switch one per frame from the next frame on (archetypes.js); wait for the first one.
await page.waitForFunction(() => !document.querySelector('#hs-arch-decks .hs-arch-builds .deck-card.is-staged'));
check(await page.locator('#hs-arch-decks .deck-list-row').first().isVisible() && await page.locator('#hs-arch-decks .deck-list-row .deck-list-curve').count() >= 2 && !(await page.locator('#hs-arch-decks .deck-image--cards').first().isVisible()), 'The list view shows feed rows with a mana curve');
check(await page.locator('#hs-arch-decks .hs-arch-builds.hs-view-list').count() === 1 && await page.evaluate(() => localStorage.getItem('hs-decks-view-v2')) === 'list', 'One switch sets every archetype deck block and remembers the choice');
await page.waitForFunction(() => !document.querySelector('#hs-archetypes .deck-card.is-staged'));
check(await page.locator('#hs-arch-decks .deck-list-row').evaluateAll(list => list.every(row => row.getBoundingClientRect().height > 0)), 'Every row is shown once the switch has gone through the cards');
await page.reload();
await page.waitForTimeout(500);
check(await page.locator('#hs-arch-decks .hs-arch-builds.hs-view-list').count() === 1 && await page.locator('#hs-arch-decks [data-hs-arch-view="list"]').getAttribute('aria-pressed') === 'true', 'The remembered view is applied on load');
await page.locator('#hs-arch-decks [data-hs-arch-view="cards"]').click();
await page.waitForFunction(() => !document.querySelector('#hs-arch-decks .deck-card.is-staged'));
check(await page.locator('#hs-arch-decks .deck-image--cards').first().isVisible(), 'The switch returns to cards');

check(await builds.first().evaluate(card => getComputedStyle(card, '::before').content === 'none' &&
	getComputedStyle(document.querySelector('.hs-arch-summary'), '::before').content === 'none' &&
	getComputedStyle(document.querySelector('#hs-arch-decks .hs-arch-section__head')).backgroundImage === 'none'), 'No stripes on the summary, heading or deck');
const pager = page.locator('#hs-arch-decks .hs-arch-all');
await page.locator('#hs-arch-decks [data-hs-arch-view="list"]').click();
await pager.evaluate(nav => {
	window.pagerDocument = true;
	const next = nav.querySelector('[data-step="1"]');
	next.click();
	next.click();
});
await page.waitForURL(/builds=3#/);
check(await page.evaluate(() => window.pagerDocument) && await builds.count() === 1 && await builds.first().locator('.deck-list-row').isVisible(), 'Two quick clicks reach the last page in place and preserve list mode');
await page.goBack();
await page.waitForFunction(() => document.querySelectorAll('#hs-arch-decks .deck-card').length === 6);
check(!page.url().includes('builds=') && await page.evaluate(() => window.pagerDocument), 'Back restores the initial page without reloading');
await pager.locator('[data-step="1"]').click();
await page.waitForURL(/builds=2#/);
const restoredBuilds = await pager.evaluate(nav => new Promise(resolve => {
	window.addEventListener('popstate', () => {
		nav.querySelector('[data-step="1"]').click();
		resolve(nav.dataset.page === '2' && new URL(location.href).searchParams.get('builds') === '2');
	}, { once: true });
	history.back();
}));
check(restoredBuilds, 'Next immediately after Back keeps the visible builds and URL in sync');
await page.locator('#hs-arch-decks [data-hs-arch-view="cards"]').click();

// Mulligan: card tiles with Russian names and the change beside them; a tile opens the site lightbox.
const cardNames = await page.locator('#hs-arch-mulligan .hs-alg-tile__name').allTextContents();
check(cardNames.length > 10 && cardNames.includes('Озарение') && !cardNames.includes('Innervate'), 'Mulligan card names are Russian, also where the API lacks them');
check(await page.locator('#hs-arch-mulligan .hs-arch-mull li > .hs-alg-tile + .hs-arch-mull__n').count() >= 2 && await page.locator('#hs-arch-mulligan .hs-arch-table--cards tbody th .hs-alg-tile').count() > 10, 'Mulligan lists and the card table use card tiles, the numbers outside them');
const tile = page.locator('#hs-arch-mulligan .hs-arch-mull .hs-alg-tile').first();
const tileBox = await tile.evaluate(node => { const style = getComputedStyle(node); return { height: node.getBoundingClientRect().height, display: style.display, gem: getComputedStyle(node.querySelector('.hs-alg-tile__cost')).backgroundColor }; });
check(tileBox.display === 'flex' && tileBox.height === 28 && tileBox.gem !== 'rgba(0, 0, 0, 0)', 'Tiles take the shared tile style: ' + JSON.stringify(tileBox));
await tile.scrollIntoViewIfNeeded();
const sharedTile = node => {
	const style = getComputedStyle(node);
	return node.classList.contains('hs-card-tooltip') && style.display === 'flex' && style.fontStyle === 'normal' &&
		style.backgroundColor === 'rgb(25, 33, 44)' && style.borderWidth === '1px' && node.clientHeight === 26;
};
for (const target of [tile, page.locator('.hs-arch-table--cards .hs-alg-tile').first()]) {
	await target.hover();
	check(await target.evaluate(sharedTile), 'Mouse preview preserves the shared tile');
	await page.locator('.hs-tooltip-box.is-visible').first().waitFor();
	await page.keyboard.press('Escape');
	await page.locator('.hs-tooltip-box.is-visible').first().waitFor({state: 'hidden'});
}
await tile.focus();
await page.keyboard.press('Tab');
check(await page.locator('#hs-arch-mulligan .hs-alg-tile:focus-visible').evaluate(sharedTile), 'Keyboard preview preserves the shared tile');
await page.keyboard.press('Escape');
await tile.click();
await page.waitForFunction(() => /\/512x\/[A-Za-z0-9_]+\.png$/.test(document.querySelector('dialog[open] .hs-lightbox__image')?.getAttribute('src') || ''), null, { timeout: 15000 });
check(await page.locator('#image-modal:visible').count() === 0 && new URL(page.url()).pathname === `/archetypes/${fixture.top.slug}/`, 'A tile opens the full card in the site lightbox, not a new page');
await page.keyboard.press('Escape');
await page.waitForFunction(() => !document.querySelector('dialog[open].hs-lightbox'));

// Touch, and the card CDN out of reach (as from Russia): tiles keep their colour without broken images.
// Embedded decks send no feed views and keep the feed paging off.
const touch = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });
const tapPage = await touch.newPage();
await tapPage.route(/art\.hearthstonejson\.com\/v1\/(?:tiles|256x)\//, route => route.abort());
const feedViews = [];
tapPage.on('request', request => { if (/admin-ajax\.php/.test(request.url()) && /deck_view/.test(request.postData() || '')) feedViews.push(request.postData()); });
await tapPage.goto(`${base}/archetypes/${fixture.top.slug}/`);
// Some 256×59 strips have a white band through column 88. Check the painted pixels
// against the dark tile itself, including the seam between two rows on a white page.
async function checkDeckSeams(screen, list) {
	const sample = await screen.context().newPage();
	await sample.setContent('<meta name="viewport" content="width=device-width">' + await list.evaluate(ul => {
		const copy = ul.cloneNode(false);
		copy.style.width = 'min(100%, 328px)';
		const row = ul.querySelector('.hs-alg-tile__count').closest('li').cloneNode(true);
		row.querySelector('.hs-alg-tile__name').textContent = '';
		const art = row.querySelector('img.hs-alg-tile__art');
		art.loading = 'eager';
		art.style.removeProperty('visibility');
		art.src = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="256" height="59"><rect width="90" height="59" fill="white"/><rect x="90" width="166" height="59" fill="red"/></svg>');
		const single = row.cloneNode(true);
		single.querySelector('.hs-alg-tile__count').remove();
		copy.append(row, single);
		return copy.outerHTML;
	}));
	await sample.addStyleTag({ content: readFileSync('wordpress/mu-plugins/hs-card-tile/tile.css', 'utf8') });
	const deck = sample.locator('ul.hs-alg-tiles');
	const png = await deck.screenshot({ animations: 'disabled' });
	const clean = await deck.evaluate(async (ul, data) => {
		const image = await createImageBitmap(new Blob([new Uint8Array(data)], { type: 'image/png' }));
		const ctx = document.createElement('canvas').getContext('2d');
		ctx.canvas.width = image.width;
		ctx.drawImage(image, 0, 0);
		const pixel = (x, y) => ctx.getImageData(x, y, 1, 1).data;
		const height = ul.firstElementChild.offsetHeight;
		return pixel(60, height)[0] < 50 && [...ul.children].every(row => {
			const y = row.offsetTop - ul.offsetTop + height / 2;
			const end = (row.querySelector('.hs-alg-tile__count')?.getBoundingClientRect().left ??
				row.getBoundingClientRect().right) - ul.getBoundingClientRect().left;
			// A wide fade, no white band and the bright end of the picture clear of the counter.
			const artEnd = row.querySelector('img').getBoundingClientRect().right - ul.getBoundingClientRect().left;
			return Math.abs(artEnd - end) <= 1 && pixel(end - row.clientWidth * .4, y)[0] < 50 &&
				pixel(end - row.clientWidth * .32, y)[0] > 55 && pixel(end - 5, y)[0] > 210 &&
				pixel(end - row.clientWidth * .32, y)[1] < 50;
		});
	}, Array.from(png));
	await sample.close();
	check(clean, 'Wide art without white seams, with and without a copy count');
}
const deckRowsFit = list => {
	const rows = [...list.querySelectorAll('.hs-alg-tile')];
	const touch = matchMedia('(pointer: coarse)').matches;
	return rows.length >= 10 && list.offsetHeight <= rows.length * (touch ? 33 : 29) &&
		rows.every(row => {
			const name = row.querySelector('.hs-alg-tile__name');
			return row.offsetHeight === (touch ? 32 : 28) && name.offsetHeight <= row.clientHeight &&
				parseFloat(getComputedStyle(name).fontSize) >= 13;
		});
};
for (const [screen, width, height] of [[page, 1366, 768], [page, 540, 720], [tapPage, 768, 1024], [tapPage, 320, 640], [tapPage, 390, 844]]) {
	await screen.setViewportSize({ width, height });
	const list = screen.locator('#hs-arch-decks .deck-image--cards .hs-alg-tiles').first();
	await list.scrollIntoViewIfNeeded();
	if (width === 1366 || width === 390) await checkDeckSeams(screen, list);
	check(await list.evaluate(deckRowsFit) && await overflow(screen) <= 0, 'Dense, legible deck without horizontal overflow at ' + width);
}
await page.setViewportSize({ width: 1440, height: 1000 });
const tapTile = tapPage.locator('#hs-arch-mulligan .hs-arch-mull .hs-alg-tile').first();
await tapTile.scrollIntoViewIfNeeded();
// A failed strip retries once. Wait for the visible card to finish both attempts, even on a busy runner.
await tapPage.waitForFunction(img => img.complete && !img.naturalWidth && img.src.includes('/256x/')
	&& getComputedStyle(img).visibility === 'hidden', await tapTile.locator('img.hs-alg-tile__art').elementHandle());
await tapPage.waitForFunction(() => [...document.querySelectorAll('#hs-archetypes img.hs-alg-tile__art')]
	.every(img => !img.complete || img.naturalWidth || getComputedStyle(img).visibility === 'hidden'));
check(await tapTile.locator('.hs-alg-tile__name').isVisible(), 'Unreachable tile art leaves no broken image');
await tapTile.tap();
await tapPage.waitForFunction(() => !!document.querySelector('dialog[open].hs-lightbox'), null, { timeout: 15000 });
check(!await tapPage.evaluate(() => !!document.querySelector('.hs-tooltip-box.is-visible')), 'A tap opens the lightbox and no tooltip');
await tapPage.keyboard.press('Escape');
const embedded = await tapPage.locator('#hs-arch-decks .deck-card').count();
check(await tapPage.locator('#hs-arch-decks .hs-view-btn').evaluateAll(buttons => buttons.length === 3 && buttons.every(button =>
	button.offsetHeight >= 44 && button.offsetWidth >= 44 && button.scrollWidth <= button.clientWidth)), 'All deck view buttons fit their touch targets');
await tapPage.locator('#hs-arch-decks').scrollIntoViewIfNeeded();
await tapPage.waitForTimeout(400);
const paged = await tapPage.evaluate(() => document.querySelectorAll('#hs-archetypes .deck-card[style*="display"]').length);
// Leaving the page flushes the feed's queued views (sendBeacon on pagehide).
await tapPage.goto('about:blank');
await tapPage.waitForTimeout(300);
check(embedded > 0 && paged === 0 && feedViews.length === 0, 'Embedded decks send no feed views and keep the feed paging off: ' + JSON.stringify({ embedded, paged, feedViews }));
await touch.close();

// Matchups: a heat grid against classes, ordered in place; a sortable, foldable table against archetypes.
const heat = page.locator('#hs-arch-heat-list > li');
check(await heat.count() >= 5 && await page.locator('#hs-arch-heat-list .hs-arch-crest').count() === await heat.count(), 'Class matchups are crest cells');
const heatColour = await heat.evaluateAll(cells => cells.map(cell => [cell.dataset.wr, getComputedStyle(cell).backgroundColor]));
check(new Set(heatColour.map(([, colour]) => colour)).size > 2, 'Heat cells are coloured by winrate');
check(await page.locator('[data-hs-arch-order]').count() === 0, 'No redundant sort controls');
const versus = page.locator('#hs-arch-matchups .hs-arch-table--versus tbody tr');
check(await versus.count() === fixture.standard - 1 && await versus.filter({ visible: true }).count() === 12, 'Archetype matchups show twelve rows first');
await page.locator('#hs-arch-matchups [data-hs-arch-unfold]').click();
check(await versus.filter({ visible: true }).count() === fixture.standard - 1, 'All archetype matchups unfold in place');
await page.locator('#hs-arch-matchups .hs-arch-table--versus thead button', { hasText: 'Винрейт' }).click();
const versusWr = await versus.evaluateAll(list => list.map(row => parseFloat(row.children[1].getAttribute('data-value'))));
check(versusWr.every((value, index) => index === 0 || versusWr[index - 1] >= value) || versusWr.every((value, index) => index === 0 || versusWr[index - 1] <= value), 'Archetype matchups sort by winrate');

// Related: other archetypes of the class as rows with art and numbers.
const siblings = page.locator('#hs-arch-siblings .hs-arch-rows > li');
check(await siblings.count() >= 1 && await page.locator(`#hs-arch-siblings a[href$="/archetypes/${fixture.top.slug}/"]`).count() === 0, 'Other archetypes of the class exclude the current one');
check(await page.locator('#hs-arch-siblings .hs-arch-thumb').count() === await siblings.count() && /%/.test(await siblings.first().locator('.hs-arch-rows__wr').textContent()), 'Sibling rows have art and a winrate');
check(await page.locator('#hs-archetypes .deck-card:not(.deck-card--embed)').count() === 0, 'Only provider rows on the detail page');
await page.screenshot({ path: `${shots}/detail-1440.png`, fullPage: true });
// Wild detail: no mulligan or class data; archetype matchups and builds stay.
await page.goto(`${base}/archetypes/wild/${fixture.wildTop}/`);
check(await page.locator('#hs-arch-mulligan, #hs-arch-heat-list').count() === 0 && await page.locator('#hs-arch-decks').count() === 1 && await page.locator('#hs-arch-matchups .hs-arch-table--versus').count() === 1, 'Wild detail leaves out sections without data');

const mapped = await page.goto(fixture.term);
check(mapped.request().redirectedFrom() && new URL(page.url()).pathname === `/archetypes/${fixture.top.slug}/`, 'Mapped term resolves directly to the single archetype page');
// Feed deck cards: «Об архетипе» is the site's own archetype page with its art, never HearthPulse.
await page.goto(fixture.deck);
const archetypeBox = page.locator(`.deck-archetype-link--site[href$="/archetypes/${fixture.top.slug}/"]`);
check(await archetypeBox.count() === 1 && await archetypeBox.getAttribute('target') === null && (await archetypeBox.textContent()).includes(fixture.top.name) && await archetypeBox.locator('img.deck-archetype-link-art').count() === 1, 'The deck card links its archetype page on the site');
for (const width of [390, 1080]) {
	await page.setViewportSize({ width, height: 850 });
	const filled = await archetypeBox.locator('.deck-archetype-link-frame').evaluate(frame => {
		const style = getComputedStyle(frame);
		const image = frame.querySelector('img').getBoundingClientRect();
		const box = frame.getBoundingClientRect();
		return box.width === 40 && box.height === 40 && style.borderRadius === '50%' && style.overflow === 'hidden' &&
			style.borderTopWidth === '2px' && image.width >= 54 && image.height >= 54 &&
			Math.abs(image.left + image.width / 2 - box.left - box.width / 2) < 1 &&
			Math.abs(image.top + image.height / 2 - box.top - box.height / 2) < 1;
	});
	check(filled, 'Deck archetype artwork fills the ring at ' + width);
}
for (const url of [fixture.term, fixture.deck]) {
	await page.goto(url);
	check(await page.locator('a[href*="hearthpulse"]').count() === 0 && !/HearthPulse/.test(await page.locator('main, #td-outer-wrap').first().textContent()), 'No deck card links to HearthPulse: ' + url);
}

// Widths: list and detail never scroll sideways; the table scrolls inside its frame.
for (const path of ['/archetypes/', `/archetypes/${fixture.top.slug}/`]) {
	await page.goto(base + path);
	for (const width of [320, 390, 768, 1024, 1440]) {
		await page.setViewportSize({ width, height: 900 });
		await page.waitForTimeout(150);
		check(await overflow(page) <= 0, `No horizontal scroll on ${path} at ${width}px`);
		const name = path === '/archetypes/' ? 'list' : 'detail';
		if (name === 'detail' && width <= 390) {
			const facts = page.locator('.hs-arch-summary dl > div');
			check(await facts.evaluateAll(items => items[0].offsetTop === items[1].offsetTop), `Summary starts with two metrics at ${width}px`);
		}
		if (name === 'detail') {
			check(await page.locator('#hs-archetypes-art img').evaluate(img => {
				const frame = img.parentElement.getBoundingClientRect();
				const art = img.getBoundingClientRect();
				return img.naturalWidth > 0 && getComputedStyle(img.parentElement).overflow === 'hidden'
					&& getComputedStyle(img).objectFit === 'cover' && frame.width > 0 && frame.height > 0
					&& Math.min(frame.left - art.left, art.right - frame.right) >= art.width * 0.15
					&& Math.min(frame.top - art.top, art.bottom - frame.bottom) >= art.height * 0.15;
			}), `Masthead crops all four padded edges at ${width}px`);
		}
		await page.screenshot({ path: `${shots}/${name}-${width}.png` });
	}
}
await page.setViewportSize({ width: 390, height: 900 });
await page.goto(`${base}/archetypes/`);
const taps = await page.locator('#hs-archetypes .hs-arch-classes a').evaluateAll(items => items.map(item => item.getBoundingClientRect().height));
check(taps.every(height => height >= 44), 'Class crests are large enough to tap');
// Phone class strip: compact crests, no share line; rank and period options wrap instead of scrolling.
for (const width of [320, 390]) {
	await page.setViewportSize({ width, height: 900 });
	await page.waitForTimeout(150);
	check(await rows(page).first().locator('th + td').evaluate(cell =>
		cell.getBoundingClientRect().right <= cell.closest('.hs-arch-scroll').getBoundingClientRect().right
	), `Win rate is visible before scrolling at ${width}px`);
	check(await page.locator('.hs-arch-switch__group').first().locator('li').evaluateAll(items =>
		items.length !== 4 || items[2].offsetTop === items[3].offsetTop
	), `The last rank is not alone at ${width}px`);
	check(await page.locator('#hs-archetypes .hs-arch-switch li > :is(a, span)').evaluateAll(items =>
		items.length > 0 && items.every(item => item.offsetHeight >= 44)
	), `Rank and period controls retain phone touch targets at ${width}px`);
	// A cached page can load new styles before its HTML gets the shared mode attributes.
	check(await page.locator('#hs-archetypes .hs-arch-tools').evaluate(panel => {
		// A soft navigation refreshes the list items but keeps the cached panel.
		return [false, true].every(refreshed => {
			const cached = panel.cloneNode(true);
			cached.removeAttribute('data-hs-modes');
			if (!refreshed) cached.querySelectorAll('[data-hs-mode]').forEach(item => item.removeAttribute('data-hs-mode'));
			panel.after(cached);
			const links = [...cached.querySelectorAll('.hs-arch-formats li > :is(a, span)')];
			const selected = cached.querySelector('.hs-arch-formats [aria-current]');
			const usable = links.length > 0 && links.every(link => link.offsetHeight >= 44) &&
				getComputedStyle(selected).backgroundColor === getComputedStyle(panel.querySelector('.hs-arch-formats [aria-current]')).backgroundColor;
			cached.remove();
			return usable;
		});
	}), `Cached format controls retain phone touch targets at ${width}px`);
	const strip = await page.locator('#hs-archetypes .hs-arch-classes ul').evaluate(list => list.getBoundingClientRect().height);
	check(strip <= (width < 360 ? 340 : 290), `Class strip is compact at ${width}px: ${Math.round(strip)}px`);
	const crests = await page.locator('#hs-archetypes .hs-arch-classes a').evaluateAll(links => links.map(link => [link.querySelector('img, .hs-arch-classes__all')?.getBoundingClientRect().width || 0, link.getAttribute('title') || link.textContent.trim()]));
	check(crests.every(([size, name]) => size >= 30 && name !== ''), `Every class is a named crest at ${width}px`);
	check(await page.locator('#hs-archetypes .hs-arch-classes__share').evaluateAll(items => items.every(item => getComputedStyle(item).display === 'none')), `No share line on phones at ${width}px`);
	const hidden = await page.locator('#hs-archetypes .hs-arch-switch ul').evaluateAll(lists => lists.filter(list => list.scrollWidth > list.clientWidth + 1 || [...list.querySelectorAll('li')].some(item => item.getBoundingClientRect().right > document.documentElement.clientWidth)).length);
	check(hidden === 0, `Every rank and period option is in view at ${width}px`);
}
await page.setViewportSize({ width: 390, height: 900 });
const mobileRow = rows(page).first();
const metrics = mobileRow.locator('.hs-arch-metrics');
check(await mobileRow.locator('th').isVisible() && await mobileRow.locator('td.hs-arch-table__num:visible').count() === 1, 'Show the name and active metric together');
await metrics.click();
check(await metrics.getAttribute('aria-expanded') === 'true' && await mobileRow.locator('td.hs-arch-table__num:visible').count() > 1, 'Expand additional metrics');
check(await mobileRow.evaluate(row => row.getBoundingClientRect().right <= document.documentElement.clientWidth), 'Expanded row fits the viewport');
await metrics.click();

// Search filters the rows in place: no request, no reload; the address keeps the query for sharing.
await page.setViewportSize({ width: 1440, height: 1000 });
await page.goto(`${base}/archetypes/`);
check(await page.locator('#hs-archetypes .hs-arch-table[data-hs-arch-sortable] tbody .hs-arch-thumb').count() === fixture.standard, 'Every row has its archetype art or crest');
check(await page.locator('#hs-archetypes .hs-arch-thumb img').evaluateAll(list => list.every(img => img.getAttribute('width') && img.getAttribute('height'))), 'Row images are sized');
check(await page.locator('#hs-archetypes .hs-arch-switch').getByText('Ранг', { exact: true }).count() === 0, 'No bare rank and period labels');
const searched = [];
page.on('request', request => { if (request.resourceType() === 'document' || request.resourceType() === 'fetch') searched.push(request.url()); });
await page.evaluate(() => { window.hsMarker = 'kept'; });
await page.locator('#hs-arch-q').fill('друид');
await page.waitForFunction(() => document.querySelectorAll('#hs-archetypes tbody tr.is-unmatched').length > 0);
// Names and class names are searched: «друид» finds Russian names and English-named Druid archetypes.
const found = await rows(page).filter({ visible: true }).evaluateAll(list => list.map(row => row.getAttribute('data-search') || ''));
check(found.length >= 2 && found.length < fixture.standard && found.every(text => text.includes('друид')), 'Search narrows the rows: ' + found.length);
await page.locator('#hs-arch-q').press('Enter');
await page.waitForTimeout(200);
check(searched.length === 0 && await page.evaluate(() => window.hsMarker) === 'kept' && /[?&]q=/.test(page.url()), 'Search needs no request or reload: ' + searched.join(', '));
await page.locator('#hs-arch-q').fill('');
await page.waitForFunction(() => document.querySelectorAll('#hs-archetypes tbody tr.is-unmatched').length === 0);
check(await rows(page).filter({ visible: true }).count() === fixture.standard, 'Clearing the search shows every row');
const served = await (await context.request.get(`${base}/archetypes/?q=${encodeURIComponent('друид')}`)).text();
check((served.match(/<tr data-class="[^"]*" data-search="[^"]*">/g) || []).length === found.length && (served.match(/class="is-unmatched"/g) || []).length === fixture.standard - found.length, 'The search address keeps every row and marks the others on the server');
// A page loaded with a search widens again when the field is cleared.
await page.goto(`${base}/archetypes/?q=${encodeURIComponent('друид')}`);
check(await page.locator('#hs-arch-q').inputValue() === 'друид' && await rows(page).filter({ visible: true }).count() === found.length, 'A search address opens narrowed');
await page.locator('#hs-arch-q').fill('');
await page.waitForFunction(() => document.querySelectorAll('#hs-archetypes tbody tr.is-unmatched').length === 0);
check(await rows(page).filter({ visible: true }).count() === fixture.standard && !/[?&]q=/.test(page.url()), 'Clearing a loaded search shows every row');
// A search survives a swap and still clears in place; the class filter works on top of it.
await page.locator('#hs-arch-q').fill('друид');
await page.waitForFunction(() => document.querySelectorAll('#hs-archetypes tbody tr.is-unmatched').length > 0);
swaps = await swapsOf(page);
await page.locator('#hs-archetypes .hs-arch-switch').getByRole('link', { name: 'Легенда', exact: true }).click();
await afterSwap(page, swaps);
const legendAll = await rows(page).count();
check(/[?&]q=/.test(page.url()) && await page.locator('#hs-arch-q').inputValue() === 'друид' && await rows(page).filter({ visible: true }).count() < legendAll, 'A search stays applied after a rank swap');
await page.locator('#hs-arch-q').fill('');
await page.waitForFunction(() => document.querySelectorAll('#hs-archetypes tbody tr.is-unmatched').length === 0);
check(await rows(page).filter({ visible: true }).count() === legendAll && !/[?&]q=/.test(page.url()), 'Clearing a search after a swap shows every row');
await page.locator('#hs-arch-q').fill('жрец');
await page.waitForFunction(() => document.querySelectorAll('#hs-archetypes tbody tr.is-unmatched').length > 0);
await page.locator('#hs-arch-q').fill('');
await page.waitForFunction(() => document.querySelectorAll('#hs-archetypes tbody tr.is-unmatched').length === 0);
check(await rows(page).filter({ visible: true }).count() === legendAll, 'A second search after a swap also clears');
// A search address keeps its search through a filter swap: the server links carry it.
const druidQ = `q=${encodeURIComponent('друид')}`;
await page.goto(`${base}/archetypes/?${druidQ}`);
check(await page.locator('#hs-archetypes .hs-arch-switch a').evaluateAll((links, q) => links.every(link => link.href.includes(q)), druidQ), 'Filter links of a search address keep the search');
swaps = await swapsOf(page);
await page.locator('#hs-archetypes .hs-arch-switch').getByRole('link', { name: 'Топ легенды', exact: true }).click();
await afterSwap(page, swaps);
check(/rank=top/.test(page.url()) && page.url().includes(druidQ) && await page.locator('#hs-arch-q').inputValue() === 'друид' && await rows(page).filter({ visible: true }).count() < await rows(page).count(), 'A loaded search survives a rank swap');
// A typed search survives two swaps in a row: rank, then period from the links the first swap put in.
await page.goto(`${base}/archetypes/`);
await page.locator('#hs-arch-q').fill('друид');
await page.waitForFunction(() => document.querySelectorAll('#hs-archetypes tbody tr.is-unmatched').length > 0);
for (const name of ['Легенда', 'Неделя']) {
	swaps = await swapsOf(page);
	await page.locator('#hs-archetypes .hs-arch-switch').getByRole('link', { name, exact: true }).click();
	await afterSwap(page, swaps);
}
check(/period=week/.test(page.url()) && page.url().includes(druidQ) && await page.locator('#hs-arch-q').inputValue() === 'друид' && await rows(page).filter({ visible: true }).count() < await rows(page).count(), 'A typed search survives a rank and then a period swap');
// A class filter that leaves no row of the search shows the empty note; «all classes» hides it again.
const otherClass = await rows(page).evaluateAll(list => {
	const matched = new Set(list.filter(row => !row.classList.contains('is-unmatched')).map(row => row.getAttribute('data-class')));
	return list.map(row => row.getAttribute('data-class')).find(name => !matched.has(name)) || '';
});
const otherLink = page.locator(`#hs-archetypes .hs-arch-classes a[href*="class=${otherClass}"]`);
if (otherClass && await otherLink.count() === 1) {
	await otherLink.click();
	await page.waitForFunction(() => !document.querySelector('#hs-archetypes .is-filtering') && !document.querySelector('#hs-archetypes [data-hs-arch-nomatch]').hidden);
	check(await rows(page).filter({ visible: true }).count() === 0, 'A class without search results shows the empty note');
	await page.locator('#hs-archetypes .hs-arch-classes a[title="Все классы"]').click();
	await page.waitForFunction(() => document.querySelector('#hs-archetypes [data-hs-arch-nomatch]').hidden);
	check(await rows(page).filter({ visible: true }).count() > 0, '«All classes» brings the found rows back');
} else {
	check(false, 'The fixture has a class without druid rows: ' + otherClass);
}
// Typing during a slow swap: the field keeps what is typed and the address follows it.
await page.route(/rank=top/, async route => { await new Promise(resolve => setTimeout(resolve, 900)); await route.continue().catch(() => {}); });
swaps = await swapsOf(page);
await page.locator('#hs-archetypes .hs-arch-switch').getByRole('link', { name: 'Топ легенды', exact: true }).click();
await page.locator('#hs-arch-q').focus();
await page.locator('#hs-arch-q').fill('жрец');
await afterSwap(page, swaps);
await page.unroute(/rank=top/);
check(await page.locator('#hs-arch-q').inputValue() === 'жрец' && page.url().includes(`q=${encodeURIComponent('жрец')}`) && (await rows(page).filter({ visible: true }).evaluateAll(list => list.map(row => row.getAttribute('data-search') || ''))).every(text => text.includes('жрец')), 'Typing during a swap is kept: ' + page.url());
await page.setViewportSize({ width: 390, height: 900 });

// Dark theme.
const dark = await browser.newContext({ viewport: { width: 1024, height: 900 } });
await dark.addInitScript(() => { try { localStorage.setItem('hs-color-scheme', 'dark'); } catch (e) {} });
const night = await dark.newPage();
await night.goto(`${base}/archetypes/${fixture.top.slug}/`);
check(await night.evaluate(() => document.documentElement.getAttribute('data-hs-theme')) === 'dark', 'Dark theme is on');
const surfaces = await night.evaluate(() => [...document.querySelectorAll('#hs-archetypes .hs-arch-scroll, #hs-archetypes .hs-arch-card')].map(el => getComputedStyle(el).backgroundColor));
check(surfaces.length > 0 && surfaces.every(color => !/rgb\(255, 255, 255\)/.test(color)), 'Tables and cards take the dark surface');
const ink = await night.locator('#hs-archetypes .hs-arch-summary dd').first().evaluate(el => getComputedStyle(el).color);
check(!/rgb\(24, 48, 59\)/.test(ink), 'Text turns light in the dark theme');
await night.screenshot({ path: `${shots}/detail-dark.png`, fullPage: true });
await night.goto(`${base}/archetypes/`);
await night.screenshot({ path: `${shots}/list-dark.png` });
for (const width of [1280, 390]) {
	await night.setViewportSize({ width, height: 900 });
	check(await night.locator('.hs-arch-classes a[aria-current] .hs-arch-classes__all').evaluate(el => {
		const link = getComputedStyle(el.closest('a'));
		const selection = getComputedStyle(document.querySelector('.hs-arch-formats [aria-current]'));
		return link.backgroundColor === selection.backgroundColor && link.color === selection.color &&
			link.backgroundColor === 'rgb(14, 74, 102)' && link.color === 'rgb(255, 255, 255)' &&
			[...document.querySelectorAll('.hs-arch-switch [aria-current]')].every(item =>
				getComputedStyle(item).backgroundColor === selection.backgroundColor && getComputedStyle(item).color === selection.color) &&
			getComputedStyle(el).color === link.color && getComputedStyle(el, '::before').color === link.color;
	}), 'Rank, period and class share the selected format palette at ' + width);
}
await dark.close();

// Reduced motion keeps the page usable.
const calm = await browser.newContext({ viewport: { width: 1024, height: 900 }, reducedMotion: 'reduce' });
const still = await calm.newPage();
await still.goto(`${base}/archetypes/`);
check(await rows(still).count() === fixture.standard, 'Reduced motion page renders');
let calmSwaps = await swapsOf(still);
await still.locator('#hs-archetypes .hs-arch-switch').getByRole('link', { name: 'Неделя', exact: true }).click();
await afterSwap(still, calmSwaps);
check(await still.evaluate(() => ['.hs-arch-view', '.hs-arch-ind'].every(selector => getComputedStyle(document.querySelector('#hs-archetypes ' + selector)).transitionDuration.split(',').every(value => parseFloat(value) === 0)) && document.getAnimations().length === 0), 'Reduced motion swaps without animation');
await still.goto(`${base}/archetypes/${fixture.top.slug}/`);
check(await still.locator('#hs-arch-decks .hs-view-btn').evaluateAll(buttons => buttons.length === 3 && buttons.every(button =>
	getComputedStyle(button).transitionDuration.split(',').every(value => parseFloat(value) === 0))), 'Deck view controls respect reduced motion');
await calm.close();

// Without JavaScript every filter is a plain link to a server-rendered page. A page transition would swallow
// the second click, and Playwright cannot time its retry in a page without JavaScript: it stalls for 30 seconds.
const plain = await browser.newContext({ viewport: { width: 1024, height: 900 }, javaScriptEnabled: false, reducedMotion: 'reduce' });
const bare = await plain.newPage();
await bare.goto(`${base}/archetypes/`);
await bare.locator('#hs-archetypes .hs-arch-switch').getByRole('link', { name: 'Легенда', exact: true }).click({ noWaitAfter: true });
await bare.waitForURL(/rank=legend/, { waitUntil: 'domcontentloaded' });
check(/rank=legend/.test(bare.url()) && (await bare.locator('#hs-archetypes .hs-arch-switch__group').first().locator('[aria-current]').textContent()) === 'Легенда', 'Without JavaScript a rank link loads the filtered page');
await bare.locator('#hs-archetypes .hs-arch-classes a').filter({ has: bare.locator('.hs-arch-classes__name', { hasText: /^Друид$/ }) }).click({ noWaitAfter: true });
await bare.waitForURL(/class=druid/, { waitUntil: 'domcontentloaded' });
check(/class=druid/.test(bare.url()) && await bare.locator('#hs-archetypes .hs-arch-table tbody tr').count() >= 1, 'Without JavaScript the class filter loads the filtered page');
await bare.goto(`${base}/archetypes/${fixture.top.slug}/`);
const codeField = bare.locator('#hs-arch-decks .deck-code-input').first();
check(!await bare.locator('#hs-arch-decks .hs-decks-view-switch').isVisible(), 'The deck switch stays hidden without JavaScript');
check(await codeField.isVisible() && /^AA[A-Za-z0-9+/=]{20,}$/.test(await codeField.inputValue()) && await codeField.getAttribute('readonly') !== null, 'Without JavaScript every build shows its deck code');
await plain.close();

// A short recording of the in-place filters for the review.
const film = await browser.newContext({ viewport: { width: 1024, height: 800 }, recordVideo: { dir: `${out}/video`, size: { width: 1024, height: 800 } } });
const reel = await film.newPage();
await reel.goto(`${base}/archetypes/`);
await reel.waitForTimeout(600);
for (const [selector, name] of [['.hs-arch-switch', 'Легенда'], ['.hs-arch-switch', 'Неделя'], ['.hs-arch-switch', 'Все ранги']]) {
	await reel.locator(`#hs-archetypes ${selector}`).getByRole('link', { name, exact: true }).click();
	await reel.waitForTimeout(700);
}
await reel.locator('#hs-archetypes .hs-arch-classes a').nth(2).click();
await reel.waitForTimeout(700);
await reel.locator('#hs-archetypes .hs-arch-classes a').first().click();
await reel.waitForTimeout(700);
await reel.locator('#hs-archetypes .hs-arch-formats').getByRole('link', { name: 'Вольный', exact: true }).click();
await reel.waitForTimeout(900);
const video = reel.video();
await film.close();
await video.saveAs(`${out}/video/filters.webm`);

// Unknown archetypes are real 404s; old paths are moved permanently.
for (const path of ['/archetypes/no-such-deck/', '/archetypes/wild/wild/', '/archetypes/c-thun-druid/extra/']) {
	const answer = await context.request.get(base + path, { maxRedirects: 0 });
	check(answer.status() === 404, `${path} answers 404`);
}
for (const [from, to] of [['/standard/archetypes/', '/archetypes/'], ['/standard/archetypes/wild/', '/archetypes/wild/'], [`/standard/archetypes/standard/${fixture.top.slug}/`, `/archetypes/${fixture.top.slug}/`], ['/standard/archetypes/?format=wild', '/archetypes/wild/'], ['/archetypes', '/archetypes/'], ['/Archetypes/', '/archetypes/'], ['/ARCHETYPES/Wild/', '/archetypes/wild/'], [`/Archetypes/${fixture.top.slug.toUpperCase()}/`, `/archetypes/${fixture.top.slug}/`]]) {
	const answer = await context.request.get(base + from, { maxRedirects: 0 });
	check(answer.status() === 301 && new URL(answer.headers().location, base).pathname === new URL(to, base).pathname, `${from} moves to ${to}`);
}
// Sitemap follows the site's visibility setting.
const sitemap = await context.request.get(`${base}/sitemap-archetypes.xml`, { maxRedirects: 0 });
if (fixture.public) {
	const xml = await sitemap.text();
	check(sitemap.status() === 200 && xml.includes('/archetypes/wild/') && xml.includes(`/archetypes/${fixture.top.slug}/`), 'Sitemap lists lists and indexable details');
} else {
	check(sitemap.status() === 404, 'No sitemap while the site is hidden from search engines');
}

check(report.errors.length === 0, 'No page errors: ' + report.errors.join(' | '));
await browser.close();
writeFileSync(`${out}/report.json`, JSON.stringify(report, null, 2));
console.log(`archetypes browser: ${report.checks.length} checks PASS`);
