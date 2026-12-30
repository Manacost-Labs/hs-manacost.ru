// Archetype statistics in a real browser: routes, SEO head, format and slice switches, class filter, sorting,
// dark theme, reduced motion, no scripts, 404s and legacy redirects. The other parts of the suite are the
// scripts next to this one that ops/integration/archetypes.sh starts.
import { reaches } from '../support/interaction.mjs';
import { chooseWithKeyboard } from '../support/mode-contrast.mjs';
import { writeFileSync } from 'node:fs';
import { afterSwap, base, browser, check, context, finish, fixture, head, out, page, rows, shots, swapsOf } from './suite.mjs';

const sourceNames = /hearthpulse|hsguru|hsreplay|firestone|d0nkey|vicious\s*syndicate/i;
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

// Raw HTML of the three audited pages, as the server sends it.
for (const [name, path] of [['standard', '/archetypes/'], ['wild', '/archetypes/wild/'], ['detail', `/archetypes/${fixture.top.slug}/`]]) {
	const answer = await context.request.get(base + path, { maxRedirects: 0 });
	check(answer.status() === 200, `${path} answers 200`);
	const html = await answer.text();
	writeFileSync(`${out}/html/${name}.html`, html);
	if (name === 'detail') {
		check(html.includes('hs-view-deckview hs-arch-builds') && html.includes('data-view="deckview" aria-pressed="true"'),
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
const firstName = rows(page).first().getByRole('link', { name: "К'Тун Друид", exact: true });
check((await firstName.getAttribute('href'))?.endsWith('/archetypes/' + fixture.top.slug + '/'), 'Morph name links to the most played archetype');
check(await page.locator('#hs-archetypes .hs-arch-table').first().evaluate(table =>
	getComputedStyle(table.querySelector('thead th')).backgroundColor === 'rgb(18, 56, 78)' &&
	Number(getComputedStyle(table.querySelector('td.hs-arch-table__num')).fontWeight) >= 600), 'Contrasting header and stronger numeric columns');
const popularity = await values(page, 3);
check(popularity.every((value, index) => index === 0 || value <= popularity[index - 1]), 'Sorted by popularity by default');
check(await page.locator('#hs-archetypes .hs-arch-classes a').count() >= 4, 'Class strip');
check(await page.locator('.hs-arch-classes__all').evaluate(el =>
	getComputedStyle(el, '::before').maskImage.includes('svg') && el.closest('a').title === 'Все классы'), 'All classes has a grid icon and an accessible name');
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
check(await reaches(page, () => getComputedStyle(document.querySelector('.hs-arch-head .hs-cat-head__art')).opacity === '1'), 'The new masthead art fades in fully');
await page.goto(page.url());
meta = await head(page);
check(meta.canonical[0].endsWith('/archetypes/wild/') && !meta.robots.includes('noindex'), 'Wild list is its own indexable page');
await page.screenshot({ path: `${shots}/wild-1440.png`, fullPage: true });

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

await finish();
