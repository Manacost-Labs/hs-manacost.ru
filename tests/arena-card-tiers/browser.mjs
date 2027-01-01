// Arena card tier list in a real browser: routes, SEO tags, class switch, filters, search, sorting,
// shared links, card preview and lightbox, keyboard, no-script form, dark theme and widths.
import { reaches } from '../support/interaction.mjs';
import { openWhole, recordShifts, seenShifts } from '../support/first-paint.mjs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { headValue } from '../support/page-head.mjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/arena-card-tiers/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const path = '/arena/card-tier-list/';
const out = '.artifacts/arena-card-tiers';
const shots = `${out}/screenshots`;
mkdirSync(shots, { recursive: true });
const report = { errors: [], checks: [], notes: [], art: 0, api: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
const overflow = page => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
// A 256×59 grey PNG stands in for every card image (the tile shape), so the test never
// depends on the art host and no box changes shape when its image arrives.
const TILE = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAQAAAAA7CAYAAACUuFS8AAAAo0lEQVR42u3UMQEAMAjEwFI1798guGDhTkKGVJJ+wElfAjAAwAAAAwAMADAAwAAAAwAMADAAwAAAAwAMADAAwAAAAwAMADAAwAAAAwAMADAAwAAAAwAMADAAwAAAAwAMADAAwAAAAwAMADAAwAAAAwAMAAwAMADAAAADAAwAMADAAAADAAwAMADAAAADAAwAMADAAAADAAwAMADAAAADAAwAWDV61AHtHtAldAAAAABJRU5ErkJggg==', 'base64');
const stubArt = async context => {
	await context.route(/^https:\/\/(?:art\.hearthstonejson\.com|api\.hs-manacost\.ru\/v1\/renders)\//, route => {
		report.art += 1;
		return route.fulfill({ status: 200, contentType: 'image/png', body: TILE });
	});
	await context.route(/^https:\/\/api\.kolodahearthstone\.com\//, route => { report.api.push(route.request().url()); return route.abort(); });
};

check(fixture.stats.cards === 264 && fixture.stats.changed === true && fixture.stats.error === '', 'Hourly job stored the cards through the real client');
check(JSON.stringify(fixture.requests) === JSON.stringify(['https://api.kolodahearthstone.com/demo/view/hsreplay_arena_cards_advanced']), 'One request, to the view only');
check(fixture.stats.unknown === 0, 'Every card of the view has a known class');
check(fixture.counts.mage === 80 && fixture.counts.neutral === 60 && fixture.counts.warrior === 80 && fixture.counts.all > 0, 'Card counts of the pages: class, its dual-class and neutral cards');
const MAGE = fixture.counts.mage;

const browser = await launchFixtureBrowser({ headless: true });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
await stubArt(context);
await context.addInitScript(recordShifts, '#hs-arena-card-tiers');
await context.addInitScript(() => {
	window.__allShift = 0;
	window.__long = [];
	new PerformanceObserver(list => {
		for (const entry of list.getEntries()) {
			if (!entry.hadRecentInput) {
				window.__allShift += entry.value;
			}
		}
	}).observe({ type: 'layout-shift', buffered: true });
	new PerformanceObserver(list => {
		for (const entry of list.getEntries()) {
			window.__long.push({ start: entry.startTime, duration: entry.duration });
		}
	}).observe({ type: 'longtask', buffered: true });
	// Every long animation frame with its blocking time and the scripts in it (the frame budget of a swap).
	window.__frames = [];
	new PerformanceObserver(list => {
		for (const entry of list.getEntries()) {
			window.__frames.push({
				start: entry.startTime,
				duration: entry.duration,
				blocking: entry.blockingDuration,
				render: entry.renderStart ? entry.startTime + entry.duration - entry.renderStart : 0,
				style: entry.styleAndLayoutStart ? entry.startTime + entry.duration - entry.styleAndLayoutStart : 0,
				scripts: entry.scripts.map(script => ({
					source: (script.sourceURL || '').split('/').slice(-2).join('/').split('?')[0],
					invoker: script.invoker,
					duration: script.duration,
					forced: script.forcedStyleAndLayoutDuration,
				})),
			});
		}
	}).observe({ type: 'long-animation-frame', buffered: true });
	// Rows of each table the moment a new part goes into the page.
	window.__inserted = [];
	new MutationObserver(records => {
		for (const record of records) {
			record.addedNodes.forEach(node => {
				if (node.nodeType === 1 && node.matches('.hs-swap')) {
					window.__inserted.push([...node.querySelectorAll('tbody')].map(body => body.rows.length));
				}
			});
		}
	}).observe(document, { childList: true, subtree: true });
});
const page = await context.newPage();
page.on('pageerror', e => report.errors.push(e.message));
const rows = page.locator('[data-rows] tr:not([hidden])');
const count = () => page.locator('[data-count]').textContent();
const enhanced = () => page.waitForFunction(() => document.getElementById('hs-arena-card-tiers').classList.contains('is-enhanced'));

// ---------- Overview ----------
let response = await openWhole(page, `${base}${path}`);
check(response.status() === 200, 'Overview answers 200');
check(await page.locator('script[src*="/hs-arena-card-tiers/card-tiers.js"][defer]').count() === 1, 'The page script is deferred, so openWhole() shows what it moves');
check((await page.title()).startsWith('Тир-лист карт Арены Hearthstone: лучшие карты'), 'Overview title');
check(await page.locator('h1').count() === 1 && (await page.locator('h1').textContent()).trim() === 'Тир-лист карт Арены Hearthstone', 'One page heading');
const bodyClass = await page.locator('body').getAttribute('class');
check(!bodyClass.includes('error404') && bodyClass.includes('hs-arena-card-tiers-page'), 'Body class of the page, not a 404');
const robots = await headValue(page, 'meta[name="robots"]');
check(!String(robots).includes('noindex'), 'Overview with cards is indexable');
check(await page.locator('link[rel="preconnect"][href="https://art.hearthstonejson.com"]').count() >= 1, 'Early connection to the card art host');
check(await page.locator('link[rel="preload"][as="image"][fetchpriority="high"]').count() === 1, 'The heading art is preloaded');
check(await page.locator('.td-header-wrap').count() === 1 && await page.locator('.td-sub-footer-container').count() === 1, 'Theme header and footer around the page');
check(await rows.count() === fixture.counts.all, 'Overview lists the best tiers');
check(await page.locator('[data-rows] tr').evaluateAll(items => items.every(item => ['S', 'A'].includes(item.dataset.t))), 'Only tiers S and A on the overview');
check(await page.locator('.hs-ctl-class').count() === 12, 'Class overview: eleven classes and neutral cards');
const switcher = page.locator('.hs-ctl-switch a');
check(await switcher.count() === 13 && await page.locator('.hs-ctl-switch a[aria-current="page"]').getAttribute('href') === path, 'Switcher: thirteen links, the overview current');
await enhanced();
const shifts = await seenShifts(page);
check(shifts.sum < 0.01, `No layout shift in the page block while it loads: ${shifts.text}`);
writeFileSync(`${out}/overview.html`, await page.content());
await page.screenshot({ path: `${shots}/overview-1440.png`, fullPage: false });

// ---------- Class switch: in place, without a page load ----------
const documents = [];
page.on('request', request => {
	if (request.resourceType() === 'document' && request.frame() === page.mainFrame()) {
		documents.push(request.url());
	}
});
const fetched = [];
page.on('request', request => {
	if (request.resourceType() === 'fetch') {
		fetched.push(request.url());
	}
});
const barAligned = () => reaches(page, () => {
	const bar = document.querySelector('.hs-ctl-switch .hs-swap-bar');
	const item = document.querySelector('.hs-ctl-switch a[aria-current="page"]');
	if (!bar || !item) {
		return false;
	}
	const a = bar.getBoundingClientRect();
	const b = item.getBoundingClientRect();
	return Math.abs(a.left - b.left) < 1.5 && Math.abs(a.width - b.width) < 1.5 && Math.abs(a.bottom - b.bottom) < 1.5 && getComputedStyle(bar).borderBottomWidth === '0px' && getComputedStyle(item).backgroundColor === 'rgb(9, 56, 79)' && Math.abs(a.height - b.height) < 1.5;
});
check(await page.locator('.hs-swap[data-hs-swap="arena-card-tiers"] #hs-arena-card-tiers').count() === 1 && await page.locator('template[data-hs-swap-end="arena-card-tiers"]').count() === 1, 'The page marks its changing part');
check(await page.locator('script[src*="/hs-soft-nav/soft-nav.js"][defer]').count() === 1, 'The switch helper loads deferred');
await page.waitForFunction(() => document.querySelector('.hs-ctl-switch .hs-swap-bar'));
check(await barAligned(), 'One bar sits under the current class, filled navy like every choice');
await page.evaluate(() => { window.__softMarker = 'kept'; });
const mageLink = page.locator('.hs-ctl-switch a[href="/arena/card-tier-list/mage/"]');
const ahead = page.waitForRequest(request => request.url() === `${base}${path}mage/` && request.resourceType() === 'fetch');
await mageLink.hover();
await ahead;
check(true, 'Resting the pointer on a class fetches its page ahead');
const loadsBefore = documents.length;
await mageLink.click();
await page.waitForURL(`${base}${path}mage/`);
await page.waitForFunction(() => document.querySelector('h1').textContent.includes('Мага'));
await enhanced();
check(await page.evaluate(() => window.__softMarker) === 'kept' && documents.length === loadsBefore, 'The class switch changed the page in place, without loading a document');
check(fetched.filter(url => url === `${base}${path}mage/`).length === 1, 'The page fetched ahead is reused, not fetched again');
// The new site header is off in this stack (its own suite switches it on): when present, it marks the new page.
if (await page.locator('#hs-hdr').count()) {
	check(await page.locator('#hs-hdr a.hs-hdr__hero[href$="/arena/card-tier-list/mage/"][aria-current="page"]').count() === 2, 'The header marks the new class page');
}
check(await barAligned(), 'The bar slid to the chosen class');
check((await page.locator('h1').textContent()).trim() === 'Тир-лист карт Мага на Арене', 'Class page heading');
check((await page.title()).startsWith('Тир-лист карт Мага на Арене'), 'Class page title');
const classHtml = await (await page.request.get(page.url())).text();
const classHint = classHtml.match(/<link rel="preload" as="image"[^>]*imagesrcset="([^"]+)"/)?.[1];
check(classHint?.includes('/heads/arena-mage-960.webp') && classHtml.includes(` srcset="${classHint}"`), 'The class page preloads its own heading art');
check(await rows.count() === MAGE && (await count()).trim() === `Показано: ${MAGE} из ${MAGE}`, 'Class and neutral cards of the class');
const dual = page.locator('[data-rows] tr', { has: page.locator('a[href*="/END_022/normal_512.webp"]') });
check(await dual.count() === 1 && await dual.locator('.hs-ctl-crest').count() === 2 && await dual.getAttribute('data-k') === 'c', 'Dual-class card: on its class page with both crests, as a class card');
check(await page.locator('.hs-ctl-switch a[aria-current="page"]').getAttribute('href') === `${path}mage/`, 'Switcher marks the class');
check(await page.locator('.hs-cat-head__crumbs [aria-current="page"]').textContent() === 'Маг', 'Crumbs end with the class');
writeFileSync(`${out}/mage.html`, await page.content());
await page.screenshot({ path: `${shots}/mage-1440.png`, fullPage: false });

// Back and Forward swap the part again; the address, heading, title and current class follow.
await page.goBack();
await page.waitForURL(`${base}${path}`);
await page.waitForFunction(() => document.querySelector('h1').textContent.trim() === 'Тир-лист карт Арены Hearthstone');
check(await page.evaluate(() => window.__softMarker) === 'kept' && documents.length === loadsBefore, 'Back restores the overview in place');
check((await page.title()).startsWith('Тир-лист карт Арены Hearthstone') && await page.locator('.hs-ctl-switch a[aria-current="page"]').getAttribute('href') === path, 'Back restores the title and the current item');
await page.goForward();
await page.waitForURL(`${base}${path}mage/`);
await page.waitForFunction(() => document.querySelector('h1').textContent.includes('Мага'));
await enhanced();
check(await page.evaluate(() => window.__softMarker) === 'kept' && (await page.title()).startsWith('Тир-лист карт Мага'), 'Forward returns to the class in place');

// A slow answer: the part says it is busy, keeps its height and nothing shifts when it arrives; the swap at a 4×
// slower CPU has no long task.
await page.route(`${base}${path}warrior/`, async route => {
	await new Promise(resolve => setTimeout(resolve, 900));
	await route.continue();
});
const cdp = await context.newCDPSession(page);
await cdp.send('Emulation.setCPUThrottlingRate', { rate: 4 });
const shiftBefore = await page.evaluate(() => window.__allShift);
await page.locator('.hs-ctl-switch a[href="/arena/card-tier-list/warrior/"]').click();
await page.waitForSelector('.hs-swap.is-loading[aria-busy="true"]', { timeout: 2000 });
check(true, 'A slow answer marks the part busy');
check(await page.evaluate(() => document.querySelectorAll('.hs-swap [style*="opacity"]').length > 0 && !document.querySelector('.hs-ctl-switch').closest('[style*="opacity"]')), 'The old content dims while it waits, the switcher stays clear');
await page.waitForFunction(() => document.querySelector('h1').textContent.includes('Воина'));
await enhanced();
await page.waitForTimeout(600);
await cdp.send('Emulation.setCPUThrottlingRate', { rate: 1 });
const swapShift = await page.evaluate(before => window.__allShift - before, shiftBefore);
check(swapShift < 0.01, `No layout shift when the slow answer is swapped in: ${swapShift}`);
check(await page.evaluate(() => window.__softMarker) === 'kept', 'Still the same page after the slow switch');
await page.unroute(`${base}${path}warrior/`);
// Class pages padded to a production class page (352 rows; the live pages carry 330–360). The frame budget of
// swaps to such pages is held in perf.mjs (a container of its own).
const LARGE = 352;
const pad = async route => {
	const response = await route.fetch();
	const html = await response.text();
	const open = html.indexOf('<tbody data-rows>') + '<tbody data-rows>'.length;
	const close = html.indexOf('</tbody>', open);
	const rows = html.slice(open, close).split(/(?=<tr[\s>])/).filter(row => row.startsWith('<tr'));
	const padded = Array.from({ length: LARGE }, (_, index) => rows[index % rows.length]).join('');
	await route.fulfill({ response, body: html.slice(0, open) + padded + html.slice(close) });
};

// A newer choice wins: a slow class is dropped when another is clicked meanwhile, with one history entry only.
await page.route(`${base}${path}druid/`, async route => {
	await new Promise(resolve => setTimeout(resolve, 1500));
	await route.continue().catch(() => {});
});
const entriesBefore = await page.evaluate(() => history.length);
await page.locator('.hs-ctl-switch a[href="/arena/card-tier-list/druid/"]').click();
await page.waitForTimeout(150);
await page.locator('.hs-ctl-switch a[href="/arena/card-tier-list/hunter/"]').click();
await page.waitForURL(`${base}${path}hunter/`);
await page.waitForFunction(() => document.querySelector('h1').textContent.includes('Охотника'));
await page.waitForTimeout(1800);
check(page.url() === `${base}${path}hunter/` && (await page.locator('h1').textContent()).includes('Охотника') && await page.locator('.hs-ctl-switch a[aria-current="page"]').getAttribute('href') === `${path}hunter/`, 'The newer choice wins over a slower earlier one');
check(await page.evaluate(() => history.length) === entriesBefore + 1 && await page.evaluate(() => window.__softMarker) === 'kept', 'One history entry for the two clicks, still in place');
await page.unroute(`${base}${path}druid/`);

// Back to the page still shown while a slow swap is on its way: the swap is called off, nothing loads, nothing is added
// to history, the part is no longer dimmed or busy and the bar returns.
await page.route(`${base}${path}paladin/`, async route => {
	await new Promise(resolve => setTimeout(resolve, 1500));
	await route.continue().catch(() => {});
});
const stayEntries = await page.evaluate(() => history.length);
const stayLoads = documents.length;
await page.locator('.hs-ctl-switch a[href="/arena/card-tier-list/paladin/"]').click();
await page.waitForTimeout(400);
await page.locator('.hs-ctl-switch a[href="/arena/card-tier-list/hunter/"]').click();
await page.waitForTimeout(1800);
check(page.url() === `${base}${path}hunter/` && (await page.locator('h1').textContent()).includes('Охотника') && documents.length === stayLoads && await page.evaluate(() => history.length) === stayEntries, 'A→B→A: clicking the shown class while another loads keeps the page, with no load and no history entry');
check(await page.evaluate(() => !document.querySelector('.hs-swap.is-loading, .hs-swap[aria-busy]') && !document.querySelector('.hs-swap [style*="opacity"]') && document.querySelector('.hs-swap').style.minHeight === ''), 'A→B→A: the part is neither dimmed nor busy');
await page.waitForTimeout(300);
check(await page.locator('.hs-ctl-switch a[aria-current="page"]').getAttribute('href') === `${path}hunter/` && await barAligned(), 'A→B→A: the bar is back under the shown class');
await page.unroute(`${base}${path}paladin/`);

// A→B→A→B with B's rows still coming in: B is not left half built. The second click on A starts a swap back, the
// click on B calls it off; B takes all its rows, its page script and its address.
await page.route(`${base}${path}priest/`, pad);
const babLoads = documents.length;
await cdp.send('Emulation.setCPUThrottlingRate', { rate: 6 });
await page.locator('.hs-ctl-switch a[href="/arena/card-tier-list/priest/"]').click();
await page.waitForFunction(() => document.querySelector('h1').textContent.includes('Жреца'), null, { timeout: 30000 });
const filling = await page.evaluate(() => {
	const rowsNow = document.querySelectorAll('[data-rows] tr').length;
	document.querySelector('.hs-ctl-switch a[href="/arena/card-tier-list/hunter/"]').click();
	document.querySelector('.hs-ctl-switch a[href="/arena/card-tier-list/priest/"]').click();
	return rowsNow;
});
await page.waitForFunction(count => document.querySelectorAll('[data-rows] tr').length === count
	&& document.getElementById('hs-arena-card-tiers').classList.contains('is-enhanced'), LARGE, { timeout: 30000 });
await page.waitForTimeout(400);
await cdp.send('Emulation.setCPUThrottlingRate', { rate: 1 });
check(filling < LARGE, `A→B→A→B: the second click on A came while B's rows were still coming in (${filling} of ${LARGE})`);
check(page.url() === `${base}${path}priest/` && (await page.locator('h1').textContent()).includes('Жреца') && documents.length === babLoads, 'A→B→A→B: B stays, whole, with its address and no page load');
check(await page.evaluate(() => !document.querySelector('.hs-swap [style*="opacity"]') && document.querySelector('.hs-swap').style.minHeight === '' && !document.querySelector('.hs-swap.is-loading')), 'A→B→A→B: nothing stays dimmed, held or busy');
await page.locator('select[name="rarity"]').selectOption('epic');
await page.waitForFunction(() => new URL(location.href).searchParams.get('rarity') === 'epic');
check(await rows.evaluateAll(items => items.length > 0 && items.every(item => item.dataset.r === 'epic')), 'A→B→A→B: the filters of B work (its page script runs on the new part)');
await page.locator('select[name="rarity"]').selectOption('');
await page.waitForFunction(() => !new URL(location.href).searchParams.has('rarity'));
await page.unroute(`${base}${path}priest/`, pad);

// Back while a swap is on its way, then a click on the class still shown: the address returns to that class.
await page.route(`${base}${path}druid/`, async route => {
	await new Promise(resolve => setTimeout(resolve, 1500));
	await route.continue().catch(() => {});
});
await page.locator('.hs-ctl-switch a[href="/arena/card-tier-list/druid/"]').click();
await page.waitForTimeout(150);
await page.evaluate(() => new Promise(resolve => {
	window.addEventListener('popstate', () => {
		document.querySelector('.hs-ctl-switch a[href="/arena/card-tier-list/priest/"]').click();
		resolve();
	}, { once: true });
	history.back();
}));
await page.waitForTimeout(1800);
check(page.url() === `${base}${path}priest/` && (await page.locator('h1').textContent()).includes('Жреца') && await page.locator('.hs-ctl-switch a[aria-current="page"]').getAttribute('href') === `${path}priest/` && documents.length === babLoads, 'Back during a swap, then the shown class: the page and the address stay on that class');
await page.unroute(`${base}${path}druid/`);

// Back returns to where the reader was on the page they left.
await page.evaluate(() => window.scrollTo(0, 420));
await page.waitForTimeout(100);
await page.evaluate(() => document.querySelector('.hs-ctl-switch a[href="/arena/card-tier-list/rogue/"]').click());
await page.waitForURL(`${base}${path}rogue/`);
await page.goBack();
await page.waitForURL(`${base}${path}priest/`);
await page.waitForFunction(() => document.querySelector('h1').textContent.includes('Жреца'));
await page.waitForTimeout(400);
await reaches(page, () => Math.abs(scrollY - 420) < 2);
const backScroll = await page.evaluate(() => window.scrollY);
check(Math.abs(backScroll - 420) < 2, `Back restores the scroll position of the entry: ${backScroll}`);

// Back from deep in a production-size table: the stored scroll comes back, the view never shows an empty area or the
// sections below the table on the way (no rows shrinking away, the rows of the view arrive with the part).
await page.route(`${base}${path}shaman/`, pad);
await page.evaluate(() => document.querySelector('.hs-ctl-switch a[href="/arena/card-tier-list/shaman/"]').click());
await page.waitForURL(`${base}${path}shaman/`);
await page.waitForFunction(count => document.querySelectorAll('[data-rows] tr').length === count && document.getElementById('hs-arena-card-tiers').classList.contains('is-enhanced'), LARGE, { timeout: 30000 });
await page.evaluate(() => window.scrollTo(0, 9000));
await page.waitForTimeout(200);
const deepFrom = await page.evaluate(() => window.scrollY);
await page.evaluate(() => document.querySelector('.hs-ctl-switch a[href="/arena/card-tier-list/mage/"]').click());
await page.waitForURL(`${base}${path}mage/`);
await page.waitForFunction(() => document.querySelector('h1').textContent.includes('Мага') && document.getElementById('hs-arena-card-tiers').classList.contains('is-enhanced'));
await page.waitForTimeout(300);
await cdp.send('Emulation.setCPUThrottlingRate', { rate: 4 });
await page.evaluate(() => {
	// Every frame of the swap: is anything that follows the card table (in the part, or the footer) in view, and is
	// the view below the table's last row (an empty area)?
	window.__seen = [];
	const watch = () => {
		const table = document.querySelector('.hs-swap .hs-ctl-scroll');
		const below = [];
		for (let node = table; node && !node.matches('.hs-swap'); node = node.parentElement) {
			for (let next = node.nextElementSibling; next; next = next.nextElementSibling) {
				below.push(next);
			}
		}
		below.push(...document.querySelectorAll('.td-footer-wrap, .td-footer-template-wrap, body > footer'));
		const inView = below.filter(item => {
			const box = item.getBoundingClientRect();
			return box.height > 0 && box.top < innerHeight && box.bottom > 0;
		}).map(item => item.className || item.tagName);
		// Empty: a place holder of rows still to come, or the end of the rows, in view.
		const rows = table ? table.querySelectorAll('tbody tr:not(.hs-swap-spacer)') : [];
		const last = rows.length ? rows[rows.length - 1].getBoundingClientRect().bottom : 0;
		const hole = [...document.querySelectorAll('.hs-swap .hs-swap-spacer')].some(row => {
			const box = row.getBoundingClientRect();
			return box.height > 0 && box.top < innerHeight && box.bottom > 0;
		});
		window.__seen.push({ y: Math.round(scrollY), inView, empty: hole || last < innerHeight, back: document.querySelector('h1').textContent.includes('Шамана') });
		if (!window.__seenStop) {
			requestAnimationFrame(watch);
		}
	};
	window.__seenStop = false;
	requestAnimationFrame(watch);
});
const deepEnds = await page.evaluate(() => performance.getEntriesByName('hs-soft-nav:end').length);
await page.goBack();
await page.waitForURL(`${base}${path}shaman/`);
await page.waitForFunction(count => performance.getEntriesByName('hs-soft-nav:end').length > count, deepEnds, { timeout: 30000 });
await page.waitForTimeout(200);
const seen = await page.evaluate(() => { window.__seenStop = true; return window.__seen; });
await cdp.send('Emulation.setCPUThrottlingRate', { rate: 1 });
const deepBack = await page.evaluate(() => window.scrollY);
check(Math.abs(deepBack - deepFrom) < 4 && await page.locator('[data-rows] tr').count() === LARGE, `Back from ${deepFrom} px deep in the table restores the scroll: ${deepBack}`);
const leaked = seen.filter(frame => frame.inView.length);
check(seen.length > 3 && !leaked.length, `No section below the table enters the view during the swap back (${seen.length} frames): ${JSON.stringify(leaked.slice(0, 3))}`);
const emptyFrames = seen.filter(frame => frame.back && frame.empty);
check(!emptyFrames.length, `No empty area in view during the swap back: ${JSON.stringify(emptyFrames.slice(0, 3))}`);
await page.unroute(`${base}${path}shaman/`, pad);
await page.goto(`${base}${path}mage/`);
await enhanced();

// Rows of varied height (every third row is tall, so the place holders of rows still to come are sized by a wrong
// estimate): Back from deep in the table, and the rows in view do not move while the rows above them come in.
const padVaried = async route => {
	const response = await route.fetch();
	const html = await response.text();
	const open = html.indexOf('<tbody data-rows>') + '<tbody data-rows>'.length;
	const close = html.indexOf('</tbody>', open);
	const rows = html.slice(open, close).split(/(?=<tr[\s>])/).filter(row => row.startsWith('<tr'));
	const padded = Array.from({ length: LARGE }, (_, index) => {
		const row = rows[index % rows.length];
		return index % 3 ? row : `<tr style="height:96px"${row.slice(3)}`;
	}).join('');
	await route.fulfill({ response, body: html.slice(0, open) + padded + html.slice(close) });
};
await page.route(`${base}${path}warrior/`, padVaried);
await page.evaluate(() => document.querySelector('.hs-ctl-switch a[href="/arena/card-tier-list/warrior/"]').click());
await page.waitForURL(`${base}${path}warrior/`);
await page.waitForFunction(count => document.querySelectorAll('[data-rows] tr').length === count && document.getElementById('hs-arena-card-tiers').classList.contains('is-enhanced'), LARGE, { timeout: 30000 });
await page.evaluate(() => window.scrollTo(0, 9000));
await page.waitForTimeout(200);
await page.evaluate(() => document.querySelector('.hs-ctl-switch a[href="/arena/card-tier-list/mage/"]').click());
await page.waitForURL(`${base}${path}mage/`);
await page.waitForFunction(() => document.querySelector('h1').textContent.includes('Мага') && document.getElementById('hs-arena-card-tiers').classList.contains('is-enhanced'));
await page.waitForTimeout(300);
await cdp.send('Emulation.setCPUThrottlingRate', { rate: 4 });
await page.evaluate(() => {
	// From the first frame of the class back in view: the row in the middle of the view and where it is, every frame,
	// as painted: read after the frame's layout and the helper's own correction (a resize observer made after the
	// helper's runs after it, before the paint).
	window.__still = { row: null, top: 0, moved: [], frames: 0 };
	const read = () => {
		const seen = window.__still;
		if (document.querySelector('h1').textContent.includes('Воина')) {
			if (!seen.row) {
				const row = document.elementFromPoint(innerWidth / 2, innerHeight / 2)?.closest('tr');
				if (row && !row.classList.contains('hs-swap-spacer')) {
					seen.row = row;
					seen.top = row.getBoundingClientRect().top;
				}
			} else {
				seen.frames += 1;
				const top = seen.row.getBoundingClientRect().top;
				if (Math.abs(top - seen.top) > 2) {
					seen.moved.push({ frame: seen.frames, by: Math.round(top - seen.top), y: Math.round(scrollY) });
				}
			}
		}
	};
	const look = () => {
		const once = new ResizeObserver(() => {
			once.disconnect();
			read();
		});
		once.observe(document.body);
		if (!window.__stillStop) {
			requestAnimationFrame(look);
		}
	};
	window.__stillStop = false;
	requestAnimationFrame(look);
});
const variedEnds = await page.evaluate(() => performance.getEntriesByName('hs-soft-nav:end').length);
await page.goBack();
await page.waitForURL(`${base}${path}warrior/`);
await page.waitForFunction(count => performance.getEntriesByName('hs-soft-nav:end').length > count && !document.querySelector('.hs-swap-spacer'), variedEnds, { timeout: 30000 });
await page.waitForTimeout(200);
const still = await page.evaluate(() => {
	window.__stillStop = true;
	const seen = window.__still;
	return { found: Boolean(seen.row), connected: Boolean(seen.row?.isConnected), frames: seen.frames, moved: seen.moved.slice(0, 5), rows: document.querySelectorAll('[data-rows] tr').length };
});
await cdp.send('Emulation.setCPUThrottlingRate', { rate: 1 });
check(still.found && still.connected && still.frames > 3 && !still.moved.length && still.rows === LARGE, `Rows of varied height: the row in view stays still while the rows above it come in (${JSON.stringify(still)})`);
await page.unroute(`${base}${path}warrior/`, padVaried);
await page.goto(`${base}${path}mage/`);
await enhanced();

// ---------- Filters ----------
await page.locator('select[name="rarity"]').selectOption('epic');
await page.waitForFunction(() => new URL(location.href).searchParams.get('rarity') === 'epic');
const epic = await rows.evaluateAll(items => items.map(item => item.dataset.r));
check(epic.length > 0 && epic.every(rarity => rarity === 'epic'), 'Rarity filter keeps epic cards only');
check((await count()).includes(`Показано: ${epic.length} из ${MAGE}`), 'Count follows the filter');
await page.locator('select[name="rarity"]').selectOption('');
await page.locator('fieldset[data-field="cost"] label', { hasText: '7+' }).click();
const costs = await rows.evaluateAll(items => items.map(item => Number(item.dataset.c)));
check(costs.length > 0 && costs.every(cost => cost >= 7), 'Mana 7+ keeps the expensive cards');
await page.locator('fieldset[data-field="cost"] label', { hasText: 'Все' }).click();
await page.locator('fieldset[data-field="cards"] label', { hasText: 'Классовые' }).click();
const kinds = await rows.evaluateAll(items => items.map(item => item.dataset.k));
check(kinds.length === MAGE - fixture.counts.neutral && kinds.every(kind => kind === 'c'), 'Class cards only');
await page.locator('fieldset[data-field="cards"] label', { hasText: 'Все' }).click();
await page.locator('fieldset[data-field="tier"] label', { hasText: 'B' }).click();
check(await rows.evaluateAll(items => items.length > 0 && items.every(item => item.dataset.t === 'B')), 'Tier filter');
await page.locator('fieldset[data-field="tier"] label', { hasText: 'Все' }).click();
const firstName = (await page.locator('[data-rows] tr:not([hidden]) .hs-alg-tile__name').first().evaluate(span => span.firstChild.textContent)).trim();
const fragment = firstName.slice(0, 6).toUpperCase().replace(/Е/g, 'Ё');
await page.locator('input[name="q"]').fill(fragment);
await page.waitForFunction(text => new URL(location.href).searchParams.get('q') === text, fragment);
const found = await rows.evaluateAll(items => items.map(item => item.querySelector('.hs-alg-tile__name').firstChild.textContent.toLowerCase().replace(/ё/g, 'е')));
check(found.length > 0 && found.every(name => name.includes(firstName.slice(0, 6).toLowerCase().replace(/ё/g, 'е'))), 'Search ignores case and «ё»: ' + fragment);
await page.locator('input[name="q"]').fill('нет такой карты');
await page.waitForFunction(() => !document.querySelector('[data-empty]').hidden);
check(await rows.count() === 0 && await page.locator('[data-empty]').isVisible(), 'Empty result says so, with a reset link');
await page.locator('[data-empty] [data-reset]').click();
check(await rows.count() === MAGE && new URL(page.url()).search === '', 'Reset clears filters and the address');

// ---------- Sorting ----------
await page.locator('thead [data-sort="pick"]').click();
await page.waitForFunction(() => new URL(location.href).searchParams.get('sort') === 'pick');
const parse = text => Number(text.replace(/[\s %]/g, '').replace(',', '.'));
const picks = (await rows.evaluateAll(items => items.map(item => item.cells[3].textContent))).map(parse).filter(Number.isFinite);
check(picks.length > 40 && picks.every((value, index) => index === 0 || picks[index - 1] >= value), 'Sorted by pick rate, highest first');
check(await page.locator('thead th[aria-sort="descending"] [data-sort="pick"]').count() === 1 && await page.locator('select[name="sort"]').inputValue() === 'pick', 'Sort shown on the column and in the select');
await page.locator('thead [data-sort="pick"]').click();
const ascending = (await rows.evaluateAll(items => items.map(item => item.cells[3].textContent))).map(parse).filter(Number.isFinite);
check(ascending.every((value, index) => index === 0 || ascending[index - 1] <= value) && new URL(page.url()).searchParams.get('order') === 'asc', 'A second click reverses the order');
await page.locator('thead [data-sort="name"]').click();
const names = await rows.evaluateAll(items => items.map(item => item.querySelector('.hs-alg-tile__name').firstChild.textContent.trim()));
check(names.every((name, index) => index === 0 || names[index - 1].localeCompare(name, 'ru') <= 0), 'Sorted by name');

// A shared filtered address opens filtered from the server and is not indexed.
await page.goto(`${base}${path}mage/?rarity=common&sort=wr&order=asc`);
await enhanced();
const shared = await page.evaluate(() => [...document.querySelectorAll('[data-rows] tr')].filter(row => !row.hidden).map(row => row.dataset.r));
check(shared.length > 0 && shared.every(rarity => rarity === 'common') && await page.locator('select[name="rarity"]').inputValue() === 'common', 'Shared filtered link restores the filter');
const filteredRobots = await headValue(page, 'meta[name="robots"]');
check(String(filteredRobots).includes('noindex') && String(filteredRobots).includes('follow'), 'Filtered address is noindex, follow: ' + filteredRobots);
await page.goto(`${base}${path}mage/`);
await enhanced();

// ---------- Keyboard ----------
await page.locator('body').press('/');
check(await page.evaluate(() => document.activeElement && document.activeElement.name === 'q'), 'Slash focuses the search');
await page.locator('fieldset[data-field="tier"] input[value=""]').focus();
await page.keyboard.press('ArrowRight');
const tierChosen = await page.locator('fieldset[data-field="tier"] input:checked').inputValue();
check(tierChosen === 'S' && await rows.evaluateAll(items => items.every(item => item.dataset.t === 'S')), 'Tier chosen with the arrow keys');
check(await page.evaluate(() => getComputedStyle(document.activeElement.nextElementSibling).outlineStyle) === 'solid', 'Visible focus on the segment');
await page.keyboard.press('ArrowLeft');
await page.locator('thead [data-sort="wr"]').focus();
check(await page.evaluate(() => getComputedStyle(document.activeElement).outlineStyle) === 'solid', 'Visible focus on a column header');

// ---------- Preview and lightbox ----------
const tile = page.locator('[data-rows] tr:not([hidden]) .hs-alg-tile').first();
await tile.hover();
const preview = page.locator('.hs-ctl-preview');
await preview.waitFor({ state: 'visible' });
check(/^https:\/\/api\.hs-manacost\.ru\/v1\/renders\/[A-Za-z0-9_]+\/normal_256\.webp\?v=\w+(?:#\w+)?$/.test(await preview.locator('img').getAttribute('src')), 'Hover shows the rendered card');
await page.keyboard.press('Escape');
check(!(await preview.isVisible()), 'Escape hides the preview');
await tile.click();
const lightbox = page.locator('dialog.hs-lightbox[open]');
await lightbox.waitFor();
check(true, 'A click opens the card full size in the site lightbox');
await page.keyboard.press('Escape');
await lightbox.waitFor({ state: 'detached' }).catch(() => lightbox.waitFor({ state: 'hidden' }));

// ---------- Widths ----------
// Every word of a label stays on one line: «Чернокнижник» and «56,5%» never break in the middle.
const wholeWords = labels => labels.length > 0 && labels.every(label => {
	const range = document.createRange();
	const text = label.firstChild;
	return [...text.data.matchAll(/\S+/g)].every(word => {
		range.setStart(text, word.index);
		range.setEnd(text, word.index + word[0].length);
		return range.getClientRects().length === 1;
	});
});
for (const [route, name] of [[path, 'overview'], [`${path}mage/`, 'mage']]) {
	await page.goto(`${base}${route}`);
	await enhanced();
	for (const width of [320, 390, 768, 1024, 1440]) {
		await page.setViewportSize({ width, height: 900 });
		check(await overflow(page) <= 0, `No horizontal page scroll on ${name} at ${width}px`);
		check(await page.locator('.hs-ctl-seg label input:not(:checked) + span').evaluateAll(labels =>
			labels.length > 0 && labels.every(label => {
				const range = document.createRange();
				range.selectNodeContents(label.firstChild);
				const text = range.getBoundingClientRect();
				const box = label.getBoundingClientRect();
				return parseFloat(getComputedStyle(label).borderBottomWidth) > 0 &&
					Math.abs(box.top + box.bottom - text.top - text.bottom) <= 4;
			})
		), `Filter labels are centered inside a complete border on ${name} at ${width}px`);
		if (width >= 768) {
			check(await page.locator('.hs-ctl-switch__name').evaluateAll(wholeWords), `Whole class names in the switcher on ${name} at ${width}px`);
		}
		if (name === 'overview') {
			check(await page.locator('.hs-ctl-best b').evaluateAll(wholeWords), `Whole win rates of the best cards at ${width}px`);
		}
		if (width === 320) {
			check(await page.locator('[data-field="cost"] label').evaluateAll(labels =>
				labels.length === 9 && labels[7].offsetTop === labels[8].offsetTop
			), 'Mana 7+ stays with the other costs on ' + name);
		}
		const first = await page.locator('[data-rows] tr').first().evaluate(row => {
			const tier = row.cells[0].getBoundingClientRect();
			const card = row.cells[1].getBoundingClientRect();
			const wr = row.cells[2].getBoundingClientRect();
			return { tier: tier.width > 0, card: card.right <= document.documentElement.clientWidth, wr: wr.left < document.documentElement.clientWidth };
		});
		check(first.tier && first.card && first.wr, `Tier, card and deck win rate visible without scrolling on ${name} at ${width}px`);
		if (name === 'mage' && [390, 1440].includes(width) || name === 'overview' && width === 390) {
			await page.screenshot({ path: `${shots}/${name}-${width}.png`, fullPage: false });
		}
	}
	await page.setViewportSize({ width: 1440, height: 1000 });
}
// The figures scroll inside the table at 390px; tier and card stay pinned.
await page.setViewportSize({ width: 390, height: 900 });
for (const width of [320, 390]) {
	await page.setViewportSize({ width, height: 900 });
	await page.locator('thead [data-sort="name"]').focus();
	for (let column = 0; column < 8; column += 1) {
		await page.keyboard.press('Tab');
		check(await page.evaluate(() => {
			const link = document.activeElement;
			const scroll = link.closest('.hs-ctl-scroll');
			if (!scroll || !link.matches('thead [data-sort]')) return false;
			const rect = link.getBoundingClientRect();
			const pinnedEdge = scroll.querySelector('thead th:nth-child(2)').getBoundingClientRect().right;
			return rect.left >= pinnedEdge - 1 && rect.right <= scroll.getBoundingClientRect().right + 1;
		}), 'Focused metric visible at ' + width + 'px, column ' + column);
	}
	for (const key of ['games', 'offer', 'wr']) {
		await page.locator('select[name="sort"]').selectOption(key);
		const visible = await page.locator('thead th[aria-sort]').evaluate((cell, sort) => {
			const scroll = cell.closest('.hs-ctl-scroll');
			const pinnedEdge = cell.parentElement.cells[1].getBoundingClientRect().right;
			const rightEdge = scroll.getBoundingClientRect().left + scroll.clientLeft + scroll.clientWidth;
			const rect = cell.getBoundingClientRect();
			return cell.querySelector('[data-sort]').dataset.sort === sort
				&& rect.left >= pinnedEdge - 1 && rect.right <= rightEdge + 1;
		}, key);
		check(visible, 'Selected metric fully visible at ' + width + 'px: ' + key);
	}
}
const pinned = await page.evaluate(() => {
	const scroll = document.querySelector('.hs-ctl-scroll');
	const card = document.querySelector('[data-rows] tr th');
	const before = card.getBoundingClientRect().left;
	scroll.scrollLeft = 300;
	const after = card.getBoundingClientRect().left;
	scroll.scrollLeft = 0;
	return { scrolls: scroll.scrollWidth > scroll.clientWidth, before, after };
});
check(pinned.scrolls && Math.abs(pinned.before - pinned.after) < 1, 'Figures scroll inside the table, the card column stays');
await page.setViewportSize({ width: 1440, height: 1000 });

// ---------- Dark theme ----------
await page.evaluate(() => { try { localStorage.setItem('hs-color-scheme', 'dark'); } catch { /* private mode */ } });
for (const [route, name] of [[`${path}mage/`, 'mage'], [path, 'overview']]) {
	await page.goto(`${base}${route}`);
	await enhanced();
	const dark = await page.evaluate(() => ({
		theme: document.documentElement.dataset.hsTheme || '',
		cell: getComputedStyle(document.querySelector('[data-rows] td')).backgroundColor,
		ink: getComputedStyle(document.querySelector('[data-rows] td:nth-child(4)')).color,
		filters: getComputedStyle(document.querySelector('.hs-ctl-filters')).backgroundColor,
	}));
	check(dark.theme === 'dark', 'Dark theme applied from the saved choice');
	check(!/rgb\(2[3-5]\d, 2[3-5]\d, 2[3-5]\d\)/.test(dark.cell) && !/rgb\(2[3-5]\d, 2[3-5]\d, 2[3-5]\d\)/.test(dark.filters), `Dark theme keeps the table and filters dark on ${name}: ${JSON.stringify(dark)}`);
	check(/rgb\((2[0-5]\d|1[5-9]\d), /.test(dark.ink), 'Light figures in the dark theme: ' + dark.ink);
	await page.screenshot({ path: `${shots}/${name}-dark-1440.png`, fullPage: false });
	await page.setViewportSize({ width: 390, height: 900 });
	await page.screenshot({ path: `${shots}/${name}-dark-390.png`, fullPage: false });
	await page.setViewportSize({ width: 1440, height: 1000 });
}
await page.evaluate(() => { try { localStorage.removeItem('hs-color-scheme'); } catch { /* private mode */ } });

// ---------- Without JavaScript ----------
const plain = await browser.newContext({ viewport: { width: 1440, height: 1000 }, javaScriptEnabled: false });
await stubArt(plain);
const plainPage = await plain.newPage();
await plainPage.goto(`${base}${path}mage/`);
check(await plainPage.locator('.hs-ctl-apply').isVisible() && await plainPage.locator('[data-rows] tr').count() === MAGE, 'Without JavaScript: the whole table and a submit button');
await plainPage.locator('fieldset[data-field="tier"] label', { hasText: 'A' }).click();
await plainPage.locator('.hs-ctl-apply').click();
await plainPage.waitForURL(/tier=A/);
check(await plainPage.locator('[data-rows] tr:not([hidden])').evaluateAll(items => items.length > 0 && items.every(item => item.dataset.t === 'A')), 'Without JavaScript the form filters on the server');
await plainPage.locator('thead [data-sort="games"]').click();
await plainPage.waitForURL(/sort=games/);
const games = (await plainPage.locator('[data-rows] tr').evaluateAll(items => items.map(item => item.cells[9].textContent))).map(parse).filter(Number.isFinite);
check(games.every((value, index) => index === 0 || games[index - 1] >= value), 'Without JavaScript the headers sort on the server');
await plain.close();

// ---------- Reduced motion: the switch changes at once ----------
const calm = await browser.newContext({ viewport: { width: 1440, height: 1000 }, reducedMotion: 'reduce' });
await stubArt(calm);
const calmPage = await calm.newPage();
calmPage.on('pageerror', e => report.errors.push(e.message));
await calmPage.goto(`${base}${path}`);
await calmPage.waitForFunction(() => document.querySelector('.hs-ctl-switch .hs-swap-bar'));
await calmPage.evaluate(() => { window.__softMarker = 'kept'; });
await calmPage.locator('.hs-ctl-switch a[href="/arena/card-tier-list/druid/"]').click();
const calmState = await calmPage.evaluate(() => ({
	moving: document.querySelector('.hs-swap-bar').classList.contains('is-moving'),
	duration: getComputedStyle(document.querySelector('.hs-swap-bar')).transitionDuration,
	faded: [...document.querySelectorAll('.hs-swap [style*="transition"]')].length,
}));
check(!calmState.moving && calmState.duration === '0s' && calmState.faded === 0, 'Reduced motion: no sliding bar and no fade: ' + JSON.stringify(calmState));
await calmPage.waitForURL(`${base}${path}druid/`);
await calmPage.waitForFunction(() => document.querySelector('h1').textContent.includes('Друида'));
check(await calmPage.evaluate(() => window.__softMarker) === 'kept', 'Reduced motion: still switched in place');
await calm.close();

// ---------- Without JavaScript the class links are plain page loads ----------
const plainNav = await browser.newContext({ viewport: { width: 1440, height: 1000 }, javaScriptEnabled: false });
await stubArt(plainNav);
const plainNavPage = await plainNav.newPage();
await plainNavPage.goto(`${base}${path}`);
await plainNavPage.locator('.hs-ctl-switch a[href="/arena/card-tier-list/rogue/"]').click();
await plainNavPage.waitForURL(`${base}${path}rogue/`);
check((await plainNavPage.locator('h1').textContent()).includes('Разбойника'), 'Without JavaScript the class link loads the class page');
await plainNav.close();

// ---------- Routes ----------
const redirect = await context.request.get(`${base}/arena/card-tier-list/mage?rarity=epic`, { maxRedirects: 0 });
check(redirect.status() === 301 && redirect.headers().location.endsWith('/arena/card-tier-list/mage/?rarity=epic'), 'Path without the slash redirects with its filters');
response = await page.goto(`${base}/arena/card-tier-list/pirate/`);
check(response.status() === 404 && await page.locator('#hs-arena-card-tiers').count() === 0, 'Unknown class is a 404');
response = await page.goto(`${base}/?hs_arena_card_tiers=all`);
check(await page.locator('#hs-arena-card-tiers').count() === 0, 'A query parameter cannot open the page elsewhere');
for (const key of ['death-knight', 'demon-hunter', 'druid', 'hunter', 'paladin', 'priest', 'rogue', 'shaman', 'warlock', 'warrior', 'neutral']) {
	const answer = await context.request.get(`${base}${path}${key}/`);
	const html = await answer.text();
	check(answer.status() === 200 && (html.match(/<h1/g) || []).length === 1, `Class page ${key} answers with one heading`);
}

check(report.api.length === 0, 'The browser never calls the Data API');
check(report.art > 0, 'Card art requested from the art host');
check(report.errors.length === 0, 'No page errors: ' + report.errors.join('; '));
writeFileSync(`${out}/report.json`, JSON.stringify(report, null, 2));
await browser.close();
console.log(`arena-card-tiers browser: ${report.checks.length} checks passed`);
