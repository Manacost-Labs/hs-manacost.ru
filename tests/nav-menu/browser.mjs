// Header menu «Поля сражений» in a real browser with the Newspaper theme: picture tiles beside the article links on
// desktop, the gold ring seen in the pixels, lazy pictures, keyboard layout, the plain list on tablets and the mobile
// sheet, no overflow. The fixture menu has production's whole top bar, so the 1100px check is realistic.
import { chromium } from 'playwright';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const shots = '.artifacts/nav-menu/screenshots';
mkdirSync(shots, { recursive: true });
const report = { errors: [], checks: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
const until = async (fn, name) => {
	for (let i = 0; i < 60; i++) {
		if (await fn()) {
			return;
		}
		await new Promise(resolve => setTimeout(resolve, 50));
	}
	assert.fail('Timed out waiting: ' + name);
};

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
const page = await context.newPage();
page.on('pageerror', e => report.errors.push(e.message));
const pictureRequests = [];
page.on('request', r => { if (r.url().includes('/hs-manacost-nav-menu/tiles/')) { pictureRequests.push(r.url()); } });
const response = await page.goto(`${base}/`);
check(response.status() === 200, 'Home page answers 200');

const bg = page.locator('.td-header-menu-wrap .sf-menu > li.hs-nav-pics');
const panel = bg.locator(':scope > ul.sub-menu');
check(await bg.count() === 1, 'The «Поля сражений» item carries hs-nav-pics');
const tiles = panel.locator(':scope > li.hs-nav-pic');
check(await tiles.count() === 4, 'Four tiles');
const firstTileHtml = await tiles.first().evaluate(li => li.outerHTML.slice(0, 700));
check(await panel.locator('.hs-nav-pic-art img[loading="lazy"]').count() === 4, 'Each tile has a lazy picture: ' + firstTileHtml);
check(await panel.locator('.hs-nav-pic-art img').evaluateAll(imgs => imgs.every(img => /\/tiles\/[a-z]+\.webp\?ver=[0-9a-f]{8}$/.test(img.getAttribute('src')))), 'Tile picture addresses carry the file hash');
const strayArt = page.locator('.td-header-menu-wrap .sf-menu > li:not(.hs-nav-pics) .hs-nav-pic-art');
check(await strayArt.count() === 1 && await strayArt.evaluate(el => getComputedStyle(el).display) === 'none', 'A picture class in another dropdown («Арена») draws nothing');
// Newspaper hides closed dropdowns with display: none; its small fallback theme moves them off screen, hidden.
const shown = () => panel.evaluate(ul => { const c = getComputedStyle(ul); return c.display === 'grid' && c.visibility === 'visible'; });
check(!(await shown()), 'The dropdown is closed until pointed at');
await page.waitForTimeout(600);
check(pictureRequests.length === 0, 'No tile picture is requested before the dropdown opens: ' + pictureRequests.join(' '));

// Pixels of the screenshot of a box, read back through a canvas: [[r, g, b], ...] at the given box offsets.
const pixels = async (locator, points) => {
	const box = await locator.boundingBox();
	const png = await page.screenshot({ clip: { x: box.x, y: box.y, width: box.width, height: box.height } });
	return page.evaluate(async ({ data, points }) => {
		const img = new Image();
		img.src = 'data:image/png;base64,' + data;
		await img.decode();
		const canvas = document.createElement('canvas');
		canvas.width = img.width;
		canvas.height = img.height;
		const ctx = canvas.getContext('2d');
		ctx.drawImage(img, 0, 0);
		return points.map(([x, y]) => [...ctx.getImageData(Math.max(0, Math.min(img.width - 1, Math.round(x < 0 ? img.width + x : x))), Math.max(0, Math.min(img.height - 1, Math.round(y < 0 ? img.height + y : y))), 1, 1).data].slice(0, 3));
	}, { data: png.toString('base64'), points });
};
// The middle of each edge, one pixel inside (the outline is drawn 2px wide, inset by its offset).
const edges = async locator => {
	const box = await locator.boundingBox();
	return pixels(locator, [[1, box.height / 2], [box.width / 2, 1], [-2, box.height / 2], [box.width / 2, -2]]);
};
const gold = ([r, g, b]) => Math.abs(r - 240) <= 24 && Math.abs(g - 181) <= 24 && Math.abs(b - 72) <= 32;

// Desktop: hover opens a centred grid; links and their heading in column 1, tools heading across, tiles 2x2.
for (const width of [1440, 1100, 1020]) {
	await page.setViewportSize({ width, height: 900 });
	await page.mouse.move(5, 600);
	await page.waitForTimeout(500);
	await bg.hover();
	await until(shown, 'panel opens');
	await page.waitForTimeout(300);
	const geo = await panel.evaluate(ul => {
		const box = el => { const r = el.getBoundingClientRect(); return { x: Math.round(r.x), y: Math.round(r.y), w: Math.round(r.width), h: Math.round(r.height), r: Math.round(r.right), b: Math.round(r.bottom) }; };
		const items = [...ul.children];
		return {
			panel: box(ul),
			heads: items.filter(li => li.classList.contains('hs-nav-heading')).map(box),
			links: items.filter(li => !li.classList.contains('hs-nav-heading') && !li.classList.contains('hs-nav-pic')).map(box),
			tiles: items.filter(li => li.classList.contains('hs-nav-pic')).map(li => box(li.querySelector('a'))),
			descs: items.filter(li => li.classList.contains('hs-nav-pic')).map(li => { const d = li.querySelector('.hs-nav-desc'); return { h: d.getBoundingClientRect().height, line: parseFloat(getComputedStyle(d).lineHeight) || 16, cut: d.scrollWidth > d.clientWidth }; }),
			view: document.documentElement.clientWidth,
		};
	});
	check(geo.panel.x >= 0 && geo.panel.r <= geo.view, `The panel stays on screen at ${width}px: ` + JSON.stringify(geo.panel));
	const left = geo.links[0].x;
	check(geo.links.length === 4 && geo.links.every(l => l.x === left) && geo.heads[0].x === left, `Links and their heading share the first column at ${width}px`);
	check(geo.heads[1].x > geo.links[0].r && geo.heads[1].y === geo.heads[0].y, `The tools heading starts the second column on the first row at ${width}px`);
	const [t1, t2, t3, t4] = geo.tiles;
	check(t1.y === t2.y && t3.y === t4.y && t1.x === t3.x && t2.x === t4.x && t2.x > t1.r && t3.y >= t1.b, `Tiles form a 2x2 grid in menu order at ${width}px: ` + JSON.stringify(geo.tiles));
	check(t1.x > geo.links[0].r && t1.y >= geo.heads[1].b - 1 && t4.b <= geo.panel.b, `Tiles sit beside the links, inside the panel at ${width}px`);
	check(geo.tiles.every(t => t.h >= 90 && t.w >= 200), `Tiles are large enough at ${width}px`);
	check(geo.tiles.every(t => Math.abs(t.h - t1.h) <= 1 && Math.abs(t.w - t1.w) <= 1), `All tiles are the same size at ${width}px`);
	check(geo.descs.every(d => d.h <= d.line * 1.5), `Tile descriptions stay on one line at ${width}px: ` + JSON.stringify(geo.descs));
	await page.waitForFunction(() => [...document.querySelectorAll('.sf-menu > li.hs-nav-pics .hs-nav-pic-art img')].every(img => img.complete && img.naturalWidth > 0));
	check(true, `Every tile picture loads once the panel opens at ${width}px`);
	await page.screenshot({ path: `${shots}/desktop-${width}.png`, clip: { x: Math.max(0, geo.panel.x - 20), y: 0, width: Math.min(geo.view - Math.max(0, geo.panel.x - 20), geo.panel.w + 40), height: geo.panel.b + 20 } });
}

// White, readable tile text on the picture; hover rings the tile in gold (seen in the screenshot) and enlarges it.
const first = tiles.first().locator('a');
check(await first.evaluate(a => getComputedStyle(a.querySelector('.hs-nav-text')).color) === 'rgb(255, 255, 255)', 'Tile text is white');
check(await first.evaluate(a => getComputedStyle(a.querySelector('.hs-nav-ico')).display) === 'none', 'Tiles hide the small icon');
const resting = await edges(tiles.nth(1).locator('a'));
check(!resting.every(gold), 'A tile at rest has no gold ring: ' + JSON.stringify(resting));
await first.hover();
await page.waitForTimeout(500);
const hovered = await edges(first);
check(hovered.every(gold), 'Hover draws a visible gold ring on every edge: ' + JSON.stringify(hovered));
check(await first.evaluate(a => getComputedStyle(a.querySelector('.hs-nav-pic-art img')).transform) !== 'none', 'Hover enlarges the picture');
check(await page.getByRole('link', { name: /^Тир-лист героев Места, сила героя, сборки$/ }).count() === 1, 'The tile link is named by its text, not the picture');
await page.screenshot({ path: `${shots}/desktop-hover.png`, clip: { x: 200, y: 0, width: 1040, height: 560 } });

// Focus on a tile (with the panel open, after a key press so it is keyboard focus) shows the same ring in pixels.
// Tab order into header dropdowns is a separate, pre-existing limitation of every dropdown and is not asserted here.
await page.mouse.move(5, 800);
await page.waitForTimeout(400);
await bg.hover();
await until(shown, 'panel opens again');
const second = tiles.nth(1).locator('a');
await page.keyboard.press('Shift');
await second.focus();
check(await second.evaluate(a => a === document.activeElement && a.matches(':focus-visible')), 'A tile takes keyboard focus while the panel is open');
await page.waitForTimeout(300);
const focused = await edges(second);
check(focused.every(gold), 'Keyboard focus draws the same gold ring: ' + JSON.stringify(focused));
await second.blur();

// Keyboard focus on the top item lays the dropdown out as the tile grid, not the theme's generic keyboard list.
// Wait until the theme has fully closed it (sfHover lingers after the pointer leaves), so only focus can open it.
await page.mouse.move(5, 800);
await until(() => bg.evaluate(li => !li.classList.contains('sfHover') && getComputedStyle(li.querySelector(':scope > ul.sub-menu')).display !== 'grid'), 'panel closes');
await page.keyboard.press('Shift');
await bg.locator(':scope > a').focus();
check(await bg.evaluate(li => li.matches(':has(:focus-visible)')), 'The top item takes keyboard focus');
check(await panel.evaluate(ul => getComputedStyle(ul).display) === 'grid', 'Keyboard focus on «Поля сражений» opens the tile grid layout');
await bg.locator(':scope > a').blur();

// Real Tab: from the item before it, through «Поля сражений» and every link of its panel, on to «Арена». Each link is
// focused while visible on screen; leaving the panel closes it. (Before the fix Tab jumped from the item straight to
// the next one: the panel closed for a moment while focus moved into it.)
await until(() => panel.evaluate(ul => getComputedStyle(ul).display !== 'grid'), 'panel closed again');
await page.keyboard.press('Shift');
await page.locator('.td-header-menu-wrap .sf-menu > li > a', { hasText: 'Лента сайта' }).focus();
const tabbed = [];
for (let i = 0; i < 10; i++) {
	await page.keyboard.press('Tab');
	await page.waitForTimeout(150);
	tabbed.push(await page.evaluate(() => {
		const a = document.activeElement, r = a.getBoundingClientRect();
		return { name: a.innerText.trim().split('\n')[0].toLowerCase(), sub: !!a.closest('.sf-menu .sub-menu'), seen: r.width > 0 && r.top >= 0 && r.bottom <= innerHeight && a.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true }) };
	}));
}
const names = tabbed.map(t => t.name).join(' | ');
check(tabbed[0].name === 'поля сражений' && !tabbed[0].sub, 'Tab reaches «Поля сражений»: ' + names);
check(tabbed.slice(1, 9).map(t => t.name).join('|') === 'гайды по героям|гайды по стратегиям|прочие статьи и гайды|видео|тир-лист героев|хрономальные карты|финальные столы|сезоны' && tabbed.slice(1, 9).every(t => t.sub), 'Tab goes through all eight dropdown links in order: ' + names);
check(tabbed.slice(0, 9).every(t => t.seen), 'Every link is visible on screen while it has focus: ' + JSON.stringify(tabbed));
check(tabbed[9].name === 'арена' && !tabbed[9].sub, 'After the last link Tab moves on to «Арена»: ' + names);
check(!(await shown()), 'Leaving the panel by keyboard closes it');
check(await page.evaluate(() => document.documentElement.classList.contains('hs-nav-kbd')), 'Tab turns on keyboard mode');
// A pointer press ends keyboard mode, so a link clicked and left focused does not hold its panel open.
await page.mouse.click(5, 800);
check(!(await page.evaluate(() => document.documentElement.classList.contains('hs-nav-kbd'))), 'A pointer press ends keyboard mode');

// Reduced motion: the picture stays still.
await page.emulateMedia({ reducedMotion: 'reduce' });
await page.mouse.move(5, 800);
await page.waitForTimeout(300);
await bg.hover();
await first.hover();
await page.waitForTimeout(300);
check(await first.evaluate(a => getComputedStyle(a.querySelector('.hs-nav-pic-art img')).transform) === 'none', 'With reduced motion the picture does not grow');
await page.emulateMedia({ reducedMotion: null });

// Tablet (768-1018px): the theme's plain dropdown, no pictures.
await page.setViewportSize({ width: 900, height: 900 });
await page.mouse.move(5, 800);
await page.waitForTimeout(400);
check(await panel.locator('.hs-nav-pic-art').first().evaluate(el => getComputedStyle(el).display) === 'none', 'Tablets show no tile pictures');
check(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth) <= 0, 'No horizontal scroll at 900px');

// Phone: the mobile sheet lists both headings and every link, without pictures.
await page.setViewportSize({ width: 390, height: 844 });
await page.reload();
await page.locator('#td-top-mobile-toggle, .td-mobile-display .td-icon-mobile').first().click();
await page.waitForTimeout(800);
const sheet = page.locator('#td-mobile-nav .td-mobile-main-menu');
const mobileBg = sheet.locator(':scope > li').filter({ has: page.locator(':scope > a', { hasText: 'Поля сражений' }) });
check(await mobileBg.count() === 1, 'The mobile sheet has «Поля сражений»');
check(await mobileBg.locator('.hs-nav-heading-label').allTextContents().then(t => t.join('|')) === 'Гайды и статьи|Статистика и инструменты', 'Both group headings in the mobile sheet');
check(await mobileBg.locator('.sub-menu a').count() === 8 && await mobileBg.locator('.hs-nav-pic-art').count() === 0, 'Eight links and no pictures in the mobile sheet');
check(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth) <= 0, 'No horizontal scroll at 390px');
await page.screenshot({ path: `${shots}/phone-sheet.png` });

check(report.errors.length === 0, 'No page errors: ' + report.errors.join(' | '));
writeFileSync('.artifacts/nav-menu/report.json', JSON.stringify(report, null, 2));
await browser.close();
console.log(`nav-menu browser: PASS (${report.checks.length} checks)`);
