// Arena class tier list in a real browser: route, SEO tags, tiers, charts, trend switches and day readout,
// table sorting, keyboard, dark theme and widths.
import { unevenRows } from '../support/even-rows.mjs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { headValue } from '../support/page-head.mjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/arena-class-tiers/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const path = '/arena/class-tier-list/';
const shots = '.artifacts/arena-class-tiers/screenshots';
mkdirSync(shots, { recursive: true });
const report = { errors: [], checks: [], notes: [], external: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
const overflow = page => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

check(fixture.stats.classes === 11 && fixture.stats.days === 3 && fixture.stats.changed === true && fixture.stats.error === '', 'Hourly job stored eleven classes and the third day through the real client');
check(JSON.stringify(fixture.requests) === JSON.stringify(['https://api.kolodahearthstone.com/v1/arena/classes?limit=20&source_id=hsreplay_arena']), 'One request, to the classes');
check(fixture.classes[0] === 'deathknight' && fixture.classes.at(-1) === 'demonhunter', 'Best win rate first');
check(JSON.stringify(fixture.patches) === JSON.stringify(['37.2.2', '37.0.2']), 'Patches from the site articles: ' + fixture.patches.join(','));

const browser = await launchFixtureBrowser({ headless: true });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
// Nothing on the page may leave the site.
await context.route(url => !url.href.startsWith(base) && !url.href.startsWith('data:'), route => { report.external.push(route.request().url()); return route.abort(); });
const page = await context.newPage();
page.on('pageerror', e => report.errors.push(e.message));

const response = await page.goto(`${base}${path}`);
check(response.status() === 200, 'Page answers 200');
check((await page.title()).startsWith('Тир-лист классов Арены Hearthstone'), 'Page title');
check(await page.locator('h1').count() === 1 && (await page.locator('h1').textContent()).trim() === 'Тир-лист классов Арены', 'One page heading');
const bodyClass = await page.locator('body').getAttribute('class');
check(!bodyClass.includes('error404') && bodyClass.includes('hs-arena-class-tiers-page'), 'Body class of the page, not a 404');
const robots = await headValue(page, 'meta[name="robots"]');
check(!String(robots).includes('noindex'), 'Page with classes is indexable');
const canonical = await headValue(page, 'link[rel="canonical"]', 'href');
if (canonical) {
	check(canonical === `${base}${path}`, 'Canonical is the page itself: ' + canonical);
} else {
	report.notes.push('No canonical printer in the integration stack');
}

// Band and tiers.
const band = page.locator('.hs-cat-head');
check(await band.locator('[aria-current="page"]').textContent() === 'Тир-лист классов', 'Crumbs in the band');
check(await band.locator('.hs-cat-head__art').evaluate(img => img.complete && img.naturalWidth >= 700), 'The Arena art of the category pages loads');
const stats = await band.locator('.hs-cat-head__stats').textContent();
check(stats.includes('забегов за сутки') && stats.includes('патч 37.2.2 от 10 декабря'), 'Runs and the latest patch in the band: ' + stats);
check(await page.locator('.hs-act-tier').count() === 5 && await page.locator('.hs-act-class').count() === 11, 'Five tiers, eleven classes');
check(await page.locator('.hs-act-tier--s .hs-act-class').evaluateAll(cards => cards.map(card => card.dataset.class).join(',')) === 'deathknight,hunter', 'S tier: Death Knight and Hunter');
const letters = await page.locator('.hs-act-tier__label img.hs-act-letter').evaluateAll(imgs => imgs.map(img => img.complete && img.naturalWidth === 80));
check(letters.length === 5 && letters.every(Boolean), 'Tier emblems load');
const art = await page.locator('.hs-act-class__art').first().evaluate(img => img.complete && img.naturalWidth === 480);
check(art, 'Class art of the category pages loads');

// A tier of any size fills its width, and the names, win rates and figures of a row are level.
const levels = await context.newPage();
await levels.goto(`${base}${path}`);
const parts = { name: '.hs-act-class__name', winrate: '.hs-act-class__wr b', figures: '.hs-act-class__figs dd', runs: '.hs-act-class__figs div:last-child dd', line: '.hs-act-spark' };
await levels.evaluate(() => {
	const lists = [...document.querySelectorAll('.hs-act-tier__classes')];
	lists[0].append(...lists.slice(1).flatMap(list => [...list.children]));
	window.classCards = [...lists[0].children];
});
for (const width of [320, 390, 768, 1024, 1440]) {
	await levels.setViewportSize({ width, height: 900 });
	for (let count = 1; count <= 11; count++) {
		const rows = await levels.evaluate(count => {
			const list = document.querySelector('.hs-act-tier__classes');
			list.replaceChildren(...window.classCards.slice(-count));
			const right = list.getBoundingClientRect().right - Number.parseFloat(getComputedStyle(list).paddingRight);
			const rows = new Map();
			for (const card of list.children) {
				const box = card.getBoundingClientRect();
				rows.set(Math.round(box.top), [...rows.get(Math.round(box.top)) ?? [], box]);
			}
			return [...rows.values()].map(row => ({ size: row.length, gap: right - row.at(-1).right }));
		}, count);
		check(rows.every(row => Math.abs(row.gap) < 1.5), `${count} classes leave no empty place at ${width}px: ${JSON.stringify(rows)}`);
		check(width < 1024 || count === 1 || rows.every(row => row.size > 1), `No class stands alone among ${count} on a wide screen (${width}px): ${rows.map(row => row.size)}`);
		const level = await unevenRows(levels, '.hs-act-tier:first-child .hs-act-class', parts);
		check(level.uneven.length === 0, `Rows of ${count} classes are level at ${width}px: ${level.uneven.slice(0, 3).join('; ')}`);
	}
	check(await levels.locator('.hs-act-class__name').evaluateAll(names => names.every(name => { const text = document.createRange(); text.selectNodeContents(name); return text.getBoundingClientRect().right <= name.closest('.hs-act-class').getBoundingClientRect().right - 4; })), `Every name fits its card at ${width}px`);
	check(await overflow(levels) <= 0, `Tiers fit at ${width}px`);
}
await levels.close();
check(await page.locator('.hs-act-spark').count() === 11 && await page.locator('.hs-act-delta').count() >= 11, 'Every card has its line and its change since the day before');
await page.locator('#hs-act-tiers').screenshot({ path: `${shots}/tiers-1440.png` });

// Charts.
check(await page.locator('.hs-act-bars--winrate .hs-act-bar').count() === 11, 'Win rate chart lists every class');
const up = await page.locator('.hs-act-bar[data-class="deathknight"] .hs-act-bar__fill').first().evaluate(el => { const box = el.getBoundingClientRect(); const track = el.parentElement.getBoundingClientRect(); return { left: box.left - track.left, mid: track.width / 2, image: getComputedStyle(el).backgroundImage }; });
check(Math.abs(up.left - up.mid) < 1.5 && up.image.startsWith('linear-gradient'), 'A strong class grows right from the 50% line, painted as an image');
check(await page.locator('.hs-act-bars--seven .hs-act-bar').first().getAttribute('data-class') === 'hunter', '7+ chart: Hunter first');
check(await page.locator('.hs-act-bars--pick .hs-act-bar').first().getAttribute('data-class') === 'deathknight', 'Pick chart: Death Knight first');
check(await page.locator('.hs-act-dot').count() === 11, 'Strength/popularity plot has every class');
await page.locator('.hs-act-dot').first().focus();
check(await page.locator('.hs-act-dot').first().locator('.hs-act-dot__tip').isVisible(), 'A plot point shows its figures on focus');
await page.locator('#hs-act-charts').screenshot({ path: `${shots}/charts-1440.png` });

// Rise and fall, at the bottom.
const order3 = await page.evaluate(() => ['hs-act-charts', 'hs-act-table', 'hs-act-trend'].map(id => document.getElementById(id).getBoundingClientRect().top));
check(order3[0] < order3[1] && order3[1] < order3[2], 'Rise and fall section below the table');
check(await page.locator('.hs-act-bars--change-winrate .hs-act-bar').count() === 11 && await page.locator('.hs-act-bars--change-pick .hs-act-bar').count() === 11, 'Win rate and popularity change of every class');
const firstValue = await page.locator('.hs-act-bars--change-winrate .hs-act-bar__value').first().textContent();
check(/^(\+|\u2212)?\d+,\d п\.п\.$/.test(firstValue), 'Change in percentage points: ' + firstValue);
check(await page.locator('.hs-act-patch').first().textContent() === 'Патч 37.2.2', 'Patch inside the shown days is marked');
await page.locator('#hs-act-trend').screenshot({ path: `${shots}/moves-1440.png` });

// Trend.
const trend = page.locator('.hs-act-trend');
check(await trend.locator('.hs-act-plot--trend:not([hidden])').getAttribute('data-metric') === 'winrate', 'Win rate trend shown first');
check(await trend.locator('.hs-act-line.is-active').first().getAttribute('data-class') === 'deathknight', 'Best class highlighted first');
await trend.locator('.hs-act-pick[data-class="mage"]').click();
check(await trend.locator('.hs-act-plot--trend:not([hidden]) .hs-act-line.is-active').getAttribute('data-class') === 'mage' && (await trend.locator('[data-active-name]').textContent()) === 'Маг', 'Another class highlighted');
await trend.locator('.hs-act-switch button[data-metric="pick"]').click();
check(await trend.locator('.hs-act-plot--trend:not([hidden])').getAttribute('data-metric') === 'pick' && await trend.locator('.hs-act-switch button[data-metric="pick"]').getAttribute('aria-pressed') === 'true', 'Metric switched');
const plot = await trend.locator('.hs-act-plot--trend:not([hidden])').boundingBox();
await page.mouse.move(plot.x + plot.width - 2, plot.y + plot.height / 2);
const tip = trend.locator('.hs-act-tip');
await tip.waitFor({ state: 'visible' });
const tipText = await tip.textContent();
check(tipText.startsWith('11 декабря') && tipText.includes('83,3%') && tipText.includes('Рыцарь смерти'), 'Day readout lists the classes of the day: ' + tipText.slice(0, 60));
await page.mouse.move(5, 5);
await trend.locator('.hs-act-trend__box').focus();
await page.keyboard.press('ArrowLeft');
check((await tip.textContent()).startsWith('10 декабря'), 'Arrow keys move the readout through the days');
check(await page.evaluate(() => getComputedStyle(document.activeElement).outlineStyle) === 'solid', 'Visible focus on the chart');
await page.keyboard.press('Escape');
check(!(await tip.isVisible()), 'Escape hides the readout');
await page.locator('#hs-act-trend').screenshot({ path: `${shots}/trend-1440.png` });

// Touch: a tap picks the day under the finger, not always the last one.
const phone = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });
await phone.route(url => !url.href.startsWith(base) && !url.href.startsWith('data:'), route => { report.external.push(route.request().url()); return route.abort(); });
const touch = await phone.newPage();
touch.on('pageerror', e => report.errors.push(e.message));
await touch.goto(`${base}${path}`);
const touchPlot = await touch.locator('.hs-act-plot--trend:not([hidden])').boundingBox();
await touch.locator('.hs-act-plot--trend:not([hidden])').scrollIntoViewIfNeeded();
const touchBox = await touch.locator('.hs-act-plot--trend:not([hidden])').boundingBox();
await touch.touchscreen.tap(touchBox.x + 2, touchBox.y + touchBox.height / 2);
await touch.locator('.hs-act-tip').waitFor({ state: 'visible' });
check(touchPlot && (await touch.locator('.hs-act-tip').textContent()).startsWith('9 декабря'), 'A tap on the left edge shows the first day');
await touch.locator('h1').tap();
check(!(await touch.locator('.hs-act-tip').isVisible()), 'A tap elsewhere hides the readout');
// A scroll swipe that starts on the chart: the browser cancels the pointer, the readout must not stay.
// The h1 tap scrolled the page up: bring the chart back, or the swipe would start off screen.
await touch.locator('.hs-act-plot--trend:not([hidden])').scrollIntoViewIfNeeded();
const cdp = await phone.newCDPSession(touch);
const swipeBox = await touch.locator('.hs-act-plot--trend:not([hidden])').boundingBox();
const sx = swipeBox.x + swipeBox.width * 0.3;
const sy = swipeBox.y + swipeBox.height * 0.8;
await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: sx, y: sy }] });
check(await touch.locator('.hs-act-tip').isVisible(), 'The swipe starts on the chart (the readout appears)');
for (let i = 1; i <= 10; i++) {
	await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: sx, y: sy - i * 25 }] });
}
await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
await touch.waitForTimeout(300);
check(!(await touch.locator('.hs-act-tip').isVisible()), 'A scroll swipe from the chart leaves no readout behind');
// After a tap the chart has focus: a later swipe from its left edge must not move the readout to the first day.
await touch.locator('.hs-act-plot--trend:not([hidden])').scrollIntoViewIfNeeded();
const tapBox = await touch.locator('.hs-act-plot--trend:not([hidden])').boundingBox();
await touch.touchscreen.tap(tapBox.x + tapBox.width - 2, tapBox.y + tapBox.height / 2);
check((await touch.locator('.hs-act-tip').textContent()).startsWith('11 декабря'), 'A tap on the right edge shows the last day');
await touch.locator('.hs-act-plot--trend:not([hidden])').scrollIntoViewIfNeeded();
const edgeBox = await touch.locator('.hs-act-plot--trend:not([hidden])').boundingBox();
await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: edgeBox.x + 3, y: edgeBox.y + edgeBox.height * 0.8 }] });
for (let i = 1; i <= 10; i++) {
	await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: edgeBox.x + 3, y: edgeBox.y + edgeBox.height * 0.8 - i * 25 }] });
}
await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
await touch.waitForTimeout(300);
check((await touch.locator('.hs-act-tip').textContent()).startsWith('11 декабря'), 'A swipe after a tap keeps the tapped day');
await phone.close();

// Table.
const order = () => page.locator('.hs-act-table[data-sortable] tbody tr').evaluateAll(rows => rows.map(row => row.dataset.class));
check((await order())[0] === 'deathknight', 'Table sorted by win rate');
await page.locator('th[data-sort="seven"] button').click();
check((await order())[0] === 'hunter' && await page.locator('th[data-sort="seven"]').getAttribute('aria-sort') === 'descending', 'Sorted by 7+ share');
await page.locator('th[data-sort="seven"] button').click();
check((await order())[0] === 'druid' && await page.locator('th[data-sort="seven"]').getAttribute('aria-sort') === 'ascending', 'Sort order flips');

// Dark theme keeps its own fills.
await page.evaluate(() => { try { localStorage.setItem('hs-color-scheme', 'dark'); } catch { /* private mode */ } });
await page.reload();
const dark = await page.evaluate(() => ({
	theme: document.documentElement.dataset.hsTheme || '',
	repainted: document.querySelectorAll('#hs-arena-class-tiers [data-hs-light-style]').length,
	card: getComputedStyle(document.querySelector('.hs-act-class')).backgroundColor,
}));
check(dark.theme === 'dark', 'Dark theme applied from the saved choice');
check(!/rgb\(2[3-5]\d, 2[3-5]\d, 2[3-5]\d\)/.test(dark.card), 'Dark theme keeps the cards dark: ' + dark.card);
report.notes.push(`Dark theme repainted ${dark.repainted} nodes inside the page`);
await page.locator('#hs-arena-class-tiers').screenshot({ path: `${shots}/page-dark-1440.png` });
await page.evaluate(() => { try { localStorage.removeItem('hs-color-scheme'); } catch { /* private mode */ } });
await page.reload();

// Widths.
for (const width of [320, 390, 768, 1024, 1440]) {
	await page.setViewportSize({ width, height: 900 });
	check(await overflow(page) <= 0, `No horizontal scroll at ${width}px`);
	check(await page.locator('.hs-act-scatter').evaluate(figure => {
		const plot = figure.querySelector('.hs-act-plot--scatter').getBoundingClientRect();
		return [...figure.querySelectorAll('.hs-act-corner')].every(label => {
			const box = label.getBoundingClientRect();
			return box.width && (box.bottom <= plot.top - 14 || box.top >= plot.bottom + 14);
		});
	}), `Quadrant labels clear of points at the plot edges at ${width}px`);
	check(await page.locator('.hs-act-patch:visible').first().evaluate(mark => {
		const next = mark.cloneNode(true);
		next.style.left = '53%';
		next.textContent = 'Патч 37.2.1';
		mark.after(next);
		const a = mark.getBoundingClientRect();
		const b = next.getBoundingClientRect();
		next.remove();
		return a.bottom <= b.top || a.top >= b.bottom || a.right <= b.left || a.left >= b.right;
	}), `Neighboring patch dates stay readable at ${width}px`);
	await page.screenshot({ path: `${shots}/page-${width}.png`, fullPage: false });
}

// Redirects and other routes stay as they were.
const redirect = await context.request.get(`${base}/arena/class-tier-list`, { maxRedirects: 0 });
check(redirect.status() === 301 && new URL(redirect.headers().location, base).pathname === path, 'Path without the slash redirects');
const injected = await page.goto(`${base}/?hs_arena_class_tiers=1`);
check(injected.status() === 200 && await page.locator('#hs-arena-class-tiers').count() === 0, 'A query parameter cannot open the page elsewhere');
await page.goto(`${base}${path}page/2/`);
check(await page.locator('#hs-arena-class-tiers').count() === 0, 'Deeper paths are not the page');

const hub = page.locator('#mc-arena');
const cardArt = route => route.fulfill({
	contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="256" height="388"></svg>',
});
await page.route('https://art.hearthstonejson.com/**', cardArt);
await page.route('https://api.hs-manacost.ru/v1/renders/**', cardArt);
const unavailable = '**/renders/BE_013/normal_256.webp*';
await page.route(unavailable, route => route.abort());
const failedThumbnail = page.waitForRequest(unavailable);
const hubResponse = await page.goto(`${base}/arena/`);
const hubHead = page.locator('.hs-cat-head');
check(hubResponse.status() === 200 && await page.getByRole('heading', { level: 1, name: 'Арена Hearthstone' }).count() === 1, 'Arena hub');
check(await hubHead.getByRole('heading', { level: 1, name: 'Арена Hearthstone' }).isVisible()
	&& await hubHead.locator('nav [aria-current="page"]').innerText() === 'Арена'
	&& await hubHead.locator('img').evaluate(img => img.naturalWidth > 0), 'Arena heading, breadcrumbs and loaded artwork');
check(await hub.locator('[data-rank]').count() === 11 && await hub.getByText("Г'уун", { exact: true }).isVisible(), 'Top class and its legendary group');
const legend = hub.locator('[data-group="BE_287"] .ah-cards > a');
check(await legend.evaluate(async link => {
	const img = link.querySelector('img');
	await img.decode();
	return /\/BE_287\/normal_256\.webp\?v=[0-9a-f]{12}/.test(img.currentSrc)
		&& img.alt === "Г'уун" && img.loading === 'lazy' && /\/BE_287\/normal_512\.webp\?v=[0-9a-f]{12}/.test(link.href);
}), 'The versioned WebP keeps the Russian name and full-size card link');
await failedThumbnail;
const recovered = hub.locator('[data-group="BE_013"] .ah-cards > a img[src$="/256x/BE_013.png"]');
await recovered.evaluate(img => img.decode());
check(await recovered.isVisible(), 'The original Russian thumbnail replaces an unavailable WebP');
const decks = hub.locator('[data-deck]');
check(await decks.count() === 3 && (await decks.first().innerText()).includes('Игрок 1 <проба>'), 'Three newest decks for the selected class with escaped names');
check((await decks.first().getAttribute('href')).endsWith('/deck1.jpg'), 'Full deck image');
// Serve a sheet at the original resolution without contacting the external host.
await page.route('https://api.kolodahs.ru/output/**', route => route.fulfill({
	contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="3200" height="2000"></svg>',
}));
check(await hub.locator('.ah-advice').isVisible() && !await hub.getByText('Как читать статистику Арены').count() && !await hub.locator('a[href="#arena-help"]').count(), 'Class advice without the reading guide');
// A deck opens only its original sheet, in the site's image viewer.
await decks.first().click();
const viewer = page.locator('dialog.hs-lightbox[open]');
await viewer.waitFor({ timeout: 5000 });
check(await viewer.locator('img[src$="/deck1.jpg"]').count() === 1 && !await hub.locator('dialog[open]').count(), 'Deck opens its original sheet alone');
await page.keyboard.press('Escape');
await viewer.waitFor({ state: 'hidden', timeout: 5000 });
const picks = hub.locator('.ah-title [data-pick]');
check(await picks.count() === 11 && await picks.first().isVisible() && await picks.locator('img.ah-face').count() === 11, 'Class portraits next to the title');
check(await hub.locator('.ah-title').getByRole('button', { name: 'Сравнить классы' }).isVisible(), 'Comparison next to the title');
check(await hub.locator('.ah-groups .ah-bar').getByRole('button', { name: 'Найти карту' }).isVisible(), 'Card search sits in the group section');
check(await hub.locator('[data-group] footer').getByRole('button', { name: /Сравнить/ }).count() > 0, 'Group comparison shares the figures row');
check(await hub.locator('[data-stat] td').evaluateAll(cells => cells.every(cell =>
	!/^[+−]/.test(cell.textContent) || cell.className === (cell.textContent.startsWith('+') ? 'ah-up' : 'ah-down'))), 'Daily change is coloured by direction');
// Section links lead to their pages; nothing on the overview intercepts them.
const groupsLink = hub.locator('.ah-groups .ah-bar').getByRole('link', { name: 'Все группы' });
const decksLink = hub.locator('.ah-runs .ah-bar').getByRole('link', { name: 'Все колоды' });
check((await groupsLink.getAttribute('href')).endsWith('/#class=death-knight') && /\/arena-decks\/\?arena_class=/.test(await decksLink.getAttribute('href')), 'Section links name their pages');
await Promise.all([page.waitForURL(url => url.pathname !== '/arena/', { timeout: 5000 }), groupsLink.click()]);
check(!page.url().endsWith('/arena/') && await page.locator('#mc-arena .ah-browser[open]').count() === 0, 'All groups navigates to the legendary page');
await page.goBack();
await hub.locator('[data-current]').waitFor({ timeout: 5000 });
const hoverCard = hub.locator('.hs-alg-tile').first();
await hoverCard.hover();
await hub.locator('.ah-peek').waitFor({timeout:5000});
check(/\/RLK_066\/normal_256\.webp\?v=[0-9a-f]{12}/.test(await hub.locator('.ah-peek').getAttribute('src')), 'Hover shows the actual Russian card');
await page.keyboard.press('Escape');
check(!await hub.locator('.ah-peek').isVisible(), 'Escape hides preview');
await page.keyboard.press('/');
const groupList = hub.locator('.ah-browser[open]').first();
await groupList.getByRole('searchbox').fill('кровь вампира');
await groupList.getByLabel('Класс группы').selectOption('deathknight');
await groupList.getByLabel('Сортировка групп').selectOption('0');
check(await groupList.locator('.ah-matches .ah-row').first().locator('.ah-stat').count() === 2 && await groupList.locator('.ah-matches .ah-row img.ah-face').count() > 0, 'Search rows show the legendary art and its figures');
await groupList.screenshot({ path: `${shots}/hub-search-1440.png` });
await groupList.locator('.ah-matches button').first().click();
const details = hub.locator('.ah-browser[open]').last();
check((await details.innerText()).includes('похищает 6 ед.') && await details.locator('.hs-alg-tile').count() === 3, 'Full group with card text and tiles');
await page.keyboard.press('Escape');
check(await groupList.getByRole('searchbox').inputValue() === 'кровь вампира', 'Search preserved after details');
await page.keyboard.press('Escape');
check(await hub.locator('[data-stat]').count() === 11, 'Class change table');
check(await hub.getByText('Обзор Арены publish').count() === 1 && await hub.getByText('Обзор Арены draft').count() === 0, 'Only published guides');
const compare = hub.getByRole('button', { name: 'Сравнить классы' });
await compare.press('Enter');
const dialog = hub.getByRole('dialog');
for (const name of ['Маг', 'Охотник', 'Воин']) await dialog.getByRole('checkbox', { name, exact: true }).check();
check(await dialog.getByRole('checkbox', { name: 'Шаман' }).isDisabled(), 'Comparison limit');
check(await dialog.locator('.ah-options label img.ah-face').count() === 11 && await dialog.locator('.ah-results .ah-stat').count() === 6, 'Class tiles and result rows with portraits and figures');
await dialog.screenshot({ path: `${shots}/hub-compare-1440.png` });
check(await dialog.getByRole('link').count() === 3 && (await dialog.getByRole('link').first().innerText()).includes('Охотник'), 'Results ordered by win rate');
await dialog.getByRole('button', {name: 'Сбросить'}).click();
check(await dialog.locator(':checked').count() === 0 && await dialog.locator(':disabled').count() === 0, 'Comparison reset');
await page.keyboard.press('Escape');
check(await compare.evaluate(el => el === document.activeElement), 'Comparison returns keyboard focus');
const panel = hub.locator('.hs-alg-group__panel').first();
check(await panel.getByRole('list', { name: 'Карты в группе' }).count() === 1, 'Shared legendary group panel');
const costs = await panel.locator('.hs-alg-tile__cost').evaluateAll(nodes => nodes.map(node =>
	[node.textContent, getComputedStyle(node).backgroundColor, node.offsetWidth].join('/')
));
// The shared deck-list tile (hs-card-tile): rare #215e9a, epic #7144a0, a 32 px cost box.
check(costs.join('|') === '2/rgb(33, 94, 154)/32|2/rgb(33, 94, 154)/32|4/rgb(113, 68, 160)/32', 'Rarity and mana match the legendary group tiles: ' + costs.join('|'));
check((await panel.locator('.hs-alg-tile__name').allTextContents()).join('|') === 'Гематург|Кровь вампира|Кровавое отродье', 'Included cards in cost order');
// Use the shared framed strips with the library crop as backup.
check(await panel.locator('a[data-hs-lightbox][rel="nofollow"] img.hs-alg-tile__art').evaluateAll(imgs => imgs.filter(img => /\/v1\/tiles\/[A-Za-z0-9_]+\.webp$|\/hs-card-library\/art\/u\//.test(img.src) && !!img.dataset.fallback).length) === 3, 'Card art and full renders are linked');
await hub.getByRole('link', { name: /Охотник на демонов/ }).first().press('Enter');
await hub.getByRole('heading', { name: 'Охотник на демонов' }).waitFor({ timeout: 5000 });
check(await hub.getByRole('heading', { name: 'Охотник на демонов' }).isVisible(), 'Keyboard changes class');
check((await hub.getByRole('link', { name: 'Все группы' }).getAttribute('href')).endsWith('#class=demon-hunter'), 'Legendary slug');
check((await hub.locator('.ah-runs .ah-bar a').getAttribute('href')).endsWith('?arena_class=demonhunter'), 'Deck slug');
check(await hub.locator('.ah-runs').getByText('Свежих колод этого класса пока нет.').isVisible(), 'Empty deck selection explains itself');
check(await decks.count() === 0, 'No decks from other classes in an empty selection');
check(!await hub.locator('.ah-groups').getByText("Г'уун", { exact: true }).count(), 'Other class groups removed');
await page.goBack();
await hub.locator('.ah-groups').getByText("Г'уун", { exact: true }).waitFor({ timeout: 5000 });
check(await hub.locator('.ah-groups').getByText("Г'уун", { exact: true }).isVisible(), 'Back restores the previous groups');
await hub.getByLabel('Сортировка классов').selectOption('seven');
check(await hub.locator('[data-rank]').first().getAttribute('data-rank') === 'hunter', 'Ranks sorted by seven wins');
await hub.getByRole('link', { name: 'Все классы', exact: true }).click();
await hub.getByRole('heading', { name: 'Все классы' }).waitFor({ timeout: 5000 });
check(await decks.count() === 3 && (await decks.first().innerText()).includes('Игрок 0'), 'All classes include the most recent deck');
check(await hub.locator('article').count() === 4, 'Four groups across all classes');
for (const width of [320, 390, 600, 768, 960, 1024, 1440]) {
	await page.setViewportSize({ width, height: 900 });
	check(await overflow(page) <= 0, `Hub fits ${width}px`);
	check(await hubHead.evaluate(el => {
		const head = el.getBoundingClientRect();
		const title = el.querySelector('h1').getBoundingClientRect();
		return title.top >= head.top && title.bottom <= head.bottom && head.bottom <= document.querySelector('#mc-arena').getBoundingClientRect().top;
	}), `Hub heading stays inside the banner and above the controls at ${width}px`);
	await hub.screenshot({ path: `${shots}/hub-${width}.png` });
}

// Draft choices are local to the class, even when starting from the combined overview.
const draft = hub.locator('.ah-draft');
const draftButton = name => hub.getByRole('button', { name, exact: true });
const search = dialog.getByRole('searchbox');
await draftButton('Мой драфт').press('Enter');
await dialog.getByRole('button', { name: 'Рыцарь смерти' }).click();
await draftButton('Добавить группу').press('Enter');
check(await dialog.locator('.ah-row .ah-stat').count() > 0, 'Draft choices show the class figures of each group');
await dialog.screenshot({ path: `${shots}/hub-add-group-1440.png` });
await search.fill('несуществующая карта');
check(await dialog.getByText('Ничего не найдено').isVisible(), 'Empty draft search');
await search.fill('КРОВЬ вампира');
await dialog.getByRole('button', { name: /Г.уун/ }).press('Enter');
check((await draft.locator('.hs-alg-tile__cost').allTextContents()).join() === '2,2,4', 'Draft reuses the group tiles');
await draftButton('Добавить группу').click();
check(!await dialog.getByRole('button', { name: /Г.уун/ }).count(), 'No duplicate picks');
await search.fill('ктун');
await dialog.getByRole('button', { name: /Око Империи/ }).click();
check((await draft.innerText()).includes('5,0 п. п.') && !await draftButton('Добавить группу').count(), 'Class-specific gap and exhausted choices');
await draftButton('К обзору').click();
await hub.locator('[data-rank="paladin"]').click();
await hub.getByRole('heading', { name: 'Паладин', exact: true }).waitFor();
check(await hub.locator('.ah-title [data-pick="paladin"][aria-current]').count() === 1, 'Title portrait marks the selected class');
await hub.locator('.ah-title [data-pick="mage"]').click();
await hub.getByRole('heading', { name: 'Маг', exact: true }).waitFor({ timeout: 5000 });
check(await hub.locator('[data-rank="mage"][aria-current]').count() === 1, 'Title portrait switches the class');
await hub.locator('.ah-title [data-pick="paladin"]').click();
await hub.getByRole('heading', { name: 'Паладин', exact: true }).waitFor({ timeout: 5000 });
const anchored = await context.newPage();
await anchored.goto(page.url().replace(/#.*$/, '') + '#not-a-class');
await anchored.locator('#mc-arena [data-rank][aria-current]').first().waitFor({ timeout: 5000 });
check(await anchored.locator('#mc-arena .ah-controls select').inputValue() === await anchored.locator('#mc-arena [data-rank][aria-current]').getAttribute('data-rank'), 'Opening at a fragment that is not a class keeps the picker on the shown class');
await anchored.close();
await hub.locator('[data-group]').first().getByRole('button', {name: /Сравнить/}).click();
check(await draft.locator('article').count() === 1, 'Independent draft from overview');
await draftButton('Добавить группу').click();
await dialog.getByRole('button', {name: /Финли/}).click();
await draft.getByRole('button', {name: /Заменить/}).first().click();
await dialog.getByRole('button', {name: /Око Империи/}).click();
check(!await draft.getByRole('heading', {name: 'Радж'}).count(), 'Replace a pick in place');
await draftButton('Добавить группу').click();
await dialog.getByRole('button', {name: /Радж/}).click();
check(await draft.locator('article').count() === 3 && !await draftButton('Добавить группу').count(), 'Three choices');
for (const width of [320, 390, 600, 768, 960, 1024, 1440]) {
	await page.setViewportSize({ width, height: 900 });
	check(await overflow(page) <= 0, 'Draft fits ' + width);
}
await draft.getByRole('button', {name: /Убрать.*Финли/}).click();
check(await draft.locator('article').count() === 2, 'Remove one choice');
await draftButton('Сбросить').click();
check(!await draft.locator('article').count(), 'Clear draft');
await hub.locator('[data-rank="deathknight"]').click();
await draftButton('Мой драфт').click();
check(await draft.locator('article').count() === 2, 'Class change preserved previous choices');
await draftButton('К обзору').click();

await hub.locator('[data-rank="warrior"]').click();
await hub.getByRole('heading', { name: 'Воин', exact: true }).waitFor();
// An annotated run from the local collection shows its mana curve and still opens only its sheet.
const annotated = hub.locator('[data-deck="warrior"]');
check(await annotated.count() === 1 && (await annotated.locator('.ah-mini').innerText()).replace(/\s+/g, ' ').trim() === '0 1 2 3 4 5 6 7+', 'Annotated run shows a labelled mana curve');
await annotated.click();
await viewer.waitFor({ timeout: 5000 });
check(await viewer.locator('img[src$="/c65e5be83d4e969125debc7834582a5a.jpg"]').count() === 1, 'Annotated run opens its sheet');
await page.keyboard.press('Escape');
await viewer.waitFor({ state: 'hidden', timeout: 5000 });
check(!await hub.getByRole('heading', {name: /Оплот/}).count(), 'Overview excludes fifth group');
await draftButton('Мой драфт').click();
for (const name of [/Радж/, /Око Империи/]) {
	await draftButton('Добавить группу').click();
	await dialog.getByRole('button', { name }).click();
}
check((await draft.innerText()).includes('одинаковая доля побед'), 'Tied leaders');
await draftButton('Добавить группу').click();
await dialog.getByRole('button', {name: /Оплот/}).click();
check((await draft.innerText()).includes('0,0%') && !await draftButton('Добавить группу').count(), 'Fifth group and zero win rate');
await draftButton('К обзору').click();
await hub.getByRole('button', {name: /Сравнить Малыш/}).click();
await dialog.getByRole('button', {name: /Оплот/}).click();
check(await draft.locator('article').count() === 3 && (await draft.innerText()).includes('нет данных о победах'), 'Explicit replacement, missing win rate prevents ranking');

const hubTouch = await browser.newContext({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, hasTouch: true, isMobile: true });
await hubTouch.route(url => !url.href.startsWith(base), route => route.abort());
const hubPhone = await hubTouch.newPage();
// Hold the deferred controls until the visitor can already read the server-rendered profile.
let releaseHub;
const pendingHub = new Promise(resolve => { releaseHub = resolve; });
await hubPhone.route('**/hs-arena-class-tiers/hub.js*', async route => {
	await pendingHub;
	await route.continue();
});
const loadedHub = hubPhone.goto(`${base}/arena/`);
await hubPhone.locator('.ah-profile').waitFor();
const positions = () => hubPhone.locator('#mc-arena').evaluate(async root => {
	await document.fonts.ready;
	const top = root.getBoundingClientRect().top;
	return Array.from(root.querySelectorAll('.ah-profile, .ah-ranking ol, .ah-groups .ah-bar a, .ah-groups .ah-cards'), el => {
		const rect = el.getBoundingClientRect();
		return [rect.left, rect.top - top];
	});
});
const initialPositions = await positions();
check(!await hubPhone.locator('[data-compare]').isVisible(), 'Comparison is unavailable until initialized');
releaseHub();
await loadedHub;
await hubPhone.getByRole('button', { name: 'Найти карту' }).waitFor();
assert.deepEqual(await positions(), initialPositions, 'Class controls and group actions leave the profile, ranks and cards in place');
for (const width of [320, 390]) {
	await hubPhone.setViewportSize({ width, height: 720 });
	await hubPhone.locator('.ah-classes').waitFor();
	check(await hubPhone.locator('.ah-classes a').evaluateAll(links =>
		links.length > 0 && links.every(link => link.offsetWidth >= 44 && link.offsetHeight >= 44)
	), `Class portraits are easy to tap at ${width}px`);
}
await hubPhone.locator('#mc-arena [data-rank="demonhunter"]').tap();
const selected = hubPhone.getByRole('heading', { name: 'Охотник на демонов' });
await selected.waitFor({ timeout: 5000 });
const profileBox = await selected.boundingBox();
check(profileBox.y >= 0 && profileBox.y + profileBox.height < 720, 'Tap in ranking brings class profile into view');
await hubPhone.getByRole('button', { name: 'Сравнить классы' }).tap();
const mobileDialog = hubPhone.getByRole('dialog');
await mobileDialog.getByRole('checkbox', { name: 'Маг', exact: true }).tap();
await mobileDialog.getByRole('link').tap();
await hubPhone.getByRole('heading', { name: 'Маг', exact: true }).waitFor({ timeout: 5000 });
check(!await mobileDialog.isVisible() && await hubPhone.locator('[data-deck]').count() === 1, 'Choosing a comparison result updates the profile and filters out unfinished runs');
await hubPhone.getByRole('button', { name: 'Мой драфт' }).tap();
const addGroup = hubPhone.getByRole('button', { name: 'Добавить группу' });
await addGroup.tap();
await mobileDialog.getByRole('searchbox').fill('ктун');
await hubPhone.keyboard.press('Escape');
check(await addGroup.evaluate(el => el === document.activeElement), 'Draft search returns focus');
const phoneTitle = await hubPhone.locator('#mc-arena .ah-title').evaluate(el => ({ width: el.scrollWidth - el.clientWidth, picks: Array.from(el.querySelectorAll('[data-pick]'), a => a.getBoundingClientRect().width) }));
check(phoneTitle.width <= 0 && phoneTitle.picks.every(width => width >= 24), 'Phone title row fits every class portrait');
await hubPhone.getByRole('button', {name: 'Найти карту'}).tap();
await mobileDialog.getByRole('searchbox').fill('Гуун');
check(await mobileDialog.evaluate(el => el.scrollWidth <= el.clientWidth), 'Card search fits mobile');
await mobileDialog.screenshot({ path: `${shots}/hub-search-390.png` });
await mobileDialog.locator('.ah-matches button').first().tap();
await hubPhone.getByRole('button', {name:'Сравнить в драфте'}).tap();
// The fixture offers this group to two classes. Pick one without losing the group.
await mobileDialog.getByRole('button', { name: 'Рыцарь смерти' }).tap();
await hubPhone.getByRole('heading', {name:'Рыцарь смерти'}).waitFor({timeout:5000});
check(await hubPhone.locator('.ah-draft article').count() === 1, 'Transfer from group detail into the eligible class draft');

// A cached page can request a freshly deployed script before the edge has refreshed its HTML.
const cached = await hubTouch.newPage();
cached.on('pageerror', error => report.errors.push(error.message));
await cached.route(`${base}/arena/`, async route => {
	const response = await route.fetch();
	const html = await response.text();
	const body = html.replace(/<button type="button" (?:data-draft |data-search )?hidden>(?:Мой драфт|Найти карту|Сравнить)<\/button>/g, '');
	assert.ok(!body.includes('data-draft hidden') && body !== html, 'Use HTML before group controls were rendered on the server');
	await route.fulfill({ response, body });
});
await cached.goto(`${base}/arena/`);
const cachedGroups = cached.locator('[data-current] .ah-groups');
check(await cachedGroups.getByRole('button', { name: /Сравнить/ }).count() > 0, 'Cached groups still support comparison');
await cachedGroups.getByRole('button', { name: 'Найти карту' }).tap();
check(await cached.getByRole('dialog').isVisible(), 'Search works on cached HTML');
await cached.keyboard.press('Escape');
await cachedGroups.getByRole('button', { name: 'Мой драфт' }).tap();
check(await cachedGroups.locator('.ah-draft').isVisible(), 'Draft opens on cached HTML');
await hubTouch.close();

const plain = await browser.newContext({ javaScriptEnabled: false });
await plain.route(url => !url.href.startsWith(base), route => route.abort());
const fallback = await plain.newPage();
await fallback.goto(`${base}/arena/`);
for (const width of [390, 1280]) {
	await fallback.setViewportSize({ width, height: 844 });
	check(await fallback.locator('#mc-arena select:visible, .ah-classes:visible, [data-compare]:visible, .ah-groups button:visible').count() === 0,
		`No inert selectors, portraits or group actions without scripts at ${width}px`);
	check((await fallback.locator('.ah-title').boundingBox()).height === 0, `No empty space for controls without scripts at ${width}px`);
}
check((await fallback.locator('[data-rank="mage"]').getAttribute('href')).endsWith('?arena_class=mage'), 'Ranks open decks without scripts');
await plain.close();

await hub.locator('[data-rank="deathknight"]').click();
await hub.getByRole('heading', { name: 'Рыцарь смерти' }).waitFor({ timeout: 5000 });
await page.evaluate(() => { document.documentElement.dataset.hsTheme = 'dark'; document.body.style.zoom = '2'; });
check(await overflow(page) <= 0, 'Hub fits at 200% zoom');
await draftButton('Мой драфт').click();
check(await overflow(page) <= 0 && await draft.locator('article').count() === 2, `Dark draft at 200% zoom: ${await overflow(page)}px over, ${await draft.locator('article').count()} groups`);
await hub.screenshot({ path: `${shots}/hub-dark-zoom.png` });

check(report.external.filter(url => url.includes('kolodahearthstone') || url.includes('hsreplay')).length === 0, 'The browser never calls the Data API or HSReplay');
check(report.errors.length === 0, 'No page errors: ' + report.errors.join('; '));
writeFileSync('.artifacts/arena-class-tiers/report.json', JSON.stringify(report, null, 2));
await browser.close();
console.log(`arena-class-tiers browser: ${report.checks.length} checks passed`);
