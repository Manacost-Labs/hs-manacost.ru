import assert from 'node:assert/strict';
import { chromium } from 'playwright';
import { readFileSync } from 'node:fs';

const origin = 'http://127.0.0.1:' + (process.env.WP_TEST_PORT || '8888');
const path = '/battleground/strategies/';
const { rows } = JSON.parse(readFileSync('wordpress/mu-plugins/hs-bg-strategies/catalog.json', 'utf8'));
const browser = await chromium.launch();
const page = await browser.newPage({ reducedMotion: 'reduce', hasTouch: true });
page.setDefaultTimeout(7000);
const errors = [];
page.on('pageerror', error => errors.push(error.message));
page.on('response', r => {
	if (r.status() >= 400 && r.url().includes('/mu-plugins/hs-bg-')) errors.push(r.url());
});
await page.route('**/*', route => route.request().url().startsWith(origin + '/') ? route.continue() : route.abort());
const app = page.locator('#hs-bg-strategies');
const visible = app.locator('.item:visible');
const click = selector => app.locator(selector).click();
const option = key => click('[data-option="' + key + '"]:visible');
const sizes = async () => {
	for (const width of [320, 355, 390, 568, 760, 768, 840, 1018, 1024, 1140, 1280, 1440]) {
		await page.setViewportSize({ width, height: width === 568 ? 320 : 900 });
		assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'Overflow at ' + width);
	}
};
async function metadata(suffix = '') {
	assert.equal(await page.locator('.manacost-telegram-news').count(), 0);
	assert.ok(await app.locator('.hs-cat-head__art').evaluate(async img => {
		await img.decode();
		return img.currentSrc.includes('/hs-bg-strategies/banner/') && img.naturalWidth > 0;
	}));
	assert.equal(await page.locator('link[rel=canonical]').getAttribute('href'), 'https://hs-manacost.ru' + path + suffix);
	assert.equal(await page.locator('meta[name=description]').count(), 1);
	assert.equal(await app.locator('h1').count(), 1);
	for (const tag of ['meta[property="og:title"]', 'meta[name="twitter:title"]']) {
		assert.equal(await page.locator(tag).getAttribute('content'), await page.title());
	}
	assert.equal(await page.locator('meta[property="og:url"]').getAttribute('content'), 'https://hs-manacost.ru' + path + suffix);
	assert.match(await page.locator('meta[property="og:image"]').getAttribute('content'), /hs-bg-strategies\/banner\/aberrations\.jpg$/);
	const block = (await page.locator('head').innerHTML()).match(/<!-- IndexPilot fixture -->([\s\S]*?)<!-- \/IndexPilot fixture -->/);
	assert.ok(block && block[1].includes('property="og:image"') && block[1].includes('name="twitter:image"'),
		'Keep fallback images inside the IndexPilot block');
}
try {
	await page.goto(origin + path);
	await metadata();
	assert.match(await page.title(), /^Сборки Полей сражений Hearthstone.*декабрь 2026/);
	const leaders = Object.entries(rows).filter(([, r]) => r.sources.fs)
		.sort((a, b) => a[1].sources.fs.stats.patch[100][0] - b[1].sources.fs.stats.patch[100][0]).slice(0, 3);
	assert.equal(await app.locator('.hs-cat-head__stats a').getAttribute('href'), '#patch-leaders');
	const summary = app.locator('#patch-leaders li');
	assert.equal(await summary.count(), leaders.length);
	for (const [i, [slug, row]] of leaders.entries()) {
		const [place, games] = row.sources.fs.stats.patch[100];
		assert.equal(await summary.nth(i).locator('a').getAttribute('href'), path + slug + '.html');
		const text = (await summary.nth(i).innerText()).replace(/\s/g, '');
		assert.ok(text.includes(place.toFixed(2).replace('.', ',')) && text.includes(String(games)));
	}
	assert.equal(await app.locator('#build-guide a[href$="murloc-hand.html"]').count(), 1);
	assert.equal(await app.locator('#build-guide a[href="/battleground/heroes/"]').count(), 1);
	assert.equal(await visible.count(), 19);
	await sizes();
	assert.equal(await app.locator('.hs-cat-head').evaluate(el => el.offsetHeight), 216);
	for (const text of ['АПМ Мурлоки', 'APM мурлоки', 'Мурлоки в руке']) {
		await app.locator('#query').fill(text);
		assert.equal(await visible.getAttribute('data-key'), 'murloc-hand');
	}
	await app.locator('#query').fill('Горлок-садовница');
	assert.ok(await visible.count() > 0 && await visible.count() < 19);
	await app.locator('#query').fill('нетсовпадений');
	assert.equal(await visible.count(), 0);
	await click('.empty button');
	await click('#tribeBtn');
	await option('type-murloc');
	await page.keyboard.press('Escape');
	assert.ok(await app.locator('#tribeBtn').evaluate(b => b === document.activeElement));
	assert.equal(await visible.count(), 2);
	await option('tier-S');
	assert.equal(await visible.count(), 1);
	await click('.item:visible .save');
	await option('reset');
	await click('#stars');
	assert.equal(await visible.count(), 1);
	await click('#stars');
	await click('[data-src=fs]');
	assert.equal(await app.locator('[data-stamp]:visible').getAttribute('data-stamp'), 'patch');
	assert.equal(await visible.count(), 16);
	await sizes();
	await click('#more');
	await option('mmr-1');
	await option('diff-Hard');
	await click('#options [data-done]');
	const undead = app.locator('.item[data-key="undead-attack"]:visible');
	assert.equal(await undead.locator('.metrics strong span').textContent(), '2,95');
	await undead.locator('.intro').click();
	await page.waitForURL('**/undead-attack.html?source=fs');
	await metadata('undead-attack.html');
	assert.equal(await app.locator('.neighbors:visible a').last().getAttribute('href'), path + 'quilboar-keywords.html?source=fs');
	await sizes();
	assert.equal(await app.locator('.hs-cat-head').evaluate(el => el.offsetHeight), 216);
	assert.equal(await app.locator('#primary .cardBtn:visible').count(), 3);
	assert.ok(await app.locator('.switch').evaluate(el => parseInt(getComputedStyle(el).borderWidth) > 0));
	await click('[data-home]');
	await page.waitForURL('**/strategies/?source=fs');
	assert.equal(await undead.locator('.metrics strong span').textContent(), '2,95');
	assert.ok(await visible.count() < 16);
	await undead.locator('.intro').click();
	await page.waitForURL('**/undead-attack.html?source=fs');
	await click('[data-src=hs]');
	assert.equal(await app.locator('#primary .cardBtn:visible').count(), 4);
	await click('#after');
	assert.equal(await app.locator('#pos').textContent(), '2 / 4');
	await click('#showall');
	assert.equal(await app.locator('.board:visible').count(), 4);
	await app.locator('.cardBtn:visible').first().click();
	await app.locator('#zoom[open] img').waitFor({ state: 'visible' });
	assert.ok(await app.locator('#zoom img').evaluate(async img => {
		await img.decode();
		return img.naturalWidth > 0;
	}));
	await page.keyboard.press('Escape');
	const [download] = await Promise.all([page.waitForEvent('download'), app.locator('.download').first().click()]);
	const png = readFileSync(await download.path());
	assert.equal(png.readUInt32BE(16), 1920);
	assert.equal(png.readUInt32BE(20), 370);
	// Export the same board while the lazy loader still shows placeholders.
	await app.locator('.board .face').evaluateAll(images => {
		for (const image of images) {
			image.dataset.src = image.src;
			image.src = 'data:image/svg+xml,<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>';
		}
	});
	const [lazy] = await Promise.all([page.waitForEvent('download'), app.locator('.download').first().click()]);
	assert.ok(png.equals(readFileSync(await lazy.path())), 'Lazy placeholders must not replace the board portraits');
	await page.goBack();
	await page.waitForURL('**/strategies/?source=fs');
	await option('reset');
	await page.setViewportSize({ width: 390, height: 844 });
	// Perfmatters places data-src on the cover before the provider buttons.
	await page.route('**/battleground/strategies/*.html', async route => {
		const response = await route.fetch();
		const html = (await response.text()).replace('<span class="cover"><img ', '<span class="cover"><img data-src="/cover.webp" ');
		await route.fulfill({ response, body: html });
	});
	for (const [slug, row] of Object.entries(rows)) {
		const response = await page.goto(origin + path + slug + '.html');
		assert.equal(response.status(), 200, slug);
		await metadata(slug + '.html');
		assert.equal(await app.locator('.topic .cover img[data-src]').count(), 1);
		assert.equal(await app.locator('.switch button[aria-pressed=true]').count(), 1, slug);
		assert.ok(await app.locator('#primary .cardBtn:visible').count() > 0, slug);
		assert.equal(await app.locator('h1').textContent(), row.title);
		assert.equal(await app.locator('.board').count(), row.boards.length);
		assert.equal(await app.locator('.board:visible').count(), 1);
		assert.equal(await app.locator('.story').count(), Number(Boolean(row.story)));
		if (row.story) {
			assert.equal(await app.locator('.pageTabs a').last().getAttribute('href'), '#story');
			assert.equal(await app.locator('#guide + #story').count(), 1);
			await click('.readTab');
			await app.locator('.readTab.current').waitFor();
		}
		assert.equal(await app.locator('.step').count(), 3);
		assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), slug);
	}
	await page.goto(origin + path + '?source=fs&tier=S');
	assert.equal(await visible.count(), 5);
	await app.locator('#more').tap();
	await app.locator('#options [data-option=period-3]').tap();
	await app.locator('#options [data-done]').tap();
	assert.equal(await app.locator('[data-stamp]:visible').getAttribute('data-stamp'), '3');
	assert.equal(await visible.count(), 5);
	await page.goto(origin + '/');
	assert.equal(await page.locator('.manacost-telegram-news').count(), 1);
	assert.equal(await app.count(), 0);
	assert.equal(await page.locator('script[src*="hs-bg-strategies"]').count(), 0);
	assert.deepEqual(errors, []);
	console.log('PASS: 22 strategies, both providers, filters, keyboard, touch, PNG, metadata and widths');
} finally {
	await browser.close();
}
