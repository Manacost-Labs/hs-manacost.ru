import assert from 'node:assert/strict';
import { frameBudget } from '../support/frame-budget.mjs';
import { clickForSwap, interactionFrames, waitForPaint } from '../support/interaction.mjs';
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
const sort = field => page.locator('#hs-meta thead a[href*="sort=' + field + '"]');
const rows = page.locator('#hs-meta tbody tr');
const toggle = page.locator('#hs-meta .hm-controls details > summary');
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
await page.goto('/meta/');
assert.equal(await page.locator('h1').count(), 1);
assert.equal(await rows.count(), fixture.standard);
assert(await page.locator('a[href="' + base + '/meta/"]').count() >= 2, 'menu on desktop and phone');
assert.equal(await page.locator('#hs-meta thead a').count(), 7);
assert.equal(await page.locator('#hs-meta [aria-current]').count(), 5);
assert.equal(await page.locator('#hs-meta [data-hs-swap-nav="min"] [aria-current]').textContent(), 'Доля от 0,5%');
assert.equal(await page.locator('#hs-meta [data-hs-swap-nav="min"] a').count(), 7);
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
await nav('period', 'period=week').focus();
assert(await nav('period', 'period=week').evaluate(link => document.activeElement === link), 'desktop period is focusable');
for (const width of [1440, 1100, 1024, 880, 768, 720, 540, 390, 320]) {
	await page.setViewportSize({ width, height: 900 });
	await page.evaluate(async () => {
		await document.fonts.ready;
		await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
	});
	assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth &&
		[...document.querySelectorAll('#hs-meta nav a, #hs-meta td, #hs-meta th')].every(el => el.scrollWidth <= el.clientWidth + 1)), 'overflow at ' + width);
	assert.equal(await toggle.isVisible(), width < 768);
	assert.equal(await nav('period', 'period=week').isVisible(), width >= 768);
	assert.equal(await page.locator('#hs-meta a[href="/meta/?min=100"]').isVisible(), width >= 768);
	if (width <= 390) {
		assert((await page.locator('#hs-meta .hm-controls').boundingBox()).height < 300, 'compact mobile controls');
		assert((await rows.first().boundingBox()).y < 900, 'first archetype on screen');
	}
	if (width === 390) {
		const selected = page.locator('#hs-meta [data-hs-swap-nav="class"] a[aria-current]');
		for (const theme of ['light', 'dark']) {
			await page.evaluate(value => { document.documentElement.dataset.hsTheme = value; }, theme);
			await toggle.focus();
			for (const key of ['Tab', 'Shift+Tab']) {
				await page.keyboard.press(key);
				assert(await selected.evaluate(link => {
					const css = getComputedStyle(link);
					return link.matches(':focus-visible') && css.outlineStyle === 'solid' &&
						css.outlineColor === css.color && css.outlineColor !== css.backgroundColor;
				}), theme + ' current class has a contrasting inset focus ring with ' + key);
				if (key === 'Tab') await page.keyboard.press('Tab');
			}
		}
		await page.evaluate(() => { delete document.documentElement.dataset.hsTheme; document.activeElement.blur(); window.scrollTo(0, 0); });
	}
	if ([1440, 390, 320].includes(width)) await page.screenshot({ path: out + '/' + width + '.png' });
}
await page.evaluate(() => { window.sameDocument = true; document.documentElement.dataset.hsTheme = 'dark'; });
await swap(nav('rank', 'rank=top'), 'keyboard');
assert.equal(await rows.count(), 5);
await toggle.press('Space');
assert(await nav('period', 'period=week').isVisible());
assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
await page.screenshot({ path: out + '/mobile-filters.png' });
await swap(nav('period', 'period=week'), 'keyboard');
assert(await page.locator('#hs-meta .hm-controls details[open]').isVisible(), 'filters stay open after the swap');
assert(await nav('period', 'period=week').evaluate(link => document.activeElement === link), 'focus stays on the selected period');
assert.match(await toggle.textContent(), /Неделя/);
await swap(nav('class', 'class=druid'));
assert(await rows.count() && (await rows.locator('small').allTextContents()).every(name => name === 'Друид'));
await page.waitForTimeout(300);
assert(await page.evaluate(() => [...document.querySelectorAll('#hs-meta nav')].every(group => {
	const bar = group.querySelector('.hs-swap-bar').getBoundingClientRect();
	const active = group.querySelector('[aria-current]').getBoundingClientRect();
	return Math.abs(bar.left - active.left) < 2 && Math.abs(bar.bottom - active.bottom) < 2 && Math.abs(bar.width - active.width) < 2;
})), 'underline follows the selected item');
await page.locator('#hs-meta table').scrollIntoViewIfNeeded();
await page.screenshot({ path: out + '/dark.png' });
await swap(page.locator('#hs-meta [data-hs-swap-nav="class"] a').first());
await toggle.click();
await swap(nav('min', 'min=100&'));
assert.match(await toggle.textContent(), /Игр от 100/);
assert(await page.locator('#hs-meta .hm-controls details[open]').isVisible());
await swap(nav('min', 'min=250&'));
await page.locator('#hs-meta .hm-sort > summary').click();
await swap(page.locator('#hs-meta .hm-sort a[href*="sort=games"]'), 'keyboard');
assert.equal(await page.locator('#hs-meta th[aria-sort="descending"]').textContent(), 'Игры');
await page.locator('#hs-meta .hm-sort > summary').click();
await swap(page.locator('#hs-meta .hm-sort a[href*="sort=games"]'));
assert.equal(await page.locator('#hs-meta th[aria-sort="ascending"]').textContent(), 'Игры');
await swap(nav('format', '/meta/wild/'));
assert.match(await page.locator('h1').textContent(), /Вольного/);
assert.equal(await page.locator('link[rel="canonical"]').getAttribute('href'), 'https://hs-manacost.ru/meta/wild/');
assert.match(await page.locator('meta[name=robots]').first().getAttribute('content'), /noindex/);
await toggle.click();
await swap(nav('period', 'period=day'));
assert(await page.locator('#hs-meta .hm-empty').isVisible());
await page.goBack();
await page.waitForSelector('#hs-meta tbody a[href^="/archetypes/wild/"]');
assert(await page.evaluate(() => window.sameDocument));

const plain = await localPage({ javaScriptEnabled: false, reducedMotion: 'reduce' });
await plain.goto('/meta/');
const currentPanels = await plain.locator('#hs-meta .hm-controls nav [aria-current]').evaluateAll(links =>
	links.map(link => getComputedStyle(link).backgroundColor)
);
assert(currentPanels.length >= 3 && currentPanels.every(color => color === 'rgb(9, 56, 79)'),
	'The same selection colour applies before any navigation script runs');
await plain.setViewportSize({ width: 390, height: 844 });
await plain.locator('#hs-meta .hm-controls details > summary').click();
await plain.locator('#hs-meta a[href="/meta/?min=100"]').click();
await plain.waitForURL(base + '/meta/?min=100');
await plain.setViewportSize({ width: 1280, height: 900 });
for (const selector of ['nav a[href*="/meta/wild/"]', 'nav a[href*="rank=legend"]', 'nav a[href*="period=week"]', 'thead a[href*="sort=duration"]', 'nav a[href*="class=mage"]']) {
	const link = plain.locator('#hs-meta ' + selector);
	const href = await link.getAttribute('href');
	await link.click();
	await plain.waitForURL(base + href);
	assert(await plain.locator('#hs-meta').isVisible());
}
// The Standard fixture shares one signature card. Wild has different cards even within Warrior.
await plain.goto('/meta/wild/');
const warriors = plain.locator('#hs-meta tbody a[href$="-warrior/"] picture img');
assert(await warriors.evaluateAll(images => new Set(images.map(image => image.src)).size >= 2), 'distinct Warrior art');
await plain.context().close();

// A saved dark choice runs the colour pass. It once took the bar fills for light boxes and hid them.
const dark = await localPage({ viewport: { width: 1440, height: 900 } });
await dark.addInitScript(() => localStorage.setItem('hs-color-scheme', 'dark'));
await dark.goto('/meta/');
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
	return { rate: paint('.hm-rate:nth-child(2) i'), share: paint('.hm-rate:nth-child(3) i'),
		track: paint('.hm-rate span'), cells: paint('tbody :is(th, td)') };
});
assert.deepEqual(colours, { rate: ['rgb(83, 205, 182)'], share: ['rgb(226, 172, 64)'],
	track: ['rgb(69, 85, 102)'], cells: ['rgba(0, 0, 0, 0)'] }, 'dark bars keep their fill and rows stay even');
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
	await page.goto('/meta/');
	await painted();
	await page.evaluate(observe);
	await swap(nav('rank', 'rank=all'), 'measure');
	await painted();
	const swaps = [];
	for (const link of [nav('rank', 'rank=legend'), nav('period', 'period=week'), sort('games'), nav('class', 'class=druid'), nav('format', '/meta/wild/')]) {
		await swap(link, 'measure');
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
