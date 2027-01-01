// Card library on a phone, in the dark theme, with reduced motion, without scripts and in WebKit.
import { openWhole, recordShifts, seenShifts } from '../support/first-paint.mjs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { stubArt } from './support.mjs';
import { addPinnedMenu, base, browser, check, finish, fixture, pick, report, shots, warpCard, warpPath } from './suite.mjs';

// Phone.
const phone = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 });
await stubArt(phone, base);
const handset = await phone.newPage();
handset.on('pageerror', e => report.errors.push(e.message));
await handset.addInitScript(recordShifts, '#hs-card-library');
await handset.goto(`${base}/library/`);
await handset.waitForLoadState('load');
check(await handset.locator('.hscl-card__name').first().evaluate(el => el.getBoundingClientRect().bottom <= innerHeight), 'First card caption fits on the phone');
await handset.locator('.hscl-filter-toggle').tap();
await pick(handset, 'class', 'mage').tap();
await handset.waitForURL(/class=mage/);
await handset.locator('.hscl-filter-toggle').tap();
check(await handset.locator('.hscl-clear').first().isVisible() && await handset.locator('.hscl-filter-toggle').textContent() === 'Фильтры (1)', 'Selected filter stays visible');
// The pinned row opens the filters, which stand above the list: the reader is taken to them.
await handset.goto(`${base}/library/`);
// The row is pinned within the list, which is short here.
await handset.evaluate(() => { document.querySelector('.hscl-results').style.minHeight = '4000px'; scrollTo(0, 1500); });
check((await handset.locator('.hscl-filter-toggle').boundingBox()).y >= 0, 'The closed filter row stays pinned in the middle of the list');
await handset.locator('.hscl-filter-toggle[aria-expanded="false"]').tap();
const opened = await handset.locator('.hscl-filter-toggle[aria-expanded="true"]').boundingBox();
check(opened.y >= 0 && opened.y < 120 && await handset.locator('.hscl-filter-toggle ~ .hscl-field select').first().isVisible(), `Filters opened from the middle of the list are on the screen: ${opened.y}`);
await openWhole(handset, `${base}/library/`);
check(await handset.locator('script[src*="/hs-card-library/library.js"][defer]').count() === 1, 'The page script is deferred, so openWhole() shows what it moves');
const columns = await handset.locator('.hscl-grid').evaluate(grid => getComputedStyle(grid).gridTemplateColumns.split(' ').length);
check(columns === 2, 'Phones show two readable cards in a row: ' + columns);
const shifts = await seenShifts(handset);
check(shifts.sum < 0.05, `Nothing moves while the list loads: ${shifts.text}`);
const target = await handset.locator('.hscl-modes a').first().boundingBox();
check(target.height >= 24, 'Mode links are large enough to tap');
await handset.screenshot({ path: `${shots}/standard-phone.png`, animations: 'disabled' });
await handset.goto(`${base}${fixture.card.path}`);
await handset.screenshot({ path: `${shots}/card-phone.png`, fullPage: true, animations: 'disabled' });
await handset.goto(`${base}/library/battlegrounds/minions/`);
check(await handset.locator('.hscl-kinds a').evaluateAll(links => links.every(a => { const r = a.getBoundingClientRect(); return r.left >= 0 && r.right <= window.innerWidth; })), 'Every kind tab is visible on a phone');
await handset.screenshot({ path: `${shots}/battlegrounds-phone.png`, animations: 'disabled' });
await handset.setViewportSize({ width: 360, height: 780 });
await handset.locator('[data-minion]').first().evaluate(link => {
	const data = JSON.parse(link.dataset.minion);
	data.golden.url = link.querySelector('img').src;
	link.dataset.minion = JSON.stringify(data);
});
await handset.locator('[data-minion]').first().tap();
const mobilePanel = handset.locator('#hscl-compare');
await mobilePanel.waitFor();
check(await mobilePanel.evaluate(el => {
	const r = el.getBoundingClientRect();
	return r.left >= 0 && r.top >= 0 && r.right <= innerWidth && Math.abs(r.bottom - innerHeight) < 1;
}), 'Comparison docks to the bottom of the phone');
const closeSheet = mobilePanel.getByRole('button', { name: 'Закрыть сравнение' });
check(await closeSheet.evaluate(button => button === document.activeElement), 'Pinned sheet focuses close');
const phoneFan = await mobilePanel.locator('.hscl-compare__fan').boundingBox();
await handset.touchscreen.tap(phoneFan.x + phoneFan.width * .88, phoneFan.y + phoneFan.height / 2);
check(await mobilePanel.locator('.hscl-compare__gold').getAttribute('aria-pressed') === 'true', 'Tap raises golden card');
await closeSheet.tap();
check(!await mobilePanel.count() && await handset.locator('[data-minion]').first().evaluate(el => el === document.activeElement), 'Close restores minion focus');
await handset.keyboard.press('Space');
await closeSheet.waitFor();
await handset.keyboard.press('Escape');
check(!await mobilePanel.count(), 'Escape dismisses the sheet');
await handset.locator('[data-minion]').first().tap();
await handset.touchscreen.tap(2, 2);
check(!await mobilePanel.count(), 'Outside tap closes comparison');
await handset.setViewportSize({ width: 390, height: 844 });
await handset.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
await addPinnedMenu(handset);
await handset.locator('[data-minion]').first().evaluate(el => el.scrollIntoView({ block: 'center' }));
await handset.locator('[data-minion]').first().tap();
await mobilePanel.waitFor();
check(await mobilePanel.evaluate(el => {
	const box = el.getBoundingClientRect();
	const table = el.querySelector('table').getBoundingClientRect();
	return box.left >= 0 && box.right <= innerWidth && box.bottom <= innerHeight && box.top >= 104 &&
		table.left >= 0 && table.right <= innerWidth && el.scrollWidth <= el.clientWidth;
}), 'At 390 the comparison and its stats fit the viewport');
await closeSheet.tap();
await handset.goto(base + warpPath);
await handset.locator('.hscl-card__link img').first().tap();
await handset.waitForURL(base + warpCard);
check(!await mobilePanel.count(), 'Timewarped image opens the card on the first tap');
await handset.goto(base + '/library/battlegrounds/minions/?sort=impact');
const impactPaths = await handset.locator('#hscl-results [data-minion]').evaluateAll(links => links.map(a => a.pathname));
await handset.locator('#hscl-results [data-minion]').nth(1).tap();
await mobilePanel.locator('a').tap();
await handset.waitForURL(base + impactPaths[1]);
await handset.waitForFunction(paths => history.state?.hsclOrder?.order.cards.join() === paths.join(), impactPaths);
for (const [rel, expected] of [['prev', impactPaths[0]], ['next', impactPaths[2]]]) {
	await handset.waitForFunction(([rel, expected]) => document.querySelector('.hscl-neighbours a[rel="' + rel + '"]')?.pathname === expected, [rel, expected]);
}
await handset.setViewportSize({ width: 390, height: 844 });
await phone.close();

// Dark theme: the site switch repaints the library with translucent fills.
const dark = await browser.newContext({ viewport: { width: 1024, height: 900 } });
await stubArt(dark, base);
await dark.addInitScript(() => { try { localStorage.setItem('hs-color-scheme', 'dark'); } catch (e) {} });
const night = await dark.newPage();
await night.goto(`${base}/library/`);
const themed = await night.evaluate(() => document.documentElement.getAttribute('data-hs-theme'));
report.darkTheme = themed;
if (themed === 'dark') {
	check(await night.locator('.hscl-modes [aria-current]').evaluate(a => getComputedStyle(a).backgroundColor === 'rgb(14, 74, 102)' && getComputedStyle(a).color === 'rgb(255, 255, 255)'), 'Dark mode keeps the selected label white');
	const fills = await night.evaluate(() => [...document.querySelectorAll('#hs-card-library select, #hs-card-library input, #hs-card-library .hscl-card, #hs-card-library .hscl-filters')].map(el => getComputedStyle(el).backgroundColor));
	check(fills.every(fill => !/^rgb\(255, 255, 255\)$/.test(fill)), 'No white fills in the dark theme: ' + [...new Set(fills)].join(' '));
	check(await night.locator('#hs-card-library [data-hs-light-style], #hs-card-library [style*="--hs-dark-surface"]').count() === 0, 'The dark theme script repaints nothing inside the library');
	check(await night.locator('.hscl-button').evaluate(el => getComputedStyle(el).backgroundColor) === 'rgb(214, 160, 58)', 'The button stays flat gold in the dark theme');
	const text = await night.locator('.hscl-card__name').first().evaluate(el => getComputedStyle(el).color);
	check(!/^rgb\((?:[0-5]?\d), (?:[0-5]?\d), (?:[0-9]?\d)\)$/.test(text), 'Card names are light in the dark theme: ' + text);
	await night.screenshot({ path: `${shots}/standard-dark.png`, animations: 'disabled' });
	await night.goto(`${base}${fixture.card.path}`);
	await night.screenshot({ path: `${shots}/card-dark.png`, animations: 'disabled' });
}
await dark.close();

// Reduced motion: the same swaps without animation.
const calm = await browser.newContext({ viewport: { width: 1280, height: 900 }, reducedMotion: 'reduce' });
await stubArt(calm, base);
const still = await calm.newPage();
still.on('pageerror', e => report.errors.push(e.message));
await still.goto(`${base}/library/`);
check(await still.locator('.hscl-modes .hscl-tabbar').evaluate(el => getComputedStyle(el).transitionDuration === '0s'), 'Reduced motion: the tab bar does not slide');
await still.evaluate(() => { window.hsclMarker = 1; window.hsclFaded = 0; new MutationObserver(m => { for (const r of m) if (r.target.classList?.contains('hscl-enter')) window.hsclFaded++; }).observe(document.body, { attributes: true, subtree: true, attributeFilter: ['class'] }); });
await pick(still, 'class', 'mage').click();
await still.waitForURL(/class=mage/);
await still.waitForTimeout(300);
check(await still.evaluate(() => window.hsclMarker === 1 && window.hsclFaded === 0 && !document.querySelector('.hscl-fade, .hscl-enter')), 'Reduced motion: filters apply without fading');
await calm.close();

// Without the script: the button submits the GET form and links are plain links.
const plain = await browser.newContext({ viewport: { width: 1280, height: 900 }, javaScriptEnabled: false });
await stubArt(plain, base);
const bare = await plain.newPage();
await bare.goto(`${base}/library/`);
check(await bare.locator('.hscl-filters .hscl-button').isVisible(), 'Without the script the button is shown');
await bare.locator('select[name="type"]').selectOption({ index: 1 });
await bare.waitForTimeout(300);
check(bare.url() === `${base}/library/`, 'Without the script a select waits for the button');
await Promise.all([bare.waitForURL(/type=/), bare.locator('.hscl-filters .hscl-button').click()]);
check(await bare.locator('select[name="type"]').inputValue() !== '' && await bare.locator('.hscl-card').count() > 0, 'Without the script the form filters on the server: ' + bare.url());
await Promise.all([bare.waitForURL(/class=mage/), pick(bare, 'class', 'mage').click()]);
check(/type=/.test(bare.url()) && await bare.locator('.hscl-icons--class a[aria-current] img').getAttribute('alt') === 'Маг', 'Without the script a crest is a link that keeps the other filters: ' + bare.url());
await Promise.all([bare.waitForURL(`${base}/library/wild/`), bare.locator('.hscl-modes a', { hasText: 'Вольный' }).click()]);
check((await bare.locator('h1').textContent()).includes('Вольного'), 'Without the script the tabs are links');
await plain.close();
await browser.close();

// WebKit can report decoded images even when the horizontal scroller paints a blank tile.
const safari = await launchFixtureBrowser({ headless: true, engine: 'webkit' });
try {
	const mobile = await safari.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 1 });
	await stubArt(mobile, base);
	const view = await mobile.newPage();
	await view.goto(base + '/library/battlegrounds/minions/');
	const owner = view.locator('[data-minion]').first();
	await owner.evaluate(link => {
		const url = 'https://api.hs-manacost.ru/v1/renders/fixture/';
		link.dataset.minion = JSON.stringify({
			normal: { url: url + 'normal_512.webp' }, golden: { url: url + 'golden_512.webp' },
			tokens: [{ url: url + 'token_512.webp', name: 'Жетон' }]
		});
	});
	await owner.tap();
	const sheet = view.locator('#hscl-compare');
	await sheet.waitFor();
	check(await sheet.getAttribute('popover') === null, 'WebKit 390 uses a fixed sheet outside the popover layer');
	check(await sheet.evaluate(el => getComputedStyle(el).animationName === 'none'), 'WebKit 390 opens without fading the image container');
	await sheet.evaluate(el => Promise.all([...el.querySelectorAll('img')].map(img => img.decode())));
	for (const raised of [false, true]) {
		const golden = sheet.locator('.hscl-compare__gold');
		if (raised) await golden.tap();
		check(await golden.getAttribute('aria-pressed') === String(raised), 'WebKit 390 golden selection, raised=' + raised);
		await sheet.evaluate(el => Promise.all(el.getAnimations({ subtree: true }).map(animation => animation.finished)));
		const shot = await view.screenshot({ path: shots + '/webkit-390-' + (raised ? 'gold' : 'normal') + '.png' });
		const visible = await sheet.evaluate(async (el, png) => {
			const image = new Image();
			image.src = 'data:image/png;base64,' + png;
			await image.decode();
			const canvas = document.createElement('canvas');
			canvas.width = innerWidth;
			canvas.height = innerHeight;
			const ctx = canvas.getContext('2d');
			ctx.drawImage(image, 0, 0, innerWidth, innerHeight);
			return ['.hscl-compare__fan > img', '.hscl-compare__gold img', '.hscl-compare__art > img'].every(selector => {
				const card = el.querySelector(selector);
				const r = card.getBoundingClientRect();
				const x = r.left + r.width / 2, y = r.top + r.height / 2;
				// Sample the inner half of each fixture, excluding the focus ring and transparent margins.
				let painted = 0;
				for (let i = -2; i <= 2; i++) {
					for (let j = -2; j <= 2; j++) {
						const [red, green, blue] = ctx.getImageData(x + i * r.width / 8, y + j * r.height / 8, 1, 1).data;
						if (Math.abs(red - 120) <= 5 && Math.abs(green - 96) <= 5 && Math.abs(blue - 60) <= 5) painted++;
					}
				}
				return card.naturalWidth > 0 && r.left >= 0 && r.right <= innerWidth && r.top >= 0 && r.bottom <= innerHeight &&
					document.elementFromPoint(x, y) === (card.closest('button') || card) && painted === 25;
			});
		}, shot.toString('base64'));
		check(visible, 'WebKit 390 paints normal, golden and token without overlap, raised=' + raised);
	}
} finally {
	await safari.close();
}

await finish();
