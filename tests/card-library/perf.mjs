// Card library: the frame budget of swapping a list in place. Runs in a container of its own with two CPUs
// (ops/integration/card-library.sh): under a one-CPU quota the browser's compositor, GPU and network threads use up
// the quota and stop the page's main thread for up to 100 ms at random, inside whatever task runs then, so a
// per-frame budget there measures the quota, not the page. The slow phone is modelled by CPU throttling (4×;
// HS_PERF_CPU sets another rate, e.g. 6 for headroom on a fast machine).
import { fastDispatch, forcedLayouts, frameMetrics, limits } from './frame-metrics.mjs';
import { frameBudget, judgesTime } from '../support/frame-budget.mjs';
import { interactionFrames, waitForPaint } from '../support/interaction.mjs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';
import { stubArt } from './support.mjs';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const out = '.artifacts/card-library';
mkdirSync(out, { recursive: true });
const RATE = Number(process.env.HS_PERF_CPU || 4);
// Diagnostic only. Do not discard slow runs or adjust the thresholds for CPU pressure.
function cpu() {
	const read = name => {
		try { return readFileSync('/sys/fs/cgroup/' + name, 'utf8').trim(); }
		catch { return ''; } // cgroup v2 is optional outside Actions.
	};
	return {
		cpus: read('cpuset.cpus.effective'), quota: read('cpu.max'),
		throttled: Number(read('cpu.stat').match(/^throttled_usec (\d+)/m)?.[1]),
		pressure: Number(read('cpu.pressure').match(/^some .*total=(\d+)/m)?.[1]),
		time: performance.now(),
	};
}

// Fixed before sampling: no retries until green. A majority requires six full runs.
const samples = 11;
// Reuse the browser process, but isolate each sample's session, cache and document.
const browser = await launchFixtureBrowser({ headless: true });
async function measure(index) {
	const report = { rate: RATE, errors: [], checks: [] };
	const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };

	const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
	await stubArt(context, base);
	const page = await context.newPage();
	page.on('pageerror', e => report.errors.push(e.message));
	const painted = () => waitForPaint(page, '#hs-card-library');
	const settled = async () => {
		await page.waitForFunction(() => !document.documentElement.hasAttribute('data-hscl-busy') &&
			!document.querySelector('#hs-card-library.hscl-loading, #hs-card-library .hscl-enter, #hs-card-library .hscl-fade'));
		await painted();
	};
	if (index === 1) {
		// Prime the renderer on a disposable document, without populating the measured tab cache.
		await page.goto(base + '/library/wild/');
		await painted();
		await page.locator('.hscl-modes a[href="' + base + '/library/battlegrounds/"]').click();
		await page.waitForURL(base + '/library/battlegrounds/');
		await settled();
		await page.mouse.move(0, 0);
	}
	// The list the swaps start from: Wild, one class and one card type, reached in place like a visitor does.
	await page.goto(`${base}/library/wild/?class=druid`);
	const cdp = await context.newCDPSession(page);
	await cdp.send('Emulation.setCPUThrottlingRate', { rate: RATE });
	await painted();
	await page.locator('select[name="type"]').selectOption({ index: 1 });
	await page.waitForURL(url => /class=druid/.test(url) && /type=/.test(url));
	await settled();

	// A swap costs at most 50 ms of the library's script time on a four times slower processor, forces at most
	// 15 ms of style and layout, and no frame of it blocks input for more than 10 ms beyond the 50 ms a long
	// animation frame already discounts (so no frame over about 60 ms, rendering included). Long animation frames
	// attribute script time to its source; raw long tasks are reported, not gated.
	check(await page.evaluate(() => PerformanceObserver.supportedEntryTypes.includes('long-animation-frame')), 'The browser reports long animation frames');
	await page.evaluate(() => {
		window.hsclLong = [];
		new PerformanceObserver(list => { for (const e of list.getEntries()) window.hsclLong.push([Math.round(e.startTime), Math.round(e.duration)]); }).observe({ type: 'longtask' });
		window.hsclFrames = [];
		window.hsclSwaps = [];
		new PerformanceObserver(list => {
			for (const entry of list.getEntries()) {
				window.hsclFrames.push({
					start: entry.startTime, end: entry.startTime + entry.duration,
					duration: Math.round(entry.duration),
					blocking: Math.round(entry.blockingDuration),
					blockingMs: entry.blockingDuration,
					renderMs: entry.renderStart ? entry.startTime + entry.duration - entry.renderStart : null,
					render: Math.round(entry.duration - (entry.renderStart ? entry.renderStart - entry.startTime : entry.duration)),
					scripts: entry.scripts.map(script => ({
						ours: ['/hs-card-library/library.js', '/hs-soft-nav/soft-nav.js'].some(path => (script.sourceURL || '').includes(path)),
						duration: Math.round(script.duration),
						forced: Math.round(script.forcedStyleAndLayoutDuration),
						invoker: script.invoker,
						fn: script.sourceFunctionName,
						at: script.sourceCharPosition,
						source: (script.sourceURL || '').split('/').slice(-2).join('/').split('?')[0],
					})),
				});
			}
		}).observe({ type: 'long-animation-frame' });
		new MutationObserver(() => {
			if (document.documentElement.hasAttribute('data-hscl-busy')) window.hsclSwaps.push([window.hsclStart, Infinity]);
			else if (window.hsclSwaps.length) window.hsclSwaps[window.hsclSwaps.length - 1][1] = performance.now();
		}).observe(document.documentElement, { attributes: true, attributeFilter: ['data-hscl-busy'] });
	});
	for (const value of ['mage', 'priest', 'mage']) {
		await page.evaluate(() => { window.hsclStart = performance.now(); });
		await page.locator(`.hscl-icons--class a[href*="class=${value}"]`).click();
		await page.waitForURL(new RegExp(`class=${value}`));
		await settled();
	}
	const timing = await page.evaluate(() => ({ long: window.hsclLong, frames: window.hsclFrames, swaps: window.hsclSwaps }));
	// Each swap includes the input frame through the last paint before the next interaction.
	const perSwap = timing.swaps.map(([from], index) => {
		const frames = interactionFrames(timing.frames, from, timing.swaps[index + 1]?.[0]);
		const ours = frames.flatMap(frame => frame.scripts.filter(script => script.ours));
		return { script: ours.reduce((sum, item) => sum + item.duration, 0), forced: ours.reduce((sum, item) => sum + item.forced, 0), blocking: Math.max(0, ...frames.map(frame => frame.blocking)), frames };
	});
	const worst = perSwap.flatMap(swap => swap.frames).sort((x, y) => y.duration - x.duration)[0] || null;
	report.frames = { raw: timing.long, swaps: timing.swaps, script: perSwap.map(swap => swap.script), forced: perSwap.map(swap => swap.forced), blocking: perSwap.map(swap => swap.blocking), ours: perSwap.map(swap => swap.frames.flatMap(frame => frame.scripts.filter(script => script.ours).map(script => [frame.start, script.invoker, script.duration, script.forced, script.at]))), worstFrame: worst };
	console.log('card-library swaps at ' + RATE + '×: script ' + JSON.stringify(report.frames.script) + ' ms, forced ' + JSON.stringify(report.frames.forced) + ' ms, blocking ' + JSON.stringify(report.frames.blocking) + ' ms, raw long tasks ' + JSON.stringify(timing.long) + ', worst frame ' + JSON.stringify(worst));
	check(timing.swaps.length === 3, 'Every swap was timed: ' + timing.swaps.length);
	// Test real transitions and column changes in the same document, including the frame that handles the click.
	await page.evaluate(() => {
		window.hsclAnimations = [];
		document.addEventListener('transitionrun', event => {
			if (event.target.matches('.hscl-tabbar, .hscl-results, .hscl-overview, .hscl-section')) {
				window.hsclAnimations.push(event.propertyName);
			}
		});
	});
	report.tabs = [];
	const before = cpu();
	for (const [selector, path] of [
		['.hscl-modes', '/library/battlegrounds/'],
		['.hscl-overview', '/library/battlegrounds/minions/'],
		['.hscl-kinds', '/library/battlegrounds/spells/'],
		['.hscl-modes', '/library/wild/'],
	]) {
		const link = page.locator(selector + ' a[href="' + base + path + '"]');
		const start = await page.evaluate(() => {
			window.hsclFrames = [];
			window.hsclAnimations = [];
			return performance.now();
		});
		await link.hover();
		await painted();
		await link.evaluate(a => a.click());
		await page.waitForURL(base + path);
		await settled();
		const { seen, transitions } = await page.evaluate(() => ({ seen: window.hsclFrames, transitions: window.hsclAnimations }));
		const frames = interactionFrames(seen, start);
		report.tabs.push({ path, frames, transitions });
		if (selector !== '.hscl-overview') {
			check(transitions.includes('transform') && transitions.includes('opacity'), 'Underline and content transition on ' + path);
		}
		if (frames.length) console.log('Tab frames', index, path, JSON.stringify(frames));
	}
	const after = cpu();
	report.cpu = {
		cpus: after.cpus, quota: after.quota, elapsedMs: Math.round(after.time - before.time),
		pressureUs: after.pressure - before.pressure, throttledUs: after.throttled - before.throttled,
	};
	const density = page.getByRole('slider', { name: 'Карт в ряду' });
	await density.hover();
	await painted();
	const sliderBefore = cpu();
	const { counts, dispatchMs } = await density.evaluate(async input => {
		const frame = () => new Promise(resolve => requestAnimationFrame(resolve));
		const grid = document.querySelector('.hscl-grid');
		const actual = [];
		const dispatchMs = [];
		await frame();
		window.hsclStart = performance.now();
		window.hsclFrames = [];
		await frame();
		for (const count of [3, 4, 5, 6]) {
			input.value = count;
			const start = performance.now();
			input.dispatchEvent(new Event('input', { bubbles: true }));
			dispatchMs.push(performance.now() - start);
			await frame();
			await frame();
			actual.push(getComputedStyle(grid).gridTemplateColumns.split(' ').length);
		}
		return { counts: actual, dispatchMs };
	});
	const sliderAfter = cpu();
	report.sliderTiming = { dispatchMs, elapsedMs: sliderAfter.time - sliderBefore.time,
		pressureUs: sliderAfter.pressure - sliderBefore.pressure,
		throttledUs: sliderAfter.throttled - sliderBefore.throttled };
	await painted();
	const slider = await page.evaluate(() => ({ frames: window.hsclFrames, start: window.hsclStart }));
	report.slider = interactionFrames(slider.frames, slider.start);
	check(counts.join() === '3,4,5,6', 'All four column settings change the visible grid');
	if (report.slider.length) console.log('Slider frames', index, JSON.stringify(report.slider));
	report.metrics = frameMetrics(report.tabs, report.slider);
	console.log('Slider timing', index, JSON.stringify(report.sliderTiming));
	check(!judgesTime() || fastDispatch(dispatchMs), 'Slider dispatch under 50 ms');

	console.log('Tab sample', JSON.stringify({ index, ...report.cpu, ...report.metrics }));
	// The trace and slow attribution probe verify the instrumentation once per browser.
	// Every sample still exercises the entire untraced sequence at the measured rate.
	if (index === 1) await checkControls(page, cdp, density, settled, report, check);
	await cdp.send('Emulation.setCPUThrottlingRate', { rate: 1 });

	check(report.errors.length === 0, 'No script errors: ' + JSON.stringify(report.errors));
	writeFileSync(`${out}/perf${index === 1 ? '' : '-' + index}.json`, JSON.stringify(report, null, 2));
	await context.close();
	console.log(`card-library perf: ${report.checks.length} checks passed`);
	return { ...report.metrics, script: Math.max(...report.frames.script), forced: Math.max(...report.frames.forced), blocking: Math.max(...report.frames.blocking) };
}

async function checkControls(page, cdp, density, settled, report, check) {
	// Replay separately so tracing does not change the measured frames.
	// Use a clean frame per change and a positive control on a disposable node.
	const events = [];
	cdp.on('Tracing.dataCollected', ({ value }) => {
		for (const e of value) if (e.name === 'Layout' || e.name.startsWith('hscl-probe-')) events.push(e);
	});
	const complete = new Promise(resolve => cdp.once('Tracing.tracingComplete', resolve));
	await cdp.send('Tracing.start', { categories: 'devtools.timeline,blink.user_timing', transferMode: 'ReportEvents' });
	try {
		await density.evaluate(async input => {
			const frame = () => new Promise(resolve => requestAnimationFrame(resolve));
			for (const n of [3, 4, 5, 6]) {
				await frame();
				input.value = n;
				performance.mark('hscl-probe-' + n + '-start');
				input.dispatchEvent(new Event('input', { bubbles: true }));
				performance.mark('hscl-probe-' + n + '-end');
			}
			await frame();
			const node = document.createElement('div');
			node.style.cssText = 'position:fixed;width:1px;height:1px';
			performance.mark('hscl-probe-control-start');
			document.body.append(node);
			void node.offsetWidth;
			performance.mark('hscl-probe-control-end');
			node.remove();
		});
	} finally {
		await cdp.send('Tracing.end');
		let timer;
		try {
			await Promise.race([complete, new Promise((_, reject) => {
				timer = setTimeout(() => reject(new Error('Slider trace timeout')), 10000);
			})]);
		} finally {
			clearTimeout(timer);
		}
	}
	check(forcedLayouts(events, 'hscl-probe-control') > 0, 'Trace captures a forced layout');
	report.sliderLayouts = [3, 4, 5, 6].map(n => forcedLayouts(events, 'hscl-probe-' + n));
	check(report.sliderLayouts.every(n => n === 0), 'No forced layout in slider dispatch: ' + report.sliderLayouts);

	// Control: at a twenty times slower processor a swap does make long frames, and they are attributed to the
	// library's script, so the gate above cannot pass for want of data.
	await page.evaluate(() => { window.hsclFrames = []; });
	await cdp.send('Emulation.setCPUThrottlingRate', { rate: 20 });
	await page.locator('.hscl-icons--class a[href*="class=hunter"]').click();
	await page.waitForURL(/class=hunter/);
	await settled();
	check(await page.evaluate(() => window.hsclFrames.some(frame => frame.scripts.some(script => script.ours))), 'Long frames of a swap are attributed to library.js');
}

try {
	await frameBudget(measure, { ...limits, script: 50, forced: 15, blocking: 10 }, samples, { stopOnMajority: true });
} finally {
	await browser.close();
}
