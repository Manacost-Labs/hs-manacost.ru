// Archetype statistics in a real browser: routes, SEO head, format and slice switches, class filter, sorting,
// detail navigation, deck code copy, keyboard, widths from 320 to 1440 px, dark theme, 404s and legacy redirects.
import { chromium } from 'playwright';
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
const rows = page => page.locator('#hs-archetypes .hs-arch-table[data-hs-arch-sortable] tbody tr');
const values = (page, column) => rows(page).evaluateAll((list, index) => list.map(row => parseFloat(row.children[index].getAttribute('data-value'))), column);

check(fixture.standard >= 10 && fixture.wild >= 5 && fixture.top.slug === 'c-thun-druid', 'The import filled both formats');
check(fixture.runs.at(-1).backlog === false && (fixture.runs[0].updated === 0 || fixture.runs.length > 1), 'Follow-up runs finish the details and card names');

const browser = await chromium.launch({ headless: true });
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
const popularity = await values(page, 3);
check(popularity.every((value, index) => index === 0 || value <= popularity[index - 1]), 'Sorted by popularity by default');
check(await page.locator('#hs-archetypes .hs-arch-classes a').count() >= 4, 'Class strip');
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
await page.locator('#hs-archetypes .hs-arch-switch').getByRole('link', { name: 'Легенда', exact: true }).click();
await page.waitForURL(/rank=legend/);
check((await page.locator('#hs-archetypes .hs-arch-switch__group').first().locator('[aria-current]').textContent()) === 'Легенда' && await rows(page).count() > 0, 'Legend slice');
meta = await head(page);
check(meta.robots.includes('noindex') && meta.canonical[0].endsWith('/archetypes/'), 'Slices are noindex, canonical to the list');
check(!meta.schema.includes('"ItemList"'), 'A filtered list has no top-10 item list in the schema');

// Class filter.
await page.goto(`${base}/archetypes/`);
await page.locator('#hs-archetypes .hs-arch-classes a').filter({ has: page.locator('.hs-arch-classes__name', { hasText: /^Друид$/ }) }).click();
await page.waitForURL(/class=druid/);
const crests = await rows(page).evaluateAll(list => list.map(row => row.querySelector('.hs-arch-crest')?.getAttribute('src') || ''));
check(crests.length > 0 && crests.every(src => src.includes('/druid.')), 'Class filter keeps only Druid archetypes');
check((await page.locator('#hs-archetypes .hs-arch-classes a[aria-current] .hs-arch-classes__name').textContent()) === 'Друид', 'Current class is marked');

// Format switch.
await page.goto(`${base}/archetypes/`);
await page.locator('#hs-archetypes .hs-arch-formats').getByRole('link', { name: 'Вольный', exact: true }).click();
await page.waitForURL(`${base}/archetypes/wild/`);
check(await rows(page).count() === fixture.wild && (await page.locator('h1').textContent()).includes('Вольного'), 'Wild list');
meta = await head(page);
check(meta.canonical[0].endsWith('/archetypes/wild/') && !meta.robots.includes('noindex'), 'Wild list is its own indexable page');
await page.screenshot({ path: `${shots}/wild-1440.png`, fullPage: true });

// Detail navigation from the list.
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
check(await page.locator(`#hs-archetypes a[href$="${new URL(fixture.term).pathname}"]`).count() >= 1, 'Detail links the deck collection of the archetype');
check(await page.locator(`#hs-archetypes a[href="${fixture.deck}"]`).count() >= 1, 'The site deck with the same code is linked');
// Table of contents jumps to a section.
await page.locator('#hs-archetypes .hs-arch-toc a[href="#hs-arch-matchups"]').click();
check(page.url().endsWith('#hs-arch-matchups'), 'Table of contents jumps to the section');
// Deck code copy.
await page.locator('#hs-archetypes [data-hs-arch-copy]').first().click();
await page.locator('#hs-archetypes .hs-arch-copied', { hasText: 'Код скопирован' }).first().waitFor();
const copied = await page.evaluate(() => navigator.clipboard.readText());
check(copied.startsWith('AAE'), 'Deck code is on the clipboard');
await page.screenshot({ path: `${shots}/detail-1440.png`, fullPage: true });
// Wild detail: no mulligan or matchup data, so those sections are left out entirely.
await page.goto(`${base}/archetypes/wild/${fixture.wildTop}/`);
check(await page.locator('#hs-arch-mulligan, #hs-arch-matchups').count() === 0 && await page.locator('#hs-arch-decks').count() === 1, 'Wild detail leaves out sections without data');

// The deck collection page links back to the statistics.
await page.goto(fixture.term);
check(await page.locator(`.hs-archetype-stats-link a[href$="/archetypes/${fixture.top.slug}/"]`).count() === 1, 'Deck archetype page links to the statistics');

// Widths: list and detail never scroll sideways; the table scrolls inside its frame.
for (const path of ['/archetypes/', `/archetypes/${fixture.top.slug}/`]) {
	await page.goto(base + path);
	for (const width of [320, 390, 768, 1024, 1440]) {
		await page.setViewportSize({ width, height: 900 });
		await page.waitForTimeout(150);
		check(await overflow(page) <= 0, `No horizontal scroll on ${path} at ${width}px`);
		const name = path === '/archetypes/' ? 'list' : 'detail';
		await page.screenshot({ path: `${shots}/${name}-${width}.png` });
	}
}
await page.setViewportSize({ width: 390, height: 900 });
await page.goto(`${base}/archetypes/`);
const taps = await page.locator('#hs-archetypes .hs-arch-classes a').evaluateAll(items => items.map(item => item.getBoundingClientRect().height));
check(taps.every(height => height >= 44), 'Class tiles are large enough to tap');
// Phone class strip: compact, whole words, no share line; rank and period options wrap instead of scrolling.
for (const width of [320, 390]) {
	await page.setViewportSize({ width, height: 900 });
	await page.waitForTimeout(150);
	const strip = await page.locator('#hs-archetypes .hs-arch-classes ul').evaluate(list => list.getBoundingClientRect().height);
	check(strip <= (width < 360 ? 340 : 290), `Class strip is compact at ${width}px: ${Math.round(strip)}px`);
	const cut = await page.locator('#hs-archetypes .hs-arch-classes__name').evaluateAll(names => names.filter(name => {
		name.style.overflowWrap = 'normal';
		const over = name.scrollWidth > name.clientWidth + 1;
		name.style.overflowWrap = '';
		return over;
	}).map(name => name.textContent));
	check(cut.length === 0, `Class names fit without breaking a word at ${width}px: ${cut.join(', ')}`);
	check(await page.locator('#hs-archetypes .hs-arch-classes__share').evaluateAll(items => items.every(item => getComputedStyle(item).display === 'none')), `No share line on phones at ${width}px`);
	const hidden = await page.locator('#hs-archetypes .hs-arch-switch ul').evaluateAll(lists => lists.filter(list => list.scrollWidth > list.clientWidth + 1 || [...list.querySelectorAll('li')].some(item => item.getBoundingClientRect().right > document.documentElement.clientWidth)).length);
	check(hidden === 0, `Every rank and period option is in view at ${width}px`);
}
await page.setViewportSize({ width: 390, height: 900 });
const sticky = await rows(page).first().locator('th').evaluate(cell => getComputedStyle(cell).position);
check(sticky === 'sticky', 'Archetype names stay in view while the table scrolls');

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
await dark.close();

// Reduced motion keeps the page usable.
const calm = await browser.newContext({ viewport: { width: 1024, height: 900 }, reducedMotion: 'reduce' });
const still = await calm.newPage();
await still.goto(`${base}/archetypes/`);
check(await rows(still).count() === fixture.standard, 'Reduced motion page renders');
await calm.close();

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
