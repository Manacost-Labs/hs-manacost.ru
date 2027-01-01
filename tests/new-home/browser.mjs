// New home page in a real browser: widths, bookmarks, opened articles, dialogs, tabs, copying and the menu switch.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const port = readFileSync('.artifacts/integration/runtime.env', 'utf8').match(/^WP_TEST_PORT=(\d+)$/m)[1];
const base = `http://127.0.0.1:${port}`;
const fixture = JSON.parse(readFileSync('.artifacts/new-home/fixture.json', 'utf8'));
assert.equal(fixture.days.length, 2, 'Two archetypes moved since the patch');
const browser = await launchFixtureBrowser();
const errors = [];
const tagdiv = ['td-composer/legacy/Newspaper/assets/css/td_legacy_main.css', 'td-standard-pack/Newspaper/assets/css/td_standard_pack_main.css'].map(file => 'wordpress/plugins/' + file);

async function open(width, { path = '/glavnaya/', dark = false, storage = {} } = {}) {
	const context = await browser.newContext({ viewport: { width, height: 900 }, hasTouch: width < 1019, isMobile: width < 1019, permissions: ['clipboard-read', 'clipboard-write'] });
	const entries = dark ? { ...storage, 'hs-color-scheme': 'dark' } : storage;
	// Only for the first page: later ones must see what the site itself has stored.
	await context.addInitScript(values => {
		if (!sessionStorage.getItem('fixture')) {
			Object.entries(values).forEach(([key, value]) => localStorage.setItem(key, value));
			sessionStorage.setItem('fixture', '1');
		}
	}, entries);
	const page = await context.newPage();
	page.on('pageerror', error => errors.push(`${width} ${path}: ${error.message}`));
	await page.goto(base + path);
	return page;
}
const fits = async (page, where) => assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'Scrolls sideways: ' + where);
const stored = (page, key) => page.evaluate(name => localStorage.getItem(name), key);

try {
	for (const width of [320, 390, 768, 1024, 1440]) {
		const page = await open(width, { dark: width === 390 || width === 1024 });
		const home = page.locator('#hs-home');
		// On the live site tagDiv, switched off here, loads its own styles after ours.
		for (const path of tagdiv) await page.addStyleTag({ path });
		await fits(page, `new home page at ${width}`);
		assert.equal(await page.locator('h1').count(), 1, 'One main heading');
		assert.equal(await home.locator('.hsh-front [data-id]').count(), 6, 'Six covers on top');
		assert.equal(await home.locator(`[data-id="${fixture.hidden}"]`).count(), 0, 'An article kept off the home page stays off');
		assert.deepEqual(await home.locator('.hsh-vip').evaluateAll(nodes => [...new Set(nodes.map(node => getComputedStyle(node).backgroundImage + getComputedStyle(node).backgroundColor))]), ['nonergba(0, 0, 0, 0)'], 'The VIP mark has no plate');
		assert.ok(await home.locator('.hsh-daily').isVisible(), 'Deck of the day');
		assert.match(await home.locator('.hsh-daily').innerText(), /Колода дня для проверки[\s\S]*63,5%/);
		assert.equal(await home.locator('.hsh-build').count(), 3, 'Three popular decks');
		assert.equal(await home.locator('.hsh-stats--heroes').count(), 1, 'Battlegrounds leaders');
		assert.equal(await home.locator('.hsh-stats--meta a.hsh-stat').count(), fixture.days.length, 'Meta changes');
		assert.match(await home.locator('.hsh-daily').evaluate(node => getComputedStyle(node).backgroundImage), /\/art\/class-druid\.webp/, 'The deck of the day shows its class');
		// Card and hero art has white side margins of up to an eighth: the circle must crop past them.
		assert.deepEqual([...new Set(await home.locator(':is(.hsh-stat__img, .hsh-build__img) img').evaluateAll(nodes => nodes.filter(node => node.checkVisibility()).map(node => getComputedStyle(node).transform)))], ['matrix(1.5, 0, 0, 1.5, 0, 0)'], 'Portraits fill their circles');
		assert.equal(await home.locator('img[src*="/crests/"]').count(), 0, 'Art, never a class crest');
		// tagDiv paints every content frame white: the page must keep the background its text is made for.
		const contrast = await home.locator('.hsh-intro h1').evaluate((title, root) => {
			const light = color => color.match(/[\d.]+/g).slice(0, 3).map(part => (part / 255) ** 2.2).reduce((sum, part, index) => sum + part * [.2126, .7152, .0722][index], .05);
			const pair = [light(getComputedStyle(title).color), light(getComputedStyle(root).backgroundColor)];
			return Math.max(...pair) / Math.min(...pair);
		}, await home.elementHandle());
		assert.ok(contrast >= 7, `Headings are readable on the page at ${width}: ${contrast.toFixed(2)}`);
		// Colour that a page-wide recolouring would spoil: dark text on the gold button.
		assert.equal(await home.locator('.hsh-club__join').evaluate(node => node.style.color), '', 'The dark theme leaves the page to its own palette');
		const small = await home.locator('button:visible, .hsh-more:visible').evaluateAll(nodes => nodes.filter(node => {
			const box = node.getBoundingClientRect();
			return box.width < 24 || box.height < 24;
		}).map(node => node.outerHTML.slice(0, 120)));
		assert.deepEqual(small, [], 'Buttons are large enough at ' + width);
		await page.screenshot({ path: `.artifacts/new-home/screenshots/home-${width}.png`, fullPage: true });
		await page.context().close();
	}

	// Phone: the first number row opens the rest, tabs change the season panel, by touch and by keyboard.
	{
		const page = await open(390);
		const toggle = page.locator('.hsh-stats--heroes .hsh-stats__toggle');
		assert.equal(await page.locator('#hsh-stats-heroes').isVisible(), false);
		await toggle.tap();
		assert.equal(await toggle.getAttribute('aria-expanded'), 'true');
		assert.equal(await page.locator('#hsh-stats-heroes').isVisible(), true);
		await page.locator('#hsh-tab-season').tap();
		assert.equal(await page.locator('#hsh-season-season').isVisible(), true);
		assert.equal(await page.locator('#hsh-season-addon').isVisible(), false);
		await page.keyboard.press('ArrowLeft');
		assert.equal(await page.locator('#hsh-tab-addon').evaluate(node => node === document.activeElement && node.getAttribute('aria-selected')), 'true');
		assert.equal(await page.locator('#hsh-season-addon').isVisible(), true);
		// The switch in the phone panel.
		await page.locator('.hs-hdr__menu, [aria-controls="hs-hdr-panel"]').first().tap();
		for (const [choice, current] of [['new', 'true'], ['old', null]]) {
			const link = page.locator(`.hs-hdr__panel [data-hs-home="${choice}"]`);
			await link.waitFor({ state: 'visible' });
			assert.equal(await link.getAttribute('aria-current'), current);
			const box = await link.boundingBox();
			assert.ok(box.height >= 44 && box.width >= 44, 'The switch is easy to tap');
		}
		assert.equal(await page.locator('.hs-hdr__panel .hs-hdr__switch .hs-hdr__i').isVisible(), true, 'The phone panel keeps the house beside the switch');
		await page.screenshot({ path: '.artifacts/new-home/screenshots/panel-390.png' });
		await fits(page, 'phone panel');
		await page.context().close();
	}

	// The narrowest phone: both halves of the switch fit into its frame.
	{
		const page = await open(320);
		await page.locator('.hs-hdr__menu, [aria-controls="hs-hdr-panel"]').first().tap();
		const pair = page.locator('.hs-hdr__panel .hs-hdr__switch-pair');
		await pair.waitFor({ state: 'visible' });
		assert.deepEqual(await pair.evaluate(node => [node, ...node.querySelectorAll('a')].filter(part => part.scrollWidth > part.clientWidth + 1 || part.getBoundingClientRect().right > node.getBoundingClientRect().right + 1).map(part => part.className + part.textContent)), [], 'The switch is not cut off');
		await page.screenshot({ path: '.artifacts/new-home/screenshots/panel-320.png' });
		await page.context().close();
	}

	// Bookmarks and opened articles of a guest, dialogs, copying, another batch.
	{
		const page = await open(1440);
		const card = page.locator('.hsh-front [data-id]').first();
		const save = card.locator('[data-hsh-save]');
		const title = await card.locator('[role="heading"]').innerText();
		await save.click();
		assert.equal(await save.getAttribute('aria-pressed'), 'true');
		assert.equal(await page.locator('[data-hsh-count]').innerText(), '1');
		await page.locator('[data-hsh-saved]').click();
		const saved = page.locator('[data-hsh-dialog="saved"]');
		assert.equal(await saved.locator('.hsh-event strong').innerText(), title);
		await page.keyboard.press('Escape');
		assert.equal(await saved.isVisible(), false);
		await page.reload();
		assert.equal(await save.getAttribute('aria-pressed'), 'true', 'A bookmark outlives the page');
		// Another tab saves its own article meanwhile: neither tab may wipe the other's bookmark.
		const other = await page.context().newPage();
		await other.goto(base + '/glavnaya/');
		await other.locator('.hsh-front [data-hsh-save]').nth(1).click();
		await page.locator('.hsh-front [data-hsh-save]').nth(2).click();
		assert.equal(JSON.parse(await stored(page, 'hs-bookmarks')).length, 3, 'Bookmarks of two tabs add up');
		await other.close();
		await page.locator('.hsh-front [data-hsh-save]').nth(2).click();
		await save.click();
		assert.deepEqual(JSON.parse(await stored(page, 'hs-bookmarks')).map(item => item.id), [Number(await page.locator('.hsh-front [data-id]').nth(1).getAttribute('data-id'))]);

		const events = page.locator('[data-hsh-dialog="events"]');
		if (await events.count()) {
			await page.locator('[data-hsh-open="events"]').click();
			assert.equal(await events.isVisible(), true);
			assert.ok((await events.locator('a').evaluateAll(links => links.map(link => link.getAttribute('href')))).every(href => /\/#[a-z-]+(:~:text=%D0[%A-Z0-9a-z._~-]+)?$/.test(href)), 'Every event opens its part of the article');
			await events.locator('[data-hsh-close]').click();
			assert.equal(await events.isVisible(), false);
			assert.equal(await page.locator('[data-hsh-open="events"]').evaluate(node => node === document.activeElement), true, 'Focus returns to the button');
		}

		const counted = page.waitForResponse(response => response.url().endsWith('/wp-admin/admin-ajax.php') && response.request().postData()?.includes('copy_deck_code'));
		await page.locator('.hsh-daily [data-hsh-copy]').click();
		await page.locator('[data-hsh-toast]', { hasText: 'Код колоды скопирован' }).waitFor();
		assert.equal(await page.evaluate(() => navigator.clipboard.readText()), fixture.code);
		// The request outlives the page, so its body cannot be read here; new-home.sh looks at the counter itself.
		assert.equal((await counted).status(), 200, 'The copy is sent to the counter of the deck feed');

		const picks = page.locator('.hsh-shelf--picks .hsh-grid');
		const first = await picks.locator('visible=true').first().innerText();
		await page.locator('[data-hsh-next]').click();
		assert.notEqual(await picks.locator('visible=true').first().innerText(), first, 'Another batch');

		await card.locator('a').click();
		await page.waitForURL(url => url.pathname !== '/glavnaya/');
		await page.goto(base + '/glavnaya/');
		assert.equal(await card.evaluate(node => node.classList.contains('is-opened')), true, 'An opened article is marked');
		await page.context().close();
	}

	// The editorial front stays in place even with just one matching unread guide.
	{
		const page = await open(390);
		const shelf = page.locator('[data-hsh-related]');
		const first = shelf.locator('article').first();
		const note = shelf.locator('[data-hsh-related-note]');
		const front = page.locator('.hsh-front').getByRole('link');
		const headlines = await front.allTextContents();
		assert.ok(await shelf.isHidden(), 'No fabricated interests');
		const signal = weights => page.evaluate(values => {
			window.hsReadingInterests = () => values;
			window.dispatchEvent(new Event('hs-reading-interests'));
		}, weights);
		await signal({ 'volnyj-rezhim': 8, 'mage-hearthstone': 2 });
		assert.ok(await shelf.isVisible(), 'Reading interests reveal recommendations');
		assert.match(await first.getAttribute('data-tags'), /volnyj-rezhim/);
		await signal({});
		assert.ok(await shelf.isHidden(), 'Revoking interests restores the editorial page');
		await page.evaluate(() => localStorage.setItem('hs-home-tastes', JSON.stringify(['wild', 'bg', 'bg'])));
		await page.reload();
		assert.match(await first.getAttribute('data-tags'), /^bg /, 'Repeated reading outweighs one recent visit');
		await page.evaluate(() => localStorage.setItem('hs-home-tastes', JSON.stringify(['wild', 'bg'])));
		await page.reload();
		assert.match(await first.getAttribute('data-tags'), /^wild /, 'Recent reading breaks a tie');
		const wild = await page.locator('[data-hsh-pool]').evaluate(pool =>
			Array.from(pool.content.querySelectorAll('[data-tags~="volnyj-rezhim"]'), card => Number(card.dataset.id)));
		await page.evaluate(() => localStorage.clear());
		await page.context().addCookies([{ name: 'mc_reader_signed_in', value: '1', url: base }]);
		await page.route('**/reader-api/v1/favorites**', route => route.fulfill({ json: { items: [{ postId: fixture.ids[3], createdAt: 1 }] } }));
		let history = [], weights = { 'mage-hearthstone': 10 };
		await page.route('**/reader-api/v1/reading-history', route => {
			assert.equal(route.request().headers()['x-reader-interests'], 'home');
			return route.fulfill({ json: { postIds: history, weights } });
		});
		await page.reload({ waitUntil: 'networkidle' });
		assert.match(await first.getAttribute('data-tags'), /mage-hearthstone/, 'Account interests work without recent IDs in the page pool');
		assert.match(await note.innerText(), /интерес/i);
		weights = {};
		await page.reload({ waitUntil: 'networkidle' });
		assert.match(await first.getAttribute('data-tags'), /volnyj-rezhim/, 'Account bookmarks alone suggest similar articles');
		history = wild.slice(1);
		await page.reload({ waitUntil: 'networkidle' });
		assert.deepEqual(await shelf.locator('article').evaluateAll(cards => cards.map(c => Number(c.dataset.id))), [wild[0]]);
		assert.match(await note.innerText(), /заклад/i);
		await fits(page, 'recommendations');
		await shelf.getByRole('button', { name: 'Скрыть' }).press('Enter');
		await signal({ 'mage-hearthstone': 10 });
		assert.ok(await shelf.isHidden());
		assert.deepEqual(await front.allTextContents(), headlines);
		await page.context().close();
	}

	// The same cached HTML follows the reader, including reads on another device.
	{
		const page = await open(390);
		const rows = page.locator('[data-hsh-missed] article');
		const visible = () => rows.evaluateAll(cards => cards.filter(c => !c.hidden).map(c => Number(c.dataset.id)));
		const ids = await rows.evaluateAll(cards => cards.map(c => Number(c.dataset.id)));
		const first = await visible();
		await page.evaluate(list => localStorage.setItem('hs-home-opened', JSON.stringify(list)), ids);
		await page.reload();
		assert.equal(await page.getByText('Вы могли пропустить', { exact: true }).isVisible(), false, 'No recycled reads');
		await page.evaluate(() => localStorage.clear());
		await page.clock.install({ time: new Date('2026-12-28T01:00Z') });
		await page.reload();
		const before = await visible();
		await page.clock.fastForward(6 * 3600000);
		await page.reload();
		assert.notDeepEqual(await visible(), before, 'Next six-hour selection on the same HTML');
		const want = await rows.evaluateAll(cards => cards.find(c => !c.querySelector('.hsh-vip') && c.dataset.tags.startsWith('wild ')).dataset.tags);
		await page.evaluate(tags => localStorage.setItem('hs-home-tastes', JSON.stringify(tags.split(' '))), want);
		await page.reload();
		assert.match(await rows.first().getAttribute('data-tags'), /^wild /, 'Recent interests move Wild up');
		await page.context().addCookies([{ name: 'mc_reader_signed_in', value: '1', url: base }]);
		await page.route('**/reader-api/v1/favorites**', route => route.fulfill({ json: { items: [] } }));
		let history = [];
		await page.route('**/reader-api/v1/reading-history', route => route.fulfill({ json: { postIds: history, favoriteClass: "mage" } }));
		await page.reload({ waitUntil: 'networkidle' });
		assert.match(await rows.first().getAttribute('data-tags'), /mage-hearthstone/, 'Profile class even before first read');
		assert.match(await page.locator('[data-hsh-related-note]').innerText(), /любимый класс/);
		history = first;
		await page.reload({ waitUntil: 'networkidle' });
		assert.equal((await visible()).length, 4);
		assert.ok((await visible()).every(id => !first.includes(id)), 'Replace account reads first');
		assert.equal(await stored(page, 'hs-home-opened'), null, 'Account data stays out of local storage');
		history = ids;
		await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
		await page.locator('.hsh-shelf--missed').waitFor({ state: 'hidden', timeout: 3000 });
		await page.context().close();
	}

	// A signed-in reader: a bookmark far down the account's list is shown, and an ended sign-in is told.
	{
		const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
		await context.addCookies([{ name: 'mc_reader_signed_in', value: '1', url: base }]);
		const page = await context.newPage();
		page.on('pageerror', error => errors.push(`account: ${error.message}`));
		await context.route('**/reader-api/v1/reading-history', route => route.fulfill({ status: 503, json: {} }));
		let saved = 0, reads = 0, ended = 99, broken = 99;
		await context.route('**/reader-api/v1/favorites**', route => {
			const url = new URL(route.request().url());
			if (url.pathname !== '/reader-api/v1/favorites' && broken < 99) return route.fulfill({ json: { saved: false, csrfToken: 'fixture' } });
			if (url.pathname !== '/reader-api/v1/favorites') return route.fulfill({ status: 401, json: { error: 'not_authenticated' } });
			const number = Number(url.searchParams.get('cursor') || 1);
			reads++;
			if (number >= broken) return route.fulfill({ status: 503, json: { error: 'unavailable' } });
			if (number >= ended) return route.fulfill({ status: 401, json: { error: 'not_authenticated' } });
			return route.fulfill({ json: number < 8 ? { items: [{ postId: number === 1 && ended < 99 ? saved : 9000000 + number, createdAt: 1000 - number }], nextCursor: String(number + 1) } : { items: [{ postId: saved, createdAt: 1 }], nextCursor: null } });
		});
		await page.goto(base + '/glavnaya/');
		const card = page.locator('.hsh-front [data-id]').first();
		saved = Number(await card.getAttribute('data-id'));
		const pressed = card.locator('[data-hsh-save][aria-pressed="true"]');
		await page.waitForLoadState('networkidle');
		reads = 0;
		await page.reload();
		await pressed.waitFor();
		assert.equal(reads, 8, 'A distant bookmark is still found');
		assert.equal(await page.evaluate(() => sessionStorage.getItem('hs-home-account')), null, 'Account bookmarks stay in memory');
		// A later visit may be another account, even with the same signed-in flag.
		saved = 9000123;
		await page.reload({ waitUntil: 'networkidle' });
		assert.equal(await pressed.count(), 0, 'No stale account marks');
		saved = Number(await card.getAttribute('data-id'));
		broken = 2;
		await page.evaluate(() => sessionStorage.setItem('hs-home-account', '{"1":5}'));
		await page.reload();
		await page.waitForLoadState('networkidle');
		await page.locator('.hsh-front [data-hsh-save]').nth(1).click();
		await page.locator('[data-hsh-toast]', { hasText: 'Добавлено в закладки' }).waitFor();
		assert.equal(await page.evaluate(() => sessionStorage.getItem('hs-home-account')), null, 'A half-read list is not kept');
		broken = 99;
		await page.reload();
		await pressed.click();
		await page.locator('[data-hsh-toast]', { hasText: 'Вход закончился' }).waitFor();
		assert.equal(await card.locator('[data-hsh-save]').getAttribute('aria-pressed'), 'false');
		assert.equal(await stored(page, 'hs-bookmarks'), '[]', 'Removing does not leave a bookmark in the browser');
		// The sign-in ends in the middle of the list: nothing of the account stays marked, the window of this browser opens.
		ended = 2;
		reads = 0;
		await page.reload();
		await page.waitForLoadState('networkidle');
		assert.equal(reads, 2);
		assert.equal(await page.locator('[data-hsh-save][aria-pressed="true"]').count(), 0, 'Marks of the ended account are gone');
		await page.locator('[data-hsh-saved]').click();
		assert.equal(await page.locator('[data-hsh-dialog="saved"] [data-hsh-account]').isVisible(), true, 'The window offers to sign in again');
		await context.close();
	}

	// The switch: a choice is kept, the site's own home links follow it, and there is a way back.
	{
		const page = await open(1440, { path: '/' });
		const link = choice => page.locator(`.hs-hdr__row2 [data-hs-home="${choice}"]`);
		const chosen = async (choice, where) => {
			for (const name of ['new', 'old']) {
				assert.equal(await link(name).isVisible(), true, `Both halves are in view ${where}`);
				assert.equal(await link(name).getAttribute('aria-current'), name === choice ? 'true' : null, `${choice} is chosen ${where}`);
			}
			// The plate stands under the chosen half once it has slid there.
			await page.waitForFunction(right => {
				const pair = document.querySelector('.hs-hdr__row2 .hs-hdr__switch-pair');
				const shift = new DOMMatrix(getComputedStyle(pair, '::before').transform).m41;
				return right ? shift > pair.clientWidth / 2 - 1 : shift === 0;
			}, choice === 'old');
		};
		await chosen('old', 'on the present home page');
		assert.equal(await page.locator('.hs-hdr__row2 .hs-hdr__switch-name').innerText(), 'Главная', 'The second row names the switch in a word');
		assert.equal(await page.locator('.hs-hdr__row2 .hs-hdr__i:visible').count(), 0, 'The second row shows no pictures');
		await page.locator('.hs-hdr__row2').screenshot({ path: '.artifacts/new-home/screenshots/switch-old.png' });
		await link('new').click();
		await page.waitForURL(base + '/glavnaya/');
		await chosen('new', 'on the new home page');
		await page.locator('.hs-hdr__row2').screenshot({ path: '.artifacts/new-home/screenshots/switch-new.png' });
		await page.goto(base + '/');
		await page.waitForURL(base + '/glavnaya/');
		await page.goto(base + `/?p=${fixture.ids[0]}`);
		await chosen('new', 'on an article');
		await page.evaluate(() => {
			const home = Object.assign(document.createElement('a'), { href: '/', id: 'fixture-home', textContent: 'Главная' });
			document.body.prepend(home);
		});
		await page.locator('#fixture-home').click({ force: true });
		await page.waitForURL(base + '/glavnaya/');
		await link('old').click();
		await page.waitForURL(base + '/');
		assert.equal(await stored(page, 'hs-home-choice'), 'old');
		await page.reload();
		assert.equal(new URL(page.url()).pathname, '/');
		assert.equal(await page.evaluate(() => document.documentElement.style.visibility), '');
		// The middle button keeps the choice too, though this page stays open.
		await page.evaluate(() => {
			document.addEventListener('auxclick', event => event.preventDefault());
			document.querySelector('.hs-hdr__row2 [data-hs-home="new"]').dispatchEvent(new MouseEvent('auxclick', { bubbles: true, cancelable: true, button: 1 }));
		});
		assert.equal(await stored(page, 'hs-home-choice'), 'new', 'The middle button stores the choice');
		await chosen('old', 'on the page that stays open');
		// Chrome prerenders «Старая главная» while the pointer is over it: the choice made by the click must win.
		for (const [kept, expected] of [['old', '/'], ['new', '/glavnaya/']]) {
			const early = await page.context().newPage();
			await early.addInitScript(() => {
				let prerendering = location.pathname === '/';
				Object.defineProperty(document, 'prerendering', { get: () => prerendering });
				window.fixtureActivate = () => {
					prerendering = false;
					document.dispatchEvent(new Event('prerenderingchange'));
				};
			});
			await page.evaluate(() => localStorage.setItem('hs-home-choice', 'new'));
			await early.goto(base + '/');
			assert.equal(new URL(early.url()).pathname, '/', 'A prerendered page does not move by itself');
			await page.evaluate(value => localStorage.setItem('hs-home-choice', value), kept);
			await early.evaluate(() => window.fixtureActivate());
			await early.waitForURL(base + expected);
			await early.locator(`.hs-hdr__row2 [data-hs-home="${kept}"][aria-current="true"]`).waitFor();
			await early.close();
		}
		await page.evaluate(() => localStorage.setItem('hs-home-choice', 'old'));
		for (const width of [1019, 1199, 1200, 1440]) {
			await page.setViewportSize({ width, height: 900 });
			await fits(page, `header with the switch at ${width}`);
			const row = await page.locator('.hs-hdr__row2').evaluate(node => [node.getBoundingClientRect().height, node.scrollWidth - node.clientWidth]);
			assert.ok(row[0] <= 60 && row[1] <= 1, `The second row stays on one line at ${width}: ${row}`);
		}
		await page.context().close();
	}
	assert.deepEqual(errors, [], 'No script errors');
	console.log('New home page browser checks OK');
} finally {
	await browser.close();
}
