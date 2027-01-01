import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { unevenRows } from '../support/even-rows.mjs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const port = readFileSync('.artifacts/integration/runtime.env', 'utf8').match(/^WP_TEST_PORT=(\d+)$/m)[1];
const origin = 'http://127.0.0.1:' + port;
const url = origin + '/standard/assemble/';
const browser = await launchFixtureBrowser();
const errors = [];
const localOnly = route => route.request().url().startsWith(origin + '/') ? route.continue() : route.abort();
try {
	const page = await browser.newPage({ viewport: { width: 1440, height: 980 } });
	page.setDefaultTimeout(6000);
	page.on('pageerror', error => errors.push(error.message));
	await page.route('**/*', localOnly);
	const landing = await page.goto(url);
	assert.equal(landing.status(), 200);
	assert.doesNotMatch(await landing.text(), /data-tree=/, 'Only embed statistics on a direct card link');
	const ui = page.locator('#hs-assemble');
	const gallery = ui.locator('#hsa-catalog');
	const base = ui.locator('#hsa-bases');
	const results = ui.locator('#hsa-results');
	const donors = results.locator('.hsa-donor');
	assert.equal(await page.locator('h1').innerText(), 'Сборка в Hearthstone');
	const heading = page.locator('.hs-cat-head');
	const facts = (await heading.locator('.hs-cat-head__stats li').allTextContents()).map(text => text.trim());
	assert.deepEqual(facts.slice(0, 2), ['3 карты в Стандарте', '3 карты в Вольном'], 'The masthead counts the cards of both formats, so switching keeps it true');
	assert.match(facts[2], /^обновлено \d{1,2} \S+, \d\d:\d\d$/, 'and says when the data were collected: ' + facts[2]);
	assert.doesNotMatch(await heading.textContent(), /Статистика за 7 дней|HSReplay/);
	assert.deepEqual(await heading.locator('nav :is(a, [aria-current])').allTextContents(), ['Главная', 'Колоды', 'Сборка']);
	assert.equal(await page.title(), 'Сборка в Hearthstone — какую способность выбрать | Манакост');
	for (const tag of ['[property="og:title"]', '[name="twitter:title"]']) {
		assert.equal(await page.locator('meta' + tag).getAttribute('content'), await page.title());
	}
	assert.equal(await page.locator('link[rel=canonical]').getAttribute('href'), 'https://hs-manacost.ru/standard/assemble/');
	const description = await page.locator('meta[name=description]').getAttribute('content');
	assert.match(description, /«Собирает».*существо в центре.*винрейт/);
	assert.equal(await page.locator('meta[name="twitter:description"]').getAttribute('content'), description);
	assert.equal(await page.locator('meta[property="og:description"]').first().getAttribute('content'), description);
	assert.equal(await page.locator('meta[property="og:url"]').getAttribute('content'), 'https://hs-manacost.ru/standard/assemble/');
	assert.equal(await page.locator('meta[property="og:type"]').getAttribute('content'), 'website');
	const socialArt = await page.locator('meta[property="og:image"]').getAttribute('content');
	assert.equal(socialArt, 'https://hs-manacost.ru/wp-content/mu-plugins/hs-expansions/band/reign-of-the-black-empire-1400.webp');
	assert.equal(await page.locator('meta[property="og:image:width"]').getAttribute('content'), '1400');
	assert.equal(await page.locator('meta[property="og:image:height"]').getAttribute('content'), '467');
	assert.equal(await page.locator('meta[name="twitter:image"]').getAttribute('content'), socialArt);
	assert.equal(await page.locator('meta[name="twitter:image:alt"]').getAttribute('content'),
		await page.locator('meta[property="og:image:alt"]').getAttribute('content'));
	const banner = page.locator('.hs-cat-head__art');
	assert.ok((await banner.getAttribute('srcset')).includes(new URL(socialArt).pathname + ' 1400w'));
	assert.match(await banner.getAttribute('srcset'), /reign-of-the-black-empire-700\.webp 700w/);
	assert.equal(await banner.getAttribute('width'), '700');
	assert.equal(await banner.getAttribute('height'), '233');
	assert.ok(await banner.evaluate(img => img.naturalWidth > 0 && img.fetchPriority === 'high'));
	assert.match(await page.locator('meta[name=robots]').first().getAttribute('content'), /noindex/);
	await gallery.waitFor();
	assert.equal(await gallery.locator('a:visible').count(), 3);
	assert.equal(await base.isVisible(), false);
	const played = gallery.locator('[data-card="BE_044"]:visible');
	assert.match(await played.innerText(), /РЕ-3-ВЕР/);
	assert.match(await played.innerText(), /2 существа/);
	await page.evaluate(() => { window.keep = true; });
	await page.route('**/cards/standard/BE_044/69621*', async route => {
		const response = await route.fetch();
		const data = await response.json();
		// One lucky game must not displace a well-observed card in win-rate order.
		const rare = data.donors[1];
		rare.win = 100;
		rare.options[0] = { ...rare.options[0], picks:1, win:100, low:true };
		rare.options[1] = { ...rare.options[1], picks:0, win:null, low:true };
		const time = Date.UTC(2025, 0, 3) / 1000;
		await route.fulfill({ response, json:{ ...data, time, stale:true } });
	});
	await played.click();
	await base.waitFor();
	assert.equal(await base.locator('button').count(), 2);
	assert.match(await base.innerText(), /60,0%/);
	assert.match(await ui.locator('#hsa-path').innerText(), /собирает существо за \(4\)/);
	const catalogDate = await ui.locator('#hsa-date').innerText();
	await ui.locator('#hsa-class').selectOption('MAGE');
	const search = ui.locator('#hsa-search');
	const retained = await base.locator('button').last().elementHandle();
	await search.fill('Антонидас');
	assert.ok(await retained.evaluate(button => button.isConnected), 'Filtering preserves already loaded artwork');
	assert.equal(await base.locator('button').count(), 1);
	await page.keyboard.press('Enter');
	await results.waitFor();
	assert.equal(await ui.locator('#hsa-date').innerText(), 'Архив за 03.01.2025');
	assert.match(await ui.locator('#hsa-path').innerText(), /Антонидас/);
	assert.equal(await ui.locator('#hsa-path img').count(), 2);
	assert.equal(await ui.locator('#hsa-tool details, details:visible, #hsa-advice, #hsa-picker').count(), 0, 'No disclosures or extra steps in the selection flow');
	assert.equal(await donors.count(), 2, 'Show choices directly after selecting the middle card');
	assert.match(await donors.first().innerText(), /Тюремщик/);
	assert.match(await donors.first().innerText(), /Выпадает 48,2%/);
	await ui.locator('#hsa-order').selectOption('win');
	assert.match(await donors.first().innerText(), /Кэрн/);
	await donors.first().scrollIntoViewIfNeeded();
	await donors.first().locator('img').waitFor({ state:'attached' });
	assert.equal(await donors.first().locator('img').count(), 1);
	assert.equal(await donors.first().locator('.hsa-choice').count(), 2);
	assert.match(await donors.first().innerText(), /Винрейт карты 69,5%/);
	assert.match(await donors.last().locator('.hsa-label').innerText(), /100,0%.*Мало данных/s);
	assert.doesNotMatch(await donors.first().locator('.hsa-label').innerText(), /Мало данных/);
	await ui.locator('#hsa-order').selectOption('pick');
	assert.match(await donors.first().innerText(), /Выбор карты 87,2%/);
	const pair = donors.first().locator('.hsa-choice');
	assert.match(await pair.first().innerText(), /69,5%/);
	assert.match(await pair.first().innerText(), /84,3%/);
	assert.match(await pair.first().locator('mark').innerText(), /призывает Бейна/);
	assert.match(await pair.last().locator('mark').innerText(), /Предсмертный хрип/);
	assert.match(await pair.last().innerText(), /Мало данных/);
	await search.fill('кэрн');
	assert.equal(await donors.count(),1);
	await search.fill('несуществующее');
	assert.match(await results.innerText(), /Ничего/);
	await search.fill('Дракон');
	assert.match(await results.innerText(), /Нет данных/);
	await search.fill('');
	for (const width of [1440, 1024, 880, 768, 540, 390, 320]) {
		await page.setViewportSize({ width, height: 1000 });
		await page.evaluate(() => document.fonts.ready);
		const spill = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
		assert.ok(spill <= 0, 'page overflow at ' + width + ' by ' + spill);
		assert.ok(await results.locator('.hsa-choice').evaluateAll(nodes => nodes.every(node => node.scrollWidth <= node.clientWidth + 1)));
		if ([390, 1440].includes(width)) await ui.screenshot({path: '.artifacts/assemble/ui-' + width + '.png'});
	}
	await page.setViewportSize({ width: 1280, height: 960 });
	await page.evaluate(() => { document.documentElement.style.zoom = '2'; });
	assert.ok(await ui.evaluate(el => el.scrollWidth <= el.clientWidth + 1));
	await page.evaluate(() => { document.documentElement.style.zoom = ''; });
	await page.reload();
	await results.waitFor();
	assert.match(await ui.locator('#hsa-path').innerText(), /Антонидас/);
	await page.goBack();
	await base.waitFor();
	assert.equal(await ui.locator('#hsa-date').innerText(), catalogDate);
	// Forward updates the address before the detail request finishes. Cancelling must restore the visible state.
	const baseURL = page.url();
	await page.route('**/cards/standard/BE_044/69621*', route => route.fulfill({ status:503 }), { times:1 });
	await page.goForward();
	await ui.getByRole('button', {name:'Повторить'}).waitFor();
	await ui.locator('[data-format=standard]').click();
	await base.waitFor();
	assert.equal(page.url(), baseURL, 'Re-selecting the active format clears the failed history URL');
	assert.equal(await ui.locator('#hsa-status').textContent(), '');
	await page.evaluate(() => { window.keep = true; });
	const requests = [];
	page.on('request', request => {
		if (request.url().includes('/hs-assemble/v1/cards/')) requests.push(request.url());
	});
	for (const format of ['wild', 'standard', 'wild', 'standard']) {
		const tab = ui.locator('[data-format=' + format + ']');
		await tab.focus();
		await page.keyboard.press('Enter');
		await ui.locator('[aria-current=page][data-format=' + format + ']').waitFor();
		assert.ok(await tab.evaluate(a => document.activeElement === a), 'Format changes must keep keyboard focus');
	}
	assert.equal(requests.length, 1, 'Reuse both the embedded and fetched format');
	await ui.locator('#hsa-back').click();
	await gallery.waitFor();
	assert.equal(page.url(), url, 'Returning to the main catalogue keeps the canonical URL');
	await ui.getByRole('link', {name:'Вольный'}).click();
	await ui.locator('[data-format="wild"][aria-current="page"]').waitFor();
	await gallery.locator('[data-card="BE_004"]:visible').click();
	await base.waitFor();
	assert.equal(await ui.locator('#hsa-class:visible').count(),0);
	await page.goBack();
	await gallery.waitFor();
	assert.ok(await page.evaluate(() => window.keep), 'selections do not reload the page');
	await page.route('**/cards/wild/BE_087/top*', route => route.fulfill({ status:503 }));
	await gallery.locator('[data-card="BE_087"]:visible').click();
	await ui.getByRole('button',{name:'Повторить'}).waitFor();
	await page.unroute('**/cards/wild/BE_087/top*');
	await page.route('**/cards/wild/BE_087/top*', route => route.fulfill({ json:{ id:'BE_087', format:'wild', bases:[] } }), { times:1 });
	await ui.getByRole('button',{name:'Повторить'}).click();
	await ui.getByRole('button',{name:'Повторить'}).click();
	await base.waitFor();
	assert.match(await ui.locator('#hsa-path').innerText(), /Непроглядные глубины/);
	const plain = await browser.newPage({ javaScriptEnabled:false });
	await plain.route('**/*', localOnly);
	await plain.goto(url);
	assert.equal(await plain.locator('#hsa-catalog a:visible').count(), 3);
	assert.equal(await plain.locator('#hsa-catalog details').count(), 0, 'No collapsed how-to details block in catalogue');
	assert.equal(await plain.locator('#hsa-catalog [data-list=standard] img').count(), 3);
	const detail = await plain.goto(url+'?format=wild&card=BE_004');
	assert.match(detail.headers()['x-robots-tag'] || '', /noindex/);
	assert.match(await plain.locator('#hs-assemble').innerText(), /призывает Бейна/);
	const touch = await browser.newPage({ viewport:{ width:390, height:844 }, isMobile:true, hasTouch:true });
	await touch.route('**/*', localOnly);
	await touch.route(/renders\/|constructed-related\//, route =>
		route.fulfill({ contentType:'image/svg+xml', body:'<svg xmlns="http://www.w3.org/2000/svg" width="256" height="388"></svg>' }));
	await touch.goto(url);
	assert.equal(await touch.locator('.hs-cat-head__stats li').count(), 3);
	assert.equal(await touch.title(), await page.title());
	await touch.evaluate(() => { document.documentElement.dataset.hsTheme = 'dark'; });
	// Light text on the dark page itself: a surface of its own stood out as a second dark rectangle.
	assert.deepEqual(await touch.locator('#hs-assemble').evaluate(el => [getComputedStyle(el).backgroundColor, getComputedStyle(el).color]), ['rgba(0, 0, 0, 0)', 'rgb(231, 234, 236)']);
	const ours = /^https:\/\/api\.hs-manacost\.ru\/v1\/renders\/BE_044\/normal_512\.webp\?v=[a-f0-9]{12}/;
	assert.match(await touch.locator('[data-card="BE_044"]:visible img').getAttribute('src'), ours);
	await touch.locator('[data-card="BE_044"]:visible').tap();
	await touch.locator('#hsa-bases button').first().tap();
	await touch.locator('#hsa-results').waitFor();
	assert.match(await touch.locator('#hsa-path img').first().getAttribute('src'), ours, 'The selected card is ours too');
	// A card that arrives while its button is off the page loses its placeholder too: nobody tells the page about it.
	const slow = await browser.newPage({ viewport:{ width:1440, height:980 } });
	let arrive;
	const late = new Promise(resolve => { arrive = resolve; });
	await slow.route('**/*', localOnly);
	await slow.route(/renders\/|constructed-related\//, async route => {
		await late;
		await route.fulfill({ contentType:'image/svg+xml', body:'<svg xmlns="http://www.w3.org/2000/svg" width="256" height="388"></svg>' });
	});
	await slow.goto(url, { waitUntil:'domcontentloaded' });
	await slow.locator('[data-card="BE_044"]:visible').click();
	const button = await slow.locator('#hsa-bases button').first().elementHandle();
	await slow.waitForFunction(node => node.querySelector('img')?.dataset.hsSkeleton === 'card', button);
	await slow.locator('#hsa-search').fill('несуществующее');
	assert.equal(await button.evaluate(node => node.isConnected), false);
	arrive();
	await slow.waitForFunction(node => node.querySelector('img').complete && node.querySelector('img').naturalWidth > 0, button);
	await slow.locator('#hsa-search').fill('');
	assert.deepEqual(await button.evaluate(node => [node.isConnected, node.querySelector('img').hasAttribute('data-hs-skeleton')]), [true, false]);
	await slow.close();
	// Our server fails: the spare picture loads once. Both fail: the card stays without a picture, and nothing loops.
	for (const spare of [true, false]) {
		const failing = await browser.newPage({ viewport:{ width:390, height:844 } });
		const asked = [];
		await failing.route('**/*', localOnly);
		await failing.route(/renders\/BE_044\/|constructed-related\/BE_044\.png/, route => {
			asked.push(route.request().url());
			return spare && asked.at(-1).includes('constructed-related')
				? route.fulfill({ contentType:'image/svg+xml', body:'<svg xmlns="http://www.w3.org/2000/svg" width="404" height="558"></svg>' }) : route.abort();
		});
		await failing.goto(url);
		const art = failing.locator('#hsa-catalog [data-list=standard] [data-card="BE_044"] img');
		await failing.waitForFunction(loaded => {
			const img = document.querySelector('#hsa-catalog [data-list=standard] [data-card="BE_044"] img');
			return img && (loaded ? img.src.includes('constructed-related') && img.naturalWidth > 0 : img.hidden);
		}, spare);
		await failing.waitForTimeout(300);
		assert.equal(asked.filter(address => address.includes('constructed-related')).length, 1, 'One try of the spare: ' + asked);
		assert.equal(await art.isVisible(), spare);
		await failing.close();
	}
	await touch.locator('.hsa-donor button').first().tap();
	await touch.locator('#hsa-preview img').waitFor();
	const dialog = touch.getByRole('dialog', { name:/Кэрн|Тюремщик/ });
	assert.equal(await dialog.evaluate(el => getComputedStyle(el).backgroundColor), 'rgba(0, 0, 0, 0)');
	assert.equal(await dialog.evaluate(el => getComputedStyle(el).borderTopWidth), '0px');
	for (const [width, height] of [[320, 568], [640, 320], [390, 844]]) {
		await touch.setViewportSize({width, height});
		const close = await dialog.getByRole('button', {name:'Закрыть'}).boundingBox();
		const art = await dialog.locator('img').boundingBox();
		assert.ok(close.width >= 44 && close.height >= 44 && close.y >= 0 && close.x + close.width <= width);
		assert.ok(art.x >= 0 && art.y >= 0 && art.x + art.width <= width && art.y + art.height <= height);
		assert.ok(art.height >= Math.min(width, height) * 0.75);
	}
	await touch.touchscreen.tap(2, 2);
	assert.ok(await touch.locator('#hsa-preview').isHidden());
	await touch.locator('.hsa-donor button').first().tap();
	await touch.locator('#hsa-dismiss').tap();
	assert.ok(await touch.locator('#hsa-preview').isHidden());
	assert.equal(await touch.locator('.hsa-choice:visible').count(),4);
	assert.ok(await touch.locator('.hsa-donor').first().evaluate(row => {
		const [art, text] = [...row.children].map(c => c.getBoundingClientRect());
		return art.right <= text.left && row.scrollWidth <= row.clientWidth + 1;
	}));
	await touch.setViewportSize({width:320,height:640});
	for (const control of await touch.locator('#hs-assemble :is(select,input,button):visible').all()) {
		assert.ok((await control.boundingBox()).height >= 44, 'Touch controls are at least 44 px tall');
	}
	await touch.emulateMedia({reducedMotion:'reduce'});
	const zoom = touch.locator('.hsa-donor button').first();
	await zoom.focus();
	await touch.keyboard.press('Enter');
	await dialog.waitFor();
	assert.equal(await dialog.evaluate(el => el.getAnimations({subtree:true}).length), 0);
	await touch.keyboard.press('Escape');
	assert.ok(await zoom.evaluate(button => document.activeElement === button));
	const controls = await touch.locator('.hsa-filters select').evaluateAll(nodes => nodes.map(n => n.getBoundingClientRect().top));
	assert.equal(controls[0], controls[1], 'Common filters fit in one row on the smallest phone');
	const baseId = new URL(touch.url()).searchParams.get('base');
	for (const format of ['wild', 'standard']) {
		await touch.locator('[data-format=' + format + ']').tap();
		await touch.locator('[data-format=' + format + '][aria-current]').waitFor();
		assert.ok(await touch.locator('#hsa-results').isVisible(), 'Keep the chosen creature when it exists in both formats');
		assert.equal(new URL(touch.url()).searchParams.get('base'), baseId);
	}
	await touch.locator('#hsa-back').tap();
	await touch.locator('#hsa-bases').waitFor();
	// Whatever the number of cards, none stands alone in the last row; names start and numbers end level.
	const layout = await browser.newPage({ viewport:{ width:1440, height:900 } });
	await layout.route('**/*', localOnly);
	await layout.goto(url);
	for (const width of [320, 390, 640, 768, 960, 1024, 1440]) {
		await layout.setViewportSize({ width, height:900 });
		for (const count of [...Array(30).keys()].map(index => index + 2).concat(37, 41, 43, 49, 61, 85, 121, 127, 151)) {
			const rows = await layout.evaluate(count => {
				const list = document.querySelector('#hsa-catalog .hsa-gallery:not([hidden])');
				window.sample ??= list.firstElementChild.cloneNode(true);
				const names = ['Радж', 'Непроглядные глубины', 'Последний хранитель древних стихий'];
				list.replaceChildren(...Array.from({ length:count }, (_, index) => {
					const card = window.sample.cloneNode(true);
					card.querySelector('.hsa-name').textContent = names[index % names.length];
					return card;
				}));
				const tops = new Map();
				for (const card of list.children) tops.set(Math.round(card.getBoundingClientRect().top), (tops.get(Math.round(card.getBoundingClientRect().top)) ?? 0) + 1);
				return [...tops.values()];
			}, count);
			assert.ok(rows.every(size => size > 1), `No card stands alone: ${count} cards at ${width}px give rows of ${rows}`);
			assert.ok(rows.every(size => size <= 7) && (width > 700 ? rows[0] >= Math.min(count, 4) : rows[0] <= 3), `Sensible rows at ${width}px: ${rows}`);
			if (count === 13 || count === 7) {
				const level = await unevenRows(layout, '#hsa-catalog .hsa-gallery:not([hidden]) > a', { picture:'img, .hsa-cover', name:'.hsa-name', number:'small' });
				assert.ok(level.compared > 0 && !level.uneven.length, `Rows are level at ${width}px: ${level.uneven.slice(0, 3).join('; ')}`);
			}
		}
		assert.ok(await layout.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth), `No horizontal scroll at ${width}px`);
	}
	await layout.close();
	assert.deepEqual(errors, []);
	console.log('Assemble gallery, direct pools, statistics, history, keyboard, touch, archive, retry and no-JS checks passed');
} finally {
	await browser.close();
}
