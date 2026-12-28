// Right column of articles, archives and search in a real browser: parts, order, widths, both themes and the keyboard.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const pages = JSON.parse(readFileSync('.artifacts/new-home/sidebar.json', 'utf8'));
const browser = await launchFixtureBrowser();
const errors = [];

async function open(url, width, { dark = false } = {}) {
	const context = await browser.newContext({ viewport: { width, height: 900 }, hasTouch: width < 768, isMobile: width < 768 });
	if (dark) {
		// A sandboxed frame of the theme has no storage.
		await context.addInitScript(() => { if (self === top) { localStorage.setItem('hs-color-scheme', 'dark'); } });
	}
	const page = await context.newPage();
	page.on('pageerror', error => errors.push(`${width} ${url}: ${error.message}`));
	await page.goto(url);
	return page;
}
const parts = page => page.locator('.td-ss-main-sidebar .hs-side').evaluateAll(nodes => nodes.map(node => node.className.match(/hs-side--(\w+)/)[1]));

try {
	// Every page gets its own parts, and the widgets they replace are gone.
	for (const [name, expected] of Object.entries({ std: ['latest', 'deck', 'vip'], bg: ['latest', 'heroes', 'vip'], wild: ['latest', 'vip'], vip: ['latest', 'deck', 'vip'], deck: ['latest', 'vip'], category: ['latest', 'heroes', 'vip'], search: ['latest', 'deck', 'vip'] })) {
		const page = await open(pages[name], 1440);
		assert.deepEqual(await parts(page), expected, name);
		const side = page.locator('.td-ss-main-sidebar');
		assert.equal(await side.locator('.td_block_8, .td_block_popular_categories, .widget_nav_menu, a[href*="tribute.tg"]').count(), 0, 'Old widgets: ' + name);
		assert.equal(await side.locator('#editor-widget').count(), 1, 'A widget added by an editor stays: ' + name);
		assert.equal(await side.locator('a[href*="boosty.to"]').count(), name === 'deck' ? 0 : 1, 'Subscription button: ' + name);
		const links = await side.locator('.hs-side--latest :is(.hs-side-lead, .hs-side-row), .hs-side-vip__row').evaluateAll(nodes => nodes.map(node => node.href));
		assert.equal(links.length, 8, 'Five newest and three VIP articles: ' + name);
		assert.equal(new Set(links).size, 8, 'No article twice: ' + name);
		assert.ok(!links.includes(page.url()), 'The open article is not offered: ' + name);
		await page.context().close();
	}

	// The site feed has the newest articles in its own column: only the VIP part stands beside it.
	{
		const page = await open(pages.feed, 1440);
		assert.deepEqual(await parts(page), ['vip'], 'The site feed');
		const links = await page.locator('#hs-site-feed .hs-sf-latest a[href], .hs-side-vip__row').evaluateAll(nodes => [...new Set(nodes.map(node => (node.matches('.hs-side-vip__row') ? 'vip ' : '') + node.href))]);
		assert.equal(links.filter(link => link.startsWith('vip ')).length, 3);
		assert.deepEqual(links.filter(link => link.startsWith('vip ') && links.includes(link.slice(4))), [], 'The top of the feed is not repeated');
		await page.context().close();
	}

	for (const width of [320, 390, 768, 1019, 1024, 1140, 1440]) {
		for (const dark of [false, true]) {
			const page = await open(pages.bg, width, { dark });
			const where = `${width} ${dark ? 'dark' : 'light'}`;
			const side = page.locator('.td-ss-main-sidebar');
			await side.locator('.hs-side--vip').scrollIntoViewIfNeeded();
			assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'Scrolls sideways: ' + where);
			const outside = await side.locator('.hs-side *').evaluateAll(nodes => nodes.filter(node => {
				const box = node.getBoundingClientRect();
				const part = node.closest('.hs-side').getBoundingClientRect();
				return box.width && !node.closest('.hs-side-hero__img') && (box.left < part.left - 1 || box.right > part.right + 1);
			}).map(node => node.className || node.tagName));
			assert.deepEqual(outside, [], 'Text and pictures stay inside their part: ' + where);
			// The theme indents list items by 21px; the frames keep their shape while pictures load.
			assert.deepEqual(await side.locator('.hs-side li').evaluateAll(nodes => [...new Set(nodes.map(node => getComputedStyle(node).marginLeft))]), ['0px'], where);
			const ratios = await side.locator('.hs-side-cover').evaluateAll(nodes => nodes.map(node => node.offsetWidth / node.offsetHeight));
			assert.ok(ratios.every(ratio => Math.abs(ratio - 696 / 353) < 0.05), `Covers of one shape: ${where} ${ratios}`);
			// Readable text: 4.5 against the surface it stands on. Dark parts carry their own.
			const faint = await side.locator('.hs-side').evaluateAll(nodes => {
				const parse = value => value.match(/[\d.]+/g).map(Number);
				const light = ([r, g, b]) => [r, g, b].map(v => (v /= 255) <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4).reduce((sum, v, i) => sum + v * [0.2126, 0.7152, 0.0722][i], 0);
				const back = node => {
					for (; node; node = node.parentElement) {
						const color = parse(getComputedStyle(node).backgroundColor);
						if (color.length < 4 || color[3] > 0.9) {
							return color;
						}
					}
					return [255, 255, 255];
				};
				return nodes.flatMap(part => [...part.querySelectorAll('*')]).filter(node => [...node.childNodes].some(child => child.nodeType === 3 && child.nodeValue.trim())).map(node => {
					const [a, b] = [light(parse(getComputedStyle(node).color)), light(back(node))].sort((x, y) => y - x);
					return [node.textContent.trim().slice(0, 30), Math.round((a + 0.05) / (b + 0.05) * 10) / 10];
				}).filter(([, ratio]) => ratio < 4.5);
			});
			assert.deepEqual(faint, [], 'Contrast: ' + where);
			const low = await side.locator('.hs-side a').evaluateAll(nodes => nodes.filter(node => node.getBoundingClientRect().height < 24).map(node => node.textContent));
			assert.deepEqual(low, [], 'Links are high enough: ' + where);
			await side.screenshot({ path: `.artifacts/new-home/screenshots/sidebar-${width}${dark ? '-dark' : ''}.png` });
			await page.context().close();
		}
	}

	// Keyboard: every link is reached in reading order with a visible outline.
	{
		const page = await open(pages.std, 1440);
		const side = page.locator('.td-ss-main-sidebar .hs-side');
		const expected = await side.locator('a').evaluateAll(nodes => nodes.map(node => node.href));
		await side.locator('a').first().focus();
		const reached = [];
		for (let step = 0; step < expected.length; step++) {
			const state = await page.evaluate(() => [document.activeElement.href, getComputedStyle(document.activeElement).outlineStyle]);
			reached.push(state[0]);
			assert.equal(state[1] === 'none' && step > 0, false, 'Focus is visible: ' + state[0]);
			await page.keyboard.press('Tab');
		}
		assert.deepEqual(reached, expected);
		await page.context().close();
	}
	assert.deepEqual(errors, [], 'No script errors');
	console.log('Sidebar browser checks OK');
} finally {
	await browser.close();
}
