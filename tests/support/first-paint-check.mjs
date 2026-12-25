// openWhole() must show a suite what deferred scripts and card art move, and not what the end of the document moves.
// A page that it cannot hold back is an error for the suite, not a page without shifts.
import assert from 'node:assert/strict';
import { once } from 'node:events';
import { createServer } from 'node:http';
import { setTimeout as delay } from 'node:timers/promises';
import { openWhole } from './first-paint.mjs';
import { launchFixtureBrowser } from './fixture-browser.cjs';

const art = ['art.hearthstonejson.com', 'api.hs-manacost.ru', 'api.kolodahearthstone.com'];
// What moves the list: the end of the document, the script of the page or a picture without a size.
const pages = {
	document: '<script src="/slow.js"></script><div style="order:-1;height:200px"></div>',
	script: '<div id="late" style="order:-1;height:200px" hidden></div><script defer src="/page.js"></script>',
	...Object.fromEntries(art.map(host => [host, `<img style="order:-1" alt="" src="https://${host}/one.svg">`])),
};
const server = createServer(async (request, response) => {
	const { pathname } = new URL(request.url, 'http://fixture');
	const name = pathname.slice(1);
	if (name.endsWith('.js')) {
		// Chromium paints the list while the document waits here.
		if (name === 'slow.js') await delay(1000);
		response.writeHead(200, { 'content-type': 'text/javascript' });
		return response.end(name === 'page.js' ? 'document.getElementById("late").hidden = false;' : '');
	}
	response.writeHead(name === 'moved' ? 301 : 200, {
		'content-type': 'text/html; charset=utf-8',
		...(name === 'moved' && { location: '/document' }),
		...(name === 'strict' && { 'content-security-policy': "script-src 'none'" }),
	});
	return response.end(`<!doctype html><html lang="ru">${name === 'bare' ? '' : '<head>'}<meta name="viewport" content="width=device-width, initial-scale=1">
		<style>main{display:flex;flex-direction:column}img{align-self:start}[hidden]{display:none}</style><main>
		<div id="list">${'<p>Строка списка</p>'.repeat(200)}</div>${pages[name] ?? ''}</main></html>`);
});
server.listen(0, '127.0.0.1');
await once(server, 'listening');
const base = `http://127.0.0.1:${server.address().port}`;
const browser = await launchFixtureBrowser();
const devices = {
	desktop: { viewport: { width: 1440, height: 1000 } },
	phone: { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true },
};
const visit = async (device, name) => {
	const context = await browser.newContext(devices[device]);
	// The picture answers at once, as in the suites.
	await context.route(({ hostname }) => art.includes(hostname), route => route.fulfill({
		contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="300" height="300"/>',
	}));
	await context.addInitScript(() => {
		window.moved = 0;
		new PerformanceObserver(list => {
			for (const entry of list.getEntries()) if (!entry.hadRecentInput) window.moved += entry.value;
		}).observe({ type: 'layout-shift', buffered: true });
	});
	const page = await context.newPage();
	assert.equal((await openWhole(page, `${base}/${name}`)).status(), 200);
	const moved = await page.evaluate(() => window.moved);
	assert.equal(await page.locator('#list').evaluate(list => list.offsetTop >= 200), true, `${name} has moved the list`);
	if (name === 'document') assert.equal(moved, 0, `The end of the document is not counted on a ${device}`);
	else assert.ok(moved > 0.05, `A late ${name} is seen on a ${device}: ${moved}`);
	// Only the first visit is held.
	await page.reload();
	assert.equal(await page.locator('#hs-whole-document').count(), 0);
	// The browser stays on its page and asks for no document.
	await assert.rejects(openWhole(page, `${base}/${name}#list`), /was not held back/);
	await context.close();
};
const refuse = async (name, reason) => {
	const page = await browser.newPage();
	await assert.rejects(openWhole(page, `${base}/${name}`), reason);
	await page.close();
};
try {
	const visits = Object.keys(devices).flatMap(device => Object.keys(pages).map(name => visit(device, name)));
	const refusals = [['moved', /answers 301 without a page/], ['bare', /answers 200 without a page/], ['strict', /was not held back/]];
	const results = await Promise.allSettled([...visits, ...refusals.map(refusal => refuse(...refusal))]);
	assert.deepEqual(results.filter(({ status }) => status === 'rejected').map(({ reason }) => reason.message), []);
	console.log('A suite sees what late files move, and the document is whole at its first paint');
} finally {
	await browser.close();
	server.close();
}
