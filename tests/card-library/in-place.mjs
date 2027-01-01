// Cards open in place, and the minion comparison is ready before the pointer reaches it.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';
import './downloads.mjs';
import { stubArt } from './support.mjs';

const port = readFileSync('.artifacts/integration/runtime.env', 'utf8').match(/^WP_TEST_PORT=(\d+)$/m)[1];
const base = 'http://127.0.0.1:' + port;
const { card: constructed } = JSON.parse(readFileSync('.artifacts/card-library/fixture.json', 'utf8'));
const errors = [];
const settled = page => page.waitForFunction(() => !document.documentElement.hasAttribute('data-hscl-busy'));
const open = async (browser, options = {}) => {
	const context = await browser.newContext({ viewport: { width: 1280, height: 900 }, ...options });
	await stubArt(context, base);
	await context.route(/^https:\/\/api\.hs-manacost\.ru\/v1\/cards\/\w+$/, route => {
		const id = route.request().url().split('/').pop();
		const picture = kind => ({ 512: { url: 'https://api.hs-manacost.ru/v1/renders/' + id + '/' + kind + '_512.webp?v=abcd' } });
		return route.fulfill({ headers: { 'Access-Control-Allow-Origin': '*' }, json: { data: { id, renders: { normal: picture('normal'), golden: picture('golden') } } } });
	});
	const page = await context.newPage();
	// Not a speed limit: next to other parts WebKit alone takes up to 7 s to paint the minion list.
	page.setDefaultTimeout(30000);
	page.on('pageerror', error => errors.push(error.message));
	return page;
};
// The reader's place, the page views the counter got and the scripts of the page, read together.
const state = page => page.evaluate(() => ({
	same: window.samePage === true, path: location.pathname + location.search, title: document.title, hits: window.hits.length,
	h1: document.querySelector('h1').textContent.trim(), h1Top: document.querySelector('h1').getBoundingClientRect().top,
	canonical: document.querySelector('link[rel="canonical"]').href, focus: document.activeElement.tagName + (document.activeElement.rel ? ':' + document.activeElement.rel : ''),
	scroll: Math.round(scrollY), finishes: document.querySelectorAll('[data-render-id] [data-kind]').length,
	scripts: document.querySelectorAll('#hs-card-versions-js').length,
}));

const chromium = await launchFixtureBrowser();
{
	const page = await open(chromium);
	const documents = [];
	page.on('request', request => { if (request.isNavigationRequest()) documents.push(request.url()); });
	await page.goto(base + '/library/battlegrounds/minions/');
	const rules = await page.locator('script[type="speculationrules"]').allTextContents();
	assert(rules.every(text => text.includes('/library/*')), 'Library links are not prerendered next to the in-place loader');
	await page.evaluate(() => {
		window.samePage = true;
		window.hits = [];
		window.yaCounter1 = { hit: url => window.hits.push(url) };
		window.views = [];
		document.addEventListener('hs:pageview', event => window.views.push([new URL(event.detail.referrer).pathname, new URL(event.detail.url).pathname, document.title]));
	});
	const card = page.locator('.hscl-card__link').nth(12);
	const paths = await page.locator('.hscl-card__link').evaluateAll(links => links.map(link => link.pathname));
	await card.scrollIntoViewIfNeeded();
	await page.evaluate(() => window.scrollBy({ top: 200, behavior: 'instant' }));
	await page.waitForTimeout(200);
	const left = (await state(page)).scroll;
	assert(left > 100, 'The list is scrolled');

	await card.locator('img').click();
	await page.waitForURL(base + paths[12]);
	await settled(page);
	const first = await state(page);
	assert(first.same && first.path === paths[12] && first.canonical === base + paths[12] && first.title.includes(first.h1), 'A card opens in place: ' + JSON.stringify(first));
	assert(first.h1Top >= 0 && first.h1Top < 900 && first.focus === 'H1', 'The card starts at its heading: ' + JSON.stringify(first));
	assert.equal(first.hits, 1, 'One page view for the card');
	await page.waitForFunction(() => document.querySelectorAll('[data-render-id] [data-kind]').length >= 2);
	assert.equal(await page.locator('#hscl-compare').count(), 0, 'The comparison stays with the list');

	await page.locator('.hscl-neighbours [rel="next"]').click();
	await page.waitForURL(base + paths[13]);
	await settled(page);
	const second = await state(page);
	assert(second.same && second.h1 !== first.h1 && second.canonical === base + paths[13] && second.focus === 'A:next', 'The next card keeps the link under the hand: ' + JSON.stringify(second));
	assert.equal(second.scroll, first.scroll, 'The page does not jump between cards');
	assert(second.hits === 2 && second.scripts === 1, 'One more page view, no second copy of the script');
	await page.waitForFunction(() => document.querySelectorAll('[data-render-id] [data-kind]').length >= 2, null).catch(() => assert.fail('The next card has its finishes too'));
	assert.equal(await page.locator('.hscl-detail__card .hscl-card__zoom').count(), 1);

	await page.goBack();
	await page.waitForURL(base + paths[12]);
	await settled(page);
	assert.equal((await state(page)).h1, first.h1, 'Back shows the previous card');
	await page.goBack();
	await page.waitForURL(base + '/library/battlegrounds/minions/');
	await settled(page);
	const list = await state(page);
	assert(list.same && Math.abs(list.scroll - left) < 5, 'Back returns to the same place of the list: ' + left + ' and ' + list.scroll);
	assert.equal(await page.evaluate(() => document.activeElement.pathname), paths[12], 'The focus is on the card the reader opened');
	assert.equal(await page.locator('#hscl-compare').count(), 0, 'Returning the focus opens no comparison');
	assert.equal(list.hits, 4, 'One page view for every step');
	const minions = '/library/battlegrounds/minions/';
	const views = await page.evaluate(() => window.views);
	assert.deepEqual(views.map(view => view.slice(0, 2)), [[minions, paths[12]], [paths[12], paths[13]], [paths[13], paths[12]], [paths[12], minions]], 'Counters of loaded documents hear of every page once');
	assert(views[0][2] === first.title && views[1][2] === second.title, 'With the title of the new page');
	await page.locator('.hscl-icons a[href*="tribe="]').first().click();
	await page.waitForFunction(() => window.hits.length === 5);
	assert.equal(await page.evaluate(() => window.views.length), 4, 'A filter of the same list is not another page for them');

	await page.locator('.hs-cat-head__crumbs a[href$="/library/"]').click();
	await page.waitForURL(base + '/library/');
	await settled(page);
	assert((await state(page)).same, 'A crumb opens in place');
	assert.deepEqual(documents, [base + '/library/battlegrounds/minions/'], 'One document for the whole walk');

	// A modified click and a failed request stay with the browser.
	await page.route(base + '/library/*-*/', route => route.request().resourceType() === 'fetch' ? route.abort() : route.continue());
	const target = await page.locator('.hscl-card__link').first().getAttribute('href');
	await page.locator('.hscl-card__link').first().click();
	await page.waitForURL(target);
	assert.equal(await page.evaluate(() => window.samePage), undefined, 'A failed request falls back to an ordinary page');
	await page.context().close();
}

// A visit that starts on a card: the way back shows it again with players, switches and finishes that work.
{
	const page = await open(chromium);
	const works = () => page.evaluate(async () => {
		document.querySelectorAll('.hscl-extra').forEach(part => { part.open = true; });
		const audio = document.querySelector('.hscl-audio audio');
		let played = 0;
		audio.play = () => { played++; return Promise.resolve(); };
		document.querySelector('.hscl-player button').click();
		const format = document.querySelector('.hscl-stat-controls [aria-controls][aria-pressed="false"]:not(:disabled)');
		format.click();
		const golden = document.querySelector('.hscl-versions [data-kind="golden"]');
		golden.click();
		await new Promise(resolve => setTimeout(resolve, 200));
		// Illustrations open from the keyboard.
		const pictures = [...document.querySelectorAll('figure[data-hs-lightbox] img')];
		return [played, format.getAttribute('aria-pressed'), golden.getAttribute('aria-pressed'), document.querySelectorAll('.hscl-versions').length,
			pictures.length > 0 && pictures.every(image => image.tabIndex === 0 && image.getAttribute('role') === 'button')];
	});
	const ready = () => page.waitForFunction(() => document.querySelectorAll('.hscl-versions [data-kind]').length >= 2);
	await page.goto(base + constructed.path);
	await ready();
	// Reloaded, the page gets its finishes from the session at once.
	await page.reload();
	await ready();
	assert.deepEqual(await works(), [1, 'true', 'true', 1, true], 'The card opened directly');
	await page.evaluate(() => { window.samePage = true; window.scrollTo({ top: 150, behavior: 'instant' }); });
	await page.waitForTimeout(300);
	await page.locator('.hscl-neighbours a:not([hidden])').first().click();
	await page.waitForURL(url => url.pathname !== constructed.path);
	await settled(page);
	const next = page.url();
	const place = await page.evaluate(() => scrollY);
	assert(place > 0, 'A step to the next card keeps the place on screen');
	await page.waitForTimeout(300);
	await page.goBack();
	await page.waitForURL(base + constructed.path);
	await settled(page);
	await ready();
	assert.deepEqual(await works(), [1, 'true', 'true', 1, true], 'The same card after Back');
	await page.goForward();
	await page.waitForURL(next);
	await settled(page);
	assert(await page.evaluate(() => window.samePage), 'All of it in one document');
	assert.equal(await page.evaluate(() => scrollY), place, 'Forward returns to the place too');
	await page.context().close();
}

// A finger asks only for the pages it opens.
{
	const page = await open(chromium, { viewport: { width: 390, height: 800 }, hasTouch: true, isMobile: true });
	const pages = [];
	page.on('request', request => { if (request.resourceType() === 'fetch' && request.url().startsWith(base + '/library/')) pages.push(request.url()); });
	await page.goto(base + '/library/battlegrounds/minions/');
	const paths = await page.locator('.hscl-card__link').evaluateAll(links => links.map(link => link.pathname));
	// The first tap on a minion opens its comparison, the name in it leads to the card.
	await page.locator('.hscl-card__link').nth(2).tap();
	await page.locator('#hscl-compare .hscl-compare__info > a').tap();
	for (let step = 0; step <= 2; step++) {
		if (step) await page.locator('.hscl-neighbours [rel="next"]').tap();
		await page.waitForURL(base + paths[2 + step]);
		await settled(page);
		await page.waitForTimeout(300);
		assert.deepEqual(pages, paths.slice(2, 3 + step).map(path => base + path), 'One request for a tap');
	}
	await page.context().close();
}

{
	const page = await open(chromium, { deviceScaleFactor: 1 });
	const pictures = [];
	page.on('request', request => { if (/\/v1\/renders\//.test(request.url())) pictures.push(request.url()); });
	await page.goto(base + '/library/battlegrounds/minions/');
	await page.waitForLoadState('load');
	const golden = () => pictures.filter(url => url.includes('/golden_'));
	const cards = page.locator('[data-minion]');
	// The head and the controls fill the first screen; only cards in view get their golden pictures.
	await cards.first().evaluate(card => card.scrollIntoView({ block: 'center' }));
	assert.deepEqual(golden(), [], 'No golden picture before the reader moves the pointer');
	await page.mouse.move(5, 5);
	await page.mouse.move(8, 8);
	const wanted = await cards.evaluateAll(links => links.slice(0, 6).map(link => JSON.parse(link.dataset.minion).golden.url.replace('_512.', '_256.')).filter(Boolean));
	await page.waitForFunction(count => performance.getEntriesByType('resource').filter(entry => entry.name.includes('/golden_256.')).length >= count, Math.min(3, wanted.length));
	const before = golden().length;
	assert(before > 0 && before <= 40 && golden().every(url => url.includes('_256.')), 'Small golden pictures of the cards in view: ' + before);

	const panel = page.locator('#hscl-compare');
	await cards.first().scrollIntoViewIfNeeded();
	await page.evaluate(() => {
		window.opened = [];
		document.addEventListener('mouseover', event => {
			const link = event.target.closest && event.target.closest('[data-minion]');
			if (!link || window.watching === link) return;
			window.watching = link;
			const start = performance.now();
			const look = () => {
				const node = document.getElementById('hscl-compare');
				const image = node && node.querySelector('.hscl-compare__gold img');
				if (node && image && image.complete && image.naturalWidth) window.opened.push(node);
				else if (performance.now() - start < 3000) requestAnimationFrame(look);
			};
			requestAnimationFrame(look);
		}, true);
	});
	await cards.nth(0).hover();
	await panel.waitFor();
	await page.waitForFunction(() => window.opened.length === 1);
	const title = await panel.locator('.hscl-compare__info > a').textContent();
	await cards.nth(1).hover();
	await page.waitForFunction(text => document.querySelector('.hscl-compare__info > a')?.textContent !== text, title);
	await page.waitForFunction(() => window.opened.length === 2);
	assert(await page.evaluate(() => window.opened[0] === window.opened[1]), 'One panel serves every minion');
	assert.equal(new Set(golden()).size, golden().length, 'No golden picture is requested twice');
	assert.equal(await panel.locator('.hscl-compare__info > a').getAttribute('href'), await cards.nth(1).getAttribute('href'), 'The panel follows the pointer');
	assert.equal((await panel.textContent()).match(/[↗→]/), null, 'No arrow signs');
	await page.mouse.move(5, 5);
	await panel.waitFor({ state: 'detached' });
	await page.context().close();
}

// A slow look over the grid leaves the reader's page allowance for the cards they open.
{
	const page = await open(chromium);
	const pages = [];
	page.on('request', request => { if (request.resourceType() === 'fetch' && request.url().startsWith(base + '/library/')) pages.push(request.url()); });
	await page.goto(base + '/library/battlegrounds/minions/');
	const links = page.locator('.hscl-card__link');
	for (let index = 0; index < 16; index++) {
		await links.nth(index).evaluate(link => link.dispatchEvent(new PointerEvent('pointerover', { bubbles: true, pointerType: 'mouse' })));
		await page.waitForTimeout(190);
	}
	assert.equal(pages.length, 12, 'Twelve pages ahead at most');
	const path = await links.nth(15).evaluate(link => link.pathname);
	await links.nth(15).click();
	await page.waitForURL(base + path);
	await settled(page);
	assert.equal(pages.length, 13, 'A click is always answered');
	await page.context().close();
}

// A press asks for the page at once, a refusal stops the requests ahead but not the click.
{
	const page = await open(chromium);
	await page.goto(base + '/library/');
	await page.evaluate(() => {
		const get = window.fetch;
		window.asked = [];
		window.fetch = function (...args) {
			window.asked.push(performance.now());
			return get.apply(this, args);
		};
		document.addEventListener('pointerdown', () => { window.pressed = performance.now(); }, true);
	});
	const links = page.locator('.hscl-card__link');
	const point = await links.nth(1).evaluate(link => { const box = link.getBoundingClientRect(); return [box.left + box.width / 2, box.top + 40]; });
	const pressed = await links.nth(1).evaluate(link => link.pathname);
	await page.mouse.move(...point);
	await page.mouse.down();
	await page.waitForFunction(() => window.asked.length > 0);
	assert(await page.evaluate(() => window.asked[0] - window.pressed) < 100, 'The request does not wait for the end of the press');
	await page.mouse.up();
	await page.waitForURL(base + pressed);
	await page.goto(base + '/library/');

	let refused = 0;
	const refuse = route => { refused++; return route.fulfill({ status: 429, body: '' }); };
	await page.route(base + '/library/*-*/', refuse);
	for (const index of [2, 3, 4]) {
		await links.nth(index).evaluate(link => link.dispatchEvent(new PointerEvent('pointerover', { bubbles: true, pointerType: 'mouse' })));
		await page.waitForTimeout(400);
	}
	assert.equal(refused, 1, 'No more requests ahead after a refusal');
	await page.unroute(base + '/library/*-*/', refuse);
	const path = await links.nth(4).evaluate(link => link.pathname);
	await page.evaluate(() => { window.samePage = true; });
	await links.nth(4).click();
	await page.waitForURL(base + path);
	await settled(page);
	assert(await page.evaluate(() => window.samePage), 'The click still opens the card in place');
	await page.context().close();
}

{
	const page = await open(chromium, { reducedMotion: 'reduce' });
	await page.goto(base + '/library/battlegrounds/minions/');
	await page.evaluate(() => {
		Object.defineProperty(navigator, 'connection', { value: { saveData: true }, configurable: true });
		window.golden = 0;
		new PerformanceObserver(list => { window.golden += list.getEntries().filter(entry => entry.name.includes('/golden_')).length; }).observe({ type: 'resource', buffered: true });
	});
	await page.mouse.move(5, 5);
	await page.mouse.move(9, 9);
	await page.waitForTimeout(400);
	assert.equal(await page.evaluate(() => window.golden), 0, 'Data saving turns the early loading off');
	await page.context().close();
}
await chromium.close();

// Firefox and Safari have no speculation rules: the same steps there.
for (const engine of ['firefox', 'webkit']) {
	const browser = await launchFixtureBrowser({ headless: true, engine });
	const page = await open(browser);
	await page.goto(base + '/library/battlegrounds/minions/');
	await page.evaluate(() => { window.samePage = true; window.hits = []; });
	const paths = await page.locator('.hscl-card__link').evaluateAll(links => links.map(link => link.pathname));
	await page.locator('[data-minion]').first().hover();
	await page.locator('#hscl-compare').waitFor();
	await page.locator('.hscl-card__link').first().click();
	await page.waitForURL(base + paths[0]);
	await settled(page);
	await page.locator('.hscl-neighbours [rel="next"]').click();
	await page.waitForURL(base + paths[1]);
	await settled(page);
	const shown = await state(page);
	assert(shown.same && shown.canonical === base + paths[1], engine + ' opens cards in place: ' + JSON.stringify(shown));
	await browser.close();
}

assert.deepEqual(errors, []);
console.log('card-library in-place passed');
