// Header menu «Поля сражений» in a real browser with the Newspaper theme: picture tiles beside the article links on
// desktop, keyboard access, the plain list on tablets and the mobile sheet, no overflow.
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
const response = await page.goto(`${base}/`);
check(response.status() === 200, 'Home page answers 200');

const bg = page.locator('.td-header-menu-wrap .sf-menu > li.hs-nav-tiles');
const panel = bg.locator(':scope > ul.sub-menu');
check(await bg.count() === 1, 'The «Поля сражений» item carries hs-nav-tiles');
const tiles = panel.locator(':scope > li.hs-nav-tile');
check(await tiles.count() === 4, 'Four tiles');
const firstTileHtml = await tiles.first().evaluate(li => li.outerHTML.slice(0, 700));
check(await panel.locator('.hs-nav-tile-art img[loading="lazy"]').count() === 4, 'Each tile has a lazy picture: ' + firstTileHtml);
// Newspaper hides closed dropdowns with display: none; its small fallback theme moves them off screen, hidden.
const shown = () => panel.evaluate(ul => { const c = getComputedStyle(ul); return c.display === 'grid' && c.visibility === 'visible'; });
check(!(await shown()), 'The dropdown is closed until pointed at');

// Desktop: hover opens a centred grid; links and their heading in column 1, tools heading across, tiles 2x2.
for (const width of [1440, 1100]) {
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
			links: items.filter(li => !li.classList.contains('hs-nav-heading') && !li.classList.contains('hs-nav-tile')).map(box),
			tiles: items.filter(li => li.classList.contains('hs-nav-tile')).map(li => box(li.querySelector('a'))),
			view: document.documentElement.clientWidth,
		};
	});
	check(geo.panel.x >= 0 && geo.panel.r <= geo.view, `The panel stays on screen at ${width}px: ` + JSON.stringify(geo.panel));
	const left = geo.links[0].x;
	check(geo.links.length === 4 && geo.links.every(l => l.x === left) && geo.heads[0].x === left, `Links and their heading share the first column at ${width}px`);
	check(geo.heads[1].x > geo.links[0].r && geo.heads[1].y === geo.heads[0].y, `The tools heading starts the second column on the first row at ${width}px`);
	const [t1, t2, t3, t4] = geo.tiles;
	check(t1.y === t2.y && t3.y === t4.y && t1.x === t3.x && t2.x === t4.x && t2.x > t1.r && t3.y >= t1.b, `Tiles form a 2x2 grid at ${width}px: ` + JSON.stringify(geo.tiles));
	check(t1.x > geo.links[0].r && t1.y >= geo.heads[1].b - 1 && t4.b <= geo.panel.b, `Tiles sit beside the links, inside the panel at ${width}px`);
	check(geo.tiles.every(t => t.h >= 90 && t.w >= 200), `Tiles are large enough at ${width}px`);
	await page.waitForFunction(() => [...document.querySelectorAll('.hs-nav-tile-art img')].every(img => img.complete && img.naturalWidth > 0));
	check(true, `Every tile picture loads once the panel opens at ${width}px`);
	await page.screenshot({ path: `${shots}/desktop-${width}.png`, clip: { x: Math.max(0, geo.panel.x - 20), y: 0, width: Math.min(geo.view - Math.max(0, geo.panel.x - 20), geo.panel.w + 40), height: geo.panel.b + 20 } });
}

// White, readable tile text on the picture; hover rings the tile in gold and enlarges the picture.
const first = tiles.first().locator('a');
check(await first.evaluate(a => getComputedStyle(a.querySelector('.hs-nav-text')).color) === 'rgb(255, 255, 255)', 'Tile text is white');
check(await first.evaluate(a => getComputedStyle(a.querySelector('.hs-nav-ico')).display) === 'none', 'Tiles hide the small icon');
await first.hover();
await until(async () => (await first.evaluate(a => getComputedStyle(a).boxShadow)).includes('240, 181, 72'), 'tile hover ring');
check(await first.evaluate(a => getComputedStyle(a.querySelector('.hs-nav-tile-art img')).transform) !== 'none', 'Hover enlarges the picture');
check(await page.getByRole('link', { name: /^Тир-лист героев Места, сила героя, сборки$/ }).count() === 1, 'The tile link is named by its text, not the picture');
await page.screenshot({ path: `${shots}/desktop-hover.png`, clip: { x: 200, y: 0, width: 1040, height: 560 } });

// Focus on a tile (programmatic, with the panel open) shows the same gold ring as hover. Tab order into header
// dropdowns is a separate, pre-existing limitation of every dropdown and is not asserted here.
await page.mouse.move(5, 800);
await page.waitForTimeout(400);
await bg.hover();
await until(shown, 'panel opens again');
await page.keyboard.press('Shift');
await tiles.nth(1).locator('a').focus();
check(await tiles.nth(1).locator('a').evaluate(a => a === document.activeElement), 'A tile takes focus while the panel is open');
await until(async () => (await tiles.nth(1).locator('a').evaluate(a => getComputedStyle(a).boxShadow)).includes('240, 181, 72'), 'tile focus ring');
check(true, 'Focus shows the gold ring');

// Reduced motion: the picture stays still.
await page.emulateMedia({ reducedMotion: 'reduce' });
await page.mouse.move(5, 800);
await page.waitForTimeout(300);
await bg.hover();
await first.hover();
await page.waitForTimeout(300);
check(await first.evaluate(a => getComputedStyle(a.querySelector('.hs-nav-tile-art img')).transform) === 'none', 'With reduced motion the picture does not grow');
await page.emulateMedia({ reducedMotion: null });

// Tablet (768-1018px): the theme's plain dropdown, no pictures.
await page.setViewportSize({ width: 900, height: 900 });
await page.mouse.move(5, 800);
await page.waitForTimeout(400);
check(await panel.locator('.hs-nav-tile-art').first().evaluate(el => getComputedStyle(el).display) === 'none', 'Tablets show no tile pictures');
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
check(await mobileBg.locator('.sub-menu a').count() === 8 && await mobileBg.locator('.hs-nav-tile-art').count() === 0, 'Eight links and no pictures in the mobile sheet');
check(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth) <= 0, 'No horizontal scroll at 390px');
await page.screenshot({ path: `${shots}/phone-sheet.png` });

check(report.errors.length === 0, 'No page errors: ' + report.errors.join(' | '));
writeFileSync('.artifacts/nav-menu/report.json', JSON.stringify(report, null, 2));
await browser.close();
console.log(`nav-menu browser: PASS (${report.checks.length} checks)`);
