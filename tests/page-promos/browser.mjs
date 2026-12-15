// Section promo blocks in a real browser: an author inserts a banner and a plaque, saves and publishes,
// then the published article is checked at desktop and phone widths, in the light and dark themes.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';
import { revealEditorButton, waitForFocusReturn } from '../support/editor-menus.mjs';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/page-promos/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const shots = '.artifacts/page-promos/screenshots';
mkdirSync(shots, { recursive: true });
const report = { errors: [], checks: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
const overflow = page => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
const password = process.env.WP_PROMO_AUTHOR_PASSWORD;

const browser = await launchFixtureBrowser({ headless: true });

async function login(page, user) {
	await page.goto(`${base}/wp-login.php`);
	await page.locator('#user_login').fill(user);
	await page.locator('#user_pass').fill(password);
	await Promise.all([page.waitForURL(/\/wp-admin\//), page.locator('#wp-submit').click()]);
}

async function openDialog(page) {
	await (await revealEditorButton(page.locator('.hs-page-promos-open'))).click();
	await page.locator('#hs-page-promos-dialog[open]').waitFor();
}

async function choose(page, key, layout) {
	await page.locator(`#hs-page-promos-dialog input[name="hs-pp-page"][value="${key}"]`).check();
	await page.locator(`#hs-page-promos-dialog input[name="hs-pp-layout"][value="${layout}"]`).check();
	await page.locator(`#hs-pp-preview .hs-page-promo--${layout}[data-hs-page="${key}"]`).waitFor();
}

try {
	// ---------- Editor: an author inserts two blocks ----------
	const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
	const page = await context.newPage();
	page.on('pageerror', e => report.errors.push(e.message));
	await login(page, fixture.author);
	await page.goto(`${base}/wp-admin/post.php?post=${fixture.draft}&action=edit`);
	await page.waitForFunction(() => window.tinymce?.get('content')?.initialized);
	check(await page.locator('#hs-editor-toolbar-insert .hs-page-promos-open').count() === 1, 'Button sits in the «Вставить» menu');

	await openDialog(page);
	// The Arena class tier list waits for its plugin; every other section is always offered.
	const radios = await page.locator('#hs-page-promos-dialog input[name="hs-pp-page"]').evaluateAll(nodes => nodes.map(node => node.value));
	check(fixture.offered.length >= 14 && [...radios].sort().join() === [...fixture.offered].sort().join(), `${radios.length} sections to choose from, as the site offers`);
	check(fixture.held.every(key => !radios.includes(key)) && fixture.held.every(key => key === 'arena-classes'), 'Only a section whose plugin is missing is held back');
	check(await page.locator('#hs-pp-preview .hs-page-promo--banner[data-hs-page="top-decks"]').count() === 1, 'Preview starts with the first section as a banner');
	check(await page.locator('#hs-pp-preview').evaluate(node => node.inert), 'Preview links are inert');
	check(await page.evaluate(() => document.activeElement?.matches('input[name="hs-pp-page"]:checked')), 'Focus starts on the chosen section');
	const next = radios[1];
	await page.keyboard.press('ArrowDown');
	await page.locator(`#hs-pp-preview [data-hs-page="${next}"]`).waitFor();
	check(true, 'Arrow keys move through the sections and update the preview');
	await choose(page, 'bg-games', 'plaque');
	check(true, 'Changing section and layout updates the preview');
	await page.screenshot({ path: `${shots}/dialog-1440.png` });
	await page.keyboard.press('Escape');
	await page.waitForFunction(() => !document.querySelector('#hs-page-promos-dialog').open);
	await waitForFocusReturn(page.locator('.hs-page-promos-open'));
	check(true, 'Escape closes the dialog and focus returns to the menu');
	check(!(await page.evaluate(() => tinymce.get('content').getContent())).includes('hs-page-promo'), 'Closing inserts nothing');

	// Caret after the first paragraph, then the banner; caret at the end, then the plaque.
	const frame = page.frameLocator('#content_ifr');
	await frame.locator('p').first().click();
	await page.keyboard.press('End');
	await openDialog(page);
	await choose(page, 'top-decks', 'banner');
	await page.locator('#hs-pp-insert').click();
	await page.waitForFunction(() => !document.querySelector('#hs-page-promos-dialog').open);
	await frame.locator('p').last().click();
	await page.keyboard.press('End');
	await openDialog(page);
	await choose(page, 'vip', 'plaque');
	await page.locator('#hs-pp-insert').click();
	await page.waitForFunction(() => !document.querySelector('#hs-page-promos-dialog').open);
	// A click on the banner's art selects that image; a new block goes after the banner, never inside it.
	const art = frame.locator('.hs-page-promo--banner img');
	const artBox = await art.boundingBox();
	await art.click({ position: { x: artBox.width - 60, y: artBox.height / 2 } }); // the visible art, right of the text
	await openDialog(page);
	await choose(page, 'news', 'plaque');
	await page.locator('#hs-pp-insert').click();
	await page.waitForFunction(() => !document.querySelector('#hs-page-promos-dialog').open);
	const canvas = await page.evaluate(() => {
		const body = tinymce.get('content').getBody();
		return { order: [...body.querySelectorAll('.hs-page-promo')].map(node => node.dataset.hsPage), nested: body.querySelectorAll('.hs-page-promo .hs-page-promo, .hs-page-promo a a').length };
	});
	check(JSON.stringify(canvas.order) === '["top-decks","news","vip"]' && canvas.nested === 0, 'Blocks are in the text in order, none inside another');
	const styled = await frame.locator('.hs-page-promo--banner a.hs-page-promo__link').evaluate(node => getComputedStyle(node).backgroundColor);
	check(styled === 'rgb(7, 32, 53)', 'The editor canvas shows the published styles');
	await page.screenshot({ path: `${shots}/editor-1440.png`, fullPage: false });

	await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), page.locator('#save-post:not(.disabled)').click()]);
	await page.waitForFunction(() => window.tinymce?.get('content')?.initialized);
	check(await page.evaluate(() => tinymce.get('content').getBody().querySelectorAll('.hs-page-promo').length) === 3, 'Saved draft reopens with all blocks');
	await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), page.locator('#publish:not(.disabled)').click()]);
	check(await page.locator('#message').count() === 1, 'Article published');
	await context.close();

	// ---------- Published article ----------
	for (const [width, theme] of [[1440, 'light'], [390, 'light'], [390, 'dark'], [1024, 'dark']]) {
		const visitor = await browser.newContext({ viewport: { width, height: 900 } });
		if (theme === 'dark') await visitor.addInitScript(() => localStorage.setItem('hs-color-scheme', 'dark'));
		const view = await visitor.newPage();
		view.on('pageerror', e => report.errors.push(e.message));
		const response = await view.goto(`${base}/?p=${fixture.draft}`);
		check(response.status() === 200, `${width}/${theme}: article answers 200`);
		check(await view.locator('link[href*="hs-page-promos/promo.css"]').count() === 1, `${width}/${theme}: block stylesheet loaded once`);
		check(await view.locator('.hs-page-promo').count() === 3, `${width}/${theme}: three blocks`);
		if (theme === 'dark') check(await view.evaluate(() => document.documentElement.dataset.hsTheme === 'dark'), `${width}: dark theme is on`);
		for (const block of await view.locator('.hs-page-promo').all()) await block.scrollIntoViewIfNeeded();
		await view.waitForFunction(() => [...document.querySelectorAll('.hs-page-promo img')].every(img => img.complete && img.naturalWidth > 0));
		check(true, `${width}/${theme}: art loaded`);
		check(await view.locator('.hs-page-promo img[width][height]').count() === 3, `${width}/${theme}: art keeps its size attributes`);
		check(await view.locator('.hs-page-promo img').evaluateAll(images => images.every(img => img.getAttribute('alt') === '' && img.getAttribute('aria-hidden') === 'true')), `${width}/${theme}: decorative art keeps an empty alt after the SEO filters`);
		const facts = await view.evaluate(() => [...document.querySelectorAll('.hs-page-promo')].map(node => {
			const link = node.querySelector('a.hs-page-promo__link');
			const cta = node.querySelector('.hs-page-promo__cta');
			const box = node.getBoundingClientRect();
			const parent = node.parentElement.getBoundingClientRect();
			return {
				key: node.dataset.hsPage,
				href: new URL(link.href).pathname,
				target: link.target,
				linkBg: getComputedStyle(link).backgroundColor,
				ctaBg: getComputedStyle(cta).backgroundColor,
				ctaHeight: cta.getBoundingClientRect().height,
				weights: [node.querySelector('.hs-page-promo__title'), cta].map(el => getComputedStyle(el).fontWeight),
				inline: [link, cta, ...node.querySelectorAll('*')].some(el => (el.getAttribute('style') || '').includes('important')),
				fits: box.left >= parent.left - 1 && box.right <= parent.right + 1,
			};
		}));
		const [banner, , plaque] = facts;
		check(banner.key === 'top-decks' && banner.href === '/hearthstone-top-decks/' && banner.target === '_blank', `${width}/${theme}: banner links to the deck feed in a new tab`);
		check(plaque.key === 'vip' && plaque.href === '/viprazdel/', `${width}/${theme}: plaque links to the VIP section`);
		check(banner.linkBg === 'rgb(7, 32, 53)' && banner.ctaBg === 'rgb(226, 172, 64)', `${width}/${theme}: banner keeps its navy surface and gold button`);
		check(theme === 'dark' ? plaque.ctaBg === 'rgb(226, 172, 64)' : plaque.ctaBg === 'rgb(11, 58, 82)', `${width}/${theme}: plaque button colour`);
		check(facts.every(f => !f.inline), `${width}/${theme}: the dark-theme repaint leaves the blocks alone`);
		check(facts.every(f => f.ctaHeight >= 38 && f.ctaHeight <= 48), `${width}/${theme}: buttons keep their size`);
		check(facts.every(f => f.weights.every(weight => weight === '700')), `${width}/${theme}: theme styles do not override the bold title and button`);
		check(facts.every(f => f.fits), `${width}/${theme}: blocks stay inside the article column`);
		check(await overflow(view) <= 0, `${width}/${theme}: no horizontal scroll`);
		await view.locator('.hs-page-promo').first().screenshot({ path: `${shots}/banner-${width}-${theme}.png` });
		await view.locator('.hs-page-promo').last().screenshot({ path: `${shots}/plaque-${width}-${theme}.png` });
		if (width === 1440) {
			await view.locator('.hs-page-promo a').first().focus();
			check(await view.evaluate(() => getComputedStyle(document.activeElement).outlineStyle) === 'solid', 'Keyboard focus is visible');
		}
		// Newspaper underlines `.tagdiv-type a:hover`; on the block link that line would run under every word.
		const underlined = [];
		for (const block of await view.locator('.hs-page-promo').all()) {
			await block.locator('a.hs-page-promo__link').hover();
			underlined.push(...await block.evaluate(node => [node.querySelector('a'), ...node.querySelectorAll('a span')]
				.filter(el => getComputedStyle(el).textDecorationLine !== 'none')
				.filter(el => !(node.classList.contains('hs-page-promo--plaque') && el.classList.contains('hs-page-promo__title')))
				.map(el => `${node.dataset.hsPage} ${el.className}`)));
		}
		await view.mouse.move(0, 0);
		check(underlined.length === 0, `${width}/${theme}: hover underlines no block text but the plaque title${underlined.length ? ` (${underlined.join(', ')})` : ''}`);
		await visitor.close();
	}

	check(report.errors.length === 0, 'No page errors');
} finally {
	writeFileSync('.artifacts/page-promos/report.json', JSON.stringify(report, null, 2));
	await browser.close();
}
