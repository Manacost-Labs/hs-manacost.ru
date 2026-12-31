import assert from 'node:assert/strict';
import { frameBudget } from '../support/frame-budget.mjs';
import { clickForSwap, interactionFrames, reaches, waitForPaint } from '../support/interaction.mjs';
import { readFileSync, writeFileSync } from 'node:fs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const port = readFileSync('.artifacts/integration/runtime.env', 'utf8').match(/^WP_TEST_PORT=(\d+)$/m)[1];
const base = 'http://127.0.0.1:' + port;
const out = '.artifacts/meta';
const fixture = JSON.parse(readFileSync(out + '/fixture.json'));
const browser = await launchFixtureBrowser();
const errors = [];
async function localPage(options = {}) {
	const context = await browser.newContext({ baseURL: base, serviceWorkers: 'block', ...options });
	await context.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
	const page = await context.newPage();
	page.on('pageerror', e => errors.push([page.url(), e.message, e.stack]));
	page.setDefaultTimeout(10000);
	return page;
}

const page = await localPage({ viewport: { width: 1440, height: 900 } });
const nav = (group, value) => page.locator('#hs-meta [data-hs-swap-nav="' + group + '"] a[href*="' + value + '"]');
const otherView = page.locator('#hs-meta [data-hs-swap-nav="view"] a:not([aria-current])');
const sort = field => page.locator('#hs-meta thead a[href*="sort=' + field + '"]');
const rows = page.locator('#hs-meta tbody tr');
const field = name => page.locator('#hs-meta .hs-bar select[name="' + name + '"]');
const more = page.locator('#hs-meta .hs-bar__more > summary');
const rare = ['vs', 'coin', 'region', 'data', 'min'];
const marks = () => performance.getEntriesByName('hs-soft-nav:end').length;
async function swap(link, input = 'pointer') {
	const url = await link.evaluate(a => a.href);
	if (input === 'measure') {
		await link.evaluate(clickForSwap);
	} else {
		const before = await page.evaluate(marks);
		if (input === 'keyboard') await link.press('Enter');
		else await link.click();
		await page.waitForFunction(n => performance.getEntriesByName('hs-soft-nav:end').length > n, before);
	}
	assert.equal(page.url(), url);
	assert(await page.evaluate(() => window.sameDocument));
}

// Like clickForSwap() for a list of the panel form: choose inside the page and wait for the navigation mark.
const chooseForSwap = (list, value) => new Promise((resolve, reject) => {
	const observer = new PerformanceObserver(entries => {
		if (!entries.getEntriesByName('hs-soft-nav:end').length) return;
		observer.disconnect();
		clearTimeout(timer);
		resolve();
	});
	observer.observe({ type: 'mark' });
	const timer = setTimeout(() => {
		observer.disconnect();
		reject(new Error('Missing hs-soft-nav:end after a choice'));
	}, 10000);
	performance.mark('swap:start');
	list.value = value;
	list.dispatchEvent(new Event('change', { bubbles: true }));
});
// A list of the panel leads where a link with the same choice would.
async function choose(name, value, input = 'pointer') {
	if (input === 'measure') {
		await field(name).evaluate(chooseForSwap, value);
	} else {
		const before = await page.evaluate(marks);
		await field(name).selectOption(value);
		await page.waitForFunction(n => performance.getEntriesByName('hs-soft-nav:end').length > n, before);
	}
	assert.equal(new URL(page.url()).searchParams.get(name) ?? '', value);
	assert(await page.evaluate(() => window.sameDocument));
}
// Every cell of a row leads to the archetype of that row, and nothing beside the table does.
const strayCells = () => [...document.querySelectorAll('#hs-meta tbody tr')].slice(0, 4).flatMap(row => {
	row.scrollIntoView({ block: 'center', behavior: 'instant' });
	const own = row.querySelector('a').getAttribute('href');
	const target = (x, y) => document.elementFromPoint(x, y)?.closest('a')?.getAttribute('href');
	const table = row.closest('table').getBoundingClientRect();
	const line = row.getBoundingClientRect();
	const middle = line.top + line.height / 2;
	return [
		...[...row.cells].filter(cell => cell.offsetWidth).flatMap(cell => {
			const box = cell.getBoundingClientRect();
			return [[box.left + 3, box.top + 3], [box.left + box.width / 2, middle], [box.right - 3, box.bottom - 3]];
		}).filter(point => target(...point) !== own),
		...[[table.right + 3, middle], [table.left - 3, middle]].filter(point => target(...point) === own),
	];
});
// Portraits, names and numbers of one row of tiles start on common lines, however long the names are.
const unevenTiles = () => {
	const tops = new Map();
	for (const tile of document.querySelectorAll('#hs-meta .hm-tier li')) {
		const parts = ['.hs-arch-thumb', '.hm-tile__name', '.hm-tile__rate'].map(part => Math.round(tile.querySelector(part).getBoundingClientRect().top));
		const row = Math.round(tile.getBoundingClientRect().top) + ':' + tile.closest('section').id;
		tops.set(row, [...tops.get(row) ?? [], parts.join()]);
	}
	return [...tops.values()].filter(row => new Set(row).size > 1);
};

for (const [from, to] of [
	['/standard/meta', '/meta/'], ['/standard/meta/wild/?rank=top', '/meta/wild/?rank=top'],
	['/meta/?format=wild', '/meta/wild/'], ['/standard/meta/standard/chef-druid', '/archetypes/chef-druid/'],
	['/standard/meta/wild/' + fixture.wildTop + '/', '/archetypes/wild/' + fixture.wildTop + '/'],
	['/standard/meta/wild/chef-druid/', '/meta/wild/'],
]) {
	const response = await page.request.get(from, { maxRedirects: 0 });
	assert.equal(response.status(), 301, from);
	assert.equal(new URL(response.headers().location, base).href, base + to);
}
assert.equal((await page.request.get('/meta/unknown/', { maxRedirects: 0 })).status(), 404);
// The tier list opens first.
await page.goto('/meta/');
assert.equal(await page.locator('h1').count(), 1);
assert(await page.locator('a[href="' + base + '/meta/"]').count() >= 2, 'menu on desktop and phone');
assert.equal(await page.locator('#hs-meta .hm-tier li a[href^="/archetypes/"]').count(), fixture.standard);
assert.equal(await page.locator('#hs-meta .hm-tier li .hs-arch-thumb picture img').count(), fixture.standard, 'every archetype has a picture');
assert.equal(await page.locator('#hs-meta .hs-arch-thumb--crest').count(), 0, 'no bare class crest');
assert.equal(await page.locator('#hs-meta table').count(), 0);
assert.equal(await page.locator('#hs-meta nav [aria-current]').count(), 3);
assert.equal(await page.locator('#hs-meta .hs-bar').count(), 1);
for (const width of [1440, 1100, 1024, 880, 768, 540, 390, 320]) {
	await page.setViewportSize({ width, height: 900 });
	assert(await reaches(page, () => [...document.querySelectorAll('#hs-meta .hm-tier img')].slice(0, 4).every(img => img.naturalWidth)), 'tier pictures at ' + width);
	assert.deepEqual(await page.evaluate(unevenTiles), [], 'tiles stay even at ' + width);
	assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth &&
		[...document.querySelectorAll('#hs-meta .hm-tier :is(a, .hm-tile__name, .hm-tile__rate)')].every(el => el.scrollWidth <= el.clientWidth + 1)), 'tier list overflow at ' + width);
	if ([1440, 390].includes(width)) await page.screenshot({ path: out + '/tiers-' + width + '.png' });
}
await page.setViewportSize({ width: 1440, height: 900 });
await page.goto('/meta/?view=table');
assert.equal(await rows.count(), fixture.standard);
assert.equal(await page.locator('#hs-meta thead a').count(), 7);
assert.equal(await page.locator('#hs-meta nav [aria-current]').count(), 3);
assert.equal(await field('min').locator('option:checked').textContent(), 'Доля от 0,5%');
assert.equal(await field('min').locator('option').count(), 15);
// A value without data beside the other filters is shown and cannot be chosen.
assert.deepEqual(await page.locator('#hs-meta .hs-bar option:disabled').allTextContents(), ['3 часа', 'Китай', 'Неизвестный регион']);
// The current change of the catalogue (37.2.2 here) is «Текущий патч» and is not repeated.
assert.deepEqual(await field('period').locator('option').allTextContents(), ['Текущий патч', '3 часа', '6 часов', 'Сутки', '3 дня', 'Неделя', '14 дней', '30 дней', 'Запреты Чёрной империи', 'Патч 37.2']);
assert.equal(await page.locator('#hs-meta tbody a[href^="/archetypes/"]').count(), fixture.standard);
assert.equal(await page.locator('#hs-meta .hm-rate i').count(), fixture.standard * 2);
const art = '#hs-meta tbody .hs-arch-thumb picture img[src*="/hs-archetypes/art/"]';
assert(await page.locator(art).count() >= 2, 'signature art');
assert(await page.locator(art).first().evaluate(img => {
	const ring = img.closest('picture');
	const style = getComputedStyle(ring);
	const frame = ring.getBoundingClientRect();
	const crop = img.getBoundingClientRect();
	return frame.width === 44 && frame.height === 44 && style.borderRadius === '50%' &&
		style.overflow === 'hidden' && parseFloat(style.borderTopWidth) > 0 &&
		crop.width >= ring.clientWidth * 1.45 && crop.height === crop.width &&
		Math.abs(crop.left + crop.right - frame.left - frame.right) < 1 &&
		Math.abs(crop.top + crop.bottom - frame.top - frame.bottom) < 1;
}), 'Padded artwork fills the circular frame on both axes');
await page.waitForFunction(() => [...document.querySelectorAll('#hs-meta nav img, #hs-meta tbody tr:first-child img')].every(i => i.naturalWidth));
for (const width of [1440, 1100, 1024, 880, 768, 720, 540, 390, 320]) {
	await page.setViewportSize({ width, height: 900 });
	await page.evaluate(async () => {
		await document.fonts.ready;
		await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
	});
	assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth &&
		[...document.querySelectorAll('#hs-meta nav a, #hs-meta td, #hs-meta thead th, #hs-meta tbody th > *')].every(el => el.scrollWidth <= el.clientWidth + 1)), 'overflow at ' + width);
	assert.deepEqual(await page.evaluate(strayCells), [], 'the whole row is the link at ' + width);
	// The rank and the period are always at hand, the rare filters fold under a button on phones.
	assert(await field('rank').isVisible() && await field('period').isVisible());
	assert.equal(await field('sort').isVisible(), width < 768);
	assert.equal(await more.isVisible(), width < 768);
	for (const name of rare) assert.equal(await field(name).isVisible(), width >= 768, name + ' at ' + width);
	assert(await page.locator('#hs-meta [data-hs-swap-nav="format"] ul').evaluate(list => list.scrollWidth <= list.clientWidth), 'formats in one line at ' + width);
	if (width < 768) {
		assert.equal(await rows.first().locator('td:visible').count(), 2, 'winrate and one more number beside the name');
	}
	if (width <= 390) {
		assert((await page.locator('#hs-meta .hs-bar').boundingBox()).height < (width < 390 ? 400 : 360), 'compact mobile controls');
		assert((await rows.first().boundingBox()).y < 900, 'first archetype on screen');
	}
	if (width === 390) {
		const selected = page.locator('#hs-meta [data-hs-swap-nav="class"] a[aria-current]');
		for (const theme of ['light', 'dark']) {
			await page.evaluate(value => { document.documentElement.dataset.hsTheme = value; }, theme);
			await more.focus();
			for (const key of ['Tab', 'Shift+Tab']) {
				await page.keyboard.press(key);
				assert(await selected.evaluate(link => {
					const css = getComputedStyle(link);
					return link.matches(':focus-visible') && css.outlineStyle === 'solid' &&
						css.outlineColor === 'rgb(255, 206, 104)' && css.outlineOffset === '-3px';
				}), theme + ' current class has a contrasting inset focus ring with ' + key);
				if (key === 'Tab') await page.keyboard.press('Tab');
			}
		}
		await page.evaluate(() => { delete document.documentElement.dataset.hsTheme; document.activeElement.blur(); window.scrollTo(0, 0); });
	}
	if ([1440, 390, 320].includes(width)) await page.screenshot({ path: out + '/' + width + '.png' });
}
await page.evaluate(() => { window.sameDocument = true; document.documentElement.dataset.hsTheme = 'dark'; });
await choose('rank', 'top');
assert.equal(await rows.count(), 5);
assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
await page.screenshot({ path: out + '/mobile-filters.png' });
await choose('period', 'week');
assert.equal(new URL(page.url()).searchParams.get('rank'), 'top', 'the form keeps the other choices');
assert.equal(new URL(page.url()).searchParams.get('view'), 'table');
await swap(nav('class', 'class=druid'));
assert(await rows.count() && (await rows.locator('th small').allTextContents()).every(name => name.startsWith('Друид')));
assert(await reaches(page, () => [...document.querySelectorAll('#hs-meta nav')].filter(group => group.offsetParent).every(group => {
	const bar = group.querySelector('.hs-swap-bar').getBoundingClientRect();
	const active = group.querySelector('[aria-current]').getBoundingClientRect();
	return Math.abs(bar.left - active.left) < 2 && Math.abs(bar.bottom - active.bottom) < 2 && Math.abs(bar.width - active.width) < 2;
})), 'underline follows the selected item');
await page.locator('#hs-meta table').scrollIntoViewIfNeeded();
await page.screenshot({ path: out + '/dark.png' });
await swap(page.locator('#hs-meta [data-hs-swap-nav="class"] a').first());
// Folded filters open with the button and stay open while one of them is chosen.
await more.click();
for (const name of rare) assert(await field(name).isVisible(), name + ' under the button');
assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
await choose('min', '100');
await choose('min', '250');
assert(await field('vs').isVisible(), 'an active filter keeps the list open');
await choose('vs', 'mage');
assert.match(await page.locator('.hs-cat-head__stats').textContent(), /Против мага/);
assert.deepEqual(await field('coin').locator('option:disabled').allTextContents(), ['Первый ход', 'Второй ход'], 'no data for a turn order against one class');
await page.screenshot({ path: out + '/mobile-more.png' });
await choose('min', '');
await field('vs').focus();
await choose('vs', '');
assert(await field('vs').isVisible(), 'the list in use stays unfolded without active filters');
assert.equal(await page.evaluate(() => document.activeElement.name), 'vs');
await choose('min', '250');
await choose('sort', 'games');
assert.equal(await page.locator('#hs-meta th[aria-sort="descending"]').textContent(), 'Игры');
assert(await page.locator('#hs-meta td:nth-child(4)').first().isVisible(), 'phones show the number the table is sorted by');
await swap(sort('games'));
assert.equal(await page.locator('#hs-meta th[aria-sort="ascending"]').textContent(), 'Игры');
await swap(otherView);
assert(await page.locator('#hs-meta .hm-tier').count() > 0, 'back to the tier list');
assert(!new URL(page.url()).searchParams.has('sort'), 'a tier list has no order');
await swap(otherView);
await swap(nav('format', '/meta/wild/'));
assert.match(await page.locator('h1').textContent(), /Вольного/);
assert.equal(await page.locator('link[rel="canonical"]').getAttribute('href'), 'https://hs-manacost.ru/meta/wild/');
assert.match(await page.locator('meta[name=robots]').first().getAttribute('content'), /noindex/);
await choose('region', 'europe');
assert(await rows.count(), 'a region has its own sample');
// An empty sample offers the way back.
await page.goto('/meta/wild/?view=table&region=china');
await page.evaluate(() => { window.sameDocument = true; });
await swap(page.locator('#hs-meta .hm-empty a'));
assert.equal(page.url(), base + '/meta/wild/');
const visited = await page.evaluate(marks);
await page.goBack();
await page.waitForFunction(n => performance.getEntriesByName('hs-soft-nav:end').length > n, visited);
assert(await page.locator('#hs-meta .hm-empty').isVisible());
assert(await page.evaluate(() => window.sameDocument));
// Every archetype opens its page, also one that is too rare for the catalogue.
await page.setViewportSize({ width: 1440, height: 900 });
await page.goto('/meta/?vs=mage&min=10');
assert.equal(await page.locator('#hs-meta .hm-tier li > span').count(), 0);
assert(await page.locator('#hs-meta .hm-tier li > a').count() > 0);
assert.equal(await page.locator('#hs-meta a[href=""], #hs-meta a:not([href])').count(), 0);
assert.deepEqual(await page.evaluate(unevenTiles), []);
await page.screenshot({ path: out + '/opponent.png' });
await page.locator('#hs-meta .hm-tile__name', { hasText: 'без колоды' }).click();
await page.waitForURL(base + '/archetypes/xl-deckless-warlock/');
assert.match(await page.locator('h1').textContent(), /без колоды/);
assert.match(await page.title(), /без колоды/);
assert.equal(await page.locator('link[rel="canonical"]').getAttribute('href'), base + '/archetypes/xl-deckless-warlock/');
assert.match(await page.locator('meta[name=robots]').first().getAttribute('content'), /noindex/);
assert.deepEqual((await page.locator('.hs-cat-head__stats li').allTextContents()).slice(0, 2), ['Все ранги', '30 дней']);
assert.equal(await page.locator('#hs-archetypes .hs-arch-summary dt').first().textContent(), 'Винрейт');
assert(await page.locator('#hs-archetypes .hs-arch-rows a').count() > 0, 'other archetypes of the class');
for (const width of [1440, 390]) {
	await page.setViewportSize({ width, height: 900 });
	assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'rare archetype overflow at ' + width);
	await page.screenshot({ path: out + '/rare-' + width + '.png' });
}
const old = await page.request.get('/standard/archetypes/standard/xl-deckless-warlock/', { maxRedirects: 0 });
assert(old.status() === 200 && /без колоды/.test(await old.text()), 'the old address of the section');
assert.equal((await page.request.get('/archetypes/no-such-deck/', { maxRedirects: 0 })).status(), 404);
// The numbers of a row are a part of its link, for the pointer and for the keyboard focus.
await page.setViewportSize({ width: 1440, height: 900 });
await page.goto('/meta/?view=table');
const second = rows.nth(1);
const goal = await second.locator('a').getAttribute('href');
await page.locator('#hs-meta thead a').last().focus();
await page.keyboard.press('Tab');
await page.keyboard.press('Tab');
assert(await second.evaluate(row => {
	const css = getComputedStyle(row.querySelector('a'), '::after');
	return row.querySelector('a').matches(':focus-visible') && css.outlineStyle === 'solid' && Math.abs(parseFloat(css.width) - row.offsetWidth) < 2;
}), 'the focus ring is around the whole row');
await page.screenshot({ path: out + '/row-focus.png' });
const number = await second.locator('td').last().boundingBox();
await page.mouse.click(number.x + number.width / 2, number.y + number.height / 2);
await page.waitForURL(base + goal);

const plain = await localPage({ javaScriptEnabled: false, reducedMotion: 'reduce' });
await plain.goto('/meta/');
const currentPanels = await plain.locator('#hs-meta .hs-bar nav [aria-current]').evaluateAll(links =>
	links.map(link => getComputedStyle(link).backgroundColor)
);
assert(currentPanels.length >= 3 && currentPanels.every(color => color === 'rgb(9, 56, 79)'),
	'The same selection colour applies before any navigation script runs');
// Without scripts the lists are sent with a button.
await plain.locator('#hs-meta select[name="min"]').selectOption('100');
await plain.locator('#hs-meta .hs-bar noscript button').click();
await plain.waitForURL(target => target.searchParams.get('min') === '100');
await plain.goto('/meta/?view=table');
for (const selector of ['nav a[href*="/meta/wild/"]', 'thead a[href*="sort=duration"]', 'nav a[href*="class=mage"]']) {
	const link = plain.locator('#hs-meta ' + selector);
	const href = await link.getAttribute('href');
	await link.click();
	await plain.waitForURL(base + href);
	assert(await plain.locator('#hs-meta').isVisible());
}
// The Standard fixture shares one signature card. Wild has different cards even within Warrior.
await plain.goto('/meta/wild/?view=table');
const warriors = plain.locator('#hs-meta tbody a[href$="-warrior/"] picture img');
assert(await warriors.evaluateAll(images => new Set(images.map(image => image.src)).size >= 2), 'distinct Warrior art');
await plain.context().close();

// A saved dark choice runs the colour pass. It once took the bar fills for light boxes and hid them.
const dark = await localPage({ viewport: { width: 1440, height: 900 } });
await dark.addInitScript(() => localStorage.setItem('hs-color-scheme', 'dark'));
await dark.goto('/meta/?view=table');
// Boxes the pass must still repaint: a white one, a vivid one with text and an empty grey one.
await dark.evaluate(() => {
	for (const [text, style] of [['Светлый блок', 'background:#fff'], ['Яркий блок', 'background:#ffe599'], ['', 'background:#eee;height:9px']]) {
		document.querySelector('#hs-meta').append(Object.assign(document.createElement('div'), { className: 'pass-control', textContent: text, style }));
	}
});
await dark.waitForFunction(() => document.querySelectorAll('.pass-control[data-hs-light-style]').length === 3);
const colours = await dark.evaluate(() => {
	const paint = (selector) => [...new Set([...document.querySelectorAll('#hs-meta ' + selector)]
		.map(node => getComputedStyle(node).backgroundColor))];
	return { rate: paint('.hm-winrate:not(.is-low) i'), share: paint('.hm-popularity i'),
		track: paint('.hm-rate > span'), cells: paint('tbody :is(th, td)') };
});
assert.deepEqual(colours, { rate: ['rgb(95, 211, 166)'], share: ['rgb(226, 172, 64)'],
	track: ['rgb(59, 74, 87)'], cells: ['rgba(0, 0, 0, 0)'] }, 'dark bars keep their fill and rows stay even');
await dark.locator('#hs-meta table').scrollIntoViewIfNeeded();
await dark.screenshot({ path: out + '/dark-saved.png' });
await dark.context().close();

// Measure uncached navigations through the final paint, including rendering without script attribution.
await page.setViewportSize({ width: 1440, height: 900 });
const painted = () => waitForPaint(page, '[data-hs-swap="meta"]');
const cdp = await page.context().newCDPSession(page);
const RATE = Number(process.env.HS_PERF_CPU || 4);
const limits = { script: 50, forced: 15, blocking: 10 };
const observe = () => {
	window.sameDocument = true;
	window.framesSeen = [];
	new PerformanceObserver(list => {
		for (const entry of list.getEntries()) {
			window.framesSeen.push({
				start: entry.startTime, end: entry.startTime + entry.duration, blocking: entry.blockingDuration,
				script: entry.scripts.reduce((sum, s) => sum + s.duration, 0),
				forced: entry.scripts.reduce((sum, s) => sum + s.forcedStyleAndLayoutDuration, 0),
				sources: entry.scripts.map(s => [s.sourceURL.split('/').pop().split('?')[0], s.sourceFunctionName, s.sourceCharPosition, s.invoker]),
			});
		}
	}).observe({ type: 'long-animation-frame' });
};
await page.goto('/meta/');
await cdp.send('Emulation.setCPUThrottlingRate', { rate: RATE });
await painted();
assert(await page.evaluate(() => PerformanceObserver.supportedEntryTypes.includes('long-animation-frame')));
await page.evaluate(observe);
await page.evaluate(() => {
	requestAnimationFrame(() => {
		const probe = document.body.appendChild(document.createElement('div'));
		probe.style.cssText = 'position:absolute;visibility:hidden;width:1px';
		const stop = performance.now() + 180;
		// Invalidate and synchronously read layout in the same frame.
		while (performance.now() < stop) probe.style.width = (3 - probe.offsetWidth) + 'px';
		probe.remove();
	});
});
const control = await (await page.waitForFunction(() =>
	window.framesSeen.find(f => f.script > 50 && f.forced > 15 && f.blocking > 10)
)).jsonValue();
for (const [metric, limit] of Object.entries(limits)) {
	assert(control[metric] > limit, 'positive control trips the ' + metric + ' gate alone');
}
// Each sample starts from a new document with an empty soft-nav cache.
// A single noisy frame is reported. Repeated budget violations block release.
const samples = [];
await frameBudget(async () => {
	await page.goto('/meta/?view=table');
	await painted();
	await page.evaluate(observe);
	await choose('rank', 'all', 'measure');
	await painted();
	const swaps = [];
	for (const step of [['rank', 'legend'], ['rank', 'top'], sort('games'), otherView, otherView, ['vs', 'mage'], nav('class', 'class=druid'), nav('format', '/meta/wild/')]) {
		if (Array.isArray(step)) await choose(...step, 'measure');
		else await swap(step, 'measure');
		await painted();
		const result = await page.evaluate(() => {
			const click = performance.getEntriesByName('swap:start').at(-1);
			const start = performance.getEntriesByName('hs-soft-nav:start').at(-1);
			const end = performance.getEntriesByName('hs-soft-nav:end').at(-1);
			if (start.detail.key !== 'meta' || end.detail.href !== location.href ||
				click.startTime > start.startTime || start.startTime >= end.startTime) throw Error('missing swap marks');
			return { href: location.href, from: click.startTime, frames: framesSeen };
		});
		swaps.push({ href: result.href, frames: interactionFrames(result.frames, result.from) });
	}
	samples.push(swaps);
	writeFileSync(out + '/report.json', JSON.stringify({ control, swaps, samples, errors }, null, 2));
	assert.deepEqual(errors, []);
	const frames = swaps.flatMap(swap => swap.frames);
	return Object.fromEntries(Object.keys(limits).map(metric =>
		[metric, Math.max(0, ...frames.map(frame => frame[metric]))]));
}, limits);
console.log(`PASS meta navigation, layout, SSR and LoAF at ${RATE}x`);
await browser.close();
