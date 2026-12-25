// A suite that judges layout shifts opens its page here. Every machine then paints the page at the same moments.
//
// The first paint waits for the whole document, see the link type "expect" in the HTML standard. A busy machine can
// paint a page whose HTML is still arriving, and the rest of it then moves what is already on the screen.
//
// Deferred scripts and card art wait for the first paint. A quick machine has them before it, and then nobody sees what
// they move. They wait another 0.6 seconds: Chromium puts every shift of the first half second on an emulated phone
// down to its viewport, see hadRecentInput. Deferred scripts run in their order, so the first one holds them all.
//
// A script without "defer" still runs before the first paint, and what it moves is not seen. Chromium gives such a page
// no files from another port of this machine: it no longer knows that the page itself came from here.
import assert from 'node:assert/strict';

const ART = /^https:\/\/(art\.hearthstonejson\.com|api\.hs-manacost\.ru|api\.kolodahearthstone\.com)\//;
const HOLD = '<link rel="expect" href="#hs-whole-document" blocking="render"><script defer src="/hs-after-first-paint.js"></script>';

export async function openWhole(page, url, options) {
	const address = new URL(url);
	address.hash = '';
	let opening = true;
	let shown;
	const firstPaint = () => shown ??= page.waitForFunction(() => document.getElementById('hs-whole-document')
		&& performance.getEntriesByType('paint').length && new Promise(done => setTimeout(done, 600)));
	// These routes stay on the page. Playwright stops intercepting when the last one goes, and a page that is
	// loading at that moment can lose a file and wait for it for ever.
	await page.route(target => target.href === address.href, async route => {
		if (!opening) return route.fallback();
		opening = false;
		// A redirect is no page: the suite asked for this very address.
		const response = await route.fetch({ maxRedirects: 0 });
		const html = await response.text();
		assert.match(html, /<head\b[^>]*>/i, `${address} answers ${response.status()} without a page`);
		return route.fulfill({
			response, body: `${html.replace(/<head\b[^>]*>/i, `$&${HOLD}`)}<template id="hs-whole-document"></template>`,
		});
	});
	await page.route(ART, async route => {
		if (!opening) await firstPaint();
		return route.fallback();
	});
	await page.route('**/hs-after-first-paint.js', async route => {
		await firstPaint();
		return route.fulfill({ contentType: 'text/javascript', body: '' });
	});
	const response = await page.goto(url, options);
	assert.ok(!opening, `${address} was not held back`);
	// What the late files moved is in the numbers after the next frame.
	await page.evaluate(() => new Promise(done => requestAnimationFrame(() => requestAnimationFrame(() => setTimeout(done)))));
	return response;
}
