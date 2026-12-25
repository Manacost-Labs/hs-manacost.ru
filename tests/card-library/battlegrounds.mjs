// Battlegrounds in the card library: the overview, kinds, minions and their comparison, card pages and the archive.
import { reaches } from '../support/interaction.mjs';
import { chooseWithKeyboard } from '../support/mode-contrast.mjs';
import assert from 'node:assert/strict';
import { addPinnedMenu, base, check, desktopPage, finish, fixture, head, isMarked, isSettled, overflow, pick, save, shots, warpCard, warpPath } from './suite.mjs';

const page = await desktopPage();
const settled = () => isSettled(page);
const marked = () => isMarked(page);

// Battlegrounds.
let response = await page.goto(`${base}/library/battlegrounds/`);
check(response.status() === 200 && await page.locator('.hscl-modes [aria-current="page"]').textContent() === 'Поля сражений', 'Battlegrounds landing');
check(await page.locator('#hscl-results .hscl-overview li').count() >= 5, 'Overview of every kind');
await save(page, 'battlegrounds');
await page.screenshot({ path: `${shots}/battlegrounds-desktop.png`, animations: 'disabled' });
const overviewLinks = () => page.locator('.hscl-section .hscl-card__link').evaluateAll(links => links.map(link => link.href));
const directOverview = await overviewLinks();
await page.goto(base + '/library/');
await page.evaluate(() => {
	const previousResults = document.getElementById('hscl-results');
	const previousHeight = previousResults.getBoundingClientRect().height;
	const observer = new MutationObserver(() => {
		if (previousResults.isConnected && document.querySelector('.hscl-modes a[href$="/battlegrounds/"][aria-current]') && !document.querySelector('.hscl-filters')) {
			window.overviewControlsFirst = true;
			window.heldGrid = previousResults.style.contentVisibility === 'hidden' &&
				Math.abs(parseFloat(previousResults.style.minHeight) - previousHeight) < 1;
		}
		if (!document.querySelector('.hscl-overview')) return;
		window.firstOverviewCards = document.querySelectorAll('.hscl-section .hscl-card__link').length;
		observer.disconnect();
	});
	observer.observe(document.querySelector('#hs-card-library'), { childList: true, subtree: true });
});
await pick(page, 'class', 'mage').focus();
await page.locator('.hscl-modes a[href$="/battlegrounds/"]').evaluate(link => link.click());
await page.waitForURL(base + '/library/battlegrounds/');
await settled();
check(await page.evaluate(() => document.activeElement.matches('.hscl-modes a[aria-current]')), 'Focus moves from the removed class filter to the selected mode');
check(await page.evaluate(() => window.overviewControlsFirst), 'The overview controls update before the card grid is replaced');
check(await page.evaluate(() => window.heldGrid && getComputedStyle(document.getElementById('hscl-results')).contentVisibility !== 'hidden'),
	'The outgoing grid keeps its height without repainting and the new results are visible');
const firstCards = await page.evaluate(() => window.firstOverviewCards);
check(firstCards > 0 && firstCards <= 4 && directOverview.length > firstCards, 'Overview sections share the first tab batch');
assert.deepEqual(await overviewLinks(), directOverview, 'Batched overview preserves every card and its order');
await Promise.all([page.waitForURL(`${base}/library/battlegrounds/minions/`), page.locator('.hscl-overview a').first().click()]);
await settled();
check(page.url() === `${base}/library/battlegrounds/minions/`, 'Overview leads to minions');
check((await head(page)).canonical.join() === page.url(), 'The canonical follows the overview link');
check(await page.getByRole('heading', { name: 'Уровень таверны 1', exact: true }).count() === 1, 'Minions grouped by tavern tier');
await save(page, 'battlegrounds-minions');
await page.setViewportSize({ width: 1280, height: 800 });
const minion = page.locator('[data-minion]').first();
const comparison = page.locator('#hscl-compare');
check(!await page.locator('.hscl-card__stats, #hscl-compare').count(), 'No inline stats or eager panels');
await addPinnedMenu(page);
for (const position of ['under header', 'second row']) {
	await page.mouse.move(10, 10);
	await minion.evaluate((link, position) => {
		const rect = link.getBoundingClientRect();
		const top = position === 'under header' ? 100 : (innerHeight - rect.height) / 2 + 12;
		window.scrollBy({ top: rect.top - top, behavior: 'instant' });
	}, position);
	await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
	await minion.hover();
	await comparison.waitFor();
	const box = await comparison.boundingBox();
	const card = await minion.boundingBox();
	check(box.y >= 104 && box.y + box.height <= 793 && box.y > card.y,
		'Comparison opens below the card and clears the pinned menu at 1280: ' + position);
	await page.keyboard.press('Escape');
}
await page.mouse.move(10, 10);
await page.locator('.hs-hdr').evaluate(el => el.remove());
await minion.scrollIntoViewIfNeeded();
const minionBox = await minion.boundingBox();
await minion.hover();
await comparison.waitFor();
check((await minion.boundingBox()).y === minionBox.y && await comparison.isVisible(), 'Hover does not move the grid');
check(await comparison.evaluate(el => getComputedStyle(el).backgroundColor === 'rgb(255, 255, 255)' &&
	getComputedStyle(el).backgroundImage === 'none' && getComputedStyle(el.querySelector('.hscl-compare__info')).backgroundColor === 'rgba(0, 0, 0, 0)'), 'One plain surface under the cards and the numbers');
await page.keyboard.press('Escape');
check(!await comparison.count(), 'Escape dismisses comparison');
await minion.evaluate(link => {
	const url = link.querySelector('img').currentSrc;
	link.dataset.minion = JSON.stringify({
		normal: {url, available: true, winrate: 53.1, impact: -0.02, popularity: 0},
		golden: {url, available: false}, tokens: [{url, name: 'Домашняя кошка'}]
	});
});
await minion.press('Space');
check(await comparison.locator('img').count() === 3 && await comparison.locator('.hscl-compare__stats td').first().textContent() === '53,1%' && !await comparison.locator('.is-up').count() &&
	await comparison.locator('.is-down').textContent() === '−' && await comparison.locator('td').nth(1).textContent() === '−0,02' && (await comparison.textContent()).includes('Недостаточно данных'), 'Keyboard shows separate variants, token and missing data');
const goldButton = comparison.locator('.hscl-compare__gold');
const front = () => goldButton.evaluate(button => Number(getComputedStyle(button).zIndex) > Number(getComputedStyle(button.nextElementSibling).zIndex));
check(await goldButton.evaluate(button => button === document.activeElement) && await front(), 'Space focuses and raises golden card');
await page.keyboard.press('Tab');
check(!await front(), 'Leaving keyboard focus restores normal card');
await page.keyboard.press('Shift+Tab');
await page.keyboard.press('Enter');
await page.keyboard.press('Tab');
check(await goldButton.getAttribute('aria-pressed') === 'true' && await front(), 'Enter pins gold after Tab');
await page.keyboard.press('Shift+Tab');
await page.keyboard.press('Space');
await page.keyboard.press('Tab');
check(await goldButton.getAttribute('aria-pressed') === 'false' && !await front(), 'Space unpins gold after Tab');
await comparison.evaluate(el => Promise.all(Array.from(el.querySelectorAll('img'), img => img.decode().catch(() => {}))));
const fanBox = await comparison.locator('.hscl-compare__fan').boundingBox();
await page.mouse.move(fanBox.x + fanBox.width * .971, fanBox.y + fanBox.height * .05);
await page.waitForTimeout(260);
check(await front() && await goldButton.evaluate(el => el.matches(':hover')), 'Upper corner stays active after rotation');
await page.mouse.move(fanBox.x + fanBox.width * .88, fanBox.y + fanBox.height / 2);
await page.waitForSelector('.hscl-compare__gold.is-hover');
check(await front(), 'Hover raises the golden card');
await page.waitForTimeout(230);
check(await reaches(page, el => {
	const blocks = el.querySelectorAll('tbody tr');
	const cards = [...el.querySelectorAll('img')].map(img => img.getBoundingClientRect()).sort((a, b) => a.x - b.x);
	const style = getComputedStyle(el.querySelector('td'));
	if (cards[0].right > cards[1].left || cards[1].right > cards[2].left + 4 || cards.some(r => r.width < 170)) return false;
	if (el.offsetHeight > 320 || style.fontSize !== '18px' || style.fontWeight !== '600') return false;
	if (Array.from(el.querySelectorAll('thead th'), th => th.textContent).join('|') !== 'Версия|Доля побед|Влияние|Популярность') return false;
	return blocks[0].offsetHeight === blocks[1].offsetHeight &&
		[el, el.querySelector('.hscl-compare__art')].every(node => node.scrollHeight <= node.clientHeight);
}, await comparison.elementHandle()), 'Compact stats and three adjacent cards without vertical scrolling at 1280 with token and raised golden card');
await comparison.locator('a').hover();
check(!await front() && (await minion.boundingBox()).y === minionBox.y, 'Leaving the fan restores normal card without moving the grid');
await page.keyboard.press('Escape');
await minion.evaluate(link => {
	const data = JSON.parse(link.dataset.minion);
	link.dataset.minion = JSON.stringify({ normal: data.golden, golden: data.normal, tokens: [] });
});
await minion.press('Space');
check((await comparison.locator('tbody tr').last().textContent()).includes('Золотая') &&
	await comparison.locator('tbody tr').last().locator('td').first().textContent() === '53,1%', 'Golden-only statistics are retained');
await page.keyboard.press('Escape');
const hints = page.getByRole('switch', { name: 'Подсказки при наведении' });
check(await hints.getAttribute('aria-checked') === 'true', 'Hover hints default to on');
await hints.press('Space');
await page.reload();
await minion.hover();
check(await hints.getAttribute('aria-checked') === 'false' && !await comparison.count(), 'Preference survives reload and suppresses mouse previews');
const minionHref = await minion.evaluate(a => a.href);
await minion.click();
await page.waitForURL(minionHref);
await page.goto(base + '/library/battlegrounds/minions/');
await hints.click();
check(await hints.getAttribute('aria-checked') === 'true', 'Restore mouse previews');
await minion.scrollIntoViewIfNeeded();
await minion.hover();
await comparison.waitFor();
check(await minion.getAttribute('aria-describedby') === 'hscl-compare' && await comparison.isVisible(), 'Hover opens the panel again after re-enabling hints');
await page.keyboard.press('Escape');
await page.evaluate(() => { window.hsclMarker = 1; });
await page.locator('select[name="sort"]').selectOption('impact');
await page.waitForURL(/sort=impact/);
await settled();
check(await marked() && await page.locator('.hscl-card').count() > 0, 'Battlegrounds sort applies without a reload');
check((await head(page)).robots.includes('noindex'), 'The sorted list updates robots in place');
await page.evaluate(() => { document.documentElement.dataset.hsTheme = 'dark'; });
await chooseWithKeyboard(page, page.locator('.hscl-kinds a', { hasText: 'Заклинания таверны' }), '.hscl-kinds .hscl-tabbar');
await page.evaluate(() => { delete document.documentElement.dataset.hsTheme; });
await page.waitForURL(/\/battlegrounds\/spells\//);
await settled();
check(await marked() && await page.locator('.hscl-kinds [aria-current="page"]').textContent() === 'Заклинания таверны', 'Battlegrounds kind tabs switch without a reload');
await page.goBack();
await settled();
check(/minions\/\?sort=impact/.test(page.url()) && await page.locator('select[name="sort"]').inputValue() === 'impact', 'Back returns to the sorted minions');
await page.goto(`${base}/library/battlegrounds/minions/?sort=impact`);
check((await head(page)).robots.includes('noindex'), 'Sorted list is noindex');
await page.goto(`${base}/library/battlegrounds/minions/?pool=archive`);
check(await page.locator('.hscl-card').count() > 0, 'Archive lists removed minions');
response = await page.goto(`${base}${fixture.minion.path}`);
check(response.status() === 200 && (await page.locator('h1').textContent()).trim() === fixture.minion.name, 'Battlegrounds card page');
check((await page.locator('#hs-card-library').textContent()).includes('Среднее место'), 'Minion statistics');
check(await page.locator('.hscl-metrics dd').count() === 3 && await page.locator('.hscl-detail__text small').count() > 0 && await page.locator('.hscl-metrics meter').count() === 0 && await page.locator('#hs-card-library table').count() === 0 && await overflow(page) <= 0, 'Minion statistics fit without a table');
check(await page.locator('.hscl-detail img').first().evaluate(img => img.complete && img.naturalWidth > 0 && img.srcset.includes('_512.webp')), 'Minion art with a 2x source');
check(!await page.locator('.hscl-media figcaption', { hasText: 'Золотая карта' }).count(), 'No duplicate golden minion in related media');
check(await page.locator('.hscl-gallery a[data-hs-lightbox][href*="BG_ICC_026t"]').count() === 1, 'Related card opens at full size');
await page.locator('.hscl-detail__card a[data-hs-lightbox]').press('Enter');
await page.waitForSelector('dialog.hs-lightbox[open]');
await page.keyboard.press('Escape');
await save(page, 'battlegrounds-card');
{
	const id = await page.locator('[data-render-id]').first().getAttribute('data-render-id');
	const endpoint = 'https://api.hs-manacost.ru/v1/cards/' + id;
	const fallback = page.locator('.hscl-gold-fallback:has(img[src*="/golden/test.png"]) summary');
	await page.evaluate(id => sessionStorage.removeItem('hscl:metadata:' + id), id);
	await page.route(endpoint, route => route.fulfill({ status: 503, headers: { 'Access-Control-Allow-Origin': '*' }, body: '{}' }), { times: 1 });
	await page.reload();
	check(await fallback.isVisible(), 'Gold disclosure remains outside the gallery on API failure');
	await page.evaluate(id => {
		const normal = { 512: { url: 'https://api.hs-manacost.ru/v1/renders/' + id + '/normal_512.webp?v=aaa' } };
		sessionStorage.setItem('hscl:metadata:' + id, JSON.stringify({ data: { id, renders: { normal } }, expires: Date.now() + 60000 }));
	}, id);
	await page.reload();
	await page.locator('.hscl-versions').waitFor({ state: 'attached' });
	check(await fallback.isVisible(), 'Normal-only metadata retains gold disclosure');

	const golden = 'https://api.hs-manacost.ru/v1/renders/' + id + '/golden_512.webp?v=bbb';
	await page.evaluate(({ id, golden }) => {
		const key = 'hscl:metadata:' + id;
		const cached = JSON.parse(sessionStorage.getItem(key));
		cached.data.renders.golden = { 512: { url: golden } };
		sessionStorage.setItem(key, JSON.stringify(cached));
	}, { id, golden });
	let release;
	const gate = new Promise(resolve => { release = resolve; });
	// Deliver differently proportioned fallback art only after measuring the open disclosure.
	await page.route('https://api.kolodahearthstone.com/uploads/golden/test.png', async route => {
		await gate;
		await route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="404" height="558"/>' });
	}, { times: 1 });
	await page.route(golden, async route => {
		await gate;
		await route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="256" height="388"/>' });
	}, { times: 1 });
	const requested = page.waitForRequest(golden);
	await page.reload({ waitUntil: 'domcontentloaded' });
	await requested;
	const disclosure = page.locator('.hscl-gold-fallback');
	const nextTop = () => disclosure.evaluate(el => el.nextElementSibling.getBoundingClientRect().top + scrollY);
	let top;
	try {
		await fallback.press('Enter');
		await page.waitForSelector('.hscl-gold-fallback[open]');
		await disclosure.evaluate(el => {
			if (!el.nextElementSibling) el.after(document.createElement('div'));
		});
		top = await nextTop();
	} finally {
		release();
	}
	await disclosure.locator('img').evaluate(img => {
		img.loading = 'eager';
		return img.decode();
	});
	// Select without moving focus so aria-pressed signals that decode has finished.
	const gold = page.locator('.hscl-versions [data-kind="golden"]');
	await gold.evaluate(button => button.click());
	await page.waitForSelector('.hscl-versions [data-kind="golden"][aria-pressed="true"]');
	check(await fallback.evaluate(el => el === document.activeElement && el.parentElement.open) &&
		Math.abs(await nextTop() - top) < 1, 'Gold decode preserves the open disclosure, focus and following content');
	await page.keyboard.press('Enter');
	await page.waitForSelector('.hscl-gold-fallback:not([open])');
	check(await fallback.evaluate(el => el === document.activeElement), 'Closed gold summary stays while focused');
	await page.keyboard.press('Shift+Tab');
	await disclosure.waitFor({ state: 'detached' });
}

// Timewarped minions: tab, filters and search keep the same document. Save clean pages for the SEO audit.
await page.goto(base + '/library/battlegrounds/minions/');
await page.evaluate(() => { window.hsclMarker = 1; });
await page.locator('.hscl-kinds a', { hasText: 'Хрономальные существа' }).click();
await page.waitForURL(base + warpPath);
await settled();
check(await marked() && await page.locator('.hscl-card__name').first().textContent() === 'Хрономальный компаньон', 'Timewarped tab opens with the top pick first without a reload');
await pick(page, 'tribe', 'dragon').click();
await page.waitForURL(/tribe=dragon/);
await settled();
await pick(page, 'tier', '5').click();
await page.waitForURL(/tier=5/);
await settled();
await page.locator('input[name="q"]').fill('компаньон');
await page.waitForURL(/q=/);
await settled();
check(await marked() && page.url().includes('tribe=dragon') && page.url().includes('tier=5') && await page.locator('.hscl-card').count() === 1, 'Timewarped tribe, tier and search combine in place');
await page.goto(base + warpPath);
await save(page, 'battlegrounds-timewarped');
check(!await page.locator('.hscl-grid [data-hs-lightbox], .hscl-grid .hscl-card__zoom, .hscl-open-card').count(), 'A timewarped card has one action: its page');
await page.evaluate(() => { window.hsclMarker = 1; });
await page.locator('.hscl-card__link img').first().click();
await page.waitForURL(base + warpCard);
await settled();
check(await marked(), 'A timewarped card opens in place');
await page.locator('.hscl-detail__card .hscl-card__zoom').click();
await page.waitForSelector('dialog.hs-lightbox[open]');
check((await page.locator('dialog.hs-lightbox .hs-lightbox__image').getAttribute('src')).includes('/BG37_Giant_400/normal.webp?v='), 'The timewarped lightbox uses full BG art');
await page.keyboard.press('Escape');
await page.locator('dialog.hs-lightbox[open]').waitFor({ state: 'hidden', timeout: 3000 });
check((await page.locator('h1').textContent()).trim() === 'Хрономальный компаньон', 'Timewarped name leads to the card page');
await page.evaluate(() => {
	const id = 'BG37_Giant_400';
	const path = 'https://api.hs-manacost.ru/v1/renders/' + id + '/';
	const renders = { normal: { 512: { url: path + 'normal_512.webp?v=aaa' } },
		golden: { 512: { url: path + 'golden_512.webp?v=bbb' }, animation: { url: path + 'golden.webm?v=bbb' } } };
	sessionStorage.setItem('hscl:metadata:' + id, JSON.stringify({ data: { id, renders }, expires: Date.now() + 60000 }));
});
await page.route('**/renders/BG37_Giant_400/*_512.webp*', route => route.fulfill({
	contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="256" height="' + (route.request().url().includes('golden') ? 320 : 388) + '"/>'
}));
await page.goto(base + warpCard);
const bgFrame = page.locator('[data-bg-card] .hscl-card__zoom');
await page.waitForSelector('[data-bg-card] [data-kind="normal"][aria-pressed="true"]');
const normalBox = await bgFrame.boundingBox();
await page.locator('[data-bg-card] [data-kind="golden"]').click();
await page.waitForSelector('[data-bg-card] [data-kind="golden"][aria-pressed="true"]');
check(!await page.locator('.hscl-gold-fallback').count(), 'Decoded golden version replaces fallback disclosure');
const goldBox = await bgFrame.boundingBox();
check(normalBox.height === goldBox.height && normalBox.width === goldBox.width &&
	await page.locator('[data-bg-card] video, [data-bg-card] button:not([data-kind])').count() === 0, 'BG variants keep the same box without playback controls');
await save(page, 'battlegrounds-timewarped-card');

await finish();
