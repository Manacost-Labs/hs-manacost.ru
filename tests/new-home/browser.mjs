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
		await fits(page, `new home page at ${width}`);
		assert.equal(await page.locator('h1').count(), 1, 'One main heading');
		assert.equal(await home.locator('.hsh-front [data-id]').count(), 6, 'Six covers on top');
		assert.equal(await home.locator(`[data-id="${fixture.hidden}"]`).count(), 0, 'An article kept off the home page stays off');
		assert.ok(await home.locator('.hsh-daily').isVisible(), 'Deck of the day');
		assert.match(await home.locator('.hsh-daily').innerText(), /Колода дня для проверки[\s\S]*63,5%/);
		assert.equal(await home.locator('.hsh-build').count(), 3, 'Three popular decks');
		assert.equal(await home.locator('.hsh-stats--heroes').count(), 1, 'Battlegrounds leaders');
		assert.equal(await home.locator('.hsh-stats--meta a.hsh-stat').count(), fixture.days.length, 'Meta changes');
		assert.match(await home.locator('.hsh-daily').evaluate(node => getComputedStyle(node).backgroundImage), /\/art\/class-druid\.webp/, 'The deck of the day shows its class');
		// Card and hero art has white side margins of up to an eighth: the circle must crop past them, but not a crest.
		assert.deepEqual([...new Set(await home.locator('.hsh-stat__img img').evaluateAll(nodes => nodes.filter(node => node.checkVisibility()).map(node => node.src.includes('/crests/') === (getComputedStyle(node).transform === 'none'))))], [true], 'Portraits fill their circles');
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
		const link = page.locator('.hs-hdr__panel [data-hs-home="old"]');
		await link.waitFor({ state: 'visible' });
		assert.equal(await page.locator('.hs-hdr__panel [data-hs-home="new"]').isVisible(), false);
		assert.ok((await link.boundingBox()).height >= 44, 'The switch is easy to tap');
		await fits(page, 'phone panel');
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

	// A signed-in reader: a bookmark far down the account's list is shown, and an ended sign-in is told.
	{
		const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
		await context.addCookies([{ name: 'mc_reader_signed_in', value: '1', url: base }]);
		const page = await context.newPage();
		page.on('pageerror', error => errors.push(`account: ${error.message}`));
		let saved = 0;
		await context.route('**/reader-api/v1/favorites**', route => {
			const url = new URL(route.request().url());
			if (url.pathname !== '/reader-api/v1/favorites') return route.fulfill({ status: 401, json: { error: 'not_authenticated' } });
			const number = Number(url.searchParams.get('cursor') || 1);
			return route.fulfill({ json: number < 8 ? { items: [{ postId: 9000000 + number }], nextCursor: String(number + 1) } : { items: [{ postId: saved }], nextCursor: null } });
		});
		await page.goto(base + '/glavnaya/');
		const card = page.locator('.hsh-front [data-id]').first();
		saved = Number(await card.getAttribute('data-id'));
		await page.reload();
		await card.locator('[data-hsh-save][aria-pressed="true"]').click();
		await page.locator('[data-hsh-toast]', { hasText: 'Вход закончился' }).waitFor();
		assert.equal(await card.locator('[data-hsh-save]').getAttribute('aria-pressed'), 'false');
		assert.equal(await stored(page, 'hs-bookmarks'), null, 'Removing does not leave a bookmark in the browser');
		await context.close();
	}

	// The switch: a choice is kept, the site's own home links follow it, and there is a way back.
	{
		const page = await open(1440, { path: '/' });
		const link = choice => page.locator(`.hs-hdr__row2 [data-hs-home="${choice}"]`);
		assert.equal(await link('new').isVisible(), true);
		assert.equal(await link('old').isVisible(), false);
		await link('new').click();
		await page.waitForURL(base + '/glavnaya/');
		assert.equal(await link('new').isVisible(), false);
		assert.equal(await link('old').isVisible(), true);
		await page.goto(base + '/');
		await page.waitForURL(base + '/glavnaya/');
		await page.goto(base + `/?p=${fixture.ids[0]}`);
		assert.equal(await link('old').isVisible(), true, 'An article offers the way back too');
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
		// Chrome prerenders «Старая главная» while the pointer is over it: the choice made by the click must win.
		for (const [chosen, expected] of [['old', '/'], ['new', '/glavnaya/']]) {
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
			await page.evaluate(value => localStorage.setItem('hs-home-choice', value), chosen);
			await early.evaluate(() => window.fixtureActivate());
			await early.waitForURL(base + expected);
			assert.equal(await early.locator(`.hs-hdr__row2 [data-hs-home="${chosen === 'old' ? 'new' : 'old'}"]`).evaluate(node => getComputedStyle(node).display !== 'none'), true);
			await early.close();
		}
		await page.evaluate(() => localStorage.setItem('hs-home-choice', 'old'));
		for (const width of [1019, 1199]) {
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
