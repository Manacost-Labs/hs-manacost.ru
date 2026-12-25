// Card library while an answer is slow: repeated and reverted choices, history, pages, tabs and the keyboard.
import { reaches } from '../support/interaction.mjs';
import { expect } from '@playwright/test';
import { base, check, context, desktopPage, fetches, finish, freshTitle, head, isMarked, isSettled, pick, report, shots } from './suite.mjs';

// Repeated and reverted input while an answer is slow.
const page = await desktopPage({ grid: true });
const settled = () => isSettled(page);
const marked = () => isMarked(page);
await page.goto(`${base}/library/?rank=diamond&period=7`);
const week = page.locator('select[name="period"]');
check(await week.inputValue() === '7' && await week.getAttribute('data-default') === '' && await page.locator('select[name="rank"]').inputValue() === 'diamond', 'Explicit week and rank are retained in the form');
await page.locator('select[name="rank"]').selectOption('legend');
await page.waitForURL(url => !url.searchParams.has('rank') && url.searchParams.get('period') === '7');
await settled();
check(await week.inputValue() === '7', 'Explicit week survives a rank change');
const slowly = async route => { await new Promise(r => setTimeout(r, 900)); await route.continue().catch(() => {}); };
await page.goto(`${base}/library/?view=table`);
const mageTable = url => url.searchParams.get('class') === 'mage' && url.searchParams.get('view') === 'table' && !url.searchParams.has('sort');
await page.route(mageTable, slowly);
await Promise.all([page.waitForRequest(request => mageTable(new URL(request.url()))), pick(page, 'class', 'mage').evaluate(a => a.click())]);
await page.locator('.hscl-order[href*="sort=copies"]').evaluate(a => a.click());
await page.waitForURL(url => url.searchParams.get('sort') === 'copies');
await settled();
check(new URL(page.url()).searchParams.get('class') === 'mage' && await page.locator('.hscl-table').count() === 1, 'Heading keeps pending class filter');
await page.unroute(mageTable);
await page.goto(`${base}/library/`);
await page.waitForLoadState('load');
await page.evaluate(() => { window.hsclMarker = 1; });
let start = await page.evaluate(() => history.length);
const page1 = await page.locator('.hscl-card__name').first().textContent();
await page.route(/\/library\/\?page=2$/, slowly);
await page.locator('a[rel="next"]').first().dblclick();
await page.waitForURL(/page=2/);
await settled();
check(await marked() && await page.locator('.hscl-card__name').first().textContent() !== page1 && await page.evaluate(() => history.length) === start + 1, 'A double click on a page link during a slow answer swaps the list once');
const fullCount = async url => { const other = await context.newPage(); await other.goto(url); const n = await other.locator('.hscl-card').count(); await other.close(); return n; };
check(await page.locator('.hscl-card').count() === await fullCount(`${base}/library/?page=2`), 'The swapped page has every card, appended after the first screen');
await page.unroute(/\/library\/\?page=2$/);
await page.goto(`${base}/library/`);
await page.waitForLoadState('load');
await page.evaluate(() => { window.hsclMarker = 1; });
start = await page.evaluate(() => history.length);
await page.route(/\/library\/\?class=mage$/, slowly);
await pick(page, 'class', 'mage').click();
await page.waitForTimeout(150);
await pick(page, 'class', '').click();
await page.waitForTimeout(1400);
check(page.url() === `${base}/library/` && await page.locator('.hscl-card__name').first().textContent() === page1 && await marked(), 'Choosing a class and going back to all during a slow answer keeps the full list');
check(await page.evaluate(() => !document.documentElement.hasAttribute('data-hscl-busy') && !document.querySelector('#hs-card-library.hscl-loading') && history.length) === start, 'The dropped request leaves no loading state or history entry');
await page.unroute(/\/library\/\?class=mage$/);
await page.route(/\/library\/\?q=ab$/, slowly);
await page.locator('input[name="q"]').pressSequentially('ab', { delay: 30 });
await page.waitForTimeout(400);
await page.locator('input[name="q"]').fill('');
await page.waitForTimeout(1400);
check(page.url() === `${base}/library/` && await page.locator('.hscl-card__name').first().textContent() === page1 && await page.evaluate(() => !document.documentElement.hasAttribute('data-hscl-busy')), 'Typing and clearing the search during a slow answer keeps the full list');
await page.unroute(/\/library\/\?q=ab$/);
// A list still being appended stays whole when a newer choice is reverted.
await pick(page, 'class', 'mage').click();
await page.waitForURL(/class=mage$/);
await page.route(/\/library\/\?class=priest$/, slowly);
await pick(page, 'class', 'priest').click();
await page.waitForTimeout(150);
await pick(page, 'class', 'mage').click();
await page.waitForTimeout(1400);
check(/class=mage$/.test(page.url()) && await page.locator('.hscl-card').count() === await fullCount(`${base}/library/?class=mage`) && await marked(), 'A list interrupted while appending stays whole when the newer choice is reverted');
await page.unroute(/\/library\/\?class=priest$/);
// Back then Forward while the earlier list is still loading: Forward lands on the list on screen and the
// pending answer is dropped. The memory cache is aged past its ten minutes so Back has to load.
await page.goto(`${base}/library/`);
await page.waitForLoadState('load');
await page.evaluate(() => { window.hsclMarker = 1; });
await pick(page, 'class', 'hunter').click();
await page.waitForURL(/class=hunter$/);
await settled();
const hunterFirst = await page.locator('.hscl-card__name').first().textContent();
await page.evaluate(() => { const now = Date.now; Date.now = () => now() + 11 * 60 * 1000; });
await page.route(/\/library\/$/, slowly);
await page.goBack();
await page.waitForTimeout(150);
await page.goForward();
await page.waitForTimeout(1400);
check(/class=hunter$/.test(page.url()) && await page.locator('.hscl-card__name').first().textContent() === hunterFirst && await page.evaluate(() => !document.documentElement.hasAttribute('data-hscl-busy')) && await marked(), 'Back then Forward during a slow answer keeps the list on screen');
await page.unroute(/\/library\/$/);
// A newer choice made and taken back before the new list's first frame: the list on screen still gets its
// address and its history entry.
await page.goto(`${base}/library/`);
await page.waitForLoadState('load');
await page.evaluate(() => { window.hsclMarker = 1; });
start = await page.evaluate(() => history.length);
const allFirst = await page.locator('.hscl-card__name').first().textContent();
await page.route(/\/library\/\?class=priest$/, slowly);
await page.evaluate(first => {
	new MutationObserver((records, observer) => {
		const name = document.querySelector('.hscl-card__name');
		if (name && name.textContent !== first) {
			observer.disconnect();
			document.querySelector('.hscl-icons--class a[href*="class=priest"]').click();
			document.querySelector('.hscl-icons--class a[href*="class=mage"]').click();
		}
	}).observe(document.getElementById('hscl-root'), { childList: true, subtree: true });
}, allFirst);
await pick(page, 'class', 'mage').click();
await page.waitForTimeout(1500);
check(/class=mage$/.test(page.url()) && await page.evaluate(() => history.length) === start + 1 && await page.locator('.hscl-card').count() === await fullCount(`${base}/library/?class=mage`) && await page.evaluate(() => !document.documentElement.hasAttribute('data-hscl-busy')) && await marked(), 'A choice taken back before the first frame leaves the address and history of the list on screen: ' + page.url());
await page.unroute(/\/library\/\?class=priest$/);
// A paginated swap with a slow answer: the page links appear after the last card, nothing on screen shifts
// (a tall window keeps the end of the first cards and the page links on screen).
await page.setViewportSize({ width: 1440, height: 2200 });
await page.goto(`${base}/library/`);
await page.waitForLoadState('load');
await page.evaluate(() => { window.hsclMarker = 1; window.hsclShift = 0; });
await page.route(/\/library\/\?class=mage$/, slowly);
await pick(page, 'class', 'mage').click();
await page.waitForURL(/class=mage$/);
await settled();
await page.waitForTimeout(400);
check(await page.locator('#hscl-results .hscl-pages').count() > 0 && await page.evaluate(() => window.hsclShift) < 0.01 && await marked(), 'A paginated swap after a slow answer shifts nothing: ' + await page.evaluate(() => window.hsclShift));
await page.unroute(/\/library\/\?class=mage$/);
await page.setViewportSize({ width: 1440, height: 1000 });
// One history entry per search: typing more replaces it.
start = await page.evaluate(() => history.length);
await page.locator('input[name="q"]').pressSequentially('Уче', { delay: 30 });
await page.waitForURL(/q=/);
await settled();
await page.waitForTimeout(100);
await page.locator('input[name="q"]').pressSequentially('бная', { delay: 30 });
await page.waitForURL(/q=%D0%A3%D1%87%D0%B5%D0%B1/i);
await settled();
check(await page.evaluate(() => history.length) === start + 1, 'A search typed in steps adds one history entry');

// Type again between saving the old scroll position and pushing the first search.
// Queue the input timer ahead of the pending push without relying on network timing.
{
	const race = await context.newPage();
	await race.goto(`${base}/library/`);
	const before = await race.evaluate(() => {
		const replace = history.replaceState.bind(history);
		replace({ ...history.state, y: -1, hsclOrder: { marker: 42 } }, '', location.href);
		const type = value => {
			const field = document.querySelector('.hscl-filters input[name="q"]');
			field.value = value;
			field.dispatchEvent(new Event('input', { bubbles: true }));
		};
		history.replaceState = (...args) => {
			replace(...args);
			if (location.search || !args[0]?.hscl) return;
			history.replaceState = replace;
			const timer = window.setTimeout;
			window.setTimeout = callback => timer(callback, 0);
			try { type('ab'); } finally { window.setTimeout = timer; }
		};
		type('a');
		return history.length;
	});
	await race.waitForURL(/q=ab/);
	check(await race.evaluate(() => history.length) === before + 1, 'Interrupted search keeps a separate history entry');
	await race.goBack();
	await race.waitForURL(`${base}/library/`);
	check(await race.evaluate(() => history.state?.hsclOrder?.marker === 42 && history.state.y >= 0), 'Back restores the original library order and position');
	await race.close();
	await page.bringToFront();
}

// Back from a card page returns to the filtered list where it was scrolled (the browser restores scroll).
await page.goto(`${base}/library/`);
await pick(page, 'class', 'mage').click();
await page.waitForURL(/class=mage/);
await settled();
await page.evaluate(() => window.scrollTo(0, 900));
await page.waitForTimeout(300);
// The card shown in the middle of the screen, and where it is.
const onScreen = () => page.evaluate(() => { const card = [...document.querySelectorAll('.hscl-card')].find(c => c.getBoundingClientRect().top >= 0); return card ? [card.querySelector('.hscl-card__name').textContent, Math.round(card.getBoundingClientRect().top)] : null; });
const cardLink = page.locator('.hscl-card__link').nth(20);
await cardLink.scrollIntoViewIfNeeded();
await page.waitForTimeout(300);
const seen = await onScreen();
await Promise.all([page.waitForURL(/\/library\/[a-z0-9-]+-\d+\/$/), cardLink.click()]);
await page.goBack();
await page.waitForLoadState('load');
await page.waitForTimeout(500);
let back = await onScreen();
const restored = () => seen && back && seen[0] === back[0] && Math.abs(seen[1] - back[1]) < 40;
// A busy browser may scroll back later than that.
for (let i = 0; i < 100 && !restored(); i++) { await page.waitForTimeout(50); back = await onScreen(); }
check(/class=mage/.test(page.url()) && restored(), 'Back from a card page restores the list where it was: ' + JSON.stringify([seen, back]));

// Pages and tabs.
await page.goto(`${base}/library/`);
await page.evaluate(() => { window.hsclMarker = 1; });
const firstPage = await page.locator('.hscl-card__name').first().textContent();
await page.locator('a[rel="next"]').first().click();
await page.waitForURL(/page=2/);
await settled();
check(await marked() && await page.locator('.hscl-card__name').first().textContent() !== firstPage, 'Next page swaps the cards without a reload');
const tags = await head(page);
check(tags.canonical.join() === base + '/library/?page=2' && (await page.title()).includes('страница 2'), 'The head follows the list page: ' + tags.canonical.join());
check(await page.waitForFunction(() => Math.abs(document.getElementById('hscl-results').getBoundingClientRect().top - 84) <= 2, null, { timeout: 3000 }).then(() => true, () => false), 'The new page starts at the top of the list');
check(await page.waitForFunction(() => /страница 2$/.test(document.getElementById('hscl-live')?.textContent || ''), null, { timeout: 2000 }).then(() => true, () => false), 'Screen readers hear the page number of an unfiltered list: ' + await page.locator('#hscl-live').textContent());
// The focus was in the page links: it lands on the current page in the new ones.
await page.goto(`${base}/library/`);
await page.waitForLoadState('load');
await page.evaluate(() => { window.hsclMarker = 1; });
await page.locator('a[rel="next"]').last().focus();
await page.keyboard.press('Enter');
await page.waitForURL(/page=2/);
await settled();
check(await page.evaluate(() => { const el = document.activeElement; return !!el && el.matches('.hscl-pages [aria-current="page"]') && el.textContent.trim() === '2'; }), 'With the focus in the page links, it lands on the current page: ' + await page.evaluate(() => document.activeElement?.outerHTML.slice(0, 80)));
fetches.length = 0;
const wildTab = page.locator('.hscl-modes a', { hasText: 'Вольный' });
await wildTab.hover();
// The colour transition and the pointer-intent fetch finish independently.
const hoverCheck = 'Hover keeps white text on a dark mode';
await expect.poll(() => wildTab.evaluate(link => {
	const style = getComputedStyle(link);
	return {
		hovered: link.matches(':hover:not([aria-current])'),
		moving: link.getAnimations().some(animation => ['color', 'background-color'].includes(animation.transitionProperty)),
		background: style.backgroundColor,
		color: style.color,
	};
}), { message: hoverCheck, timeout: 3000 }).toEqual({
	hovered: true, moving: false, background: 'rgb(36, 83, 108)', color: 'rgb(255, 255, 255)',
});
report.checks.push(hoverCheck);
const prefetchCheck = 'Hovering a tab prefetches it';
await expect.poll(() => fetches.some(u => u.endsWith('/library/wild/')), { message: prefetchCheck, timeout: 3000 }).toBe(true);
report.checks.push(prefetchCheck);
const prefetched = fetches.length;
await wildTab.click();
await page.waitForURL(`${base}/library/wild/`);
await settled();
check(fetches.length === prefetched && await marked(), 'The prefetched tab opens without another request or a reload: ' + JSON.stringify(fetches));
check((await page.locator('h1').textContent()).includes('Вольного') && await page.locator('.hscl-modes [aria-current="page"]').textContent() === 'Вольный', 'Wild tab shows the Wild list');
check(await page.title() === await freshTitle(`${base}/library/wild/`), 'Tab title follows');
check(await reaches(page, () => {
	const bar = document.querySelector('.hscl-modes .hscl-tabbar').getBoundingClientRect();
	const tab = document.querySelector('.hscl-modes a[aria-current]').getBoundingClientRect();
	return ['left', 'width', 'height', 'bottom'].every(side => Math.abs(bar[side] - tab[side]) < 1.5);
}), 'The selection fills the current tab');
await page.screenshot({ path: `${shots}/wild-after-tab.png`, animations: 'disabled' });
// Slow answers show the loading state over the old list.
await page.route(/\/library\/wild\/\?class=hunter/, async route => { await new Promise(r => setTimeout(r, 900)); await route.continue(); });
await pick(page, 'class', 'hunter').click();
await page.waitForSelector('#hs-card-library.hscl-loading[aria-busy="true"]');
check(await page.locator('.hscl-results .hscl-card').first().evaluate(card => getComputedStyle(card, '::before').content !== 'none'), 'Slow responses paint a skeleton in the existing card grid');
await page.screenshot({ path: `${shots}/wild-loading.png` });
await page.waitForURL(/class=hunter/);
await settled();
check(await page.locator('#hs-card-library[aria-busy]').count() === 0 && await marked(), 'Loading state while a slow answer comes, then the list');
await page.unroute(/\/library\/wild\/\?class=hunter/);
await page.waitForFunction(() => document.getElementById('hscl-live')?.textContent.includes('Найдено'), null, { timeout: 2000 }).catch(() => {});
check((await page.locator('#hscl-live').textContent()).includes('Найдено'), 'A status tells screen readers what the list shows: ' + await page.locator('#hscl-live').textContent());
// The newest choice wins over a slower earlier answer, with one history entry, and nothing shifts meanwhile.
await page.route(url => url.pathname === '/library/wild/' && url.search === '?class=druid', async route => { await new Promise(r => setTimeout(r, 1200)); await route.continue().catch(() => {}); });
const entries = await page.evaluate(() => history.length);
await page.evaluate(() => { window.hsclShift = 0; });
await pick(page, 'class', 'druid').click();
await page.waitForTimeout(150);
await page.locator('select[name="type"]').selectOption({ index: 1 });
await page.waitForURL(url => /class=druid/.test(url) && /type=/.test(url));
await settled();
await page.waitForTimeout(1500);
check(/class=druid/.test(page.url()) && /type=/.test(page.url()) && await page.locator('select[name="type"]').inputValue() !== '' && await marked(), 'A slow earlier answer never replaces the newer choice: ' + page.url());
check(await page.evaluate(() => history.length) === entries + 1, 'The superseded request adds no history entry');
check(await page.evaluate(() => window.hsclShift) < 0.01, 'Nothing shifts with a slow answer: ' + await page.evaluate(() => window.hsclShift));
await page.unroute(/\/library\/wild\/\?class=druid$/);
// The frame budget of a swap is measured in a container of its own: tests/card-library/perf.mjs.

// Keyboard: the mode switch and filters are reachable and show focus.
await page.goto(`${base}/library/`);
await page.locator('.hscl-modes a').first().focus();
await page.keyboard.press('Tab');
check(await page.evaluate(() => document.activeElement?.textContent) === 'Вольный', 'Tab moves along the mode switch');
check(await page.evaluate(() => { const s = getComputedStyle(document.activeElement); return s.outlineStyle !== 'none' && parseFloat(s.outlineWidth) >= 2; }), 'Focus is visible');
await page.locator('input[name="q"]').focus();
await page.keyboard.press('Tab');
check(await page.evaluate(() => document.activeElement?.getAttribute('name')) === 'type', 'Tab reaches the type filter after search');

await finish();
