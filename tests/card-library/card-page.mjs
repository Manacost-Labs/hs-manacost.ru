// The page of one constructed card: finishes, tokens, decks, statistics, ranks and addresses.
import { expect } from '@playwright/test';
import assert from 'node:assert/strict';
import { base, check, context, desktopPage, finish, fixture, head, isMarked, isSettled, local, save, shots } from './suite.mjs';

// Card page.
const metadata = 'https://api.hs-manacost.ru/v1/cards/' + fixture.card.id;
const prefix = 'https://api.hs-manacost.ru/v1/renders/' + fixture.card.id + '/';
const variant = kind => ({
	512: { url: prefix + kind + '_512.webp?v=abcd' },
	full: { url: prefix + kind + '.webp?v=abcd' },
});
// A late API response must not push the details below the fold on phones.
for (const kinds of [['normal', 'golden'], ['normal', 'golden', 'diamond', 'signature']]) {
	const delayed = await context.newPage();
	await delayed.setViewportSize({ width: 390, height: 844 });
	let release;
	const gate = new Promise(resolve => { release = resolve; });
	await delayed.route(metadata, async route => {
		await gate;
		const renders = Object.fromEntries(kinds.map(kind => [kind, variant(kind)]));
		await route.fulfill({ headers: { 'Access-Control-Allow-Origin': '*' }, json: { data: { id: fixture.card.id, renders } } });
	});
	await delayed.route(variant('normal')[512].url, route => route.abort());
	await delayed.goto(base + fixture.card.path);
	await delayed.evaluate(() => document.fonts.ready.then(() => true));
	const details = delayed.locator('.hscl-detail__info');
	const top = await details.evaluate(el => el.getBoundingClientRect().top + scrollY);
	check(!await delayed.locator('.hscl-versions').count(), 'Metadata is still pending');
	const galleryGold = delayed.locator('.hscl-media').getByAltText('Золотая карта');
	const indexed = /\/renders\/CATA_553\/golden_512\.webp\?v=[a-f0-9]{12}$/;
	await expect(galleryGold).toHaveAttribute('src', indexed);
	release();
	await delayed.locator('.hscl-versions [role="status"]').waitFor({ state: 'visible' });
	await expect(galleryGold).toHaveAttribute('src', variant('golden')[512].url);
	const pressed = await delayed.locator('.hscl-versions [data-kind]').evaluateAll(nodes =>
		nodes.map(node => node.getAttribute('aria-pressed')));
	assert.deepEqual(pressed, kinds.map(kind => String(kind === 'normal')));
	check(Math.abs(await details.evaluate(el => el.getBoundingClientRect().top + scrollY) - top) < 1,
		'Delayed metadata and failed normal probe keep details stable at 390px for ' + kinds.length + ' finishes');
	await delayed.close();
}
// A fast first click must keep the original bitmap through both network and decode.
{
	const cold = await context.newPage();
	const golden = variant('golden')[512].url;
	await cold.route(metadata, route => route.fulfill({
		headers: { 'Access-Control-Allow-Origin': '*' },
		json: { data: { id: fixture.card.id, renders: { normal: variant('normal'), golden: variant('golden') } } },
	}));
	let release, requests = 0;
	const gate = new Promise(resolve => { release = resolve; });
	await cold.route(golden, async route => {
		requests++;
		await gate;
		await route.fallback();
	});
	await cold.addInitScript(url => {
		const decode = HTMLImageElement.prototype.decode;
		HTMLImageElement.prototype.decode = function () {
			if (this.src !== url || window.rejectGold) return decode.call(this);
			return new Promise((resolve, reject) => { window.rejectGold = reject; });
		};
	}, golden);
	await cold.addInitScript(() => localStorage.setItem('hscl-decks-view-v2', 'cards'));
	await cold.goto(base + fixture.card.path, { waitUntil: 'domcontentloaded' });
	check(await cold.locator('.hscl-decks.hs-view-deckview').count() === 1, 'Default card feed is Deckview');
	const figure = cold.locator('[data-render-id]');
	const gold = figure.locator('[data-kind="golden"]');
	await cold.waitForFunction(url => document.querySelector('[data-render-id] a')?.dataset.zoomMedium === url,
		variant('normal')[512].url);
	const displayed = () => figure.evaluate(el => {
		const img = el.querySelector('img');
		return [img.currentSrc, img.complete && img.naturalWidth > 0, el.querySelector('a').href,
			el.querySelector('[aria-pressed="true"]')?.dataset.kind];
	});
	const original = await displayed();
	check(original[1] && original[3] === 'normal', 'Normal finish is visible before a cold switch');
	await gold.click();
	assert.deepEqual(await displayed(), original);
	release();
	await cold.waitForFunction(() => !!window.rejectGold);
	assert.deepEqual(await displayed(), original);
	await cold.evaluate(() => window.rejectGold(new Error('decode failed')));
	await figure.locator('[role="status"]').waitFor({ state: 'visible' });
	assert.deepEqual(await displayed(), original);
	await expect(cold.locator('.hscl-media').getByAltText('Золотая карта')).toHaveAttribute('src', /\/renders\/CATA_553\/golden_512\.webp\?v=[a-f0-9]{12}$/);
	await gold.click();
	await cold.waitForSelector('[data-kind="golden"][aria-pressed="true"]');
	assert.deepEqual(await displayed(), [golden, true, variant('golden').full.url, 'golden']);
	check(requests <= 2, 'Retry mounts decoded gold without another request');
	await cold.close();
}
const page = await desktopPage();
const settled = () => isSettled(page);
const marked = () => isMarked(page);
const child = 'CATA_190t14';
const childUrl = 'https://api.hs-manacost.ru/v1/cards/' + child;
const childBase = 'https://api.hs-manacost.ru/v1/renders/' + child + '/normal';
await page.route('https://api.hs-manacost.ru/v1/cards/JAIL_EVENT_100t', route => route.fulfill({
	headers: { 'Access-Control-Allow-Origin': '*' },
	json: { data: { id: 'JAIL_EVENT_100t', collectible: false, name: { ru: 'Мргл?..' }, renders: {} } },
}));
await page.route(childUrl, route => route.fulfill({
	headers: { 'Access-Control-Allow-Origin': '*' },
	json: { data: { id: child, collectible: false, name: { ru: 'Отпрыск Смертокрыла' }, renders: {
		normal: { 256: { url: childBase + '_256.webp?v=abcd' }, 512: { url: childBase + '_512.webp?v=abcd' } }
	} } },
}));
await page.route(metadata, route => route.fulfill({
	headers: { 'Access-Control-Allow-Origin': '*' },
	json: { data: { id: fixture.card.id, token_ids: [child, 'JAIL_EVENT_100t', child, '../bad'], renders: { normal: variant('normal'), signature: variant('signature'), golden: null } } },
}));
const stylesRequested = new Set();
let extraDeckRequests = 0;
let uploadedDeckRequests = 0;
await page.route('https://api.decks.hs-manacost.ru/render**', route => {
	stylesRequested.add(new URL(route.request().url()).searchParams.get('image_style'));
	if (route.request().url().includes('AAECAwQFBgcJ')) extraDeckRequests++;
	if (route.request().url().includes('AAECAwQFBgcK')) uploadedDeckRequests++;
	return route.fulfill({ headers: { 'Access-Control-Allow-Origin': '*' }, json: {
		success: true, image_style: 'parchment', image_url: 'https://api.decks.hs-manacost.ru/static/generated/test.jpg'
	} });
});
await page.route('https://api.decks.hs-manacost.ru/static/generated/test.jpg', route => route.fulfill({
	contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="600" height="1800"/>'
}));
// A standalone article shortcode below the fold has no switch or feed wrapper.
const articlePath = `${base}/deckview-article-test/`;
await page.route(articlePath, async route => {
	const source = await route.fetch({ url: base + fixture.card.path });
	const html = (await source.text()).replace(/<body[^>]*>/i, match => match +
		'<script>delete window.IntersectionObserver;</script>' +
		'<div class="hs-decks-container hs-decks-container-random"><div id="decks-grid" class="hs-decks-grid hs-decks-grid-random" data-per-page="1">' +
		'<div class="deck-card"><div class="deck-header">Случайная колода</div><div class="deck-image"><img src="https://api.decks.hs-manacost.ru/static/generated/test.jpg" alt=""></div></div>' +
		'<div class="deck-card">Другая страница</div></div></div>' +
		'<div class="tagdiv-type"><div class="hs-single-deck-container" id="uploaded-deck" style="max-width:600px">' +
		'<div class="deck-card deck-single"><div class="deck-header"><h3 class="deck-title">Колода с картинкой редактора</h3></div>' +
		'<div class="deck-image"><img src="https://api.decks.hs-manacost.ru/static/generated/test.jpg" width="600" height="1800" alt=""></div>' +
		'<div class="deck-actions"><button class="copy-code-btn" data-code="AAECAwQFBgcK">Код</button></div></div></div></div>' +
		'<div class="hs-single-deck-container" id="bare-deck" style="margin-top:300vh;max-width:600px">' +
		'<div class="deck-card deck-single"><div class="deck-header"><h3 class="deck-title">Колода в статье</h3></div><div class="deck-image">Fallback</div>' +
		'<div class="deck-actions"><button class="copy-code-btn" data-code="AAECAwQFBgcI">Код</button></div><div class="deck-list-row">List</div></div></div>' +
		'<div class="hs-single-deck-container"><div class="deck-card deck-single"><input class="deck-code-input" value="AAECAwQFBgcJ"></div></div>');
	await route.fulfill({ response: source, body: html });
});
await page.goto(articlePath);
await page.locator('.hs-single-deck-container .hs-deckview img').first().waitFor();
// The picture the editor uploaded with the deck is never swapped for Deckview.
const uploaded = page.locator('#uploaded-deck .deck-single');
check(await uploaded.locator('.deck-image img').isVisible() && await uploaded.locator('.hs-deckview').count() === 0 &&
	uploadedDeckRequests === 0, 'An article keeps the uploaded deck picture');
check(await uploaded.evaluate(card => {
	const box = card.querySelector('.deck-image');
	const image = box.querySelector('img');
	return Math.abs(image.clientWidth - card.clientWidth) <= 1 && Math.abs(box.clientHeight - image.clientHeight) <= 1 &&
		Math.abs(image.clientHeight / image.clientWidth - image.naturalHeight / image.naturalWidth) < 0.02 &&
		card.scrollHeight <= card.clientHeight;
}), 'An article block takes the full size of the uploaded picture without bands around it');
const single = page.locator('#bare-deck .deck-single');
await single.locator('.hs-deckview img').waitFor();
const random = page.locator('.hs-decks-grid-random .deck-card');
await expect(random.last()).toBeHidden();
check(await random.first().evaluate(card => card.offsetHeight <= innerHeight && card.querySelector('.deck-image').clientHeight > 0),
	'Pagination keeps the random deck image visible and fitted');
check(extraDeckRequests === 0, 'Without IntersectionObserver only the first deck is requested');
check(await page.evaluate(() => scrollY === 0) && !await single.locator('.deck-image').isVisible(), 'Article Deckview starts before scrolling without a switch');
check(await single.evaluate(card => card.offsetHeight <= innerHeight && card.scrollHeight <= card.clientHeight &&
	card.querySelector('.hs-deckview img').height > 0 && card.querySelector('.copy-code-btn').getBoundingClientRect().bottom <= card.getBoundingClientRect().bottom),
	'Article Deckview fits with its copy button');
// A feed card has extra rows below the preview. Exercise that markup outside the library.
await page.setViewportSize({ width: 1024, height: 768 });
check(await single.evaluate(card => {
	const feed = document.createElement('div');
	feed.className = 'hs-decks-container-server hs-view-deckview';
	feed.innerHTML = '<div class="hs-decks-grid"></div>';
	const grid = feed.firstElementChild;
	const item = card.cloneNode(true);
	item.classList.remove('deck-single');
	item.insertAdjacentHTML('beforeend', '<div class="deck-stats deck-stats-modern">30 игр</div><a class="deck-archetype-link" href="#">Об архетипе</a>');
	for (let i = 0; i < 4; i++) grid.append(item.cloneNode(true));
	document.body.append(feed);
	const [first, , third, fourth] = grid.children;
	const link = first.querySelector('.deck-archetype-link');
	const fits = first.offsetTop === third.offsetTop && fourth.offsetTop >= first.offsetTop + first.offsetHeight &&
		first.offsetHeight <= innerHeight && first.querySelector('.hs-deckview img').height > 0 &&
		link.getBoundingClientRect().bottom <= first.getBoundingClientRect().bottom;
	const header = first.querySelector('.deck-header');
	const title = header.querySelector('.deck-title');
	title.style.fontSize = '200%';
	title.textContent = 'Длинное название колоды Рыцаря Смерти '.repeat(5);
	const readable = header.scrollHeight <= header.clientHeight &&
		header.getBoundingClientRect().bottom <= first.querySelector('.hs-deckview').getBoundingClientRect().top;
	first.scrollTop = first.scrollHeight;
	const reachable = link.getBoundingClientRect().bottom <= first.getBoundingClientRect().bottom &&
		(first.scrollHeight <= first.clientHeight || getComputedStyle(first).overflowY === 'auto');
	feed.remove();
	return fits && readable && reachable;
}), 'Feed fits three decks across and keeps actions reachable with enlarged text');
await page.setViewportSize({ width: 1440, height: 1000 });
const preview = single.locator('.hs-deckview img');
await preview.evaluate(async image => {
	image.src = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="720" height="556"/>');
	await image.decode();
});
check(await single.evaluate(card => card.offsetHeight < innerHeight - 200 &&
	card.querySelector('.hs-deckview img').height <= card.querySelector('.hs-deckview').clientWidth),
	'A landscape Deckview does not stretch to fill the screen');
// A deck without its own picture shows Deckview: the feed view saved by the reader does not apply in articles.
for (const saved of ['list', 'cards']) {
	await page.evaluate(view => localStorage.setItem('hs-decks-view-v3', view), saved);
	await page.reload();
	await single.locator('.hs-deckview img').waitFor();
	check(!await single.locator('.deck-list-row').isVisible() && await page.evaluate(() => localStorage.getItem('hs-decks-view-v3')) === saved,
		'Article keeps Deckview with the saved ' + saved + ' feed view');
}
// The main feed already has a saved parchment. Pictures shows individual cards instead.
const feedPath = base + '/deckview-feed-test/';
let brokenFeedPreview = false;
await page.route(feedPath, async route => {
	const source = await route.fetch({ url: base + fixture.card.path });
	const html = (await source.text()).replace(/<body[^>]*>/i, match => match +
		'<div class="hs-decks-container hs-decks-container-server hs-view-deckview">' +
		'<div class="hs-view-toggle"><button class="hs-view-btn" data-view="deckview">Картинки</button>' +
		'<button class="hs-view-btn" data-view="cards">Плитки</button><button class="hs-view-btn" data-view="list">Список</button></div>' +
		'<div class="hs-decks-grid" id="decks-grid" data-server-feed="1"><div class="deck-card">' +
		'<div class="deck-header">Колода</div><div class="deck-image deck-feed-preview"><img src="https://api.decks.hs-manacost.ru/static/generated/test.jpg" alt="Колода"></div>' +
		'<div class="deck-image deck-image--cards"><a class="hs-alg-tile" href="/library/">Озарение</a></div>' +
		'<button class="copy-code-btn" data-code="AAECAwQFBgcJ">Код</button><div class="deck-list-row">Список</div></div></div></div>');
	const body = brokenFeedPreview ? html.replace('<img src="https://api.decks.hs-manacost.ru/static/generated/test.jpg" alt="Колода"',
		'<img class="deck-img-clickable" src="data:image/png,invalid" srcset="data:image/png,invalid 1x" data-fallback="https://api.decks.hs-manacost.ru/static/generated/test.jpg" alt="Колода"') : html;
	await route.fulfill({ response: source, body });
});
// Choices of the old separate switches do not hide the new default.
await page.evaluate(() => {
	localStorage.removeItem('hs-decks-view-v3');
	['hs-decks-feed-view-v2', 'hs-decks-view-v2', 'hs-decks-brief-view'].forEach(key => localStorage.setItem(key, 'cards'));
});
await page.goto(feedPath);
const feedButton = view => page.locator('.hs-decks-container > .hs-view-toggle [data-view="' + view + '"]');
const storedImage = page.locator('#decks-grid .deck-feed-preview');
const cardTiles = page.locator('#decks-grid .deck-image--cards');
await expect(feedButton('deckview')).toHaveAttribute('aria-pressed', 'true');
await expect(storedImage).toBeVisible();
await expect(cardTiles).toBeHidden();
await feedButton('cards').press('Enter');
await expect(cardTiles).toBeVisible();
await expect(storedImage).toBeHidden();
await page.reload();
await expect(feedButton('cards')).toHaveAttribute('aria-pressed', 'true');
await expect(cardTiles).toBeVisible();
await feedButton('list').press('Enter');
await expect(page.locator('#decks-grid .deck-list-row')).toBeVisible();
await expect(cardTiles).toBeHidden();
await feedButton('deckview').press('Enter');
await expect(storedImage).toBeVisible();
brokenFeedPreview = true;
await page.reload();
await expect.poll(() => storedImage.locator('img').evaluate(image => image.naturalWidth)).toBe(600);
check(extraDeckRequests === 0, 'Saved feed previews require no duplicate Deckview request');
// One choice serves the feed and the card pages.
await page.goto(base + fixture.card.path);
await expect(page.locator('.hscl-builds [data-view="deckview"]')).toHaveAttribute('aria-pressed', 'true');
await expect(page.locator('.hscl-decks .hs-deckview img')).toBeVisible();
await page.locator('.hscl-builds [data-view="cards"]').press('Enter');
let response = await page.goto(`${base}${fixture.card.path}`);
const versions = page.locator('.hscl-versions [data-kind]');
await versions.first().waitFor();
check(await versions.count() === 2, 'Only available finishes appear');
check(!await page.locator('[data-render-id] video, .hscl-versions button:not([data-kind])').count(), 'Finishes have no playback controls');
await page.waitForFunction(url => performance.getEntriesByName(url).length > 0, variant('signature')[512].url);
const createdCards = page.locator('.hscl-created .hs-card-tooltip');
await createdCards.waitFor();
const otherRank = page.locator('[aria-labelledby="hscl-rank"] a:not([aria-current])').first();
await otherRank.press('Enter');
await page.waitForURL(/\?rank=/);
await settled();
check(await versions.count() === 2 && await createdCards.count() === 1, 'Card finishes and the cards it creates survive a rank change');
await page.goBack();
await settled();
check(await versions.count() === 2 && await createdCards.count() === 1, 'Back restores the card finishes and the cards it creates');
await versions.last().press('Enter');
await page.waitForSelector('.hscl-versions [data-kind="signature"][aria-pressed="true"]');
check(await versions.first().evaluate(button => {
	button.click();
	const normal = button.getAttribute('aria-pressed') === 'true';
	button.nextElementSibling.click();
	return normal && button.nextElementSibling.getAttribute('aria-pressed') === 'true';
}), 'Warm switches commit synchronously in both directions');
check(await page.locator('[data-render-id] a').getAttribute('href') === prefix + 'signature.webp?v=abcd', 'Zoom follows the selected finish');
// A thumbnail error must not consume the independent lightbox retries.
const detailZoom = page.locator('[data-render-id] a').first();
const thumbnail = detailZoom.locator('img');
const missing = prefix + 'missing_256.webp?v=abcd';
const failImage = route => route.fulfill({ status: 404, body: '' });
await page.route(missing, failImage);
const legacy = await detailZoom.getAttribute('data-zoom-legacy');
await thumbnail.evaluate((img, args) => {
	img.removeAttribute('srcset');
	img.dataset.fallback = args.legacy;
	img.src = args.missing;
}, { missing, legacy });
await page.waitForFunction(url => {
	const img = document.querySelector('[data-render-id] img');
	return img.src === url && img.complete && img.naturalWidth > 0;
}, legacy);
check(await detailZoom.getAttribute('href') === variant('signature').full.url, '404 thumbnail preserves full zoom');
const medium = variant('signature')[512].url;
check(await detailZoom.getAttribute('data-zoom-medium') === medium, 'Zoom medium follows signature');
// The probe has already decoded medium. Use a fresh cache key to force a real second 404.
const missingMedium = medium.replace('v=abcd', 'v=dead');
await page.route(variant('signature').full.url, failImage);
for (const expected of [medium, legacy]) {
	if (expected === legacy) {
		await page.route(missingMedium, failImage);
		await detailZoom.evaluate((a, src) => { a.dataset.zoomMedium = src; }, missingMedium);
	}
	await detailZoom.press('Enter');
	await page.waitForSelector('dialog.hs-lightbox[open] .hs-lightbox__image.is-ready');
	const actual = await page.locator('dialog.hs-lightbox[open] .hs-lightbox__image').evaluate(img => img.src);
	assert.equal(actual, new URL(expected, base).href, '404 zoom retries ' + expected);
	check(await page.locator('dialog[open] .hs-lightbox__original').getAttribute('href') === actual, 'Original link tracks retry');
	await page.keyboard.press('Escape');
	await page.locator('dialog.hs-lightbox[open]').waitFor({ state: 'hidden' });
}
await page.unroute(missingMedium);
await page.unroute(variant('signature').full.url);
await page.unroute(missing);
const created = page.locator('.hscl-created .hs-card-tooltip');
await created.waitFor();
check(await page.locator('#hs-card-library :is([data-token-id="JAIL_EVENT_100t"], [src*="JAIL_EVENT_100t"], [srcset*="JAIL_EVENT_100t"], [href*="JAIL_EVENT_100t"], [data-image*="JAIL_EVENT_100t"])').count() === 0, 'No thumbnail or lightbox for the artless token');
check(await created.count() === 1 && await created.getAttribute('data-image') === childBase + '_256.webp?v=abcd', 'One published token with tooltip');
const childThumb = childBase + '_256.webp?v=abcd';
const childMedium = childBase + '_512.webp?v=abcd';
await page.route(childThumb, failImage);
await page.reload();
await created.locator('img').scrollIntoViewIfNeeded();
await page.waitForFunction(url => {
	const img = document.querySelector('.hscl-created img');
	return img?.src === url && img.naturalWidth > 0;
}, childMedium);
// A server-generated token also appears in token_ids, with a newer version.
await page.evaluate(id => sessionStorage.removeItem('hscl:metadata:' + id), child);
await page.route(childUrl, async route => {
	await page.locator('.hscl-media .hscl-token').first().evaluate((box, { child, childBase }) => {
		box.dataset.tokenId = child;
		const img = box.querySelector('img');
		img.sizes = '256px';
		img.srcset = childBase + '_256.webp?v=dead 256w, ' + childBase + '_512.webp?v=dead 512w';
	}, { child, childBase });
	await route.fallback();
}, { times: 1 });
const retry404 = page.waitForResponse(res => res.url() === childThumb && res.status() === 404);
await page.reload();
const reused = page.locator(`[data-token-id="${child}"] img`);
await reused.scrollIntoViewIfNeeded();
await retry404;
await page.waitForFunction(({ child, childMedium }) => {
	const img = document.querySelector(`[data-token-id="${child}"] img`);
	return img?.currentSrc === childMedium && img.complete && img.naturalWidth > 0;
}, { child, childMedium });
check(await reused.count() === 1 && !await reused.evaluate(img => img.hasAttribute('sizes') || img.hasAttribute('srcset')), 'Existing token uses fresh 512 after 256 fails');
let releaseMedium;
const holdMedium = new Promise(resolve => { releaseMedium = resolve; });
await page.route(childMedium, async route => {
	await holdMedium;
	await failImage(route);
});
await page.reload({ waitUntil: 'domcontentloaded' });
await created.locator('img').scrollIntoViewIfNeeded();
releaseMedium();
await page.locator('.hscl-created').waitFor({ state: 'detached' });
await page.unroute(childThumb);
await page.unroute(childMedium);
await page.unroute(childUrl);
await page.unroute(metadata);
check(response.status() === 200 && (await page.locator('h1').textContent()).trim() === fixture.card.name, 'Card page heading');
check(await page.locator('.hscl-related img').evaluateAll(images => images.length > 1 && new Set(images.map(image => image.src)).size === images.length), 'Detail banners use different artwork');
check(await page.locator('.hscl-detail img').first().evaluate(img => img.complete && img.naturalWidth > 0), 'Card art loads');
check((await page.locator('#hs-card-library').textContent()).includes('Статистика в колодах'), 'Card statistics');
check(await page.locator('.hscl-media .hscl-gallery').count() === 1 && await page.locator('.hscl-media .hscl-gallery .hscl-token').count() === 2, 'Illustrations and tokens share one gallery');
check(await page.locator('.hscl-media .hscl-gallery').evaluate(gallery => {
	const [art, token] = [gallery.querySelector('figure'), gallery.querySelector('.hscl-token')];
	return Math.abs(art.getBoundingClientRect().top - token.getBoundingClientRect().top) < 2 && !gallery.textContent.includes('EX1_');
}), 'The token starts beside the art with no technical codes');
const illustration = page.locator('.hscl-gallery .hscl-illustration img').first();
await illustration.press('Enter');
await page.waitForSelector('dialog.hs-lightbox[open]');
check(await page.locator('dialog.hs-lightbox .hs-lightbox__image').getAttribute('src') === await illustration.getAttribute('src'), 'Illustration opens from keyboard without a provider link');
{
	const viewer = page.locator('dialog.hs-lightbox[open]');
	const original = viewer.locator('.hs-lightbox__original');
	const first = await original.getAttribute('href');
	check(await viewer.locator('.hs-lightbox__next').isVisible(), 'Card gallery offers navigation');
	await page.keyboard.press('ArrowRight');
	const second = await original.getAttribute('href');
	check(second !== first && await page.locator('.hscl-media .hscl-gallery').evaluate((gallery, url) =>
		Array.from(gallery.querySelectorAll('img')).some(img => (img.closest('a')?.href || img.currentSrc || img.src) === url), second),
		'Right arrow stays in the same card gallery');
	await page.keyboard.press('ArrowLeft');
	check(await original.getAttribute('href') === first, 'Left arrow returns to the card illustration');
}
await page.keyboard.press('Escape');
await page.locator('dialog.hs-lightbox[open]').waitFor({ state: 'hidden' });
const tags = await head(page);
check(local(tags.canonical[0]) === fixture.card.path && !tags.robots.includes('noindex') && tags.description.length >= 70, 'Card page is indexable with its own canonical');
const deck = page.locator('.hscl-decks[data-hs-decks-embed]');
check(await deck.locator('.deck-image--cards .hs-alg-tile').first().isVisible(), 'The card page embeds feed cards with tiles');
const deckArt = deck.locator('.hs-arch-tiles .hs-alg-tile__art').first();
check(await deckArt.evaluate(img => /\/v1\/tiles\/|\/hs-card-library\/art\/u\//.test(img.src) && !!img.dataset.fallback),
	'Deck rows use framed portraits with a backup crop');
await deckArt.evaluate(img => img.dispatchEvent(new Event('error')));
await expect.poll(() => deckArt.evaluate(img => !img.dataset.fallback && img.complete && img.naturalWidth > 0 && getComputedStyle(img).visibility !== 'hidden')).toBe(true);
await page.locator('.hscl-builds [data-view="list"]').press('Enter');
check(await deck.locator('.deck-list-row').isVisible() && !await deck.locator('.deck-image--cards').isVisible(), 'Keyboard switches to feed rows');
check(await deck.locator('.deck-list-card-art[data-cost="8"] img').isVisible() && await deck.locator('.deck-list-curve').isVisible(), 'The imported list retains card art and the mana curve');
check(await deck.locator('.deck-list-sideboard img[alt="Хранительница тайн"]').isVisible(), 'The imported list retains sideboard cards outside the curve');
check(await deck.locator('.deck-list-card-art img').first().evaluate(img => {
	const frame = img.parentNode.getBoundingClientRect();
	const art = img.getBoundingClientRect();
	return art.left < frame.left && art.right > frame.right && art.bottom > frame.bottom && art.top < frame.top;
}), 'Portrait covers all circle edges even under theme size limits');
check(await deck.locator('.hs-arch-tiles li[data-image] a[href*="/library/"]').count() > 0, 'Deck tiles link to cards and expose a preview');
check(await deck.locator('.deck-code-input, .deck-code-field-label').count() === 0 &&
	await deck.locator('.deck-code-field .copy-code-btn[data-code]').count() === 1, 'Only the copy button exposes the deck code');
await deck.locator('.deck-image').evaluate(node => node.remove());
await page.locator('.hscl-builds [data-view="deckview"]').click();
await deck.locator('.hs-deckview img').first().waitFor();
check(await deck.locator('.deck-header + .hs-deckview').count() === 1, 'No original thumbnail needed');
// The fixture has one deck. Exercise a full row with a long title and tall render.
const grid = deck.locator('.hs-decks-grid');
await grid.evaluate(node => {
	const card = node.querySelector('.deck-card');
	for (let i = 0; i < 3; i++) node.append(card.cloneNode(true));
	node.children[2].querySelector('.deck-title > *').textContent = 'Стегодон Геренн Рыцарь Смерти';
});
for (const [width, height, columns] of [[1440, 900, 3], [1024, 768, 3], [1019, 768, 2], [768, 1024, 2], [540, 720, 2], [539, 720, 1], [390, 844, 1], [320, 640, 1]]) {
	await page.setViewportSize({ width, height });
	const layout = await grid.evaluate(node => {
		const decks = [...node.querySelectorAll('.deck-card')];
		const cards = decks.map(card => card.getBoundingClientRect());
		const row = cards.filter(card => card.top === cards[0].top);
		const bottom = Math.max(...row.map(card => card.bottom));
		return {
			columns: row.length,
			wrapped: cards.length === 4 && cards[row.length]?.top >= bottom,
			bottom: bottom - node.closest('.hscl-builds').getBoundingClientRect().top,
			overflow: node.scrollWidth - node.clientWidth,
			visible: decks.every(card => {
				const link = card.querySelector('.hs-deckview');
				const image = link.querySelector('img');
				return image.height > 0 && image.height <= link.clientHeight &&
					link.getBoundingClientRect().top >= card.querySelector('.deck-meta').getBoundingClientRect().bottom;
			}),
		};
	});
	check(layout.columns === columns && layout.wrapped && layout.overflow === 0 && layout.visible, 'Deck layout at ' + width);
	if (columns === 3) check(layout.bottom <= height, 'Full Deckview row fits at ' + width);
}
await grid.evaluate(node => node.querySelectorAll('.deck-card ~ .deck-card').forEach(card => card.remove()));
await page.setViewportSize({ width: 1440, height: 1000 });
check(stylesRequested.size === 1 && stylesRequested.has('parchment'), 'Only request the Deckview parchment template');
await deck.locator('.deck-header').evaluate(header => Promise.all(header.getAnimations().map(a => a.finished)));
check(await deck.evaluate(card => card.querySelector('.hs-deckview').getBoundingClientRect().top -
	card.querySelector('.deck-header').getBoundingClientRect().bottom >= 12), 'Gap between chips and parchment');
// Counted by the open page itself: the one being left can still ask for a picture while a reload is on its way.
const renders = await page.evaluate(() => performance.getEntriesByType('resource').filter(entry => entry.name.startsWith('https://api.decks.hs-manacost.ru/render')).length);
check(renders === 1 && await page.evaluate(() => localStorage.getItem('hs-decks-view-v3')) === 'deckview', 'A picture is requested once for all views and the choice is remembered');
await page.locator('.hscl-builds [data-view="list"]').click();
// Simulate two decoders that never finish and shorten only their watchdogs.
await page.evaluate(() => {
	const host = document.createElement('div');
	host.id = 'deck-timeout-test';
	host.className = 'hs-view-deckview';
	host.style.cssText = 'position:fixed;top:0;left:0;width:90px;z-index:1000';
	const decode = HTMLImageElement.prototype.decode;
	const timeout = window.setTimeout;
	let stalls = 2;
	HTMLImageElement.prototype.decode = function () {
		if (this.src.endsWith('/generated/test.jpg') && stalls-- > 0) return new Promise(() => {});
		return decode.call(this);
	};
	window.setTimeout = (fn, delay, ...args) => timeout(fn, delay === 10000 ? 150 : delay, ...args);
	window.restoreDeckTest = () => {
		HTMLImageElement.prototype.decode = decode;
		window.setTimeout = timeout;
		host.remove();
	};
	const code = document.querySelector('.hscl-builds .copy-code-btn[data-code]').dataset.code;
	for (let i = 0; i < 3; i++) {
		const item = document.createElement('div');
		item.className = 'deck-card';
		item.style.cssText = 'height:20px;overflow:hidden';
		item.innerHTML = '<input class="deck-code-input">';
		item.firstChild.value = code;
		host.append(item);
	}
	document.body.append(host);
	host.dispatchEvent(new Event('hs:deckview', { bubbles: true }));
});
await page.waitForSelector('#deck-timeout-test .deck-card:last-child .hs-deckview', { state: 'attached' });
check(await page.locator('#deck-timeout-test .hs-deckview').count() === 1, 'Two stalled pictures release both queue slots');
await page.evaluate(() => window.restoreDeckTest());
const formatPicker = page.locator('.hscl-stat-controls button');
const deckStatsStack = page.locator('.hscl-stat-stack');
check(await formatPicker.count() >= 1 && await deckStatsStack.locator('.hscl-metrics:visible').count() === 1 &&
	!await deckStatsStack.locator('meter:visible').count(), 'One constructed format without visible meters');
if (await formatPicker.count() > 1) {
	const height = (await deckStatsStack.boundingBox()).height;
	await formatPicker.last().press('Space');
	check(await formatPicker.last().getAttribute('aria-pressed') === 'true' &&
		await deckStatsStack.locator('.hscl-metrics:visible').count() === 1 &&
		(await deckStatsStack.boundingBox()).height === height, 'Keyboard changes format without shifting the next section');
	await formatPicker.first().click();
}
const rankLink = page.locator('[aria-labelledby="hscl-rank"] a:not([aria-current])').first();
check(await rankLink.count() === 1, 'The card page offers another rank');
{
	await page.evaluate(() => { window.hsclMarker = 1; });
	const rankName = (await rankLink.textContent()).trim();
	await page.evaluate(() => {
		window.rankFrames = [];
		function sampleRank() {
			const rank = document.querySelector('#hscl-rank');
			const section = rank?.closest('section');
			const tables = [...(section?.querySelectorAll('.hscl-metrics') || [])];
			window.rankFrames.push([!!rank?.closest('.hscl-stat-controls'), tables.filter(t => getComputedStyle(t).visibility === 'visible').length]);
			window.rankFrameId = requestAnimationFrame(sampleRank);
		}
		sampleRank();
	});
	await rankLink.click();
	await page.waitForURL(/\?rank=/);
	await settled();
	const frames = await page.evaluate(() => {
		cancelAnimationFrame(window.rankFrameId);
		return window.rankFrames;
	});
	check(frames.length > 1 && frames.every(([ready, count]) => ready && count === 1), 'Only one format is visible in every rank frame: ' + JSON.stringify(frames));
	check(await marked() && (await page.locator('[aria-labelledby="hscl-rank"] a[aria-current]').textContent()).trim() === rankName, 'The rank switch on a card page applies without a reload');
	check(await page.locator('.hscl-builds [data-view="list"]').isVisible() && await deck.locator('.deck-list-row').isVisible(), 'The current view and controls survive a rank change');
	await page.goBack();
	await settled();
	check(page.url() === `${base}${fixture.card.path}` && await marked(), 'Back returns to the default rank');
	check(await deck.locator('.deck-list-row').isVisible() && await page.locator('.hscl-builds [data-view="list"]').getAttribute('aria-pressed') === 'true', 'Back restores the chosen deck view');
	await page.locator('.hscl-builds [data-view="cards"]').click();
	check(await deck.locator('.deck-image--cards').isVisible() && await page.evaluate(() => localStorage.getItem('hs-decks-view-v3')) === 'cards', 'The card page remembers the view');
}
check((await page.locator('.hs-cat-head__crumbs').textContent()).includes('Библиотека карт'), 'Breadcrumbs lead to the library');
await page.screenshot({ path: `${shots}/card-desktop.png`, animations: 'disabled' });
await save(page, 'card');
await page.goto(`${base}/library/${fixture.card.id}/`);
check(page.url() === `${base}${fixture.card.path}`, 'Game id moves to the card page');
await page.goto(`${base}/library/wild${fixture.wild.path.slice('/library'.length)}`);
check(page.url() === `${base}${fixture.wild.path}`, 'Wild alias moves to the single card page');
response = await page.goto(`${base}/library/no-such-card-1/`);
check(response.status() === 404, 'Unknown card answers 404');

await finish();
