// Battlegrounds timewarp tier list in a real browser: route, SEO tags, icon filters, table, details, keyboard,
// lightbox galleries, animations, slices and widths.
import { aside } from '../../ops/performance/side-by-side.mjs';
import { columns, mixNames, unevenRows } from '../support/even-rows.mjs';
import { reaches } from '../support/interaction.mjs';
import { openWhole, recordShifts, seenShifts } from '../support/first-paint.mjs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/bg-timewarp/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const url = `${base}/battleground/timewarp/`;
const shots = '.artifacts/bg-timewarp/screenshots';
mkdirSync(shots, { recursive: true });
const report = { errors: [], checks: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
const overflow = page => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
const visibleCards = page => page.locator('[data-hs-bgt-group]:not([hidden]) .hs-bgt-card:not([hidden])');
// The page itself: theme and ads are not ours.
const OURS = '#hs-bg-timewarp, .hs-cat-head';
// Card names stay inside their tile, whole: no word runs into the next card and no line is cut off.
const spilledNames = page => page.evaluate(() => [...document.querySelectorAll('[data-hs-bgt-group]:not([hidden]) .hs-bgt-card:not([hidden])')].filter(card => {
	const name = card.querySelector('.hs-bgt-card__name');
	const tile = card.getBoundingClientRect();
	const box = name.getBoundingClientRect();
	return name.scrollHeight > name.clientHeight + 1 || name.scrollWidth > name.clientWidth + 1 || box.left < tile.left - 1 || box.right > tile.right + 1;
}).map(card => card.getAttribute('data-card')));
const lightboxSource = page => page.evaluate(() => document.querySelector('dialog[open] .hs-lightbox__image')?.getAttribute('src') || '');
const closeLightbox = async page => {
	await page.keyboard.press('Escape');
	await page.waitForFunction(() => !document.querySelector('dialog[open]'));
};

check(fixture.cards > 150 && fixture.minor > 60 && fixture.major > 60, 'Fixture has both timewarps');
const browser = await launchFixtureBrowser({ headless: true, cardArt: true });

// Two parts with pages of their own. On a stand with processors to spare they run beside the main one.
const visitors = aside(async () => {
	// Phone: the filters keep their place before the script, so the first screen does not jump.
	const phone = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
	await phone.addInitScript(recordShifts, OURS);
	const handset = await phone.newPage();
	await openWhole(handset, url);
	await handset.waitForTimeout(1000);
	const shifts = await seenShifts(handset);
	check(shifts.sum < 0.02, `Nothing moves on a phone while the page loads: ${shifts.text}`);
	check((await spilledNames(handset)).length === 0, 'Names stay inside their cards on a phone');
	const tapped = handset.locator('[data-hs-bgt-group="minor"] .hs-bgt-card').first();
	await tapped.locator('.hs-bgt-card__link').tap();
	await handset.locator('dialog[open] .hs-lightbox__close').tap();
	await handset.waitForFunction(() => !document.querySelector('dialog[open]'));
	check(await tapped.locator('.hs-bgt-card__link').evaluate(link => link === document.activeElement) && await handset.locator('#hs-bgt-tip').isHidden(), 'On a phone no details cover the list after the lightbox is closed');
	await phone.close();

	// Reduced motion: everything is visible at once and nothing animates.
	const calm = await browser.newContext({ viewport: { width: 1024, height: 900 }, reducedMotion: 'reduce' });
	const quiet = await calm.newPage();
	await quiet.goto(url);
	check(await quiet.locator('.hs-bgt-card').first().evaluate(card => getComputedStyle(card).opacity === '1' && getComputedStyle(card).animationName === 'none'), 'Reduced motion shows cards without animation');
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
		const tile = view.locator('[data-hs-bgt-group="minor"] .hs-bgt-card').nth(2);
		await press(tile.locator('.hs-bgt-card__link'));
		await press(view.locator('dialog[open] .hs-lightbox__close'));
		await view.waitForFunction(() => !document.querySelector('dialog[open]'));
		if (!options.hasTouch) await view.mouse.move(5, 5);
		check(await tile.locator('.hs-bgt-card__link').evaluate(link => link === document.activeElement) && await view.locator('#hs-bgt-tip').isHidden(), `No details stay over the list after a click in WebKit, ${name}`);
		if (!options.hasTouch) {
			await view.keyboard.press('ArrowRight');
			check(await view.locator('#hs-bgt-tip').isVisible(), 'The keyboard still opens the details in WebKit');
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
const requestedArts = [];
page.on('request', req => {
	if (req.url().includes('art.hearthstonejson.com')) requestedArts.push(req.url());
});
const response = await openWhole(page, url);
check(response.status() === 200, 'Page answers 200');
check(await page.locator('script[src*="/hs-bg-timewarp/timewarp.js"][defer]').count() === 1, 'The page script is deferred, so openWhole() shows what it moves');
check((await page.title()).startsWith('Хрономальные карты на Полях сражений'), 'Page title');
const head = () => page.evaluate(() => ({
	marker: document.head.innerHTML.includes('<!-- IndexPilot fixture -->'),
	canonical: [...document.querySelectorAll('link[rel="canonical"]')].map(l => l.href),
	description: document.querySelector('meta[name="description"]')?.content || '',
	ogTitle: document.querySelector('meta[property="og:title"]')?.content || '',
	ogDescription: document.querySelector('meta[property="og:description"]')?.content || '',
	ogImage: document.querySelector('meta[property="og:image"]')?.content || '',
	ogImageWidth: document.querySelector('meta[property="og:image:width"]')?.content || '',
	ogImageHeight: document.querySelector('meta[property="og:image:height"]')?.content || '',
	ogImageAlt: document.querySelector('meta[property="og:image:alt"]')?.content || '',
	twitterImage: document.querySelector('meta[name="twitter:image"]')?.content || '',
	robots: document.querySelector('meta[name="robots"]')?.content || '',
}));
const pageHead = await head();
check(pageHead.marker && pageHead.canonical.length === 1 && pageHead.canonical[0] === url, 'Canonical of the page');
check(pageHead.description.startsWith('Тир-лист хрономальных карт') && pageHead.description.length <= 155 && !pageHead.description.endsWith('…') && pageHead.ogTitle.startsWith('Хрономальные карты') && pageHead.ogDescription.startsWith('Тир-лист'), 'Description stays untruncated and social tags describe the page');
check(pageHead.ogImage.endsWith('/assets/banner-1640.webp') && pageHead.ogImageWidth === '1640' && pageHead.ogImageHeight === '630' && pageHead.ogImageAlt.includes('Хрономальные карты') && pageHead.twitterImage === pageHead.ogImage, 'Open Graph and Twitter share image uses banner-1640.webp');
check(!pageHead.robots.includes('noindex'), 'Default slice is indexable');
check(await page.locator('h1').count() === 1 && (await page.locator('h1').textContent()).trim() === 'Хрономальные карты', 'One page heading');
check((await page.locator('.hs-cat-head__crumbs').textContent()).includes('Главная') && (await page.locator('.hs-cat-head__crumbs [aria-current="page"]').textContent()).trim() === 'Хрономальные карты', 'Visible hero breadcrumbs');
check(await page.locator('.hs-links a[href$="/battleground/games/"]').count() === 1 && await page.locator('.hs-links a[href$="/battleground/video/"]').count() === 1, 'Related Battlegrounds links are present');
check(!(await page.locator('body').getAttribute('class')).includes('error404'), 'No 404 body class');
const majorArtLoaded = await page.evaluate(urls => {
	const majorIds = new Set([...document.querySelectorAll('[data-hs-bgt-group="major"] .hs-bgt-card')].map(el => el.dataset.card));
	return urls.filter(u => majorIds.has(u.split('/').pop().replace('.webp', ''))).length;
}, requestedArts);
check(majorArtLoaded === 0, 'Hidden major group downloads zero card arts on initial load: ' + majorArtLoaded);
check((await page.locator('.hs-cat-head__stats').textContent()).includes(`${fixture.cards} карт`), 'Banner counts the cards');
check(await page.locator('.hs-cat-head__art').evaluate(image => image.complete && image.naturalWidth > 0 && image.currentSrc.includes('/heads/bg-timewarp-')), 'Banner shows its own picture');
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
check(await page.locator('.hs-bgt-about').count() === 0 && !(await page.locator('#hs-bg-timewarp').textContent()).includes('Как читать'), 'No reading guide block');

// Enhanced tools: minor timewarps first, tiers from S to F, every card revealed.
check(await page.locator('[data-hs-bgt-tools]').isVisible(), 'Filters appear with the script');
check(await page.locator('.hs-bgt-tools').evaluate(bar => {
	const links = document.querySelector('.hs-bgt-switch');
	const [above, below] = [links, bar].map(part => part.getBoundingClientRect());
	const paint = part => getComputedStyle(part).backgroundColor;
	return paint(bar) === paint(links) && paint(bar) !== 'rgba(0, 0, 0, 0)' && Math.abs(above.bottom - below.top) < 1 && above.width === below.width;
}), 'The sample links and the filters are one panel');
check(await page.locator('[data-hs-bgt-group="minor"]').isVisible() && await page.locator('[data-hs-bgt-group="major"]').isHidden(), 'Minor timewarps are shown first');
check(await visibleCards(page).count() === fixture.minor && (await page.locator('[data-hs-bgt-found]').textContent()).includes(String(fixture.minor)), 'Every minor card is shown and counted');
const tiers = await page.locator('[data-hs-bgt-group="minor"] [data-hs-bgt-tier]').evaluateAll(items => items.map(item => item.getAttribute('data-hs-bgt-tier')).join(''));
check(tiers === 'SABCDF', 'Tiers run from S to F');
check(await page.locator('[data-hs-bgt-group="minor"] [data-hs-bgt-tier="S"] .hs-bgt-tier__label').evaluate(label => label.textContent.trim() === '' && label.querySelector('img').src.endsWith('/assets/tier-s.webp') && label.querySelector('img').complete && label.querySelector('img').naturalWidth === 80), 'Tier column shows only the tier letter');
check(!(await page.locator('#hs-bg-timewarp').textContent()).toLowerCase().includes('hsreplay'), 'The page does not name the provider');
const avgs = await page.locator('[data-hs-bgt-group="minor"] [data-hs-bgt-tier="S"] .hs-bgt-card').evaluateAll(items => items.map(item => parseFloat(item.getAttribute('data-avg'))));
check(avgs.every((value, index) => index === 0 || value >= avgs[index - 1]), 'Best average place first inside a tier');
const art = page.locator('.hs-bgt-card__art img').first();
await page.waitForFunction(() => { const image = document.querySelector('.hs-bgt-card__art img'); return image && image.complete && image.naturalWidth > 0; }, null, { timeout: 20000 });
check(await art.evaluate(image => image.complete && image.naturalWidth > 0 && image.src.endsWith('.webp')) && (await page.locator('.hs-bgt-card__name').first().textContent()).length > 3, 'Card art loads with names');
check(await art.evaluate(image => /^matrix\(1\.5, 0, 0, 1\.5/.test(getComputedStyle(image).transform)), 'Art is cropped past its white margins');
check(await page.locator('.hs-bgt-cost-1').first().evaluate(gem => getComputedStyle(gem).backgroundImage.includes('chronum-1.webp')), 'Chronum price is the in-game gem');
check(await page.locator('[data-hs-bgt-group="minor"] .hs-bgt-card').evaluateAll(cards => cards.every(card => getComputedStyle(card).opacity === '1' && getComputedStyle(card).animationName === 'none')), 'Every card is visible at once, without waiting for a scroll');
check(await page.locator(':is(.hs-cat-head, .hs-bgt-tools, .hs-bgt-tiers) img').evaluateAll(images => images.length > 200 && images.every(image => image.dataset.noLazy === '1' || image.loading === 'lazy')), 'Every server-rendered image is immediate or natively lazy');
check(await page.locator('.hs-bgt-card__art img').evaluateAll(images => images.filter(image => image.loading === 'eager').length === 16 && images.slice(16).every(image => image.loading === 'lazy')), 'First rows load at once, the rest natively lazy');
const shifts = await seenShifts(page);
check(shifts.sum < 0.02, `Nothing on the page moves while it loads: ${shifts.text}`);
check((await spilledNames(page)).length === 0, 'Names stay inside their cards at 1440px: ' + (await spilledNames(page)).join(', '));
await page.evaluate(() => window.scrollTo(0, 0));
await page.locator('.hs-cat-head').screenshot({ path: `${shots}/hero-1440.png` });
await page.screenshot({ path: `${shots}/page-1440.png` });

// Filters: icons combine, lists narrow, state lives in the address.
await page.locator('[data-hs-bgt-type]').selectOption('spell');
check(await visibleCards(page).count() === fixture.spells && await visibleCards(page).evaluateAll(cards => cards.every(card => card.dataset.type === 'spell')), 'Card type list');
check(page.url().endsWith('#type=spell'), 'Filter state is in the address');
await page.locator('[data-hs-bgt-type]').selectOption('');
await page.locator('[data-hs-bgt-cost="2"]').click();
check(await visibleCards(page).evaluateAll(cards => cards.length > 0 && cards.every(card => card.dataset.cost === '2')), 'Chronum price icon');
await page.waitForFunction(() => Number(getComputedStyle(document.querySelector('[data-hs-bgt-cost="1"]')).opacity) < 0.6, null, { timeout: 3000 });
check(await page.locator('.hs-bgt-icons').first().evaluate(group => group.classList.contains('is-filtered')), 'Other prices fade back');
await page.locator('[data-hs-bgt-cost="1"]').click();
check(await visibleCards(page).evaluateAll(cards => cards.length > 0 && cards.every(card => ['1', '2'].includes(card.dataset.cost))), 'Price icons combine');
await page.locator('[data-hs-bgt-cost="1"]').click();
await page.locator('[data-hs-bgt-cost="2"]').click();
await page.locator('[data-hs-bgt-tribe="ABERRATION"]').click();
check(await visibleCards(page).evaluateAll(cards => cards.length > 0 && cards.every(card => /\b(ABERRATION|ALL)\b/.test(card.dataset.tribes || ''))), 'Minion type icon');
await page.locator('[data-hs-bgt-tribe="ABERRATION"]').click();
await page.locator('[data-hs-bgt-mech]').selectOption('DEATHRATTLE');
check(await visibleCards(page).evaluateAll(cards => cards.length > 0 && cards.every(card => (card.dataset.mech || '').split(' ').includes('DEATHRATTLE'))), 'Mechanic list');
check(await page.locator('.hs-bgt-reset').isVisible(), 'Reset appears with a filter');
await page.locator('.hs-bgt-reset').click();
check(await visibleCards(page).count() === fixture.minor && await page.locator('.hs-bgt-reset').isHidden(), 'Reset restores the list');
await page.locator('[data-hs-bgt-search]').fill('ГНИЛЬ');
check(await visibleCards(page).count() === 1, 'Search ignores case');
await page.locator('[data-hs-bgt-search]').fill('несуществующая карта');
check(await page.locator('[data-hs-bgt-none]').isVisible(), 'Nothing found says so');
await page.locator('[data-hs-bgt-none] [data-hs-bgt-reset]').click();
check(await visibleCards(page).count() === fixture.minor && await page.locator('[data-hs-bgt-search]').evaluate(input => input === document.activeElement && input.value === ''), 'Reset from the empty state returns focus to search');
await page.locator('[data-hs-bgt-warp="major"]').click();
check(await page.locator('[data-hs-bgt-group="major"]').isVisible() && await visibleCards(page).count() === fixture.major, 'Major timewarps');
await page.reload();
check(await page.locator('[data-hs-bgt-group="major"]').isVisible() && await page.locator('[data-hs-bgt-warp="major"]').getAttribute('aria-pressed') === 'true', 'State survives a reload');
await page.locator('[data-hs-bgt-warp="minor"]').click();

// Details on hover and keyboard focus; arrows move between cards.
const firstCard = page.locator('[data-hs-bgt-group="minor"] .hs-bgt-card').first();
await firstCard.scrollIntoViewIfNeeded();
await firstCard.locator('.hs-bgt-card__art').hover();
const tip = page.locator('#hs-bgt-tip');
await tip.waitFor({ state: 'visible' });
const firstId = await firstCard.getAttribute('data-card');
check((await tip.locator('dt').allTextContents()).join() === 'Среднее место,Топ-1,Выбирают,Игр' && await tip.locator('svg rect').count() === 8, 'Hover shows four labelled numbers and the final places');
const tipCard = tip.locator('.hs-bgt-tip__card');
await tipCard.and(page.locator('.is-loaded')).waitFor();
check(await tipCard.locator('img').evaluate((image, id) => image.currentSrc.includes('/' + id + (image.currentSrc.includes('/renders/') ? '/normal_' : '.png')), firstId), 'Hover shows the full card');
check((await tipCard.locator('.hs-bgt-tip__text').textContent()).length > 10 && await tipCard.locator('.hs-bgt-tip__words').evaluate(words => getComputedStyle(words).opacity === '0'), 'The text printed on the card is not repeated on screen but stays for screen readers');
const tipBox = await tip.boundingBox();
check(tipBox.x >= 0 && tipBox.x + tipBox.width <= 1440, 'Details fit the viewport');
const onTop = await page.evaluate(() => {
	// The details ignore the pointer; let hit testing see them for this check only.
	const details = document.getElementById('hs-bgt-tip');
	details.style.pointerEvents = 'auto';
	const box = details.getBoundingClientRect();
	const points = [[box.left + 20, box.bottom - 20], [box.right - 20, box.bottom - 20], [box.left + box.width / 2, box.top + box.height / 2]];
	const ok = points.every(([x, y]) => details.contains(document.elementFromPoint(x, y)));
	details.style.pointerEvents = '';
	return ok;
});
check(onTop, 'Details stay above the neighbouring cards and tiers');
await page.mouse.move(5, 5);

// The site header sticks to the top; the details keep clear of it and of the card they describe.
await page.setViewportSize({ width: 1440, height: 800 });
const sticky = await page.addStyleTag({ content: '.td-header-menu-wrap { position: fixed !important; top: 0 !important; height: 96px !important; transform: none !important; }' });
const placed = [];
for (const [index, y] of [[0, 120], [2, 240], [1, 340], [4, 340], [7, 400], [3, 420], [4, 520], [0, 600]]) {
	const card = page.locator('[data-hs-bgt-group="minor"] .hs-bgt-card').nth(index + 16);
	await card.evaluate((el, top) => window.scrollBy({ top: el.getBoundingClientRect().top - top, behavior: 'instant' }), y);
	await card.locator('.hs-bgt-card__art').hover();
	await card.locator('#hs-bgt-tip').waitFor({ state: 'visible' });
	placed.push(await card.evaluate(el => {
		const details = document.getElementById('hs-bgt-tip').getBoundingClientRect();
		const own = el.getBoundingClientRect();
		const column = document.getElementById('hs-bg-timewarp').getBoundingClientRect();
		return {
			header: details.top >= document.querySelector('.td-header-menu-wrap').getBoundingClientRect().bottom,
			window: details.bottom <= innerHeight,
			column: details.left >= column.left - 1 && details.right <= column.right + 1,
			card: details.right <= own.left || details.left >= own.right || details.bottom <= own.top || details.top >= own.bottom,
		};
	}));
}
check(placed.every(spot => spot.header && spot.window && spot.column && spot.card), 'Details keep clear of the sticky header, the side banners and their own card: ' + JSON.stringify(placed));
// The header may still be sliding in when the details open: they keep its whole place free.
const slidUnder = page.locator('[data-hs-bgt-group="minor"] .hs-bgt-card').nth(18);
await slidUnder.locator('.hs-bgt-card__art').hover();
await tip.waitFor({ state: 'visible' });
// One step: nothing moves between the scroll, the details taking their place and the measurement.
const sliding = await slidUnder.evaluate(el => {
	const details = document.getElementById('hs-bgt-tip');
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
await sticky.evaluate(style => style.remove());
await page.mouse.move(5, 5);
await page.setViewportSize({ width: 1440, height: 1000 });

const links = page.locator('[data-hs-bgt-group="minor"] .hs-bgt-card__link');
await links.nth(0).focus();
await page.keyboard.press('ArrowRight');
await tip.waitFor({ state: 'visible' });
check(await links.nth(1).getAttribute('aria-describedby') === 'hs-bgt-tip', 'Focus shows the details and describes the link');
await page.keyboard.press('ArrowRight');
check(await links.nth(2).evaluate(link => link === document.activeElement), 'Arrow right moves to the next card');
await page.keyboard.press('ArrowDown');
check(await page.evaluate(() => document.activeElement?.closest('[data-hs-bgt-tier]')?.getAttribute('data-hs-bgt-tier')) !== null && !(await links.nth(2).evaluate(link => link === document.activeElement)), 'Arrow down moves to the next row');
await page.keyboard.press('Home');
check(await links.nth(0).evaluate(link => link === document.activeElement), 'Home goes to the first card');
await page.keyboard.press('Escape');
check(await tip.isHidden(), 'Escape hides the details');
await page.locator('[data-hs-bgt-group="minor"] .hs-bgt-card').nth(3).locator('.hs-bgt-card__art').hover();
await tip.waitFor({ state: 'visible' });
await page.waitForTimeout(250);
await page.screenshot({ path: `${shots}/details-1440.png` });
await page.mouse.move(5, 5);
await page.setViewportSize({ width: 390, height: 844 });
await firstCard.evaluate(el => el.scrollIntoView({ block: 'center', behavior: 'instant' }));
await firstCard.locator('.hs-bgt-card__art').hover();
await tip.waitFor({ state: 'visible' });
await page.waitForTimeout(250);
check(await tip.evaluate(el => {
	const box = el.getBoundingClientRect();
	return box.left >= 0 && box.right <= innerWidth && box.top >= 0 && box.bottom <= innerHeight;
}), 'Timewarp details stay inside a narrow viewport when the card is centred');
await page.mouse.move(5, 5);
await page.setViewportSize({ width: 320, height: 640 });
await firstCard.locator('.hs-bgt-card__art').hover();
await tip.waitFor({ state: 'visible' });
check(await tip.evaluate(el => {
	const box = el.getBoundingClientRect();
	return box.left >= 0 && box.right <= innerWidth && [...el.querySelectorAll('dd')].every(value => value.getBoundingClientRect().right <= box.right);
}), 'Every number fits the details on a 320 px screen');
await page.mouse.move(5, 5);
await page.setViewportSize({ width: 1440, height: 1000 });

// Cards no earlier step has touched: Chrome shows a picture it already holds without asking for it again.
const untouched = back => page.locator('[data-hs-bgt-group="minor"] .hs-bgt-card').nth(fixture.minor - back);
// The site's own picture is missing: the older one takes its place.
const ownPicture = /\/normal_(?:256|512)\.webp/;
const olderPicture = /\/256x\/[A-Za-z0-9_]+\.png$/;
await page.route(ownPicture, route => route.abort());
await page.route(olderPicture, route => route.fulfill({
	contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="256" height="388"/>'
}));
await untouched(1).locator('.hs-bgt-card__art').hover();
await tipCard.and(page.locator('.is-loaded')).waitFor();
check(await tipCard.locator('img').evaluate((image, id) => image.currentSrc.endsWith('/' + id + '.png'), await untouched(1).getAttribute('data-card')), 'The older picture replaces a missing one');
await page.mouse.move(5, 5);
// No picture at all: its words take the place.
await page.unroute(olderPicture);
await page.route(olderPicture, route => route.abort());
await untouched(2).locator('.hs-bgt-card__art').hover();
await tipCard.locator('img').waitFor({ state: 'detached' });
check(await tipCard.locator('.hs-bgt-tip__words').evaluate(words => getComputedStyle(words).opacity === '1') &&
	(await tipCard.textContent()).startsWith((await untouched(2).locator('.hs-bgt-card__name').textContent()).trim()), 'Without the picture the details name the card and its text');
await page.unroute(ownPicture);
await page.unroute(olderPicture);
await page.mouse.move(5, 5);

// Lightbox: tiles open the full card, the gallery walks only through visible cards.
await page.locator('[data-hs-bgt-cost="2"]').click();
const shown = await visibleCards(page).count();
await visibleCards(page).first().locator('.hs-bgt-card__link').click();
await page.waitForFunction(() => /(?:\/512x\/[A-Za-z0-9_]+\.png$|\/normal_512\.webp\?v=)/.test(document.querySelector('dialog[open] .hs-lightbox__image')?.getAttribute('src') || ''), null, { timeout: 15000 });
check(page.url().startsWith(url) && (await page.locator('dialog[open] .hs-lightbox__counter').textContent()).trim() === `1 из ${shown}`, 'A tile opens the lightbox over the visible cards only');
const secondId = await visibleCards(page).nth(1).getAttribute('data-card');
await page.keyboard.press('ArrowRight');
await page.waitForFunction(id => (document.querySelector('dialog[open] .hs-lightbox__image')?.getAttribute('src') || '').includes('/' + id + (document.querySelector('dialog[open] .hs-lightbox__image')?.src.includes('/renders/') ? '/normal_512.webp?' : '.png')), secondId, { timeout: 15000 });
check(true, 'Arrow right in the lightbox shows the next visible card');
await closeLightbox(page);
await page.locator('[data-hs-bgt-cost="2"]').click();

// Closing the full card with the mouse gives the focus back without leaving details over the list.
const clicked = visibleCards(page).nth(16);
// The filter has just moved the cards: act on one at rest.
await clicked.evaluate(async card => {
	card.scrollIntoView({ block: 'center', behavior: 'instant' });
	await Promise.all(card.getAnimations().map(animation => animation.finished.catch(() => {})));
});
await clicked.locator('.hs-bgt-card__link').click();
await page.locator('dialog[open] .hs-lightbox__close').click();
await page.waitForFunction(() => !document.querySelector('dialog[open]'));
await page.mouse.move(5, 5);
check(await clicked.locator('.hs-bgt-card__link').evaluate(link => link === document.activeElement) && await tip.isHidden(), 'No details stay over the list after the lightbox is closed with the mouse');
await page.keyboard.press('Shift');
check(await tip.isHidden(), 'A key press after that does not bring the details back');
// The card still has the focus: its details follow the pointer all the same.
await clicked.locator('.hs-bgt-card__art').hover();
await tip.waitFor({ state: 'visible' });
await page.mouse.move(5, 5);
await page.keyboard.press('Shift');
check(await tip.isHidden(), 'Details of the card clicked last close when the pointer leaves it');
// The clicked card keeps the focus; the details of the card above it open over it.
const above = visibleCards(page).nth(await visibleCards(page).evaluateAll(cards => {
	const from = cards[16].getBoundingClientRect();
	return cards.findLastIndex(card => Math.abs(card.getBoundingClientRect().left - from.left) < 2 && card.getBoundingClientRect().top < from.top);
}));
await above.evaluate(card => window.scrollBy({ top: card.getBoundingClientRect().top - 150, behavior: 'instant' }));
await above.locator('.hs-bgt-card__art').hover();
await tip.waitFor({ state: 'visible' });
const liesUnderDetails = () => clicked.locator('.hs-bgt-card__art').evaluate(art => {
	const details = document.getElementById('hs-bgt-tip');
	const box = art.getBoundingClientRect();
	details.style.pointerEvents = 'auto';
	const covered = details.contains(document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2));
	details.style.pointerEvents = '';
	return covered;
});
check(await liesUnderDetails(), 'The card clicked last does not show through the details of another card');
await page.mouse.move(5, 5);
// The other way round: the pointer rests on the clicked card and the keyboard moves on.
await clicked.evaluate(card => card.scrollIntoView({ block: 'center', behavior: 'instant' }));
await clicked.locator('.hs-bgt-card__link').click();
await page.locator('dialog[open]').waitFor();
await page.keyboard.press('Escape');
// Chrome tells the tile about the resting pointer a moment after the window has closed.
await page.waitForFunction(card => !document.querySelector('dialog[open]') && card.matches(':hover'), await clicked.elementHandle());
await page.keyboard.press('ArrowDown');
await page.locator('[data-hs-bgt-group="minor"] .hs-bgt-card:focus-within #hs-bgt-tip').waitFor({ state: 'visible' });
check(await clicked.evaluate(card => card.matches(':hover') && !card.matches(':focus-within')) && await liesUnderDetails(), 'The card under a resting pointer does not show through the details of the focused one');
await page.mouse.move(5, 5);
// Keys used inside the lightbox do not count once a click closes it.
await clicked.locator('.hs-bgt-card__link').click();
await page.locator('dialog[open]').waitFor();
await page.keyboard.press('ArrowRight');
await page.locator('dialog[open] .hs-lightbox__close').click();
await page.waitForFunction(() => !document.querySelector('dialog[open]'));
await page.mouse.move(5, 5);
check(await tip.isHidden(), 'No details stay after keys in the lightbox and a click on its cross');
await page.mouse.move(5, 5);

// Table built on demand, sorted by any column, rows open the lightbox.
check(await page.locator('table').count() === 0, 'No table before it is asked for');
await page.locator('[data-hs-bgt-view="table"]').click();
const table = page.locator('[data-hs-bgt-group="minor"] table');
await table.waitFor();
check(await table.locator('tbody tr').count() === fixture.minor && await page.locator('[data-hs-bgt-group="minor"] [data-hs-bgt-tiers]').isHidden(), 'Table replaces the tier list');
check(await table.locator('thead th[aria-sort="ascending"]').textContent() === 'Ср. место', 'Sorted by average place');
await table.locator('[data-hs-bgt-sort="games"]').click();
const games = await table.locator('tbody tr td[data-sort-games]').evaluateAll(cells => cells.map(cell => Number(cell.dataset.sortGames)));
check(games.every((value, index) => index === 0 || value <= games[index - 1]) && await table.locator('thead th[aria-sort="descending"]').textContent() === 'Игр', 'Sort by games, most first');
await table.locator('[data-hs-bgt-sort="games"]').click();
check(await table.locator('thead th[aria-sort="ascending"]').textContent() === 'Игр', 'A second click reverses the order');
await page.locator('[data-hs-bgt-type]').selectOption('spell');
check(await table.locator('tbody tr:not([hidden])').count() === fixture.spells, 'Filters apply to the table');
await page.locator('[data-hs-bgt-type]').selectOption('');
const rowArt = table.locator('tbody tr').first().locator('.hs-bgt-table__art img');
check(await rowArt.evaluate(image => image.src.startsWith('https://art.hearthstonejson.com/v1/256x/') && image.getAttribute('width') === '256'), 'Table rows show card art the lightbox accepts');
await table.locator('tbody tr').first().locator('a').click();
await page.waitForFunction(() => /(?:\/512x\/[A-Za-z0-9_]+\.png$|\/normal_512\.webp\?v=)/.test(document.querySelector('dialog[open] .hs-lightbox__image')?.getAttribute('src') || ''), null, { timeout: 15000 });
check(page.url().startsWith(url), 'A table row opens the lightbox instead of the image file');
await closeLightbox(page);
await page.screenshot({ path: `${shots}/table-1440.png` });
for (const width of [320, 390, 768, 1024]) {
	await page.setViewportSize({ width, height: 900 });
	check(await overflow(page) <= 0, `Table view has no page scroll at ${width}px`);
}
await page.setViewportSize({ width: 1440, height: 1000 });
await page.locator('[data-hs-bgt-view="tiers"]').click();

const themeToggle = page.locator('.hs-scheme-toggle').first();
await themeToggle.evaluate(button => button.click());
await page.waitForFunction(() => document.documentElement.dataset.hsTheme === 'dark');
await page.waitForTimeout(350);
check(await reaches(page, () => {
	const nodes = [...document.querySelectorAll('.hs-bgt-seg button[aria-pressed="true"], .hs-bgt-seg button[aria-pressed="true"] span')];
	return nodes.length >= 3 && nodes.every(node => getComputedStyle(node).color === 'rgb(255, 255, 255)' &&
		(!node.matches('button') || getComputedStyle(node).backgroundColor === 'rgb(14, 74, 102)'));
}), 'The selected anomaly, count and view are white on navy in the dark theme');
await themeToggle.evaluate(button => button.click());

// Widths: no horizontal page scroll, touch-size controls.
await page.evaluate(() => window.scrollTo(0, 0));
for (const width of [320, 390, 640, 767, 768, 900, 1024, 1440]) {
	await page.setViewportSize({ width, height: 900 });
	await page.waitForTimeout(150);
	check(await overflow(page) <= 0, `No horizontal scroll at ${width}px`);
	const spilled = await spilledNames(page);
	check(spilled.length === 0, `Names stay inside their cards at ${width}px: ${spilled.join(', ')}`);
	const title = await page.locator('.hs-cat-head__title').evaluate(el => getComputedStyle(el).fontSize);
	check(title === (width < 768 ? '22px' : '34px'), 'Category title size at ' + width);
	const art = await page.locator('.hs-cat-head__art').evaluate(el => [el.offsetWidth, el.parentElement.offsetWidth, el.parentElement.offsetHeight]);
	check(Math.abs(art[0] - (width < 768 ? 650 : width < 1024 ? art[1] : Math.min(960, art[1] * 0.83))) <= 1, 'Responsive category art at ' + width);
	check(width < 360 || art[2] === (width < 768 ? 176 : 224), 'One height of the head at ' + width + ': ' + art[2]);
	await page.screenshot({ path: `${shots}/page-${width}.png` });
}
await page.setViewportSize({ width: 390, height: 900 });
const controls = await page.locator('[data-hs-bgt-tools] :is(button, select, input)').evaluateAll(items => items.filter(item => !item.hidden).map(item => item.getBoundingClientRect().height));
check(controls.every(height => height >= 36), 'Filter controls are large enough to tap');
await page.locator('[data-hs-bgt-tier="S"]').first().screenshot({ path: `${shots}/tier-390.png` });
// Phones: the tier letter is a strip above its tiles, three to a row from 360 px, and a row stays level whatever the names.
for (const [width, count] of [[320, 2], [360, 3], [390, 3], [430, 3]]) {
	await page.setViewportSize({ width, height: 900 });
	check(await columns(page, '.hs-bgt-cards') === count, `${count} tiles to a row at ${width}px`);
	const strip = await page.locator('.hs-bgt-tier').evaluateAll(tiers => tiers.filter(tier => tier.offsetParent).every(tier => {
		const box = tier.getBoundingClientRect();
		const label = tier.querySelector('.hs-bgt-tier__label').getBoundingClientRect();
		const letter = tier.querySelector('.hs-bgt-tier__letter').getBoundingClientRect();
		return label.width > box.width - 4 && label.height < 60 && letter.top >= label.top && letter.bottom <= label.bottom && label.bottom <= tier.querySelector('.hs-bgt-cards').getBoundingClientRect().top + 1;
	}));
	check(strip, `The tier letter stands above its tiles at ${width}px`);
}
await mixNames(page, '.hs-bgt-card__name');
for (const width of [320, 390, 768, 1440]) {
	await page.setViewportSize({ width, height: 900 });
	const rows = await unevenRows(page, '.hs-bgt-card', { art: '.hs-bgt-card__art', name: '.hs-bgt-card__name', numbers: '.hs-bgt-card__stats' });
	check(rows.compared > 20 && rows.uneven.length === 0, `Rows are level at ${width}px (${rows.compared} compared): ${rows.uneven.slice(0, 3).join('; ')}`);
}
await page.setViewportSize({ width: 1440, height: 1000 });

// Other slices: swapped in place (no page load; the head follows), noindex, canonical on the default slice; Back
// returns; without the script they are plain links; a missing slice says so.
check(await page.locator('.hs-swap[data-hs-swap="bg-timewarp"]').count() === 1 && await page.locator('script[src*="/hs-soft-nav/soft-nav.js"][defer]').count() === 1, 'The page marks its changing part for the switch helper');
await page.waitForFunction(() => document.querySelector('.hs-bgt-switch .hs-swap-bar'));
await page.evaluate(() => { window.__softMarker = 'kept'; });
const { sum: shiftBeforeSlice } = await seenShifts(page);
const sliceLoads = [];
page.on('request', request => { if (request.resourceType() === 'document') sliceLoads.push(request.url()); });
await page.locator('.hs-bgt-switch').getByRole('link', { name: 'Топ-20%' }).click();
await page.waitForURL(/\?mmr=top20/);
await page.waitForFunction(() => document.querySelector('.hs-bgt-switch [aria-current="true"]')?.textContent.includes('Топ-20%'));
check(await page.evaluate(() => window.__softMarker) === 'kept' && sliceLoads.length === 0, 'The slice switch changes the page in place');
check(await page.locator('.hs-bgt-switch [aria-current="true"]').allTextContents().then(items => items.join('|')) === 'Топ-20%|7 дней', 'Chosen slice is marked');
check(await reaches(page, () => {
	const bar = document.querySelector('.hs-bgt-switch .hs-swap-bar');
	const item = [...document.querySelectorAll('.hs-bgt-switch [aria-current="true"]')].find(node => node.closest('ul') === bar?.parentElement);
	if (!bar || !item) return false;
	const a = bar.getBoundingClientRect();
	const b = item.getBoundingClientRect();
	return Math.abs(a.left - b.left) < 1.5 && Math.abs(a.width - b.width) < 1.5;
}), 'The bar sits under the chosen slice');
const sliceShift = (await seenShifts(page)).sum - shiftBeforeSlice;
check(await visibleCards(page).count() > 0 && sliceShift < 0.01, `Cards of the slice, with no layout shift: ${sliceShift}`);
const sliceHead = await head();
check(sliceHead.robots.includes('noindex') && sliceHead.robots.includes('follow') && sliceHead.canonical.join() === url, 'Other slices are noindex with the canonical on the default one');
await page.goBack();
await page.waitForURL(url);
await page.waitForFunction(() => document.querySelector('.hs-bgt-switch [aria-current="true"]')?.textContent.includes('Топ-50%'));
check(await page.evaluate(() => window.__softMarker) === 'kept' && sliceLoads.length === 0 && !(await head()).robots.includes('noindex'), 'Back restores the default slice in place, indexable again');
const plain = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 1440, height: 1000 } });
const plainPage = await plain.newPage();
await plainPage.goto(url);
await Promise.all([plainPage.waitForURL(/\?mmr=top20/), plainPage.locator('.hs-bgt-switch').getByRole('link', { name: 'Топ-20%' }).click()]);
check(await plainPage.locator('.hs-bgt-switch [aria-current="true"]').count() === 2, 'Without the script the slice is a plain link');
await plain.close();
const missing = await page.goto(`${url}?mmr=all&period=patch`);
check(missing.status() === 200 && (await page.locator('.hs-bgt-empty').first().textContent()).includes('Для этой выборки статистики пока нет') && await page.locator('.hs-bgt-card').count() === 0, 'Missing slice says so');
check(await page.locator('.hs-bgt-switch a.is-empty').count() === 0 && await page.locator('.hs-bgt-switch .is-active').count() === 2, 'Switch still offers every slice');

// Routing edges and XML sitemap.
const sitemap = await context.request.get(`${base}/sitemap-timewarp.xml`);
const sitemapXml = await sitemap.text();
check(sitemap.status() === 200 && (sitemap.headers()['content-type'] || '').includes('application/xml') && (sitemap.headers()['x-robots-tag'] || '').includes('noindex'), 'Timewarp XML sitemap answers 200 with XML and noindex header');
check(sitemapXml.includes(`<loc>${url}</loc>`) && sitemapXml.includes('<lastmod>'), 'Timewarp XML sitemap lists the canonical URL with lastmod');
const robotsRes = await context.request.get(`${base}/robots.txt`);
check(robotsRes.status() === 200 && (await robotsRes.text()).includes(`Sitemap: ${base}/sitemap-timewarp.xml`), 'robots.txt advertises the timewarp sitemap');
const redirect = await context.request.get(`${base}/battleground/timewarp?mmr=top20`, { maxRedirects: 0 });
check(redirect.status() === 301 && redirect.headers().location.endsWith('/battleground/timewarp/?mmr=top20'), 'Path without the slash redirects with its slice');
check((await page.goto(`${base}/battleground/timewarp/extra/`)).status() === 404, 'Deeper paths are not the page');
const injected = await page.goto(`${base}/?hs_bg_timewarp=1`);
check(injected.status() === 200 && await page.locator('#hs-bg-timewarp').count() === 0, 'Query parameters cannot open the page on other URLs');
const feed = await page.goto(`${base}/battleground/games/`);
check(feed.status() === 200 && await page.locator('#hs-bg-timewarp').count() === 0, 'Games feed is untouched');

await visitors();
await browser.close();
await safaris();

check(report.errors.length === 0, 'No page errors: ' + report.errors.join('; '));
writeFileSync('.artifacts/bg-timewarp/report.json', JSON.stringify(report, null, 2));
console.log(`bg-timewarp browser: ${report.checks.length} checks passed`);
