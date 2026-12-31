// Article header on the cover (mc-cover-hero) in a real browser: switched off it changes nothing for readers, an
// editor sees it with ?mc_hero=1, and switched on it shows the whole cover with the text and buttons in their places.
import assert from 'node:assert/strict';
import { mkdirSync, readFileSync } from 'node:fs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { oneLoginAtATime } from '../support/one-login.mjs';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const pages = JSON.parse(readFileSync('.artifacts/cover-hero/fixture.json', 'utf8'));
const shots = '.artifacts/cover-hero/screenshots';
const HERO = /mc-cover-hero|mc-cover-frame|--mc-/;
mkdirSync(shots, { recursive: true });
const guest = async url => {
	const response = await fetch(url);
	assert.equal(response.status, 200, url);
	return response.text();
};
const browser = await launchFixtureBrowser();

// `script: false` stops the script that moves the reader's buttons from the text into the header.
async function open(url, width, { dark = false, script = true } = {}) {
	const context = await browser.newContext({ viewport: { width, height: 900 }, hasTouch: width < 768, isMobile: width < 768 });
	if (dark) await context.addInitScript(() => { if (self === top) localStorage.setItem('hs-color-scheme', 'dark'); });
	const page = await context.newPage();
	const errors = [];
	let saved = false;
	await page.route('**/reader-api/v1/**', route => {
		const postId = Number(/(\d+)$/.exec(route.request().url())?.[1]);
		if (route.request().method() === 'GET') return route.fulfill({ json: { csrfToken: 'c'.repeat(43), favorite: { postId, saved } } });
		saved = route.request().method() === 'PUT';
		return route.fulfill({ json: { postId, saved } });
	});
	if (!script) await page.route('**/article-favorite.js*', route => route.abort());
	page.on('pageerror', error => errors.push(error.message));
	await page.goto(url);
	await page.evaluate(() => document.fonts.ready);
	return { context, page, errors };
}

try {
	if (process.argv[2] === 'off') {
		for (const url of Object.values(pages)) {
			assert.ok(!HERO.test(await guest(url)), 'A reader sees the present header: ' + url);
			assert.ok(!HERO.test(await guest(url + '?mc_hero=1')), 'The preview is not for readers: ' + url);
		}
		const { context, page } = await open(base + '/wp-login.php', 1440);
		await oneLoginAtATime(async () => {
			await page.fill('#user_login', env.WP_TEST_ADMIN_USER);
			await page.fill('#user_pass', env.WP_TEST_ADMIN_PASSWORD);
			await Promise.all([page.waitForURL(/wp-admin/), page.click('#wp-submit')]);
		});
		await page.goto(pages.main);
		assert.ok(!HERO.test(await page.content()), 'An editor sees the present header without the parameter');
		await page.goto(pages.main + '?mc_hero=1');
		assert.equal(await page.locator('.mc-cover-hero').count(), 1, 'An editor sees the preview');
		await page.goto(pages.carnival.replace(/\/$/, '') + '/');
		const edit = await page.locator('#wp-admin-bar-edit a').getAttribute('href');
		await page.goto(edit);
		assert.deepEqual(await page.locator('#mc_cover_frame option').evaluateAll(all => all.map(o => o.value + (o.selected ? '*' : ''))), ['auto', 'gold', 'carnival*', 'none'], 'The editor shows the chosen frame');
		await context.close();
		console.log('cover-hero off: PASS');
	} else {
		for (const name of ['none', 'deleted', 'eleven', 'video']) assert.ok(!HERO.test(await guest(pages[name])), 'The present header stays: ' + name);
		assert.ok(!HERO.test(await guest(base + '/')), 'Lists of articles do not change');
		for (const name of ['main', 'four', 'long', 'old', 'carnival']) {
			for (const width of [320, 390, 768, 1019, 1140, 1440]) {
				for (const dark of width === 390 || width === 1440 ? [false, true] : [false]) {
					const { context, page, errors } = await open(pages[name], width, { dark });
					const where = `${name} ${width}${dark ? ' dark' : ''}`;
					await page.locator('.mc-cover-hero .td-module-meta-info > .mc-article-favorite').waitFor();
					const view = await page.evaluate(() => {
						const hero = document.querySelector('.mc-cover-hero');
						const find = selector => hero.querySelector(selector);
						const box = node => node.getBoundingClientRect();
						const lines = selector => {
							const node = find(selector);
							if (!node) return [];
							const range = document.createRange();
							range.selectNodeContents(node);
							return [...range.getClientRects()].filter(line => line.width > 1);
						};
						const image = find('img.entry-thumb');
						const [h, i, buttons] = [box(hero), box(image), box(find('.mc-article-favorite'))];
						const texts = ['.td-category', '.entry-title', '.td-post-sub-title', '.td-post-date', '.td-post-views'];
						const color = selector => getComputedStyle(find(selector)).color;
						return {
							frameSources: [...hero.querySelectorAll('.mc-cover-frame--sides, .mc-cover-frame--bottom')]
								.filter(node => node.getClientRects().length)
								.map(node => node.currentSrc || getComputedStyle(node).backgroundImage.match(/url\("([^"]+)"\)/)?.[1]),
							coverSource: image.currentSrc,
							wide: h.width >= 860,
							overCover: getComputedStyle(find('.td-post-title')).position === 'absolute',
							ratio: i.width / i.height, natural: image.naturalWidth / image.naturalHeight,
							hero: h.height, image: i.height,
							covered: texts.filter(s => lines(s).some(l => l.left < buttons.right && l.right > buttons.left && l.top < buttons.bottom && l.bottom > buttons.top)),
							outside: texts.filter(s => lines(s).some(l => l.left < h.left || l.right > h.right || l.top < h.top || l.bottom > h.bottom)),
							buttonsInside: buttons.left >= h.left && buttons.right <= h.right && buttons.bottom <= h.bottom,
							sideways: document.documentElement.scrollWidth - innerWidth,
							title: getComputedStyle(find('.entry-title')).fontSize,
							font: [...document.fonts].some(f => f.family.includes('Piazzolla') && f.status === 'loaded'),
							fontFiles: performance.getEntriesByType('resource').map(entry => entry.name.match(/piazzolla-[\w-]+(?=\.woff2)/)?.[0]).filter(Boolean).sort(),
							colors: [color('.entry-title'), color('.td-category a'), color('.mc-article-favorite__discuss span')],
							terms: [...hero.querySelectorAll('.td-category a')].filter(a => a.getClientRects().length).map(a => a.textContent),
							load: [image.getAttribute('loading'), image.getAttribute('fetchpriority'), !!image.getAttribute('srcset')],
						};
					});
					assert.equal(view.overCover, view.wide, 'Text on the cover or under it: ' + where);
					for (const source of view.frameSources) {
						assert.equal(source, view.coverSource, 'Frame must reuse the selected cover: ' + where);
					}
					assert.ok(Math.abs(view.ratio - view.natural) < .02, `The whole cover is seen: ${where} ${view.ratio} ${view.natural}`);
					if (view.wide) assert.ok(Math.abs(view.hero - view.image) <= 1, `Nothing under the cover: ${where} ${view.hero} ${view.image}`);
					assert.deepEqual([view.covered, view.outside, view.buttonsInside], [[], [], true], 'Text and buttons: ' + where);
					assert.ok(view.sideways <= 0, 'Scrolls sideways: ' + where);
					assert.equal(view.title, view.wide ? '33px' : '27px', where);
					assert.ok(view.font, 'The font of the title: ' + where);
					assert.deepEqual(view.fontFiles, ['piazzolla-title-letters-800-normal', 'piazzolla-title-marks-800-normal'], 'A Russian title needs only the two small files asked for in advance: ' + where);
					const accent = name === 'carnival' ? 'rgb(25' : 'rgb(222, 175, 92)';
					assert.ok(view.colors[1].startsWith(accent), `Colour of the frame: ${where} ${view.colors}`);
					assert.deepEqual([view.colors[0], view.colors[2]], ['rgb(245, 241, 230)', 'rgb(248, 235, 203)'], 'Colours in both themes: ' + where);
					assert.deepEqual(view.terms, ['Маг', 'Подборка колод'], 'The general category gives way: ' + where);
					assert.deepEqual(view.load, ['eager', 'high', true], 'The cover still loads first: ' + where);
					assert.deepEqual(errors, [], where);
					if (!dark || name === 'main') await page.locator('.mc-cover-hero').screenshot({ path: `${shots}/${name}-${width}${dark ? '-dark' : ''}.png` });
					await context.close();
				}
			}
		}
		// The place of the buttons is kept while their script loads: the article does not jump.
		for (const width of [390, 768]) {
			const heights = [];
			for (const script of [false, true]) {
				const { context, page } = await open(pages.main, width, { script });
				if (script) await page.locator('.mc-cover-hero .mc-article-favorite').waitFor();
				heights.push(await page.locator('.mc-cover-hero').evaluate(node => Math.round(node.getBoundingClientRect().height)));
				await context.close();
			}
			assert.equal(heights[0], heights[1], `The header keeps its height at ${width}px`);
		}
		for (const dark of [false, true]) {
			const { context, page } = await open(pages.main, 1440, { dark });
			const button = page.locator('.mc-cover-hero [data-favorite-toggle]');
			await button.click();
			await page.locator('.mc-cover-hero [data-favorite-toggle][aria-pressed="true"]:enabled', { hasText: 'Сохранено' }).waitFor();
			await page.mouse.move(0, 0);
			await page.waitForTimeout(400);
			const look = await button.evaluate(node => [getComputedStyle(node.querySelector('span')).color, getComputedStyle(node).backgroundImage]);
			assert.equal(look[0], 'rgb(26, 18, 4)', 'Dark text on the filled button');
			assert.match(look[1], /^linear-gradient\(rgb\(245, 202, 129\)/, 'A saved article fills the button');
			assert.equal(await page.locator('.mc-cover-hero .mc-article-favorite__discuss').getAttribute('href'), '#reader-comments');
			await page.locator('.mc-cover-hero .td-category a').last().focus();
			await page.keyboard.press('Tab');
			assert.deepEqual(await button.evaluate(node => [node === document.activeElement, getComputedStyle(node).outlineStyle, getComputedStyle(node).outlineColor]), [true, 'solid', 'rgb(26, 18, 4)'], 'Keyboard focus is visible');
			await context.close();
		}
		console.log('cover-hero on: PASS');
	}
} finally {
	await browser.close();
}
