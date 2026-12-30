// Trailer of the new features in a real browser on the integration WordPress: it takes the Telegram strip's place
// without moving the page, comes as a window in the corner on a few pages, plays with sound after a click, and once it
// was watched or put away the reader gets the Telegram strip back. `off` checks the page with the trailer switched off.
import { reaches } from '../support/interaction.mjs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const KEY = 'hs-site-trailer';

if ('off' === process.argv[2]) {
	const html = await (await fetch(base + '/')).text();
	assert.ok(html.includes('class="manacost-telegram-news '), 'The Telegram strip stays');
	assert.ok(!/hs-trailer|hs-site-trailer/.test(html), 'Nothing of the trailer is printed');
	console.log('site-trailer off: PASS (2 checks)');
	process.exit(0);
}

const FILES = JSON.parse(readFileSync('.artifacts/site-trailer/fixture.json', 'utf8'));
// Beside the header's own, which CI keeps.
const shots = '.artifacts/site-header/screenshots';
mkdirSync(shots, { recursive: true });
const report = { errors: [], checks: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };

const browser = await launchFixtureBrowser({ headless: true });
async function reader(width, height, options = {}) {
	const phone = width < 768;
	const context = await browser.newContext({ viewport: { width, height }, isMobile: phone, hasTouch: phone, ...options });
	const page = await context.newPage();
	page.on('pageerror', e => report.errors.push(`${width}: ${e.message}`));
	const videos = [];
	page.on('request', request => {
		const name = request.url().split('/').pop();
		if (name.endsWith('.mp4')) videos.push(name);
	});
	const goto = async (state) => {
		if (undefined !== state) await page.addInitScript(([key, value]) => {
			// Only for the next page: later ones keep what the module wrote.
			if (!sessionStorage.getItem('set')) {
				sessionStorage.setItem('set', '1');
				localStorage.setItem(key, value);
			}
		}, [KEY, state]);
		const response = await page.goto(base + '/');
		check(200 === response.status(), `The page answers 200 at ${width}px`);
	};
	return { context, page, videos, goto };
}
const state = page => page.evaluate(key => localStorage.getItem(key), KEY);
const shown = page => page.evaluate(() => ['.hs-trailer-strip', '.manacost-telegram-news'].filter(s => document.querySelector(s).getClientRects().length).join());
const film = page => page.evaluate(() => {
	const video = document.querySelector('#hs-trailer video');
	return { time: video.currentTime, paused: video.paused, muted: video.muted, src: (video.getAttribute('src') || '').split('/').pop() };
});
const played = page => reaches(page, () => {
	const video = document.querySelector('#hs-trailer[open] video');
	return video && !video.paused && video.currentTime > 0;
});

// A computer: the window, then the player with the keyboard, then only the strip.
{
	const { context, page, videos, goto } = await reader(1440, 900);
	await goto();
	check('.hs-trailer-strip' === await shown(page), 'The strip stands in for the Telegram one');
	check(await page.evaluate(() => {
		const top = () => document.querySelector('.td-main-content-wrap').getBoundingClientRect().top;
		const now = top();
		document.documentElement.classList.remove('hs-trailer-on');
		const then = top();
		document.documentElement.classList.add('hs-trailer-on');
		return now === then;
	}), 'The page starts at the same place with either strip');
	await page.locator('#hs-trailer-mini').waitFor();
	check(await page.evaluate(() => {
		const box = document.querySelector('#hs-trailer-mini').getBoundingClientRect();
		return box.right <= innerWidth && box.bottom <= innerHeight && box.width > box.height;
	}), 'The window stays inside the screen');
	check(await reaches(page, () => {
		const video = document.querySelector('#hs-trailer-mini video');
		return video.muted && !video.paused && video.currentTime > 0;
	}), 'The window plays without sound');
	check(videos.every(name => FILES.loop.wide === name) && videos.length > 0, 'The film is not loaded before a click');
	check('1' === await state(page), 'The first page is counted');
	await page.screenshot({ path: `${shots}/trailer-window-1440.png` });

	await page.locator('.hs-trailer-strip__open').focus();
	await page.keyboard.press('Enter');
	check(await reaches(page, () => {
		const go = document.querySelector('#hs-trailer[open] .hs-trailer__go');
		return go && document.querySelector('#hs-trailer video').currentTime < 4 && 'Завести аккаунт' === go.textContent && '/account/' === go.pathname;
	}), 'The button invites to sign up before the first part');
	check(await played(page), 'The strip opens the player and the film plays');
	check(!(await film(page)).muted && FILES.film.wide === (await film(page)).src, 'The horizontal film plays with sound');
	check(0 === await page.locator('#hs-trailer-mini').count(), 'The window gives way to the player');
	const parts = page.locator('.hs-trailer__parts button');
	check(7 === await parts.count(), 'Seven parts to choose from');
	for (const [name, action, path] of [['Главная', 'Открыть новую главную', '/glavnaya/'], ['Карты', 'Открыть библиотеку карт', '/library/'], ['Аккаунт', 'Завести аккаунт', '/account/']]) {
		await parts.filter({ hasText: name }).click();
		check(await reaches(page, ([name, action, path]) => {
			const go = document.querySelector('.hs-trailer__go');
			return document.querySelector('.hs-trailer__parts [aria-current]')?.textContent === name && go.textContent === action && go.pathname === path;
		}, [name, action, path]), `${name}: the part is marked and the button leads to ${path}`);
	}
	check(await page.evaluate(() => {
		const dialog = document.querySelector('#hs-trailer');
		return dialog.scrollHeight <= dialog.clientHeight && dialog.scrollWidth <= dialog.clientWidth;
	}), 'The player fits the screen');
	await page.screenshot({ path: `${shots}/trailer-player-1440.png` });
	await page.keyboard.press('Escape');
	check(await reaches(page, () => !document.querySelector('#hs-trailer').open && document.activeElement.matches('.hs-trailer-strip__open')), 'Escape closes the player and returns to the strip');
	// The browser reports the closing a moment later.
	check(await reaches(page, () => !document.querySelector('#hs-trailer video').hasAttribute('src')) && (await film(page)).paused, 'A closed player stops loading');
	check('strip' === await state(page), 'A film closed early leaves the strip');

	await goto();
	await page.waitForTimeout(3500);
	check('.hs-trailer-strip' === await shown(page) && 0 === await page.locator('#hs-trailer-mini').count(), 'The next page has the strip and no window');
	await page.locator('.hs-trailer-strip__hide').click();
	check('.manacost-telegram-news' === await shown(page) && 'done' === await state(page), 'The cross on the strip brings the Telegram strip back');
	await goto();
	check('.manacost-telegram-news' === await shown(page), 'And it stays');
	await context.close();
}

// A phone: the vertical film over the whole screen; watched to the end, it does not come back.
{
	const { context, page, videos, goto } = await reader(390, 844);
	await goto('4');
	await page.locator('#hs-trailer-mini').waitFor();
	check('strip' === await state(page), 'The fifth page is the last one with the window');
	check(videos.every(name => FILES.loop.tall === name) && videos.length > 0, 'The phone gets the vertical window');
	await page.screenshot({ path: `${shots}/trailer-window-390.png` });
	await page.locator('.hs-trailer-mini__open').tap();
	check(await played(page) && FILES.film.tall === (await film(page)).src, 'The vertical film plays');
	check(await page.evaluate(() => {
		const box = document.querySelector('#hs-trailer').getBoundingClientRect(), go = document.querySelector('.hs-trailer__go').getBoundingClientRect();
		return box.width === innerWidth && box.height === innerHeight && go.bottom <= innerHeight && go.height >= 44;
	}), 'The player takes the whole screen with its button');
	await page.screenshot({ path: `${shots}/trailer-player-390.png` });
	await page.evaluate(() => { document.querySelector('#hs-trailer video').currentTime = 50.5; });
	check(await reaches(page, key => 'done' === localStorage.getItem(key), KEY), 'Seen up to the logo is watched');
	await page.locator('#hs-trailer .hs-trailer__close').tap();
	check(await reaches(page, () => !document.querySelector('#hs-trailer').open && !document.documentElement.classList.contains('hs-trailer-open')), 'The page scrolls again');
	check('.manacost-telegram-news' === await shown(page) && 'done' === await state(page), 'The Telegram strip returns after watching');
	await context.close();
}

// The window's own cross.
{
	const { context, page, goto } = await reader(1024, 768);
	await goto();
	await page.locator('.hs-trailer-mini__close').click();
	check(0 === await page.locator('#hs-trailer-mini').count() && 'strip' === await state(page), 'The cross on the window leaves the strip');
	check(await page.evaluate(() => document.activeElement.matches('.hs-trailer-strip__open')), 'The keyboard goes on from the strip');
	await context.close();
}

// Two tabs: what was put away in one stays away in the other, whose own window goes too.
{
	const { context, page, goto } = await reader(1440, 900);
	await goto();
	await page.locator('#hs-trailer-mini').waitFor();
	const second = await context.newPage();
	await second.goto(base + '/');
	await second.locator('.hs-trailer-strip__hide').click();
	check(await reaches(page, () => !document.querySelector('#hs-trailer-mini')) && '.manacost-telegram-news' === await shown(page), 'The other tab lets the trailer go');
	check(await page.evaluate(key => {
		window.hsTrailer.save('strip');
		return 'done' === localStorage.getItem(key);
	}, KEY), 'Nothing brings a finished trailer back');
	await context.close();
}

// The styles are late: the window that waited for them does not stay behind the player.
{
	const { context, page, goto } = await reader(1440, 900);
	let release;
	const held = new Promise(resolve => { release = resolve; });
	await page.route('**/hs-site-trailer/trailer.css*', async route => { await held; await route.continue(); });
	const asked = page.waitForRequest('**/hs-site-trailer/trailer.css*');
	await goto();
	await asked;
	await page.locator('.hs-trailer-strip__open').click();
	release();
	check(await played(page) && 0 === await page.locator('#hs-trailer-mini').count(), 'Only the player opens');
	// Leaving for a feature is a choice as well.
	await page.locator('.hs-trailer__parts button').filter({ hasText: 'Карты' }).click();
	await page.locator('.hs-trailer__go').click({ noWaitAfter: true });
	await page.waitForURL('**/library/**', { waitUntil: 'commit' });
	check('strip' === await state(page), 'The page of the feature has no window over it');
	await context.close();
}

// A browser that keeps nothing cannot count the pages: the strip only.
{
	const { context, page, goto } = await reader(1440, 900);
	await page.addInitScript(() => { Storage.prototype.setItem = () => { throw new DOMException('refused', 'QuotaExceededError'); }; });
	await goto();
	await page.waitForTimeout(3500);
	check('.hs-trailer-strip' === await shown(page) && 0 === await page.locator('#hs-trailer-mini').count(), 'No window without storage');
	await page.locator('.hs-trailer-strip__hide').click();
	check('.manacost-telegram-news' === await shown(page), 'The strip still closes');
	await context.close();
}

// A film that does not come: the reader is told and can try again.
{
	const { context, page, goto } = await reader(1440, 900);
	let broken = true;
	await page.route('**/' + FILES.film.wide, route => broken ? route.abort('connectionreset') : route.continue());
	await goto('strip');
	await page.locator('.hs-trailer-strip__open').click();
	await page.locator('.hs-trailer__trouble').waitFor();
	broken = false;
	await page.locator('.hs-trailer__trouble button').click();
	check(await played(page) && await page.locator('.hs-trailer__trouble').isHidden(), 'A second try plays the film');
	await context.close();
}

// Nothing moves for a reader who asked for that, and nothing sticks out on narrow screens.
for (const [width, height] of [[320, 568], [374, 700], [767, 1024], [768, 1024], [1018, 700], [1019, 700], [1920, 1080]]) {
	const { context, page, videos, goto } = await reader(width, height, { reducedMotion: 'reduce' });
	await goto();
	await page.locator('#hs-trailer-mini').waitFor();
	check(0 === videos.length && !await page.locator('#hs-trailer-mini video').getAttribute('src'), `A still picture at ${width}px`);
	check(await page.evaluate(() => {
		const strip = document.querySelector('.hs-trailer-strip'), at = s => strip.querySelector(s).getBoundingClientRect();
		return document.documentElement.scrollWidth <= innerWidth && 40 === strip.offsetHeight
			&& at('.hs-trailer-strip__what').right <= at('.hs-trailer-strip__play').left && at('.hs-trailer-strip__play').right <= at('.hs-trailer-strip__hide').left;
	}), `The strip keeps to one line at ${width}px`);
	await context.close();
}

check(0 === report.errors.length, 'No page errors: ' + report.errors.join(' | '));
await browser.close();
writeFileSync('.artifacts/site-trailer/report.json', JSON.stringify(report, null, 2));
console.log(`site-trailer browser: PASS (${report.checks.length} checks)`);
