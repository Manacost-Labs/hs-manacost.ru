// A layout shift that a suite judges from the first paint on must come from the page. A busy machine can paint a
// page whose HTML is still arriving, and the rest of it then moves what is already on the screen.
//
// This opens the page with the first paint held back until the document is complete, see the link type "expect" in
// the HTML standard. Whatever a script, a font or a picture moves after that still counts. Chromium gives such a page
// no files from another port of this machine: it no longer knows that the page itself came from here.
export async function openWhole(page, url, options) {
	const { href } = new URL(url);
	await page.route(target => target.href === href, async route => {
		const response = await route.fetch();
		const html = await response.text();
		const hold = '<link rel="expect" href="#hs-whole-document" blocking="render">';
		await route.fulfill({
			response, body: `${html.replace(/<head\b[^>]*>/i, `$&${hold}`)}<template id="hs-whole-document"></template>`,
		});
	}, { times: 1 });
	return page.goto(url, options);
}
