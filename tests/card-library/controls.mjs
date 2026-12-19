// Library interactions with the real article tooltip and lightbox.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';
import { stubArt } from './support.mjs';

const port = readFileSync('.artifacts/integration/runtime.env', 'utf8').match(/^WP_TEST_PORT=(\d+)$/m)[1];
const base = 'http://127.0.0.1:' + port;
const browser = await launchFixtureBrowser();
const errors = [];
const open = async (hasTouch, width) => {
	const context = await browser.newContext({ hasTouch, isMobile: hasTouch, viewport: { width, height: 900 } });
	await stubArt(context, base);
	const page = await context.newPage();
	page.setDefaultTimeout(6000);
	page.on('pageerror', error => errors.push(error.message));
	return page;
};
const popup = '.hs-tooltip-box[data-hs-tooltip="1"].is-visible';
const settled = page => page.waitForFunction(() => !document.documentElement.hasAttribute('data-hscl-busy'));
const desktop = await open(false, 1440);
await desktop.goto(base + '/library/wild/?class=mage&sort=name');
assert.deepEqual(await desktop.locator('.hscl-modes a').evaluateAll(links => links.map(link => {
	const icon = getComputedStyle(link, '::before');
	return [link.dataset.hsMode, icon.backgroundImage.split('/').pop().split('"')[0].split('?')[0], icon.backgroundPositionX];
})), [['standard', 'modes.webp', '0%'], ['wild', 'modes.webp', '50%'], ['bg', 'modes.webp', '100%']]);
assert.equal(await desktop.evaluate(() => performance.getEntriesByType('resource').filter(entry =>
	new URL(entry.name).pathname.endsWith('/hs-soft-nav/modes.webp') && entry.decodedBodySize > 0
).length), 1, 'Mode artwork loads once for all choices');
assert(await desktop.locator('.hscl-modes a').evaluateAll(links => links.every(link =>
	getComputedStyle(link).display === 'grid' && getComputedStyle(link, '::after').content !== 'none'
)), 'The desktop description has its own row beside the sprite');
// Cached HTML has the original ARIA selection but no sprite attributes.
assert.ok(await desktop.locator('.hscl-modes').evaluate(nav => {
	const cached = nav.cloneNode(true);
	cached.removeAttribute('data-hs-modes');
	cached.querySelectorAll('[data-hs-mode]').forEach(link => link.removeAttribute('data-hs-mode'));
	nav.after(cached);
	const selected = getComputedStyle(cached.querySelector('a[aria-current]')).backgroundColor;
	const other = getComputedStyle(cached.querySelector('a:not([aria-current])')).backgroundColor;
	cached.remove();
	return selected !== other;
}), 'Earlier page markup still distinguishes the selected format');
await desktop.emulateMedia({ forcedColors: 'active' });
assert.deepEqual(await desktop.locator('.hscl-modes a').evaluateAll(links =>
	links.map(link => getComputedStyle(link).textDecorationLine.includes('underline'))
), [false, true, false], 'Selection remains visible without panel colours or shadows');
await desktop.emulateMedia({ forcedColors: 'none' });
await desktop.evaluate(() => { window.samePage = true; });
await desktop.locator('.hscl-modes a').first().press('ArrowRight');
assert.equal(await desktop.locator('.hscl-modes a:focus').textContent(), 'Вольный');
await desktop.locator('input[name="q"]').fill('zzzzzzz');
await desktop.waitForURL(/q=zzzzzzz/);
await desktop.locator('input[name="q"]').press('Escape');
await settled(desktop);
assert.equal(new URL(desktop.url()).searchParams.has('q'), false);
await desktop.getByRole('link', { name: 'Убрать: Маг', exact: true }).click();
await settled(desktop);
assert.equal(desktop.url(), base + '/library/wild/?sort=name');
assert.ok(await desktop.evaluate(() => window.samePage && !!window.hsSoftNav));
const slider = desktop.getByRole('slider', { name: 'Карт в ряду' });
const columnCount = page => page.locator('.hscl-grid').first().evaluate(grid => getComputedStyle(grid).gridTemplateColumns.split(' ').length);
const resize = async (width, cap) => {
	await desktop.setViewportSize({ width, height: 900 });
	await desktop.waitForFunction(cap => document.querySelector('.hscl-density input').max === String(cap), cap);
};
await slider.press('ArrowLeft');
await desktop.reload();
assert.equal(await columnCount(desktop), 5);
await resize(768, 4);
assert.equal(await slider.inputValue(), '4');
assert.equal(await columnCount(desktop), 4);
await resize(1151, 6);
assert.equal(await slider.inputValue(), '5', 'Resize keeps the saved choice');
for (const [width, cap] of [[1150, 5], [1024, 5], [1023, 4], [768, 4], [1440, 6]]) {
	await resize(width, cap);
	await slider.press('Home');
	for (let n = 3; n <= cap; n++) {
		if (n > 3) await slider.press('ArrowRight');
		assert.equal(await columnCount(desktop), n, 'Every slider step changes the grid at ' + width);
	}
}
await slider.press('ArrowLeft');
assert.equal(await desktop.locator('.hscl-modes .hscl-tabbar').evaluate(el => getComputedStyle(el).transitionProperty), 'transform');
const links = desktop.locator('.hscl-card__link');
const order = await links.evaluateAll(items => items.map(item => item.href));
const art = desktop.locator('.hscl-card img').nth(6);
await art.hover();
await desktop.waitForFunction(img => getComputedStyle(img).filter.includes('drop-shadow'), await art.elementHandle());
assert.equal(await desktop.locator('.hscl-card.hs-card-tooltip, ' + popup).count(), 0);
await desktop.mouse.move(1, 1);
await desktop.keyboard.press('Tab');
await links.nth(6).focus();
assert.equal(await desktop.locator('.hscl-card.hs-card-tooltip, ' + popup).count(), 0);
await links.nth(6).click();
await desktop.waitForURL(order[6]);
assert.equal(await desktop.locator('.hscl-neighbours [rel="prev"]').getAttribute('href'), order[5]);
assert.equal(await desktop.locator('.hscl-neighbours [rel="next"]').getAttribute('href'), order[7]);
await desktop.locator('.hscl-neighbours [rel="next"]').click();
await desktop.waitForURL(order[7]);
assert.equal(await desktop.locator('.hscl-neighbours [rel="prev"]').getAttribute('href'), order[6]);
await desktop.goto(base + '/library/wild/?sort=name&page=2');
const nextPage = await links.first().getAttribute('href');
await links.first().click();
await desktop.waitForURL(nextPage);
const prev = desktop.locator('.hscl-neighbours [rel="prev"]');
await prev.waitFor({ state: 'visible' });
assert.equal(await prev.getAttribute('href'), order.at(-1), 'Previous crosses a pagination boundary in the same order');
const fixture = JSON.parse(readFileSync('.artifacts/card-library/fixture.json', 'utf8'));
await desktop.goto(base + fixture.card.path);
const checkDetail = async () => {
	const image = desktop.locator('.hscl-detail__card img');
	assert.equal(await image.getAttribute('tabindex'), null);
	await image.hover();
	assert.equal(await desktop.locator('.hscl-detail__card.hs-card-tooltip').count(), 0);
	assert.equal(await desktop.locator(popup).count(), 0);
};
await checkDetail();
await desktop.locator('.hscl-tiles .hs-alg-tile').first().hover();
await desktop.waitForSelector(popup);
assert.equal(await desktop.locator(popup).evaluate(box => getComputedStyle(box).transitionDuration), '0s');
assert.ok(!(await desktop.locator(popup + ' img').getAttribute('src')).includes('hs_tooltip_img='));
await desktop.goto(base + '/library/?view=table');
await desktop.locator('.hscl-table--cards tbody tr td').first().hover();
await desktop.waitForSelector(popup);
assert.equal(await desktop.locator(popup + ' img').getAttribute('src'), await desktop.locator('tr[data-hscl-art]').first().getAttribute('data-hscl-art'));
await desktop.evaluate(() => scrollTo(0, 1300));
await desktop.waitForTimeout(150);
assert.ok(Math.abs((await desktop.locator('.hscl-filters').boundingBox()).y) <= 1, 'Search remains visible above the table');
await desktop.goto(base + '/library/battlegrounds/minions/');
await desktop.locator('.hscl-kinds a').first().press('ArrowRight');
assert.equal(await desktop.locator('.hscl-kinds a:focus').textContent(), 'Хрономальные существа');
assert.ok(await desktop.locator('.hscl-icons img').evaluateAll(imgs => imgs.length > 10 && imgs.every(img => img.naturalWidth && new URL(img.src).origin === location.origin)));
await desktop.locator('.hscl-icons--tribe a[title="Звери"]').click();
await settled(desktop);
assert.match(desktop.url(), /tribe=beast/);
await desktop.locator('.hscl-clear').click();
await settled(desktop);
assert.equal(desktop.url(), base + '/library/battlegrounds/minions/');
await desktop.locator('.hscl-card__link').nth(1).click();
await desktop.waitForURL(/minions\/.+-\d+\/$/);
await checkDetail();
await desktop.context().close();

const phone = await open(true, 390);
await phone.goto(base + '/library/');
for (const [width, count] of [[767, 3], [359, 2], [390, 2], [520, 2], [521, 3]]) {
	await phone.setViewportSize({ width, height: 900 });
	assert.ok(await phone.locator('.hscl-density').isHidden());
	await phone.waitForFunction(count => getComputedStyle(document.querySelector('.hscl-grid')).gridTemplateColumns.split(' ').length === count, count);
}
const firstCard = phone.locator('.hscl-card__link').first();
const firstCardHref = await firstCard.getAttribute('href');
await firstCard.locator('img').tap();
await phone.waitForURL(firstCardHref);
assert.equal(await phone.locator('dialog.hs-lightbox[open]').count(), 0);
await phone.locator('.hscl-detail__card .hscl-card__zoom').tap();
await phone.waitForSelector('dialog.hs-lightbox[open]');
assert.equal(await phone.locator(popup).count(), 0);
await phone.goto(base + '/library/battlegrounds/');
await phone.locator('.hscl-overview a[href$="/minions/"]').tap();
await phone.waitForURL(base + '/library/battlegrounds/minions/');
await settled(phone);
assert.equal(await phone.locator(popup).count(), 0, 'One tap opens the category without a preview');
const minion = phone.locator('.hscl-card__link').first();
const path = await minion.getAttribute('href');
await minion.tap();
const details = phone.locator('#hscl-compare a');
await details.waitFor();
assert.equal(await details.getAttribute('href'), path, 'Comparison links to the same minion');
await details.tap();
await phone.waitForURL(path);
assert.equal(await phone.locator(popup).count(), 0, 'Comparison title opens the card without a second tooltip');
await phone.context().close();
await browser.close();
assert.deepEqual(errors, []);
console.log('card-library controls passed');
