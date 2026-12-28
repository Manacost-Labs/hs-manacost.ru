// Arena card tier list: the frame budget of switching to production-size class pages in place (hs-soft-nav).
// Runs in a container of its own with two CPUs (ops/integration/arena-card-tiers.sh): under a one-CPU quota the
// browser's compositor, GPU and network threads use up the quota and the page's main thread stops for up to 100 ms at
// random, inside whatever task runs then; a per-frame budget there measures the quota, not the page. The slow phone is
// modelled by CPU throttling (4×, HS_PERF_CPU for another rate).
import { frameBudget } from '../support/frame-budget.mjs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const path = '/arena/card-tier-list/';
const out = '.artifacts/arena-card-tiers';
const shots = `${out}/screenshots`;
mkdirSync(shots, { recursive: true });
await frameBudget(async index => {
	const report = { errors: [], checks: [], notes: [], art: 0, api: [] };
	const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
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


	const browser = await launchFixtureBrowser({ headless: true });
	const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
	await stubArt(context);
	await context.addInitScript(() => {
		window.__ctlShift = 0;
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
						fn: script.sourceFunctionName || '',
						char: script.sourceCharPosition,
					})),
				});
			}
		}).observe({ type: 'long-animation-frame', buffered: true });
		// Rows of each table and the title the moment a new part goes into the page.
		window.__inserted = [];
		new MutationObserver(records => {
			for (const record of records) {
				record.addedNodes.forEach(node => {
					if (node.nodeType === 1 && node.matches('.hs-swap')) {
						window.__inserted.push({ rows: [...node.querySelectorAll('tbody')].map(body => body.rows.length), title: node.querySelector('h1')?.textContent || '' });
					}
				});
			}
		}).observe(document, { childList: true, subtree: true });
		new PerformanceObserver(list => {
			for (const entry of list.getEntries()) {
				if (!entry.hadRecentInput && entry.sources.some(source => source.node && source.node.closest && source.node.closest('#hs-arena-card-tiers'))) {
					window.__ctlShift += entry.value;
				}
			}
		}).observe({ type: 'layout-shift', buffered: true });
	});
	const page = await context.newPage();
	page.on('pageerror', e => report.errors.push(e.message));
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
	await page.goto(`${base}${path}mage/`);
	await page.waitForFunction(() => document.getElementById('hs-arena-card-tiers').classList.contains('is-enhanced'));
	await page.waitForTimeout(500);
	const cdp = await context.newCDPSession(page);
	// Three swaps to class pages padded to a production class page (352 rows; the live pages carry 330–360), at 4× CPU
	// (HS_PERF_CPU sets another rate: the CI runner is the reference, a faster machine checks at 6× for headroom).
	const RATE = Number(process.env.HS_PERF_CPU || 4);
	check(await page.evaluate(() => PerformanceObserver.supportedEntryTypes.includes('long-animation-frame')), 'The browser reports long animation frames (the frame budget below measures them)');
	const LARGE_PAGES = [['shaman', 'Шамана'], ['warlock', 'Чернокнижника'], ['death-knight', 'Рыцаря смерти']];
	for (const [key] of LARGE_PAGES) {
		await page.route(`${base}${path}${key}/`, pad);
	}
	const ends = () => page.evaluate(() => [performance.getEntriesByName('hs-soft-nav:end').length, performance.getEntriesByName('hs-card-tiers:ranked').length]);
	// Each measured swap: from the moment of the act until the swap has ended and the page script has read and ranked
	// every row, plus a frame.
	const spans = [];
	const swapWith = async (name, act) => {
		const before = await ends();
		await cdp.send('Emulation.setCPUThrottlingRate', { rate: RATE });
		const from = await page.evaluate(() => performance.now());
		await act();
		await page.waitForFunction(([text, count]) => document.querySelector('h1').textContent.includes(text)
			&& performance.getEntriesByName('hs-soft-nav:end').length > count[0]
			&& performance.getEntriesByName('hs-card-tiers:ranked').length > count[1], [name, before], { timeout: 30000 });
		spans.push([from, await page.evaluate(() => Math.max(...['hs-soft-nav:end', 'hs-card-tiers:ranked'].map(mark => performance.getEntriesByName(mark).at(-1).startTime)) + 20)]);
		await page.waitForTimeout(400);
		await cdp.send('Emulation.setCPUThrottlingRate', { rate: 1 });
	};
	for (const [key, name] of LARGE_PAGES) {
		await swapWith(name, () => page.locator(`.hs-ctl-switch a[href="/arena/card-tier-list/${key}/"]`).click());
		check(await page.locator('[data-rows] tr').count() === LARGE, `The production-size page arrives whole: ${LARGE} rows (${key})`);
	}
	// More swaps with the reader deep in the table, under the same budget. A click from the bottom of a filtered table
	// (hidden rows have no height).
	await page.locator('select[name="rarity"]').selectOption('epic');
	await page.waitForFunction(() => new URL(location.href).searchParams.get('rarity') === 'epic');
	await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
	await page.waitForTimeout(200);
	await swapWith('Шамана', () => page.evaluate(() => document.querySelector('.hs-ctl-switch a[href="/arena/card-tier-list/shaman/"]').click()));
	check(await page.locator('[data-rows] tr').count() === LARGE, 'A click from the bottom of a filtered table: the new page arrives whole');
	// A click near the top, a scroll deep into the new class, Back: the view goes back up to the stored scroll.
	await page.evaluate(() => window.scrollTo(0, 238));
	await page.waitForTimeout(200);
	await swapWith('Чернокнижника', () => page.evaluate(() => document.querySelector('.hs-ctl-switch a[href="/arena/card-tier-list/warlock/"]').click()));
	await page.evaluate(() => window.scrollTo(0, 9200));
	await page.waitForTimeout(300);
	await swapWith('Шамана', () => page.goBack());
	const backAt = await page.evaluate(() => window.scrollY);
	check(Math.abs(backAt - 238) < 4 && await page.locator('[data-rows] tr').count() === LARGE, `Back from 9200 px to a class left near the top restores its scroll: ${backAt}`);
	// Deep Back: a class left at 9000 px, another class, Back: the class comes back at 9000 px.
	await page.evaluate(() => window.scrollTo(0, 9000));
	await page.waitForTimeout(300);
	await swapWith('Рыцаря смерти', () => page.evaluate(() => document.querySelector('.hs-ctl-switch a[href="/arena/card-tier-list/death-knight/"]').click()));
	await swapWith('Шамана', () => page.goBack());
	const deepAt = await page.evaluate(() => window.scrollY);
	check(Math.abs(deepAt - 9000) < 4 && await page.locator('[data-rows] tr').count() === LARGE, `Back to a class left at 9000 px restores its scroll: ${deepAt}`);
	// Overtake: a click from 9000 px, and a second click while the first part is in the page and still taking its rows.
	// The second swap trims that part as it stands at the trim: every frame shows rows in the middle of the view (never a
	// place holder or an empty area), and the kept height goes once the second part is whole.
	const overtake = await (async () => {
		let state = null;
		await swapWith('Рыцаря смерти', async () => {
			state = await page.evaluate(() => new Promise(resolve => {
				window.__holes = [];
				let clicked = false;
				const look = () => {
					const swap = document.querySelector('.hs-swap');
					const filling = document.querySelector('h1').textContent.includes('Чернокнижника') && !!swap.querySelector('.hs-swap-spacer');
					if (!clicked && filling) {
						clicked = true;
						document.querySelector('.hs-ctl-switch a[href="/arena/card-tier-list/death-knight/"]').click();
						resolve({ filling, rows: swap.querySelectorAll('[data-rows] tr:not(.hs-swap-spacer)').length });
					}
					if (clicked) {
						const row = document.elementFromPoint(innerWidth / 2, innerHeight / 2)?.closest('tr');
						if (!row || row.classList.contains('hs-swap-spacer')) {
							window.__holes.push({ y: Math.round(scrollY), at: row ? 'spacer' : document.elementFromPoint(innerWidth / 2, innerHeight / 2)?.className || 'none', h1: document.querySelector('h1').textContent.trim().slice(-20) });
						}
					}
					if (!document.querySelector('h1').textContent.includes('Рыцаря смерти') || swap.querySelector('.hs-swap-spacer') || !clicked) {
						requestAnimationFrame(look);
					}
				};
				document.querySelector('.hs-ctl-switch a[href="/arena/card-tier-list/warlock/"]').click();
				requestAnimationFrame(look);
			}));
		});
		return state;
	})();
	const after = await page.evaluate(() => ({ holes: window.__holes, rows: document.querySelectorAll('[data-rows] tr').length, spacers: document.querySelectorAll('.hs-swap-spacer').length, min: document.querySelector('.hs-swap').style.minHeight }));
	check(overtake.filling && overtake.rows < LARGE && !after.holes.length && after.rows === LARGE && !after.spacers && after.min === '', `A swap overtaking a part still taking its rows: rows in view every frame, the new part whole, the kept height gone: ${JSON.stringify({ ...overtake, ...after, holes: after.holes.slice(0, 3) })}`);
	for (const [key] of LARGE_PAGES) {
		await page.unroute(`${base}${path}${key}/`, pad);
	}
	// Frame budget of the nine production-size swaps (the act until the page script has ranked every row, plus a
	// frame): in each long animation frame, the script time of the switch helper and the page script, the layout they
	// force and the blocking time of the frame. Every swap keeps our script within 50 ms a frame and forced layout within
	// 15 ms; blocking time and render-only frames are reported. The worst frames are reported with their scripts.
	const OURS = /^(hs-soft-nav\/soft-nav\.js|hs-arena-card-tiers\/card-tiers\.js)$/;
	const budget = await page.evaluate(found => found.map(([from, to]) => window.__frames.filter(frame => frame.start + frame.duration >= from && frame.start <= to)), spans);
	const perSwap = budget.map(all => {
		// Frames of the swap: those running our scripts, and render-only ones (the rows put in); frames of other scripts
		// (ads, counters) are not ours to budget.
		const frames = all.filter(frame => !frame.scripts.length || frame.scripts.some(script => OURS.test(script.source)));
		const ours = frames.map(frame => frame.scripts.filter(script => OURS.test(script.source)).reduce((sum, script) => sum + script.duration, 0));
		const worst = [...frames].sort((a, b) => b.blocking - a.blocking)[0];
		const heaviest = frames[ours.indexOf(Math.max(0, ...ours))];
		return {
			heaviest: heaviest ? `frame ${Math.round(heaviest.duration)}, render ${Math.round(heaviest.render)}; ${heaviest.scripts.map(script => `${script.invoker} ${script.source} ${Math.round(script.duration)}`).join(', ')}` : 'none',
			script: Math.max(0, ...ours),
			render: Math.max(0, ...frames.map(frame => frame.render)),
			blocking: worst ? worst.blocking : 0,
			forced: Math.max(0, ...frames.flatMap(frame => frame.scripts.filter(script => script.source.startsWith('hs-soft-nav/')).map(script => script.forced))),
			forcedAt: frames.flatMap(frame => frame.scripts.filter(script => script.source.startsWith('hs-soft-nav/')).map(script => ({ frame, script })))
				.sort((a, b) => b.script.forced - a.script.forced).slice(0, 1)
				.map(({ frame, script }) => `${Math.round(script.forced)} ms forced in ${script.invoker} ${script.source} ${script.fn || '(anonymous)'}@${script.char} (script ${Math.round(script.duration)}, frame ${Math.round(frame.duration)})`)[0] || 'none',
			worst: worst ? `${Math.round(worst.blocking)} ms blocking (frame ${Math.round(worst.duration)}, render ${Math.round(worst.render)}, style+layout ${Math.round(worst.style)}; ${worst.scripts.map(script => `${script.invoker} ${script.source} ${Math.round(script.duration)}/${Math.round(script.forced)} forced`).join(', ') || 'no script'})` : 'no long frame',
		};
	});
	report.notes.push(`Production-size swaps at ${RATE}× CPU (${LARGE} rows): our script per frame ${perSwap.map(item => Math.round(item.script)).join(', ')} ms; most blocking per swap ${perSwap.map(item => Math.round(item.blocking)).join(', ')} ms; forced layout ${perSwap.map(item => Math.round(item.forced)).join(', ')} ms; longest render per swap ${perSwap.map(item => Math.round(item.render)).join(', ')} ms`);
	perSwap.forEach((item, index) => report.notes.push(`Worst frame of swap ${index + 1}: ${item.worst}; most script: ${item.heaviest}; most forced: ${item.forcedAt}`));
	console.log(report.notes.slice(-10).join('\n'));
	check(perSwap.length === 9, `Each measured swap marks its span: ${perSwap.length}`);
	// The measurement is not blind: a swap whose own work stays under what the browser reports (scripts under 5 ms, frames
	// under 50 ms) reads 0 here, so the attribution itself is proven on a known script: 80 ms of work served from the
	// helper's own address must come through the same observer, source parsing and pattern as our scripts.
	const probeUrl = `${base}/wp-content/mu-plugins/hs-soft-nav/soft-nav.js?attribution-probe`;
	await page.route(probeUrl, route => route.fulfill({ status: 200, contentType: 'text/javascript', body: '{ const until = performance.now() + 80; while (performance.now() < until) {} }' }));
	const probeFrom = await page.evaluate(() => performance.now());
	await page.evaluate(src => new Promise((resolve, reject) => {
		const script = document.createElement('script');
		script.src = src;
		script.onload = () => setTimeout(resolve, 300);
		script.onerror = () => reject(new Error(`The attribution probe did not load: ${src}`));
		document.head.append(script);
	}), probeUrl);
	const probe = await page.evaluate(from => window.__frames.filter(frame => frame.start + frame.duration >= from).flatMap(frame => frame.scripts), probeFrom);
	check(probe.some(script => OURS.test(script.source) && script.duration >= 50), `The frame budget sees our scripts: a known 80 ms script of the helper is measured (${JSON.stringify(probe.map(script => [script.source, Math.round(script.duration)]))})`);
	await page.unroute(probeUrl);
	// Our script time is gated on every swap. Blocking time is reported only: in the suite's one-CPU container every
	// frame that paints this page at 4× costs 50–70 ms with no script at all, so a blocking bound would measure the
	// container, not the swap.
	const forced = Math.max(...perSwap.map(item => item.forced));
	// Render-only frames of the swaps against frames that repaint the same page with no swap (the table's background
	// changes a frame at a time): p90 of each. Reported, not gated: the paint cost of this container varies run to run.
	const baseFrom = await page.evaluate(() => performance.now());
	await cdp.send('Emulation.setCPUThrottlingRate', { rate: RATE });
	await page.evaluate(() => new Promise(resolve => {
		const table = document.querySelector('.hs-ctl-table');
		let left = 12;
		const step = () => {
			table.style.backgroundColor = left % 2 ? 'rgba(0, 0, 0, 0.002)' : '';
			left -= 1;
			if (left > 0) {
				requestAnimationFrame(step);
			} else {
				table.style.backgroundColor = '';
				setTimeout(resolve, 200);
			}
		};
		requestAnimationFrame(step);
	}));
	await cdp.send('Emulation.setCPUThrottlingRate', { rate: 1 });
	const p90 = values => {
		const sorted = [...values].sort((a, b) => a - b);
		return sorted.length ? sorted[Math.min(sorted.length - 1, Math.ceil(sorted.length * 0.9) - 1)] : 0;
	};
	const baseline = await page.evaluate(from => window.__frames.filter(frame => frame.start >= from && !frame.scripts.length).map(frame => frame.duration), baseFrom);
	const renderOnly = budget.flatMap(all => all.filter(frame => !frame.scripts.length).map(frame => frame.duration));
	// LoAF lists only frames over 50 ms; a repaint that stays under that counts as 50.
	const baseP90 = Math.max(50, p90(baseline));
	const swapP90 = p90(renderOnly);
	report.notes.push(`Render-only frames at ${RATE}× CPU: p90 ${Math.round(swapP90)} ms during the swaps (${renderOnly.length} frames) against ${Math.round(baseP90)} ms repainting the same page with no swap (${baseline.length} long frames); ${swapP90 - baseP90 <= 20 ? 'within' : 'over'} the 20 ms allowance`);
	console.log(report.notes.slice(-1).join('\n'));
	// Each new part goes in with the rows of the view and one screen more; the rest follows a batch per frame.
	const inserted = (await page.evaluate(() => window.__inserted)).slice(-9).map(item => item.rows);
	check(inserted.length === 9 && inserted.every(bodies => bodies.length === 1 && bodies[0] >= 10 && bodies[0] <= 60), `Each swap puts in the rows of the view and one screen more first, the rest later: ${JSON.stringify(inserted)}`);
	check((await page.locator('.hs-swap-status[role="status"][aria-live="polite"]').textContent()).startsWith('Тир-лист карт Рыцаря смерти'), 'The new title is read out through a polite status line');
	check(report.errors.length === 0, `No page errors: ${report.errors.join(' | ')}`);
	writeFileSync(`${out}/perf${index === 1 ? '' : '-' + index}.json`, JSON.stringify(report, null, 2));
	await browser.close();
	console.log(`arena-card-tiers perf: ${report.checks.length} checks passed`);
	return { script: Math.max(...perSwap.map(item => item.script)), forced };
}, { script: 50, forced: 15 }, 11, { stopOnMajority: true });
