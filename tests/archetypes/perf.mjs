// Archetype pages: the frame budget of the deck view switch (at a slow phone's processor) and of opening a card
// in the lightbox. Runs in a
// container of its own with two CPUs (ops/integration/archetypes.sh), as the card library's perf.mjs does: under
// a one-CPU quota the browser's compositor, GPU and network threads use up the quota and stop the page's main
// thread for up to 100 ms at random, so a per-frame budget there measures the quota, not the page. The slow
// phone is modelled by CPU throttling (4×; HS_PERF_CPU sets another rate).
//
// Clicks are dispatched on the control itself, as in the swap gate of browser.mjs: no pointer move or scroll, so
// hover and hit testing of the whole page stay out and what is measured is the action. A frame is the action's
// when archetypes.js or the site lightbox ran in it, a job mark of archetypes.js (the switch marks every step)
// or of this test (the lightbox open) falls inside it, or it starts within 50 ms after such a mark. No frame of
// an action may block for more than 10 ms beyond the 50 ms a long animation frame already discounts.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/archetypes/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const out = '.artifacts/archetypes';
mkdirSync(out, { recursive: true });
const RATE = Number(process.env.HS_PERF_CPU || 4);
const report = { rate: RATE, errors: [], checks: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };

const browser = await launchFixtureBrowser({ headless: true });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
await context.addInitScript(() => {
	try {
		localStorage.setItem('hs-decks-view-v2', 'cards');
	} catch (error) {
		// Without storage the page starts in Deckview.
	}
	window.hsLoaf = [];
	new PerformanceObserver(list => {
		for (const entry of list.getEntries()) {
			window.hsLoaf.push({
				start: entry.startTime,
				duration: Math.round(entry.duration),
				blocking: Math.round(entry.blockingDuration),
				layout: entry.styleAndLayoutStart ? Math.round(entry.startTime + entry.duration - entry.styleAndLayoutStart) : 0,
				scripts: entry.scripts.map(script => ({ src: (script.sourceURL || '').split('/').pop().split('?')[0], duration: Math.round(script.duration), forced: Math.round(script.forcedStyleAndLayoutDuration) })),
			});
		}
	}).observe({ type: 'long-animation-frame', buffered: true });
});
const page = await context.newPage();
page.on('pageerror', error => report.errors.push(error.message));
await page.goto(`${base}/archetypes/${fixture.top.slug}/`);
await page.waitForLoadState('load');
check(await page.evaluate(() => PerformanceObserver.supportedEntryTypes.includes('long-animation-frame')), 'The browser reports long animation frames');
await page.locator('#hs-arch-decks').scrollIntoViewIfNeeded();
await page.waitForTimeout(800);

const framesSince = since => page.evaluate(since => {
	const marks = performance.getEntriesByName('hs-arch:job').map(entry => entry.startTime).filter(time => time >= since);
	const frames = window.hsLoaf.filter(frame => frame.start >= since - 20).map(frame => ({
		...frame,
		start: Math.round(frame.start - since),
		ours: frame.scripts.some(script => script.src === 'archetypes.js' || script.src === 'lightbox.js')
			|| marks.some(time => (time >= frame.start - 17 && time <= frame.start + frame.duration) || (frame.start >= time && frame.start <= time + 50)),
	}));
	return { marks: marks.length, ours: frames.filter(frame => frame.ours), others: frames.filter(frame => !frame.ours).map(frame => frame.blocking) };
}, since);
const settled = () => page.waitForFunction(() => !document.querySelector('#hs-archetypes .deck-card.is-staged'));
const switchTo = view => page.locator(`#hs-arch-decks [data-hs-arch-view="${view}"]`).evaluate(button => {
	const now = performance.now();
	button.click();
	return now;
});

// One unthrottled round first: the list view's art arrives once (two dozen images at a time from the local
// server, which is network work, not the switch's) and is cached for the measured rounds.
for (const view of ['list', 'cards']) {
	await switchTo(view);
	await settled();
	await page.waitForLoadState('networkidle');
}
await page.waitForTimeout(400);

const cdp = await context.newCDPSession(page);
await cdp.send('Emulation.setCPUThrottlingRate', { rate: RATE });
await page.waitForTimeout(300);
const actions = [];
for (const view of ['list', 'cards', 'list', 'cards']) {
	const since = await switchTo(view);
	await settled();
	await page.waitForTimeout(400);
	actions.push({ action: 'view:' + view, ...(await framesSince(since)) });
}
// The lightbox: a card tile of the mulligan opens the 512 px card in the site dialog. The dialog belongs to the
// site lightbox (hs-manacost-lightbox), whose open forces one style pass of the whole document (showModal makes
// the page inert): it keeps the budget it had in browser.mjs, at the unthrottled processor.
await cdp.send('Emulation.setCPUThrottlingRate', { rate: 1 });
const tile = page.locator('#hs-arch-mulligan .hs-arch-mull .hs-alg-tile').first();
await tile.scrollIntoViewIfNeeded();
await page.waitForTimeout(300);
const opened = await tile.evaluate(link => {
	const now = performance.now();
	performance.mark('hs-arch:job');
	link.click();
	return now;
});
await page.waitForFunction(() => document.querySelector('dialog[open].hs-lightbox'), null, { timeout: 15000 });
await page.waitForTimeout(400);
actions.push({ action: 'lightbox', ...(await framesSince(opened)) });
await page.keyboard.press('Escape');
await page.waitForFunction(() => !document.querySelector('dialog[open].hs-lightbox'));

report.actions = actions.map(item => ({ action: item.action, marks: item.marks, blocking: Math.max(0, ...item.ours.map(frame => frame.blocking)), frames: item.ours.filter(frame => frame.duration > 50), others: item.others }));
console.log(`archetypes actions (switches at ${RATE}×, lightbox at 1×): ` + JSON.stringify(report.actions.map(item => [item.action, item.marks, item.blocking, item.frames.map(frame => [frame.duration, frame.blocking, frame.layout])])));
check(report.actions.every(item => item.marks > 0), 'Every action left its job marks: ' + JSON.stringify(report.actions.map(item => [item.action, item.marks])));
check(Math.max(...report.actions.map(item => item.blocking)) <= 10, `No frame of a view switch (at ${RATE}× CPU) or of the lightbox blocks for more than 10 ms past the long-frame threshold: ` + JSON.stringify(report.actions));

// Control: at a twenty times slower processor the same switch makes long frames, and they are counted as the
// switch's, so the gate above cannot pass for want of data.
await cdp.send('Emulation.setCPUThrottlingRate', { rate: 20 });
const slow = await switchTo('list');
await settled();
await page.waitForTimeout(600);
await cdp.send('Emulation.setCPUThrottlingRate', { rate: 1 });
const control = await framesSince(slow);
report.control = control.ours.map(frame => [frame.duration, frame.blocking]);
check(control.ours.some(frame => frame.blocking > 10), 'At 20× CPU the switch makes long frames the gate counts as its own: ' + JSON.stringify(report.control));

check(report.errors.length === 0, 'No script errors: ' + JSON.stringify(report.errors));
writeFileSync(`${out}/perf.json`, JSON.stringify(report, null, 2));
await browser.close();
console.log(`archetypes perf: ${report.checks.length} checks passed`);
