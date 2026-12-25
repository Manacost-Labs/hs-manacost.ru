// A suite that judges layout shifts opens its page here. It then sees on every machine what the deferred scripts and
// the card art of the page move, and never what the end of a slow document moves.
//
// The first paint waits for the whole document: a deferred script blocks it, see the attribute "blocking" in the HTML
// standard. A busy machine can paint a page whose HTML is still arriving, and the rest of it then moves what is already
// on the screen. The link type "expect" is made for this, but in Chromium 151 it holds nothing once jQuery has started
// in the head: innerHTML with a textarea in it ends the hold.
//
// The browser can also lay out such a page before it paints, say to find what is under a point. Chromium measures the
// first paint against that layout and reports a shift that nobody saw. recordShifts() and seenShifts() leave it out.
//
// Deferred scripts and card art wait for the first paint. A quick machine has them before it, and then nobody sees what
// they move. They wait another 0.6 seconds: Chromium puts every shift of the first half second on an emulated phone
// down to its viewport, see hadRecentInput. Deferred scripts and modules run in order, so the first one holds them all.
//
// Nothing else is held. What a blocking script or a stylesheet of the document moves is never seen: the first paint
// waits for both. So a suite checks that its page defers its own script. Async scripts, other pictures and fonts come
// at any time, as they do without this helper. Chromium gives such a page no files from another port of this machine:
// it no longer knows that the page itself came from here.
import assert from 'node:assert/strict';

const ART = /^https:\/\/(art\.hearthstonejson\.com|api\.hs-manacost\.ru|api\.kolodahearthstone\.com)\//;
const HOLD = '<script defer blocking="render" src="/hs-whole-document.js"></script><script defer src="/hs-after-first-paint.js"></script>';

// Goes into addInitScript() with a selector: keeps what moves inside that part of the page.
export function recordShifts(root) {
	window.hsShifts = { root, all: [] };
	new PerformanceObserver(list => {
		for (const { startTime, value, hadRecentInput, sources } of list.getEntries()) {
			const moved = sources.flatMap(({ node, previousRect, currentRect }) => {
				const element = node?.nodeType === 1 ? node : node?.parentElement;
				return element?.closest(root) ? `${element.nodeName}.${element.getAttribute('class') ?? ''} ${Math.round(previousRect.y)}→${Math.round(currentRect.y)}` : [];
			});
			if (!hadRecentInput && moved.length) window.hsShifts.all.push({ startTime, value, moved });
		}
	}).observe({ type: 'layout-shift', buffered: true });
}

// The part of it that a reader could see.
export async function seenShifts(page) {
	const shifts = await page.evaluate(() => {
		const { root, all } = window.hsShifts;
		if (!document.querySelector(root)) throw new Error(`No ${root} on the page, so nothing in it can move`);
		// The first frame is ready at paintTime and on the screen at startTime. The next one can begin in between.
		const [{ paintTime }] = performance.getEntriesByName('first-paint');
		return all.filter(({ startTime }) => !(startTime <= paintTime));
	});
	const sum = shifts.reduce((total, { value }) => total + value, 0);
	return { sum, text: `${sum.toFixed(5)} ${JSON.stringify(shifts)}` };
}

export async function openWhole(page, url) {
	const address = new URL(url);
	address.hash = '';
	let opening = true;
	let held = false;
	let failure;
	let shown;
	const firstPaint = () => shown ??= page.waitForFunction(() => window.hsWholeDocument
		&& performance.getEntriesByType('paint').length && new Promise(done => setTimeout(done, 600)));
	// These routes stay on the page. Playwright stops intercepting when the last one goes, and a page that is
	// loading at that moment can lose a file and wait for it for ever. An error in a route would end the whole suite
	// without its report, so the caller gets it.
	const hold = (target, handler) => page.route(target, route => handler(route).catch(error => {
		failure ??= error;
		return route.abort().catch(() => {});
	}));
	await hold(target => target.href === address.href, async route => {
		if (!opening) return route.fallback();
		opening = false;
		// The suite asked for this very address, so a redirect is no page. Its own routes do not see this request.
		const response = await route.fetch({ maxRedirects: 0 });
		const html = await response.text();
		assert.ok(!response.headers().location && /<head\b[^>]*>/i.test(html), `${address} answers ${response.status()} without a page`);
		return route.fulfill({ response, body: html.replace(/<head\b[^>]*>/i, `$&${HOLD}`) });
	});
	await hold(ART, async route => {
		if (!opening) await firstPaint();
		return route.fallback();
	});
	await hold('**/hs-whole-document.js', route => route.fulfill({
		contentType: 'text/javascript', body: 'window.hsWholeDocument = performance.now();',
	}));
	await hold('**/hs-after-first-paint.js', async route => {
		await firstPaint();
		held = true;
		return route.fulfill({ contentType: 'text/javascript', body: '' });
	});
	const response = await page.goto(url).catch(error => { failure ??= error; });
	if (failure) throw failure;
	assert.ok(held, `${address} was not held back`);
	// What the late files moved is in the numbers after the next frame.
	await page.evaluate(() => new Promise(done => requestAnimationFrame(() => requestAnimationFrame(() => setTimeout(done)))));
	assert.ok(await page.evaluate(() => performance.getEntriesByName('first-paint')[0].paintTime >= window.hsWholeDocument),
		`${address} was painted before its end`);
	return response;
}
