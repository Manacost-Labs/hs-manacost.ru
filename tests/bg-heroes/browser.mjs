// Battlegrounds heroes tier list in a real browser: route, SEO tags, build and armor filters, search, table,
// details, the hero window, keyboard, white-margin crops, slices, widths, phone, dark theme and reduced motion.
import { aside } from '../../ops/performance/side-by-side.mjs';
import { columns, mixNames, unevenRows } from '../support/even-rows.mjs';
import { reaches } from '../support/interaction.mjs';
import { openWhole, recordShifts, seenShifts } from '../support/first-paint.mjs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { inflateSync } from 'node:zlib';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/bg-heroes/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const url = `${base}/battleground/heroes/`;
const shots = '.artifacts/bg-heroes/screenshots';
mkdirSync(shots, { recursive: true });
const report = { errors: [], checks: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
const overflow = page => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
const visibleCards = page => page.locator('[data-hs-bgh-group] .hs-bgh-card:not([hidden])');
// The page itself: theme and ads are not ours.
const OURS = '#hs-bg-heroes, .hs-cat-head';
// Hero names stay inside their tile, whole: no word runs into the next hero and no line is cut off.
const spilledNames = page => page.evaluate(() => [...document.querySelectorAll('[data-hs-bgh-group] .hs-bgh-card:not([hidden])')].filter(card => {
	const name = card.querySelector('.hs-bgh-card__name');
	const tile = card.getBoundingClientRect();
	const box = name.getBoundingClientRect();
	return name.scrollHeight > name.clientHeight + 1 || name.scrollWidth > name.clientWidth + 1 || box.left < tile.left - 1 || box.right > tile.right + 1;
}).map(card => card.getAttribute('data-hero')));

// Minimal PNG reader for Playwright screenshots (8-bit RGB or RGBA, not interlaced).
function decodePng(buffer) {
	let offset = 8;
	let width = 0;
	let height = 0;
	let channels = 4;
	const data = [];
	while (offset < buffer.length) {
		const length = buffer.readUInt32BE(offset);
		const type = buffer.toString('ascii', offset + 4, offset + 8);
		const chunk = buffer.subarray(offset + 8, offset + 8 + length);
		if (type === 'IHDR') {
			width = chunk.readUInt32BE(0);
			height = chunk.readUInt32BE(4);
			channels = chunk[9] === 6 ? 4 : 3;
		} else if (type === 'IDAT') {
			data.push(chunk);
		}
		offset += 12 + length;
	}
	const raw = inflateSync(Buffer.concat(data));
	const stride = width * channels;
	const pixels = Buffer.alloc(height * stride);
	for (let y = 0; y < height; y++) {
		const filter = raw[y * (stride + 1)];
		for (let x = 0; x < stride; x++) {
			const value = raw[y * (stride + 1) + 1 + x];
			const left = x >= channels ? pixels[y * stride + x - channels] : 0;
			const up = y > 0 ? pixels[(y - 1) * stride + x] : 0;
			const corner = y > 0 && x >= channels ? pixels[(y - 1) * stride + x - channels] : 0;
			let add = 0;
			if (filter === 1) add = left;
			else if (filter === 2) add = up;
			else if (filter === 3) add = (left + up) >> 1;
			else if (filter === 4) {
				const p = left + up - corner;
				const pa = Math.abs(p - left);
				const pb = Math.abs(p - up);
				const pc = Math.abs(p - corner);
				add = pa <= pb && pa <= pc ? left : (pb <= pc ? up : corner);
			}
			pixels[y * stride + x] = (value + add) & 255;
		}
	}
	return { width, height, channels, pixels };
}

// Share of near-white pixels in each column from the frame's left and right edges inwards (middle rows only,
// away from the rounded corners). A white HearthstoneJSON margin shows up as a bright stripe. The picture must
// have loaded: an empty frame would pass without testing anything. A margin stripe always touches the edge, so
// `depth` may stop short of text laid over the picture (the banner title starts 32 px in).
async function whiteEdges(locator, depth = 0) {
	await locator.scrollIntoViewIfNeeded();
	const loaded = await locator.locator('img').first().evaluate(image => image.decode().then(() => true, () => false).then(ok => ok && image.complete && image.naturalWidth > 0));
	assert.ok(loaded, 'The picture loads before it is measured');
	const shot = decodePng(await locator.screenshot({ animations: 'disabled' }));
	const inset = depth || Math.max(4, Math.round(shot.width * 0.06));
	const rows = [Math.round(shot.height * 0.25), Math.round(shot.height * 0.75)];
	const columns = [];
	for (let x = 1; x <= inset; x++) {
		columns.push(x, shot.width - 1 - x);
	}
	let worst = 0;
	for (const x of columns) {
		let white = 0;
		let total = 0;
		for (let y = rows[0]; y < rows[1]; y++) {
			const at = (y * shot.width + x) * shot.channels;
			if (Math.min(shot.pixels[at], shot.pixels[at + 1], shot.pixels[at + 2]) > 232) white++;
			total++;
		}
		worst = Math.max(worst, white / total);
	}
	return worst;
}

check(fixture.heroes > 100 && fixture.builds.ABERRATION > 10 && fixture.armored > 0, 'Fixture has a whole hero pool with builds and armor');
const browser = await launchFixtureBrowser({ headless: true, cardArt: true });

// Three parts with pages of their own. On a stand with processors to spare they run beside the main one.
// White margins: every portrait on the page, measured on screen.
const portraits = aside(async () => {
	const wall = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
	wall.on('pageerror', e => report.errors.push(e.message));
	await wall.goto(url);
	await wall.evaluate(() => document.fonts.ready);
	const striped = [];
	const frames = wall.locator('.hs-bgh-card__art');
	check(await frames.count() === fixture.heroes, 'Every hero has a tile portrait to measure');
	for (let index = 0; index < fixture.heroes; index++) {
		const share = await whiteEdges(frames.nth(index));
		if (share > 0.5) striped.push(`${await frames.nth(index).locator('xpath=ancestor::li[1]').getAttribute('data-hero')} ${share.toFixed(2)}`);
	}
	check(striped.length === 0, 'No white stripes on any tile portrait: ' + striped.join(', '));
	await wall.close();
});
const visitors = aside(async () => {
	// Phone: the filters keep their place, a tap opens the window, nothing moves.
	const phone = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
	await phone.addInitScript(recordShifts, OURS);
	const handset = await phone.newPage();
	handset.on('pageerror', e => report.errors.push(e.message));
	await openWhole(handset, url);
	await handset.waitForTimeout(1000);
	const shifts = await seenShifts(handset);
	check(shifts.sum < 0.02, `Nothing moves on a phone while the page loads: ${shifts.text}`);
	check((await spilledNames(handset)).length === 0, 'Names stay inside their tiles on a phone');
	await handset.locator('.hs-bgh-card__link').nth(2).tap();
	const phoneWindow = handset.locator('dialog.hs-bgh-window');
	await phoneWindow.waitFor({ state: 'visible' });
	check(await handset.locator('#hs-bgh-tip').isHidden(), 'A tap opens the window, not the hover details');
	const phoneBox = await phoneWindow.boundingBox();
	check(phoneBox.x >= 0 && phoneBox.x + phoneBox.width <= 390 && phoneBox.y >= 0 && phoneBox.y + phoneBox.height <= 844, 'The window fits a phone screen');
	await handset.screenshot({ path: `${shots}/window-phone.png`, animations: 'disabled' });
	await phoneWindow.locator('.hs-bgh-window__close').tap();
	await phoneWindow.waitFor({ state: 'hidden' });
	check(await handset.locator('.hs-bgh-card__link').nth(2).evaluate(link => link === document.activeElement) && await handset.locator('#hs-bgh-tip').isHidden(), 'On a phone no details cover the list after the window is closed');
	await phone.close();

	// Dark theme: the site switch repaints the page and the window with its own tokens.
	const dark = await browser.newContext({ viewport: { width: 1024, height: 900 } });
	await dark.addInitScript(() => { try { localStorage.setItem('hs-color-scheme', 'dark'); } catch (e) {} });
	const night = await dark.newPage();
	await night.goto(url);
	const themed = await night.evaluate(() => document.documentElement.getAttribute('data-hs-theme'));
	check(themed === 'dark', 'Dark theme is active on the heroes page');
	await night.waitForTimeout(350);
	check(await reaches(night, () => {
		const { color, backgroundColor } = getComputedStyle(document.querySelector('.hs-bgh-seg--view button[aria-pressed="true"]'));
		return color === 'rgb(255, 255, 255)' && backgroundColor === 'rgb(14, 74, 102)';
	}), 'The selected view is white on navy in the dark theme');
	await night.locator('.hs-bgh-card__link').first().click();
	await night.locator('dialog.hs-bgh-window').waitFor({ state: 'visible' });
	const surface = await night.locator('dialog.hs-bgh-window').evaluate(dialog => getComputedStyle(dialog).backgroundColor);
	check(!/rgb\(255, 255, 255\)/.test(surface), 'The window takes the dark surface: ' + surface);
	await night.screenshot({ path: `${shots}/window-dark.png`, animations: 'disabled' });
	await dark.close();

	// Reduced motion: everything is visible at once and nothing animates.
	const calm = await browser.newContext({ viewport: { width: 1024, height: 900 }, reducedMotion: 'reduce' });
	const quiet = await calm.newPage();
	await quiet.goto(url);
	check(await quiet.locator('.hs-bgh-card').first().evaluate(card => getComputedStyle(card).opacity === '1' && getComputedStyle(card).animationName === 'none'), 'Reduced motion shows heroes without animation');
	await calm.close();
});
// Safari's engine shows the focus given back after a click or a tap as a keyboard one.
const safaris = aside(async () => {
	const safari = await launchFixtureBrowser({ headless: true, engine: 'webkit', cardArt: true });
	for (const [name, options] of [['desktop', { viewport: { width: 1280, height: 900 } }], ['phone', { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true }]]) {
		const visitor = await safari.newContext(options);
		const view = await visitor.newPage();
		await view.goto(url);
		const press = async target => options.hasTouch ? target.tap() : target.click();
		const tile = view.locator('.hs-bgh-card').nth(2);
		await press(tile.locator('.hs-bgh-card__link'));
		await press(view.locator('.hs-bgh-window__close'));
		await view.waitForFunction(() => !document.querySelector('dialog[open]'));
		if (!options.hasTouch) await view.mouse.move(5, 5);
		check(await tile.locator('.hs-bgh-card__link').evaluate(link => link === document.activeElement) && await view.locator('#hs-bgh-tip').isHidden(), `No details stay over the list after a click in WebKit, ${name}`);
		if (!options.hasTouch) {
			await view.keyboard.press('ArrowRight');
			check(await view.locator('#hs-bgh-tip').isVisible(), 'The keyboard still opens the details in WebKit');
		}
		await visitor.close();
	}
	await safari.close();
});

const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
await context.addInitScript(recordShifts, OURS);
const page = await context.newPage();
await page.route('https://api.hs-manacost.ru/v1/renders/**', route => route.fulfill({
	contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="256" height="388"/>'
}));
page.on('pageerror', e => report.errors.push(e.message));

// Page, heading and SEO head printed by an IndexPilot-like plugin.
const response = await openWhole(page, url);
check(response.status() === 200, 'Page answers 200 (not the old attachment redirect)');
check(await page.locator('script[src*="/hs-bg-heroes/heroes.js"][defer]').count() === 1, 'The page script is deferred, so openWhole() shows what it moves');
check((await page.title()).startsWith('Тир-лист героев Полей сражений'), 'Page title');
const head = () => page.evaluate(() => ({
	marker: document.head.innerHTML.includes('<!-- IndexPilot fixture -->'),
	canonical: [...document.querySelectorAll('link[rel="canonical"]')].map(l => l.href),
	description: document.querySelector('meta[name="description"]')?.content || '',
	ogTitle: document.querySelector('meta[property="og:title"]')?.content || '',
	ogDescription: document.querySelector('meta[property="og:description"]')?.content || '',
	robots: document.querySelector('meta[name="robots"]')?.content || '',
	font: [...document.querySelectorAll('link[rel="preload"][as="font"]')].map(l => l.href).join(' '),
}));
const pageHead = await head();
check(pageHead.marker && pageHead.canonical.length === 1 && pageHead.canonical[0] === url, 'Canonical of the page');
check(pageHead.description.startsWith(`Тир-лист ${fixture.heroes} героев`) && pageHead.ogTitle.startsWith('Тир-лист героев') && pageHead.ogDescription.startsWith('Тир-лист'), 'Description and social tags describe the page');
check(!pageHead.robots.includes('noindex'), 'Default slice is indexable');
check(!pageHead.font.includes('/hs-bg-heroes/assets/belwe-subset.woff2'), 'The category heading needs no extra font');
check(await page.locator('h1').count() === 1 && (await page.locator('h1').textContent()).trim() === 'Тир-лист героев', 'One page heading');
check(!(await page.locator('body').getAttribute('class')).includes('error404'), 'No 404 body class');
check((await page.locator('.hs-cat-head__crumbs').textContent()).replace(/\s+/g, ' ').includes('Главная') && await page.locator('.hs-cat-head__crumbs [aria-current="page"]').textContent() === 'Герои', 'Breadcrumbs in the banner');
check((await page.locator('.hs-cat-head__stats').textContent()).includes(`${fixture.heroes} героев`), 'Banner counts the heroes');
check(await page.locator('.hs-cat-head__art').evaluate(image => image.complete && image.naturalWidth > 0 && image.currentSrc.includes('/heads/bg-heroes-')), 'Banner shows its own picture');
check(await page.locator('.hs-cat.td-container-wrap > .hs-cat-head--own').evaluate(el => !el.closest('.td-main-content-wrap') && el.offsetHeight === 224), 'The header sits above the content frame');
check(await page.locator('script[src*="category-archive.js"]').count() === 0, 'No archive listing script on a tier list');
const crumbs = page.locator('.hs-cat-head__crumbs a');
await crumbs.first().focus();
await page.keyboard.press('Tab');
check(await crumbs.nth(1).evaluate(link => link === document.activeElement && link.pathname === '/category/polya-srazhenij/'), 'Keyboard reaches the Battlegrounds category');
const banner = await page.locator('.hs-cat-head').boundingBox();
const bannerArt = await page.locator('.hs-cat-head__art').boundingBox();
check(Math.abs(bannerArt.x + bannerArt.width - banner.x - banner.width) <= 1 && Math.abs(bannerArt.width - Math.min(960, banner.width * 0.83)) <= 1, 'Banner art is aligned like the category header');
check(await page.locator('.hs-cat-head__art').evaluate(image => image.loading === 'eager' && image.dataset.noLazy === '1' && getComputedStyle(image).animationName === 'none'), 'Banner art loads at once and stays still');
check(await whiteEdges(page.locator('.hs-cat-head'), 24) < 0.05, 'No white stripes on the banner');
await page.evaluate(() => document.fonts.ready);

// Enhanced tools: every hero shown, tiers from S down.
check(await page.locator('[data-hs-bgh-tools]').isVisible(), 'Filters appear with the script');
check(await page.locator('.hs-bgh-tools').evaluate(bar => {
	const links = document.querySelector('.hs-bgh-switch');
	const [above, below] = [links, bar].map(part => part.getBoundingClientRect());
	const paint = part => getComputedStyle(part).backgroundColor;
	return paint(bar) === paint(links) && paint(bar) !== 'rgba(0, 0, 0, 0)' && Math.abs(above.bottom - below.top) < 1 && above.width === below.width;
}), 'The sample links and the filters are one panel');
check(await visibleCards(page).count() === fixture.heroes && (await page.locator('[data-hs-bgh-found]').textContent()).includes(String(fixture.heroes)), 'Every hero is shown and counted');
const tiers = await page.locator('[data-hs-bgh-tier]').evaluateAll(items => items.map(item => item.getAttribute('data-hs-bgh-tier')).join(''));
check(tiers === 'SABCDF'.split('').filter(tier => tiers.includes(tier)).join('') && tiers.startsWith('S'), 'Tiers run from S down: ' + tiers);
check(await page.locator('[data-hs-bgh-tier="S"] .hs-bgh-tier__label').evaluate(label => label.textContent.trim() === '' && label.querySelector('img').src.endsWith('/assets/tier-s.webp') && label.querySelector('img').complete && label.querySelector('img').naturalWidth === 80), 'Tier column shows only the tier letter');
check(!(await page.locator('#hs-bg-heroes').textContent()).toLowerCase().includes('hsreplay'), 'The page does not name the provider');
const avgs = await page.locator('[data-hs-bgh-tier="A"] .hs-bgh-card').evaluateAll(items => items.map(item => parseFloat(item.getAttribute('data-avg'))));
check(avgs.length > 1 && avgs.every((value, index) => index === 0 || value >= avgs[index - 1]), 'Best average place first inside a tier');
const art = page.locator('.hs-bgh-card__art img').first();
await page.waitForFunction(() => { const image = document.querySelector('.hs-bgh-card__art img'); return image && image.complete && image.naturalWidth > 0; }, null, { timeout: 20000 });
check(await art.evaluate(image => image.complete && image.naturalWidth > 0 && image.src.endsWith('.webp')) && (await page.locator('.hs-bgh-card__name').first().textContent()).length > 3, 'Portraits load with names');
check(await art.evaluate(image => /^matrix\(1\.25, 0, 0, 1\.25/.test(getComputedStyle(image).transform)), 'Portraits are cropped past their white margins');
check(await page.locator('.hs-bgh-card__armor').count() > fixture.heroes * 0.9 && await page.locator('.hs-bgh-card__armor').first().evaluate(shield => getComputedStyle(shield).backgroundImage.includes('/assets/armor.webp') && getComputedStyle(shield).clipPath === 'none'), 'Armor is the in-game shield on the portrait');
check(await page.evaluate(() => new Promise(resolve => { const image = new Image(); image.onload = () => resolve(image.naturalWidth === 100); image.onerror = () => resolve(false); image.src = getComputedStyle(document.querySelector('.hs-bgh-card__armor')).backgroundImage.slice(5, -2); })), 'The armor shield asset loads');
check(await page.locator('.hs-bgh-card').evaluateAll(cards => cards.every(card => getComputedStyle(card).opacity === '1' && getComputedStyle(card).animationName === 'none')), 'Every hero is visible at once, without waiting for a scroll');
check(await page.locator(':is(.hs-cat-head, .hs-bgh-tools, .hs-bgh-tiers) img').evaluateAll(images => images.length > 100 && images.every(image => image.dataset.noLazy === '1' || image.loading === 'lazy')), 'Every server-rendered image is immediate or natively lazy');
check(await page.locator('.hs-bgh-card__art img').evaluateAll(images => images.filter(image => image.loading === 'eager').length === 16 && images.slice(16).every(image => image.loading === 'lazy')), 'First rows load at once, the rest natively lazy');
const shifts = await seenShifts(page);
check(shifts.sum < 0.02, `Nothing on the page moves while it loads: ${shifts.text}`);
check((await spilledNames(page)).length === 0, 'Names stay inside their tiles at 1440px: ' + (await spilledNames(page)).join(', '));
await page.evaluate(() => window.scrollTo(0, 0));
await page.locator('.hs-cat-head').screenshot({ path: `${shots}/hero-1440.png` });
await page.screenshot({ path: `${shots}/page-1440.png` });

// Filters: build icons combine, armor narrows, search covers hero powers and key minions, state lives in the address.
await page.locator('[data-hs-bgh-tribe="ABERRATION"]').click();
check(await visibleCards(page).count() === fixture.builds.ABERRATION && await visibleCards(page).evaluateAll(cards => cards.every(card => (card.dataset.build || '').split(' ').includes('ABERRATION'))), 'Best build icon');
check(page.url().endsWith('#tribe=ABERRATION'), 'Filter state is in the address');
await page.waitForFunction(() => document.querySelector('.hs-bgh-icons')?.classList.contains('is-filtered'), null, { timeout: 3000 });
check(true, 'Other build icons fade back');
const second = Object.keys(fixture.builds).find(tribe => tribe !== 'ABERRATION');
await page.locator(`[data-hs-bgh-tribe="${second}"]`).click();
check(await visibleCards(page).count() === fixture.builds.ABERRATION + fixture.builds[second], 'Build icons combine');
await page.locator('[data-hs-bgh-tribe="ABERRATION"]').click();
await page.locator(`[data-hs-bgh-tribe="${second}"]`).click();
await page.locator('[data-hs-bgh-armor]').selectOption('high');
check(await visibleCards(page).count() === fixture.armored && await visibleCards(page).evaluateAll(cards => cards.every(card => Number(card.dataset.armor) >= 15)), 'Armor list');
check(await page.locator('.hs-bgh-reset').isVisible(), 'Reset appears with a filter');
await page.locator('.hs-bgh-reset').click();
check(await visibleCards(page).count() === fixture.heroes && await page.locator('.hs-bgh-reset').isHidden(), 'Reset restores the list');
const first = page.locator('.hs-bgh-card').first();
const firstId = await first.getAttribute('data-hero');
const powerWord = (await first.getAttribute('data-power-text')).split(/\s+/).find(word => word.length > 6).replace(/[^\p{L}]/gu, '');
await page.locator('[data-hs-bgh-search]').fill(powerWord.toUpperCase());
check(await visibleCards(page).evaluateAll((cards, id) => cards.some(card => card.dataset.hero === id), firstId), 'Search finds a hero by its hero power, ignoring case');
const minionName = JSON.parse(await first.getAttribute('data-keys'))[0].n;
await page.locator('[data-hs-bgh-search]').fill(minionName);
check(await visibleCards(page).evaluateAll((cards, id) => cards.some(card => card.dataset.hero === id), firstId), 'Search finds a hero by a key minion');
await page.locator('[data-hs-bgh-search]').fill('несуществующий герой');
check(await page.locator('[data-hs-bgh-none]').isVisible(), 'Nothing found says so');
await page.locator('[data-hs-bgh-none] [data-hs-bgh-reset]').click();
check(await visibleCards(page).count() === fixture.heroes && await page.locator('[data-hs-bgh-search]').evaluate(input => input === document.activeElement && input.value === ''), 'Reset from the empty state returns focus to search');
await page.locator('[data-hs-bgh-tribe="ABERRATION"]').click();
await page.reload();
check(await page.locator('[data-hs-bgh-tribe="ABERRATION"]').getAttribute('aria-pressed') === 'true' && await visibleCards(page).count() === fixture.builds.ABERRATION, 'State survives a reload');
await page.locator('[data-hs-bgh-tribe="ABERRATION"]').click();

// Details on hover and keyboard focus; arrows move between heroes.
const firstCard = page.locator('.hs-bgh-card').first();
await firstCard.scrollIntoViewIfNeeded();
await firstCard.locator('.hs-bgh-card__art').hover();
const tip = page.locator('#hs-bgh-tip');
await tip.waitFor({ state: 'visible' });
const tipText = await tip.textContent();
check(tipText.includes('Среднее место') && tipText.includes(`Место в рейтинге1 из ${fixture.heroes}`) && tipText.includes('Топ-4') && tipText.includes('Лучшая сборка') && await tip.locator('svg rect').count() === 8, 'Hover shows statistics, rank, build and places');
check(tipText.includes(await firstCard.getAttribute('data-power-name')), 'Hover shows the hero power');
const tipBox = await tip.boundingBox();
check(tipBox.x >= 0 && tipBox.x + tipBox.width <= 1440 && tipBox.y + tipBox.height <= 1000 + 1, 'Details fit the viewport: ' + JSON.stringify({ tip: tipBox, card: await firstCard.boundingBox() }));
const onTop = await page.evaluate(() => {
	// The details ignore the pointer; let hit testing see them for this check only.
	const details = document.getElementById('hs-bgh-tip');
	details.style.pointerEvents = 'auto';
	const box = details.getBoundingClientRect();
	const points = [[box.left + 20, box.bottom - 20], [box.right - 20, box.bottom - 20], [box.left + box.width / 2, box.top + box.height / 2]];
	const ok = points.every(([x, y]) => details.contains(document.elementFromPoint(x, y)));
	details.style.pointerEvents = '';
	return ok;
});
check(onTop, 'Details stay above the neighbouring heroes and tiers');
await page.mouse.move(5, 5);

// The site header sticks to the top; the details keep clear of it and of the hero they describe.
await page.setViewportSize({ width: 1440, height: 800 });
const sticky = await page.addStyleTag({ content: '.td-header-menu-wrap { position: fixed !important; top: 0 !important; height: 96px !important; transform: none !important; }' });
const placed = [];
for (const [index, y] of [[0, 120], [2, 240], [1, 340], [4, 340], [7, 400], [3, 420], [4, 520], [0, 600]]) {
	const card = page.locator('.hs-bgh-card').nth(index + 16);
	await card.evaluate((el, top) => window.scrollBy({ top: el.getBoundingClientRect().top - top, behavior: 'instant' }), y);
	await card.locator('.hs-bgh-card__art').hover();
	await card.locator('#hs-bgh-tip').waitFor({ state: 'visible' });
	placed.push(await card.evaluate(el => {
		const details = document.getElementById('hs-bgh-tip');
		// At rest: the details slide a few pixels while they open.
		details.getAnimations().forEach(animation => animation.finish());
		const box = details.getBoundingClientRect();
		const own = el.getBoundingClientRect();
		const column = document.getElementById('hs-bg-heroes').getBoundingClientRect();
		return {
			header: box.top >= document.querySelector('.td-header-menu-wrap').getBoundingClientRect().bottom,
			window: box.bottom <= innerHeight,
			column: box.left >= column.left - 1 && box.right <= column.right + 1,
			hero: box.right <= own.left || box.left >= own.right || box.bottom <= own.top || box.top >= own.bottom,
		};
	}));
}
check(placed.every(spot => spot.header && spot.window && spot.column && spot.hero), 'Details keep clear of the sticky header, the side banners and their own hero: ' + JSON.stringify(placed));
// The header may still be sliding in when the details open: they keep its whole place free.
const slidUnder = page.locator('.hs-bgh-card').nth(18);
await slidUnder.locator('.hs-bgh-card__art').hover();
await tip.waitFor({ state: 'visible' });
// One step: nothing moves between the scroll, the details taking their place and the measurement.
const sliding = await slidUnder.evaluate(el => {
	const details = document.getElementById('hs-bgh-tip');
	const header = document.querySelector('.td-header-menu-wrap');
	header.style.setProperty('translate', '0 -60px', 'important');
	header.style.setProperty('transition', 'none', 'important');
	window.scrollBy({ top: el.getBoundingClientRect().top - details.offsetHeight - 80, behavior: 'instant' });
	el.dispatchEvent(new MouseEvent('mouseover', { bubbles: true }));
	details.getAnimations().forEach(animation => animation.finish());
	const spot = { header: header.getBoundingClientRect().bottom, card: el.getBoundingClientRect().top, height: details.offsetHeight, top: details.getBoundingClientRect().top };
	header.style.removeProperty('translate');
	header.style.removeProperty('transition');
	return spot;
});
check(sliding.header === 36 && Math.abs(sliding.card - sliding.height - 80) < 2 && sliding.top >= 96, 'Details leave room for a header that is still sliding in: ' + JSON.stringify(sliding));
await page.mouse.move(5, 5);
// A low window: the details are shorter and still fit whole under the header.
await page.setViewportSize({ width: 1024, height: 450 });
await slidUnder.evaluate(el => window.scrollBy({ top: el.getBoundingClientRect().top - 200, behavior: 'instant' }));
await slidUnder.locator('.hs-bgh-card__art').hover();
await tip.waitFor({ state: 'visible' });
const low = await tip.evaluate(el => {
	el.getAnimations().forEach(animation => animation.finish());
	const box = el.getBoundingClientRect();
	return { top: box.top, bottom: box.bottom, facts: el.querySelectorAll('dd').length };
});
check(low.top >= 96 && low.bottom <= 450 && low.facts >= 5, 'Details fit a low window under the header: ' + JSON.stringify(low));
await sticky.evaluate(style => style.remove());
await page.mouse.move(5, 5);
await page.setViewportSize({ width: 320, height: 640 });
await firstCard.locator('.hs-bgh-card__art').hover();
await tip.waitFor({ state: 'visible' });
check(await tip.evaluate(el => {
	el.getAnimations().forEach(animation => animation.finish());
	const box = el.getBoundingClientRect();
	return box.left >= 0 && box.right <= innerWidth && box.top >= 0 && box.bottom <= innerHeight;
}), 'Details stay inside a 320 px window');
await page.mouse.move(5, 5);
await page.setViewportSize({ width: 1440, height: 1000 });

const links = page.locator('.hs-bgh-card__link');
await links.nth(0).focus();
await page.keyboard.press('ArrowRight');
await tip.waitFor({ state: 'visible' });
check(await links.nth(1).getAttribute('aria-describedby') === 'hs-bgh-tip', 'Focus shows the details and describes the button');
await page.keyboard.press('ArrowRight');
check(await links.nth(2).evaluate(link => link === document.activeElement), 'Arrow right moves to the next hero');
await page.keyboard.press('ArrowDown');
check(!(await links.nth(2).evaluate(link => link === document.activeElement)), 'Arrow down moves to the next row');
await page.keyboard.press('Home');
check(await links.nth(0).evaluate(link => link === document.activeElement), 'Home goes to the first hero');
await page.keyboard.press('Escape');
check(await tip.isHidden(), 'Escape hides the details');
await page.locator('.hs-bgh-card').nth(3).locator('.hs-bgh-card__art').hover();
await tip.waitFor({ state: 'visible' });
await page.waitForTimeout(250);
await page.screenshot({ path: `${shots}/details-1440.png`, animations: 'disabled' });
await page.mouse.move(5, 5);

// The hero window: portrait, numbers, hero power card, key minions; arrows walk the visible heroes.
const windowBox = page.locator('dialog.hs-bgh-window');
await firstCard.locator('.hs-bgh-card__link').click();
await windowBox.waitFor({ state: 'visible' });
const heroName = await firstCard.getAttribute('data-name');
check(await windowBox.locator('h2').textContent() === heroName && (await windowBox.locator('.hs-bgh-window__count').textContent()).trim() === `1 из ${fixture.heroes}`, 'A tile opens the hero window');
check(page.url().startsWith(url) && await page.locator('dialog.hs-lightbox[open]').count() === 0, 'The site lightbox stays closed');
const portrait = windowBox.locator('.hs-bgh-window__portrait');
await portrait.locator('img').evaluate(image => image.decode().catch(() => null));
check(await portrait.locator('img').evaluate(image => image.complete && image.naturalWidth === 512 && /^matrix\(1\.25, 0, 0, 1\.25/.test(getComputedStyle(image).transform)), 'The window shows the large portrait, cropped');
const powerId = await firstCard.getAttribute('data-power');
const powerCard = windowBox.locator('.hs-bgh-power__card');
await powerCard.evaluate(image => image.decode().catch(() => null));
check(await powerCard.evaluate((image, id) => (image.src.endsWith(`/bgs/latest/ruRU/256x/${id}.png`) || image.src.includes(`/renders/${id}/normal_256.webp?v=`)) && image.naturalWidth > 0, powerId) && (await windowBox.locator('.hs-bgh-power__text').textContent()).includes(await firstCard.getAttribute('data-power-name')), 'The window shows the hero power card and its text');
check(await windowBox.locator('.hs-bgh-minion').count() === 3 && (await windowBox.locator('.hs-bgh-plan').textContent()).includes('Лучшая сборка'), 'The window shows the best build and three key minions');
check(await windowBox.locator('.hs-bgh-build__icon').first().evaluate(icon => getComputedStyle(icon).borderRadius === '50%' && icon.naturalWidth > 0), 'The best build icon is the round in-game type icon');
check(await whiteEdges(portrait) < 0.5, 'No white stripes on the window portrait');
const minionStripes = [];
for (let index = 0; index < 3; index++) {
	const share = await whiteEdges(windowBox.locator('.hs-bgh-minion__art').nth(index));
	if (share > 0.5) minionStripes.push(index);
}
check(minionStripes.length === 0, 'No white stripes on key minion art');
const windowRect = await windowBox.boundingBox();
check(windowRect.x >= 0 && windowRect.x + windowRect.width <= 1440 && windowRect.y >= 0 && windowRect.y + windowRect.height <= 1000, 'The window fits the screen');
await page.screenshot({ path: `${shots}/window-1440.png`, animations: 'disabled' });
const secondName = await page.locator('.hs-bgh-card').nth(1).getAttribute('data-name');
await page.keyboard.press('ArrowRight');
check(await windowBox.locator('h2').textContent() === secondName && (await windowBox.locator('.hs-bgh-window__count').textContent()).trim() === `2 из ${fixture.heroes}`, 'Arrow right shows the next hero');
await windowBox.locator('.hs-bgh-window__nav--previous').click();
check(await windowBox.locator('h2').textContent() === heroName, 'The previous button goes back');
await page.keyboard.press('Escape');
await windowBox.waitFor({ state: 'hidden' });
check(await firstCard.locator('.hs-bgh-card__link').evaluate(link => link === document.activeElement), 'Escape closes the window and focus returns to the hero');
// The window walks only through heroes the filters show; the heroes with the widest white margins
// (24 px of 256) open without stripes too.
for (const id of ['TB_BaconShop_HERO_45', 'TB_BaconShop_HERO_12', 'TB_BaconShop_HERO_28']) {
	const card = page.locator(`.hs-bgh-card[data-hero="${id}"]`);
	if (await card.count() === 0) continue;
	const tileShare = await whiteEdges(card.locator('.hs-bgh-card__art'));
	await card.locator('.hs-bgh-card__link').click();
	await windowBox.waitFor({ state: 'visible' });
	const frame = windowBox.locator('.hs-bgh-window__portrait');
	// The enlarged portrait stays inside its rounded frame: nothing of it (or its margins) spills around.
	const spill = await frame.evaluate(node => { const box = node.getBoundingClientRect(); const image = node.querySelector('img').getBoundingClientRect(); const crop = node.querySelector('.hs-bgh-window__crop'); return getComputedStyle(crop).overflow === 'hidden' && image.width > box.width; });
	check(tileShare < 0.5 && await whiteEdges(frame) < 0.5 && spill, `No white stripes for ${id}, whose art has the widest margins`);
	await windowBox.locator('.hs-bgh-window__close').click();
	await windowBox.waitFor({ state: 'hidden' });
}
await page.locator('[data-hs-bgh-tribe="ABERRATION"]').click();
await visibleCards(page).first().locator('.hs-bgh-card__link').click();
check((await windowBox.locator('.hs-bgh-window__count').textContent()).trim() === `1 из ${fixture.builds.ABERRATION}`, 'The window walks only through the heroes the filters show');
await page.mouse.click(4, 500);
await windowBox.waitFor({ state: 'hidden' });
check(true, 'A click outside closes the window');
await page.locator('[data-hs-bgh-tribe="ABERRATION"]').click();
// After walking far through the heroes, Esc hands focus to the hero last shown, scrolled into view.
await page.evaluate(() => window.scrollTo(0, 0));
await page.locator('.hs-bgh-card__link').first().click();
await windowBox.waitFor({ state: 'visible' });
for (let step = 0; step < 59; step++) await page.keyboard.press('ArrowRight');
const farHero = await page.locator('.hs-bgh-card').nth(59).getAttribute('data-hero');
// Off the list: another hero under the pointer would take the details.
await page.mouse.move(5, 5);
await page.keyboard.press('Escape');
await windowBox.waitFor({ state: 'hidden' });
await page.waitForTimeout(100);
check(await reaches(page, id => { const active = document.activeElement; const card = active?.closest('.hs-bgh-card'); if (!card || card.dataset.hero !== id) return false; const box = active.getBoundingClientRect(); return box.top >= 0 && box.bottom <= innerHeight; }, farHero), 'Focus returns to the hero last shown, in view');
const returned = await tip.evaluate(el => {
	el.getAnimations().forEach(animation => animation.finish());
	const box = el.getBoundingClientRect();
	const own = el.parentNode.getBoundingClientRect();
	return {
		hero: el.parentNode.getAttribute('data-hero'),
		shown: el.checkVisibility() && box.top >= 0 && box.bottom <= innerHeight,
		away: Math.max(own.left - box.right, box.left - own.right, 0) + Math.max(own.top - box.bottom, box.top - own.bottom, 0),
	};
});
check(returned.hero === farHero && returned.shown && returned.away <= 11, 'Its details return with the focus, next to the hero: ' + JSON.stringify(returned));

// Closing the window with the mouse gives the focus back without leaving details over the list.
const clicked = page.locator('.hs-bgh-card').nth(16);
await clicked.evaluate(card => card.scrollIntoView({ block: 'center', behavior: 'instant' }));
await clicked.locator('.hs-bgh-card__link').click();
await windowBox.locator('.hs-bgh-window__close').click();
await windowBox.waitFor({ state: 'hidden' });
await page.mouse.move(5, 5);
check(await clicked.locator('.hs-bgh-card__link').evaluate(link => link === document.activeElement) && await tip.isHidden(), 'No details stay over the list after the window is closed with the mouse');
await page.keyboard.press('Shift');
check(await tip.isHidden(), 'A key press after that does not bring the details back');
// The hero still has the focus: its details follow the pointer all the same.
await clicked.locator('.hs-bgh-card__art').hover();
await tip.waitFor({ state: 'visible' });
await page.mouse.move(5, 5);
await page.keyboard.press('Shift');
check(await tip.isHidden(), 'Details of the hero clicked last close when the pointer leaves it');
// The clicked hero keeps the focus; the details of the hero above it open over it.
const above = page.locator('.hs-bgh-card').nth(await page.locator('.hs-bgh-card').evaluateAll(cards => {
	const from = cards[16].getBoundingClientRect();
	return cards.findLastIndex(card => Math.abs(card.getBoundingClientRect().left - from.left) < 2 && card.getBoundingClientRect().top < from.top);
}));
await above.evaluate(card => window.scrollBy({ top: card.getBoundingClientRect().top - 150, behavior: 'instant' }));
await above.locator('.hs-bgh-card__art').hover();
await tip.waitFor({ state: 'visible' });
const liesUnderDetails = () => clicked.locator('.hs-bgh-card__art').evaluate(art => {
	const details = document.getElementById('hs-bgh-tip');
	const box = art.getBoundingClientRect();
	details.style.pointerEvents = 'auto';
	const covered = details.contains(document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2));
	details.style.pointerEvents = '';
	return covered;
});
check(await liesUnderDetails(), 'The hero clicked last does not show through the details of another hero');
await page.mouse.move(5, 5);
// The other way round: the pointer rests on the clicked hero and the keyboard moves on.
await clicked.evaluate(card => card.scrollIntoView({ block: 'center', behavior: 'instant' }));
await clicked.locator('.hs-bgh-card__link').click();
await page.locator('dialog.hs-bgh-window[open]').waitFor();
await page.keyboard.press('Escape');
// Chrome tells the tile about the resting pointer a moment after the window has closed.
await page.waitForFunction(card => !document.querySelector('dialog[open]') && card.matches(':hover'), await clicked.elementHandle());
await page.keyboard.press('ArrowDown');
await page.locator('.hs-bgh-card:focus-within #hs-bgh-tip').waitFor({ state: 'visible' });
check(await clicked.evaluate(card => card.matches(':hover') && !card.matches(':focus-within')) && await liesUnderDetails(), 'The hero under a resting pointer does not show through the details of the focused one');
await page.mouse.move(5, 5);
// Keys used inside the window do not count once a click closes it.
await clicked.locator('.hs-bgh-card__link').click();
await page.locator('dialog.hs-bgh-window[open]').waitFor();
await page.keyboard.press('ArrowRight');
await page.locator('.hs-bgh-window__close').click();
await page.waitForFunction(() => !document.querySelector('dialog[open]'));
await page.mouse.move(5, 5);
check(await tip.isHidden(), 'No details stay after keys in the window and a click on its cross');
await page.mouse.move(5, 5);

// Table built on demand, sorted by any column, rows open the hero window.
check(await page.locator('table').count() === 0, 'No table before it is asked for');
await page.locator('[data-hs-bgh-view="table"]').click();
const table = page.locator('[data-hs-bgh-group] table');
await table.waitFor();
check(await table.locator('tbody tr').count() === fixture.heroes && await page.locator('[data-hs-bgh-tiers]').isHidden(), 'Table replaces the tier list');
check(await table.locator('thead th[aria-sort="ascending"]').textContent() === 'Ср. место', 'Sorted by average place');
await table.locator('[data-hs-bgh-sort="top4"]').click();
const top4 = await table.locator('tbody tr td[data-sort-top4]').evaluateAll(cells => cells.map(cell => Number(cell.dataset.sortTop4)));
check(top4.every((value, index) => index === 0 || value <= top4[index - 1]) && await table.locator('thead th[aria-sort="descending"]').textContent() === 'Топ-4', 'Sort by top-4, best first');
await table.locator('[data-hs-bgh-sort="top4"]').click();
check(await table.locator('thead th[aria-sort="ascending"]').textContent() === 'Топ-4', 'A second click reverses the order');
// From the sorted table, the window walks the rows in their on-screen order.
const rowNames = await table.locator('tbody tr').evaluateAll(rows => rows.slice(0, 2).map(row => row.querySelector('.hs-bgh-table__name').textContent));
await table.locator('tbody tr').first().locator('.hs-bgh-table__open').click();
await windowBox.waitFor({ state: 'visible' });
check(await windowBox.locator('h2').textContent() === rowNames[0] && (await windowBox.locator('.hs-bgh-window__count').textContent()).trim() === `1 из ${fixture.heroes}`, 'A sorted table opens its first row as hero 1');
await page.keyboard.press('ArrowRight');
check(await windowBox.locator('h2').textContent() === rowNames[1], 'Arrows follow the sorted table rows');
await page.keyboard.press('Escape');
await windowBox.waitFor({ state: 'hidden' });
check(await page.evaluate(() => document.activeElement?.classList.contains('hs-bgh-table__open')), 'Closing returns focus to the table row');
await page.locator('[data-hs-bgh-armor]').selectOption('high');
check(await table.locator('tbody tr:not([hidden])').count() === fixture.armored, 'Filters apply to the table');
await page.locator('[data-hs-bgh-armor]').selectOption('');
check(await table.locator('tbody tr').first().locator('.hs-bgh-table__art img').evaluate(image => image.src.startsWith('https://art.hearthstonejson.com/v1/256x/') && /^matrix\(1\.25/.test(getComputedStyle(image).transform)), 'Table rows show cropped portraits');
await table.locator('tbody tr').first().locator('.hs-bgh-table__open').click();
await windowBox.waitFor({ state: 'visible' });
check(page.url().startsWith(url) && (await windowBox.locator('h2').textContent()).length > 1, 'A table row opens the hero window');
await page.keyboard.press('Escape');
await windowBox.waitFor({ state: 'hidden' });
await page.screenshot({ path: `${shots}/table-1440.png` });
for (const width of [320, 390, 768, 1024]) {
	await page.setViewportSize({ width, height: 900 });
	check(await overflow(page) <= 0, `Table view has no page scroll at ${width}px`);
}
await page.setViewportSize({ width: 1440, height: 1000 });
await page.locator('[data-hs-bgh-view="tiers"]').click();

// Widths: no horizontal page scroll, whole names, touch-size controls, the window fits.
await page.evaluate(() => window.scrollTo(0, 0));
for (const width of [320, 390, 640, 767, 768, 900, 1024, 1440]) {
	await page.setViewportSize({ width, height: 900 });
	await page.waitForTimeout(150);
	check(await overflow(page) <= 0, `No horizontal scroll at ${width}px`);
	const spilled = await spilledNames(page);
	check(spilled.length === 0, `Names stay inside their tiles at ${width}px: ${spilled.join(', ')}`);
	const title = await page.locator('.hs-cat-head__title').evaluate(el => getComputedStyle(el).fontSize);
	check(title === (width < 768 ? '22px' : '34px'), 'Category title size at ' + width);
	const art = await page.locator('.hs-cat-head__art').evaluate(el => [el.offsetWidth, el.parentElement.offsetWidth, el.parentElement.offsetHeight]);
	check(Math.abs(art[0] - (width < 768 ? 650 : width < 1024 ? art[1] : Math.min(960, art[1] * 0.83))) <= 1, 'Responsive category art at ' + width);
	check(width < 360 || art[2] === (width < 768 ? 176 : 224), 'One height of the head at ' + width + ': ' + art[2]);
	await page.screenshot({ path: `${shots}/page-${width}.png` });
	await page.locator('.hs-bgh-card__link').first().click();
	await windowBox.waitFor({ state: 'visible' });
	const box = await windowBox.boundingBox();
	// The content never scrolls sideways (the arrows sit outside the window on wide screens by design).
	const inside = await windowBox.locator('.hs-bgh-window__body').evaluate(body => body.scrollWidth <= body.clientWidth + 1);
	check(box.x >= 0 && box.x + box.width <= width && inside, `The hero window fits ${width}px`);
	check(await windowBox.locator('.hs-bgh-window__nav--next').evaluate((button, w) => { const r = button.getBoundingClientRect(); return r.left >= 0 && r.right <= w; }, width), `Window arrows stay on screen at ${width}px`);
	await page.screenshot({ path: `${shots}/window-${width}.png`, animations: 'disabled' });
	await page.keyboard.press('Escape');
	await windowBox.waitFor({ state: 'hidden' });
}
await page.setViewportSize({ width: 390, height: 900 });
const controls = await page.locator('[data-hs-bgh-tools] :is(button, select, input)').evaluateAll(items => items.filter(item => !item.hidden).map(item => item.getBoundingClientRect().height));
check(controls.every(height => height >= 36), 'Filter controls are large enough to tap');
await page.locator('[data-hs-bgh-tier="S"]').first().screenshot({ path: `${shots}/tier-390.png` });
// Phones: the tier letter is a strip above its tiles, three to a row from 360 px, and a row stays level whatever the names.
for (const [width, count] of [[320, 2], [360, 3], [390, 3], [430, 3]]) {
	await page.setViewportSize({ width, height: 900 });
	check(await columns(page, '.hs-bgh-cards') === count, `${count} tiles to a row at ${width}px`);
	const strip = await page.locator('.hs-bgh-tier').evaluateAll(tiers => tiers.filter(tier => tier.offsetParent).every(tier => {
		const box = tier.getBoundingClientRect();
		const label = tier.querySelector('.hs-bgh-tier__label').getBoundingClientRect();
		const letter = tier.querySelector('.hs-bgh-tier__letter').getBoundingClientRect();
		return label.width > box.width - 4 && label.height < 60 && letter.top >= label.top && letter.bottom <= label.bottom && label.bottom <= tier.querySelector('.hs-bgh-cards').getBoundingClientRect().top + 1;
	}));
	check(strip, `The tier letter stands above its tiles at ${width}px`);
}
await mixNames(page, '.hs-bgh-card__name');
for (const width of [320, 390, 768, 1440]) {
	await page.setViewportSize({ width, height: 900 });
	const rows = await unevenRows(page, '.hs-bgh-card', { art: '.hs-bgh-card__art', name: '.hs-bgh-card__name', numbers: '.hs-bgh-card__stats' });
	check(rows.compared > 20 && rows.uneven.length === 0, `Rows are level at ${width}px (${rows.compared} compared): ${rows.uneven.slice(0, 3).join('; ')}`);
}
await page.setViewportSize({ width: 1440, height: 1000 });

// Other slices: swapped in place (no page load; the head follows), noindex, canonical on the default slice; Back
// returns; without the script they are plain links; a missing slice says so.
check(await page.locator('.hs-swap[data-hs-swap="bg-heroes"]').count() === 1 && await page.locator('script[src*="/hs-soft-nav/soft-nav.js"][defer]').count() === 1, 'The page marks its changing part for the switch helper');
await page.waitForFunction(() => document.querySelector('.hs-bgh-switch .hs-swap-bar'));
await page.evaluate(() => { window.__softMarker = 'kept'; });
const { sum: shiftBeforeSlice } = await seenShifts(page);
const sliceLoads = [];
page.on('request', request => { if (request.resourceType() === 'document') sliceLoads.push(request.url()); });
await page.locator('.hs-bgh-switch').getByRole('link', { name: 'Топ-20%' }).click();
await page.waitForURL(/\?mmr=top20/);
await page.waitForFunction(() => document.querySelector('.hs-bgh-switch [aria-current="true"]')?.textContent.includes('Топ-20%'));
check(await page.evaluate(() => window.__softMarker) === 'kept' && sliceLoads.length === 0, 'The slice switch changes the page in place');
check(await page.locator('.hs-bgh-switch [aria-current="true"]').allTextContents().then(items => items.join('|')) === 'Топ-20%|7 дней', 'Chosen slice is marked');
check(await reaches(page, () => {
	const bar = document.querySelector('.hs-bgh-switch .hs-swap-bar');
	const item = [...document.querySelectorAll('.hs-bgh-switch [aria-current="true"]')].find(node => node.closest('ul') === bar?.parentElement);
	if (!bar || !item) return false;
	const a = bar.getBoundingClientRect();
	const b = item.getBoundingClientRect();
	return Math.abs(a.left - b.left) < 1.5 && Math.abs(a.width - b.width) < 1.5;
}), 'The bar sits under the chosen slice');
const sliceShift = (await seenShifts(page)).sum - shiftBeforeSlice;
check(await visibleCards(page).count() > 0 && sliceShift < 0.01, `Heroes of the slice, with no layout shift: ${sliceShift}`);
const sliceHead = await head();
check(sliceHead.robots.includes('noindex') && sliceHead.robots.includes('follow') && sliceHead.canonical.join() === url, 'Other slices are noindex with the canonical on the default one');
await page.goBack();
await page.waitForURL(url);
await page.waitForFunction(() => document.querySelector('.hs-bgh-switch [aria-current="true"]')?.textContent.includes('Топ-50%'));
check(await page.evaluate(() => window.__softMarker) === 'kept' && sliceLoads.length === 0 && !(await head()).robots.includes('noindex'), 'Back restores the default slice in place, indexable again');
const plain = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 1440, height: 1000 } });
const plainPage = await plain.newPage();
await plainPage.goto(url);
await Promise.all([plainPage.waitForURL(/\?mmr=top20/), plainPage.locator('.hs-bgh-switch').getByRole('link', { name: 'Топ-20%' }).click()]);
check(await plainPage.locator('.hs-bgh-switch [aria-current="true"]').count() === 2, 'Without the script the slice is a plain link');
await plain.close();
const missing = await page.goto(`${url}?mmr=all&period=patch`);
check(missing.status() === 200 && (await page.locator('.hs-bgh-empty').first().textContent()).includes('Для этой выборки статистики пока нет') && await page.locator('.hs-bgh-card').count() === 0, 'Missing slice says so');
check(await page.locator('.hs-bgh-switch .is-active').count() === 2, 'The switch remains available on an empty slice');
const related = page.locator('.hs-links');
assert.deepEqual(await related.locator('a').evaluateAll(links => links.map(link => link.pathname).sort()), [
	'/battleground/games/',
	'/battleground/strategies/',
	'/battleground/timewarp/',
	'/battleground/video/',
	'/category/polya-srazhenij/gajdy-geroi-polej-srazhenij/',
]);
await related.getByRole('link', { name: 'Тир-лист стратегий' }).click();
await page.waitForURL(base + '/battleground/strategies/');
await page.locator('#hs-bg-strategies .item:visible').first().waitFor();
check(await page.locator('#hs-bg-strategies .item:visible').count() > 0, 'Strategies open even when the heroes slice has no data');

// Routing edges.
const redirect = await context.request.get(`${base}/battleground/heroes?mmr=top20`, { maxRedirects: 0 });
check(redirect.status() === 301 && redirect.headers().location.endsWith('/battleground/heroes/?mmr=top20'), 'Path without the slash redirects with its slice');
check((await page.goto(`${base}/battleground/heroes/extra/`)).status() === 404, 'Deeper paths are not the page');
const injected = await page.goto(`${base}/?hs_bg_heroes=1`);
check(injected.status() === 200 && await page.locator('#hs-bg-heroes').count() === 0, 'Query parameters cannot open the page on other URLs');
const feed = await page.goto(`${base}/battleground/games/`);
check(feed.status() === 200 && await page.locator('#hs-bg-heroes').count() === 0, 'Games feed is untouched');
const timewarp = await page.goto(`${base}/battleground/timewarp/`);
check(timewarp.status() === 200 && await page.locator('#hs-bg-heroes').count() === 0 && await page.locator('#hs-bg-timewarp').count() === 1, 'The timewarp page is untouched');
const sitemap = await context.request.get(`${base}/sitemap-heroes.xml`);
check(sitemap.status() === 200 && (await sitemap.text()).includes('<loc>') && (sitemap.headers()['x-robots-tag'] || '').includes('noindex'), 'The page has its own sitemap');

await portraits();
await visitors();
await browser.close();
await safaris();

check(report.errors.length === 0, 'No page errors: ' + report.errors.join('; '));
writeFileSync('.artifacts/bg-heroes/report.json', JSON.stringify(report, null, 2));
console.log(`bg-heroes browser: ${report.checks.length} checks passed`);
