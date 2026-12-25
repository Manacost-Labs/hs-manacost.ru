// A suite that judges layout shifts opens its page here. It then sees on every machine what the deferred scripts and
// the card art of the page move, and never what the end of a slow document moves.
//
// The first paint waits for the whole document, see the link type "expect" in the HTML standard. A busy machine can
// paint a page whose HTML is still arriving, and the rest of it then moves what is already on the screen.
//
// Deferred scripts and card art wait for the first paint. A quick machine has them before it, and then nobody sees what
// they move. They wait another 0.6 seconds: Chromium puts every shift of the first half second on an emulated phone
// down to its viewport, see hadRecentInput. Deferred scripts and modules run in order, so the first one holds them all.
//
// Nothing else is held. What a blocking script moves is never seen, so a suite checks that its page defers its own.
// Async scripts, other pictures, styles and fonts come at any time, as they do without this helper. Chromium gives such
// a page no files from another port of this machine: it no longer knows that the page itself came from here.
import assert from 'node:assert/strict';

const ART = /^https:\/\/(art\.hearthstonejson\.com|api\.hs-manacost\.ru|api\.kolodahearthstone\.com)\//;
const HOLD = '<link rel="expect" href="#hs-whole-document" blocking="render"><script defer src="/hs-after-first-paint.js"></script>';

export async function openWhole(page, url, options) {
	const address = new URL(url);
	address.hash = '';
	let opening = true;
	let held = false;
	let failure;
	let shown;
	const firstPaint = () => shown ??= page.waitForFunction(() => document.getElementById('hs-whole-document')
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
		return route.fulfill({
			response, body: `${html.replace(/<head\b[^>]*>/i, `$&${HOLD}`)}<template id="hs-whole-document"></template>`,
		});
	});
	await hold(ART, async route => {
		if (!opening) await firstPaint();
		return route.fallback();
	});
	await hold('**/hs-after-first-paint.js', async route => {
		await firstPaint();
		held = true;
		return route.fulfill({ contentType: 'text/javascript', body: '' });
	});
	const response = await page.goto(url, options).catch(error => { failure ??= error; });
	if (failure) throw failure;
	assert.ok(held, `${address} was not held back`);
	// What the late files moved is in the numbers after the next frame.
	await page.evaluate(() => new Promise(done => requestAnimationFrame(() => requestAnimationFrame(() => setTimeout(done)))));
	return response;
}
