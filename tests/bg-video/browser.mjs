// Battlegrounds videos in a real browser: route, SEO tags, local covers, click-to-play, playlist, chapters, keyboard and widths.
import { reaches } from '../support/interaction.mjs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/bg-video/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const shots = '.artifacts/bg-video/screenshots';
mkdirSync(shots, { recursive: true });
const report = { errors: [], checks: [], youtube: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
const overflow = page => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
const [first, second] = ['YnfRZP5tvXY', 'IGqx_TR5cjM'];

check(fixture.stats.added === 2 && fixture.stats.thumbs === 2 && fixture.stats.error === '', 'Import job stored two videos and their covers');
check(JSON.stringify(fixture.videos) === JSON.stringify([first, second]), 'Only the Battlegrounds videos, newest first');
check(fixture.thumbs.every(thumb => JSON.stringify(thumb.widths) === '[1280,640,320]' && thumb.source === 'maxresdefault'), 'Covers in three widths');
check(JSON.stringify(fixture.chapters) === '[15,8]', 'Chapters from the descriptions');

const browser = await launchFixtureBrowser({ headless: true });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
// YouTube stays outside the test: record every request and answer the player with a stub page.
await context.route(/^https:\/\/([a-z0-9-]+\.)*(youtube\.com|youtube-nocookie\.com|ytimg\.com|googlevideo\.com)\//, route => {
	report.youtube.push(route.request().url());
	return route.request().resourceType() === 'document'
		? route.fulfill({ status: 200, contentType: 'text/html', body: '<!doctype html><title>player</title><body style="margin:0;background:#000;color:#fff;font:20px sans-serif;display:grid;place-items:center;height:100vh">YouTube player</body>' })
		: route.abort();
});
const page = await context.newPage();
page.on('pageerror', e => report.errors.push(e.message));

const response = await page.goto(`${base}/battleground/video/`);
check(response.status() === 200, 'Page answers 200');
check((await page.title()).startsWith('Видео по Полям сражений Hearthstone'), 'Page title');
check(await page.locator('h1').count() === 1 && (await page.locator('h1').textContent()).trim() === 'Видео по Полям сражений', 'One page heading');
check(!(await page.locator('body').getAttribute('class')).includes('error404') && (await page.locator('body').getAttribute('class')).includes('hs-bg-video-page'), 'Body class of the page, not a 404');
const robots = await page.locator('meta[name="robots"]').getAttribute('content').catch(() => '');
check(!String(robots).includes('noindex'), 'Page with videos is indexable');
const canonical = await page.locator('link[rel="canonical"]').getAttribute('href').catch(() => '');
check(!canonical || canonical.endsWith('/battleground/video/'), 'Canonical is the page itself');
const ld = await page.locator('script[type="application/ld+json"]').evaluateAll(nodes => nodes.map(node => { try { return JSON.parse(node.textContent); } catch { return null; } }).filter(data => data && data['@type'] === 'ItemList'));
check(ld.length === 1 && ld[0].itemListElement.length === 2 && ld[0].itemListElement[0].item['@type'] === 'VideoObject' && ld[0].itemListElement[0].item.thumbnailUrl[0].includes('/wp-content/uploads/hs-bg-video/'), 'ItemList of VideoObject with local covers');
check(await page.locator('.hs-bgv-button').getAttribute('href') === 'https://www.youtube.com/@ManacostRu?sub_confirmation=1', 'Subscribe button in the heading');
check((await page.locator('.hs-bgv-playlist__count').textContent()) === '2', 'Video count');
check(await page.locator('.hs-bgv-head__link').getAttribute('href') === `${base}/battleground/games/`, 'Link to the games feed');

const videos = page.locator('.hs-bgv-video');
check(await videos.count() === 2 && await videos.nth(0).isVisible() && !(await videos.nth(1).isVisible()), 'Newest video on the stage, the other waits');
const cover = videos.nth(0).locator('.hs-bgv-poster__img');
check(await cover.evaluate(img => img.complete && img.naturalWidth >= 640 && new URL(img.currentSrc).pathname.startsWith('/wp-content/uploads/hs-bg-video/YnfRZP5tvXY-')), 'Cover served by the site, not YouTube');
check(await cover.evaluate(img => Math.abs(img.getBoundingClientRect().width / img.getBoundingClientRect().height - 16 / 9) < 0.02), 'Cover is 16:9');
check(await videos.nth(0).locator('.hs-bgv-poster').getAttribute('href') === `https://www.youtube.com/watch?v=${first}`, 'Without JavaScript the cover links to YouTube');
check((await videos.nth(0).locator('.hs-bgv-video__credits').textContent()).includes('Оригинал: Shadybunny'), 'Credits of the original video');
const items = page.locator('.hs-bgv-item');
check(await items.count() === 2 && await items.nth(0).getAttribute('aria-current') === 'true' && await items.nth(1).getAttribute('aria-current') === null, 'Playlist marks the shown video');
check(await page.locator('.hs-bgv-item__thumb img').evaluateAll(imgs => imgs.every(img => img.getAttribute('src').includes('/hs-bg-video/') && img.getAttribute('src').endsWith('-320.webp'))), 'Playlist uses the small covers');
const playlist = await page.locator('.hs-bgv-playlist').boundingBox();
const stage = await page.locator('.hs-bgv-stage').boundingBox();
check(playlist.x > stage.x + stage.width - 1 && Math.abs(playlist.y - stage.y) < 2, 'Playlist beside the player on desktop');
check(report.youtube.length === 0, 'No YouTube request before a click: ' + report.youtube.join(', '));
await page.locator('#hs-bg-video').screenshot({ path: `${shots}/page-1440.png` });

// Click to play.
await videos.nth(0).locator('.hs-bgv-poster').click();
const frame = videos.nth(0).locator('iframe.hs-bgv-frame');
await frame.waitFor();
const src = new URL(await frame.getAttribute('src'));
check(src.origin === 'https://www.youtube-nocookie.com' && src.pathname === `/embed/${first}` && src.searchParams.get('autoplay') === '1', 'Cover becomes the privacy-enhanced player');
check(await frame.getAttribute('referrerpolicy') === 'strict-origin-when-cross-origin' && await frame.getAttribute('allowfullscreen') !== null, 'Player keeps the referrer YouTube needs and allows full screen');
check(!(await videos.nth(0).locator('.hs-bgv-poster').isVisible()) && await page.evaluate(() => document.activeElement && document.activeElement.tagName === 'IFRAME'), 'Focus moves into the player');
check(report.youtube.some(url => url.startsWith(`https://www.youtube-nocookie.com/embed/${first}`)), 'YouTube is contacted only now');
await page.screenshot({ path: `${shots}/playing-1440.png` });

// Playlist switches the stage and starts the chosen video.
await items.nth(1).click();
await videos.nth(1).locator('iframe.hs-bgv-frame').waitFor();
check(!(await videos.nth(0).isVisible()) && await videos.nth(0).locator('iframe').count() === 0 && await videos.nth(0).locator('.hs-bgv-poster').evaluate(a => !a.hidden), 'Previous video stops and returns to its cover');
check(await items.nth(1).getAttribute('aria-current') === 'true' && await items.nth(0).getAttribute('aria-current') === null, 'Playlist follows the stage');
check(await page.evaluate(() => location.hash) === `#video-${second}`, 'Address points to the shown video');

// Chapters start the player at their moment.
const chapters = videos.nth(1).locator('.hs-bgv-chapters');
await chapters.locator('summary').click();
check(await chapters.locator('li').count() === 8 && (await chapters.locator('li').nth(1).textContent()).startsWith('01:16'), 'Chapters listed with their time');
await chapters.locator('a[data-at="76"]').click();
await page.waitForFunction(() => (document.querySelector('.hs-bgv-video:not([hidden]) iframe') || {}).src?.includes('start=76'));
check(true, 'A chapter restarts the player at 01:16');
await page.screenshot({ path: `${shots}/chapters-1440.png` });

// A shared link opens one video without playback; the keyboard starts it.
await page.goto('about:blank');
await page.goto(`${base}/battleground/video/#video-${second}`);
await page.waitForFunction(id => !document.getElementById(`video-${id}`).hidden, second);
check(await videos.nth(1).locator('iframe').count() === 0 && !(await videos.nth(0).isVisible()), 'Shared link shows the video without starting it');
await videos.nth(1).locator('.hs-bgv-poster').focus();
await page.keyboard.press('Enter');
await videos.nth(1).locator('iframe.hs-bgv-frame').waitFor();
check(true, 'Enter on the cover starts the player');

// Widths and phone layout.
await page.goto(`${base}/battleground/video/`);
for (const width of [320, 390, 768, 1024, 1440]) {
	await page.setViewportSize({ width, height: 900 });
	check(await overflow(page) <= 0, `No horizontal scroll at ${width}px`);
	if (width <= 768) {
		const list = await page.locator('.hs-bgv-playlist').boundingBox();
		const player = await page.locator('.hs-bgv-video:not([hidden]) .hs-bgv-player').boundingBox();
		check(list.y > player.y + player.height && player.width >= width - 40, `Player full width and playlist below at ${width}px`);
	}
	await page.locator('#hs-bg-video').screenshot({ path: `${shots}/page-${width}.png` });
}
const phone = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });
await phone.route(/^https:\/\/([a-z0-9-]+\.)*(youtube\.com|youtube-nocookie\.com|ytimg\.com|googlevideo\.com)\//, route => route.request().resourceType() === 'document' ? route.fulfill({ status: 200, contentType: 'text/html', body: '<!doctype html><body style="background:#000"></body>' }) : route.abort());
const touch = await phone.newPage();
touch.on('pageerror', e => report.errors.push(e.message));
await touch.goto(`${base}/battleground/video/`);
await touch.locator('.hs-bgv-item').nth(1).scrollIntoViewIfNeeded();
await touch.locator('.hs-bgv-item').nth(1).tap();
await touch.locator(`#video-${second} iframe`).waitFor();
check(await reaches(touch, player => {
	const { top } = document.querySelector(player).getBoundingClientRect();
	return top >= -1 && top < 300;
}, `#video-${second} .hs-bgv-player`), 'A tap in the playlist brings the player into view on a phone');
await touch.screenshot({ path: `${shots}/phone-playing.png` });
await phone.close();

// Redirects and other routes stay as they were.
const redirect = await context.request.get(`${base}/battleground/video`, { maxRedirects: 0 });
check(redirect.status() === 301 && new URL(redirect.headers().location, base).pathname === '/battleground/video/', 'Path without the slash redirects');
const injected = await page.goto(`${base}/?hs_bg_video=1`);
check(injected.status() === 200 && await page.locator('#hs-bg-video').count() === 0, 'A query parameter cannot open the page elsewhere');
await page.goto(`${base}/battleground/video/page/2/`);
check(await page.locator('#hs-bg-video').count() === 0, 'Deeper paths are not the page');

check(report.errors.length === 0, 'No page errors: ' + report.errors.join('; '));
writeFileSync('.artifacts/bg-video/report.json', JSON.stringify(report, null, 2));
await browser.close();
console.log(`bg-video browser: ${report.checks.length} checks passed`);
