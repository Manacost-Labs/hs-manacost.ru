import assert from 'node:assert/strict';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync } from 'node:fs';

const origin = 'http://127.0.0.1:' + (process.env.WP_TEST_PORT || '8888');
const path = '/battleground/strategies/';
const { rows } = JSON.parse(readFileSync('wordpress/mu-plugins/hs-bg-strategies/catalog.json', 'utf8'));
const browser = await launchFixtureBrowser();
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
	assert.equal(await app.locator('#patch-leaders, #build-guide, a[href="#patch-leaders"]').count(), 0);
	assert.equal(await app.locator('[data-stamp]:visible').getAttribute('data-stamp'), 'hs');
	assert.equal(await app.locator('#browse .below a').getAttribute('href'), '/category/polya-srazhenij/gajdy-po-strategijam-polej-srazhenij/');
	assert.equal(await app.locator('#about, #method, .copyCode:visible').count(), 0);
	for (const letter of ['S', 'A', 'B', 'C']) {
		const badge = app.locator('[data-option=tier-' + letter + '] .rank');
		assert.ok(await badge.evaluate(async img => {
			await img.decode();
			return img.currentSrc.endsWith('/hs-bg-timewarp/assets/tier-' + img.alt.toLowerCase() + '.webp');
		}));
		assert.equal(await badge.getAttribute('alt'), letter);
	}
	assert.equal(await app.locator('.gradeBar img.rank').count(), await app.locator('.gradeBar').count());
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
		assert.equal(await app.locator('.topic .copyCode:visible').count(), 0);
		assert.ok(await app.locator('.boardChoices').evaluateAll(lists => lists.every(list =>
			list.scrollWidth <= list.clientWidth + 1 && [...list.children].every(button =>
				button.offsetHeight >= 44 && button.scrollWidth <= button.clientWidth + 1))), 'Mobile board choices fit ' + slug);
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
		const advice = app.locator('#guide .step p, #guide .advice p');
		assert.deepEqual(await advice.allTextContents(), ['desc', 'plan', 'tech', 'tip'].map(key => row[key]), slug);
		assert.ok(await advice.evaluateAll(items => items.every(p => p.clientHeight > 0 &&
			p.scrollHeight <= p.clientHeight + 1 && p.scrollWidth <= p.clientWidth + 1)), slug);
		assert.deepEqual(await app.locator('#guide a').evaluateAll(links => links.map(a => a.getAttribute('href'))),
			['/battleground/games/'], slug);
		assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), slug);
	}
	await page.goto(origin + path + '?source=fs&tier=S');
	assert.equal(await visible.count(), 5);
	await app.locator('#more').tap();
	await app.locator('#options [data-option=period-3]').tap();
	await app.locator('#options [data-done]').tap();
	assert.equal(await app.locator('[data-stamp]:visible').getAttribute('data-stamp'), '3');
	assert.equal(await visible.count(), 5);
	await page.goto(origin + '/bg-strategy-article/');
	const embeds = page.locator('.hs-bgs-embed');
	assert.equal(await embeds.count(), 2);
	// The article row repeats the listing row: tier bar, portrait, key cards with tier and stats, advice.
	const murloc = rows['murloc-hand'].sources.hs;
	const first = embeds.first();
	assert.equal(await first.locator('.hs-bgs-unit').count(), murloc.ids.length);
	assert.equal(await first.locator('.hs-bgs-unit .hs-bgs-tier').count(), murloc.ids.length);
	assert.equal(await first.locator('.hs-bgs-unit .hs-bgs-stat').count(), murloc.ids.length * 2);
	assert.equal(await first.locator('.hs-bgs-cover img').count(), 1);
	// Decorative images keep an empty alt after the content SEO filter, so the link is not named by the post title.
	assert.deepEqual([...new Set(await first.locator('.hs-bgs-cover img, .hs-bgs-tier').evaluateAll(imgs => imgs.map(i => i.getAttribute('alt'))))], ['']);
	assert.match(await first.locator('.hs-bgs-bar').innerText(), /Сильнейшие/);
	assert.match(await first.locator('.hs-bgs-intro').innerText(), /Мурлоки[\s\S]*АПМ Мурлоки[\s\S]*Низкая сложность · HSReplay/);
	// The advice stays on the strategy page; the article card shows only the row.
	assert.equal(await first.locator('.hs-bgs-when').count(), 0);
	assert.ok(!(await first.innerText()).includes(rows['murloc-hand'].desc));
	assert.ok(!(await first.innerText()).includes('Когда собирать'));
	assert.equal(await first.locator('a').count(), 1);
	assert.equal(await first.locator('button').count(), 0);
	assert.ok((await embeds.last().locator('a').getAttribute('href')).endsWith('/undead-attack.html?source=fs'));
	assert.equal(await page.locator('script[src*="hs-bg-strategies"]').count(), 0);
	assert.match(await first.locator('.hs-bgs-rim').first().evaluate(e => getComputedStyle(e).backgroundImage), /hs-bg-games\/assets\/frame\.webp/);
	assert.ok(await first.locator('.hs-bgs-tier').first().evaluate(async img => {
		await img.decode();
		return img.naturalWidth > 0;
	}));
	const fits = () => page.locator('.hs-bgs-embed').evaluateAll(cards => cards.every(card => {
		const box = card.getBoundingClientRect();
		return card.scrollWidth <= card.clientWidth + 1 && [...card.querySelectorAll('.hs-bgs-unit, .hs-bgs-intro')]
			.every(el => {
				const r = el.getBoundingClientRect();
				return r.width > 0 && r.left >= box.left - 1 && r.right <= box.right + 1;
			});
	}));
	// Fixture article column is wider than a real one with a sidebar, so 820 is what most articles get.
	// Tier badge is centred over the portrait and the level name starts where the strategy name does.
	const aligned = () => first.evaluate(card => {
		const box = el => card.querySelector(el).getBoundingClientRect();
		const level = card.querySelector('.hs-bgs-level');
		const range = document.createRange();
		range.selectNodeContents(level.lastChild);
		const centre = r => r.left + r.width / 2;
		const middle = r => r.top + r.height / 2;
		const text = range.getBoundingClientRect();
		return [Math.abs(centre(box('.rank')) - centre(box('.hs-bgs-cover'))), Math.abs(text.left - box('.hs-bgs-intro strong').left),
			Math.abs(middle(box('.rank')) - middle(text)), Math.abs(middle(box('.rank')) - middle(box('.hs-bgs-bar')))];
	});
	for (const [width, columns, cover, rank] of [[1280, 3, 60, 40], [820, 3, 60, 40], [390, 2, 49, 36]]) {
		await page.setViewportSize({ width, height: 900 });
		assert.deepEqual([await first.locator('.hs-bgs-cover').evaluate(e => e.getBoundingClientRect().width),
			await first.locator('.rank').evaluate(e => e.getBoundingClientRect().width)], [cover, rank], 'Portrait and badge size at ' + width);
		assert.equal(await first.locator('.hs-bgs-line').evaluate(e => getComputedStyle(e).gridTemplateColumns.split(' ').length), columns, 'Row layout at ' + width);
		assert.ok(await fits(), 'Embed fits at ' + width);
		const offsets = await aligned();
		assert.ok(offsets.every(offset => offset <= 1.5), 'Tier badge alignment at ' + width + ': ' + offsets.join(', '));
	}
	await sizes();
	for (const width of [320, 768, 1024]) {
		await page.setViewportSize({ width, height: 900 });
		assert.ok(await fits(), 'Embed fits at ' + width);
	}
	await page.goto(origin + '/');
	assert.equal(await page.locator('.manacost-telegram-news').count(), 1);
	assert.equal(await app.count(), 0);
	assert.equal(await page.locator('script[src*="hs-bg-strategies"]').count(), 0);
	assert.equal(await page.locator('link[href*="hs-bg-strategies"]').count(), 0);
	const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').trim().split('\n').map(l => l.split('=')));
	await page.context().grantPermissions(['clipboard-write', 'clipboard-read'], { origin });
	await page.goto(origin + '/wp-login.php');
	await page.fill('#user_login', env.WP_TEST_ADMIN_USER);
	await page.fill('#user_pass', env.WP_TEST_ADMIN_PASSWORD);
	await Promise.all([page.waitForURL(/wp-admin/), page.click('#wp-submit')]);
	await page.goto(origin + path);
	await page.setViewportSize({ width: 320, height: 700 });
	const copy = app.locator('.item[data-key="murloc-hand"]:visible .copyCode');
	await copy.tap();
	await page.waitForFunction(() => document.querySelector('[data-copy-status]').textContent.includes('Скопирован'));
	assert.equal(await page.evaluate(() => navigator.clipboard.readText()), '[hs_bg_strategy id="murloc-hand" source="hs"]');
	assert.equal(new URL(page.url()).pathname, path);
	const box = await copy.boundingBox();
	assert.ok(box.width >= 44 && box.height >= 44);
	await click('[data-src=fs]');
	await undead.locator('.copyCode').press('Enter');
	await page.waitForFunction(async () => (await navigator.clipboard.readText()).includes('undead-attack'));
	assert.equal(await page.evaluate(() => navigator.clipboard.readText()), '[hs_bg_strategy id="undead-attack" source="fs"]');
	await sizes();
	await undead.locator('.intro').click();
	await page.waitForURL('**/undead-attack.html?source=fs');
	await click('[data-src=hs]');
	await page.setViewportSize({ width: 390, height: 844 });
	await app.locator('.topic .copyCode').tap();
	await page.waitForFunction(async () => (await navigator.clipboard.readText()).includes('source="hs"'));
	assert.equal(await page.evaluate(() => navigator.clipboard.readText()), '[hs_bg_strategy id="undead-attack" source="hs"]');
	await page.evaluate(() => Object.defineProperty(navigator, 'clipboard', { value: undefined }));
	const fallback = page.waitForEvent('dialog').then(async dialog => {
		const value = dialog.defaultValue();
		await dialog.dismiss();
		return value;
	});
	await app.locator('.topic .copyCode').press('Enter');
	assert.equal(await fallback, '[hs_bg_strategy id="undead-attack" source="hs"]');
	const editor = origin + '/wp-admin/tools.php?page=hs-bg-guides&guide=murloc-hand';
	await page.goto(editor);
	for (const width of [320, 390, 768, 1024, 1440]) {
		await page.setViewportSize({ width, height: 900 });
		const overflow = await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1
			? [...document.querySelectorAll('#wpbody *')].filter(el => el.getBoundingClientRect().right > innerWidth + 1)
				.map(el => [el.tagName, el.id, el.className, el.clientWidth]).slice(0, 5) : []);
		assert.deepEqual(overflow, [], 'Guide editor ' + width + ' ' + JSON.stringify(overflow));
		assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'Guide editor ' + width);
	}
	const manual = 'Оставьте сильного мурлока в руке перед началом боя.';
	await page.locator('#bg-tip').fill(manual);
	await Promise.all([page.waitForNavigation(), page.locator('[value=pin]').press('Enter')]);
	assert.match(await page.locator('.wrap [role=status]').innerText(), /закреплён/);
	await page.goto(origin + path + 'murloc-hand.html');
	assert.equal(await app.locator('#guide .advice p').textContent(), manual);
	await page.goto(editor);
	await page.setViewportSize({ width: 320, height: 720 });
	await page.locator('[name=confirm]').check();
	await Promise.all([page.waitForNavigation(), page.locator('[value=reset]').tap()]);
	assert.equal(await page.locator('#bg-tip').inputValue(), rows['murloc-hand'].tip);
	assert.deepEqual(errors, []);
	console.log('PASS: 22 strategies, both providers, filters, keyboard, touch, PNG, metadata and widths');
} finally {
	await browser.close();
}
