// Archetype filters in place: history, slow, aborted and repeated answers, layout shift, page views and the
// frame budget of a swap. The deck view switch and the lightbox have theirs in perf.mjs.
import { reaches } from '../support/interaction.mjs';
import { judgesTime } from '../support/frame-budget.mjs';
import { afterSwap, base, check, context, finish, page, report, swapsOf } from './suite.mjs';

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
let swaps = await swapsOf(page);
await period('Неделя').click();
await afterSwap(page, swaps);
check(/period=week/.test(page.url()) && (await page.locator('#hs-archetypes .hs-arch-switch__group').nth(1).locator('[aria-current]').textContent()) === 'Неделя', 'Period link swaps the view');
check(await reaches(page, () => [...document.querySelectorAll('#hs-archetypes .hs-arch-formats, #hs-archetypes .hs-arch-switch__group')].every(group => {
	const current = group.querySelector('[aria-current]').getBoundingClientRect();
	const line = group.querySelector('.hs-arch-ind').getBoundingClientRect();
	return ['left', 'width', 'height', 'bottom'].every(side => Math.abs(Math.round(line[side] - current[side])) < 2);
})), 'The selection fills the current option of every group');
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
check(await reaches(page, () => document.querySelector('#hs-archetypes .hs-arch-switch__group [aria-current]').textContent === 'Легенда'), 'Forward after it still leads to the entry kept');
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

await finish();
