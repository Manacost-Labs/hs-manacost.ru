// Archetype lists at widths from 320 to 1440 px, the phone table and the search.
import { afterSwap, base, check, context, finish, fixture, overflow, page, rows, shots, swapsOf } from './suite.mjs';

// Widths: list and detail never scroll sideways, whichever way the decks are shown; the table scrolls inside its frame.
const detail = `/archetypes/${fixture.top.slug}/`;
for (const [path, decks] of [['/archetypes/', ''], [detail, 'deckview'], [detail, 'cards']]) {
	await page.goto(base + path);
	if (decks) {
		await page.locator(`#hs-arch-decks [data-view="${decks}"]`).click();
		await page.waitForFunction(() => !document.querySelector('#hs-arch-decks .deck-card.is-staged'));
	}
	for (const width of [320, 390, 768, 1024, 1440]) {
		await page.setViewportSize({ width, height: 900 });
		await page.waitForTimeout(150);
		check(await overflow(page) <= 0, `No horizontal scroll on ${path} ${decks} at ${width}px`);
		const name = decks ? 'detail' : 'list';
		if (name === 'detail' && width <= 390) {
			const facts = page.locator('.hs-arch-summary dl > div');
			check(await facts.evaluateAll(items => items[0].offsetTop === items[1].offsetTop), `Summary starts with two metrics at ${width}px`);
		}
		if (name === 'detail') {
			// The hero: a loaded picture that fills a band of the common height; its head is below the top, right of the title.
			const hero = await page.locator('.hs-cat-head__scene img').evaluate(img => {
				const band = img.closest('.hs-cat-head').getBoundingClientRect();
				const art = img.getBoundingClientRect();
				const place = (name, otherwise) => parseFloat(getComputedStyle(img).getPropertyValue(name) || otherwise);
				const x = art.left + place('--x', 0.5) * art.width;
				return {
					loaded: img.naturalWidth > 0, height: band.height, head: Math.round(art.top + place('--y', 0.15) * art.height - band.top),
					inside: x > band.left + band.width / 2 && x < band.right - 40,
					filled: art.top + place('--t', 0.14) * art.height <= band.top + 1 && art.top + place('--b', 0.86) * art.height >= band.bottom - 1,
				};
			});
			check(hero.loaded && hero.inside && hero.filled && hero.head >= 0 && hero.head <= 60 && hero.height === (width < 768 ? 176 : 224), `The hero stands in the masthead at ${width}px: ${JSON.stringify(hero)}`);
			const crumbs = await page.locator('.hs-cat-head__crumbs > :visible').allInnerTexts();
			check(width < 768 ? crumbs.join() === 'Архетипы' : crumbs.length === 7, `Phones show only the way back to the list: ${crumbs.join(' ')}`);
		}
		await page.screenshot({ path: `${shots}/${name}${decks && `-${decks}`}-${width}.png` });
	}
}
await page.setViewportSize({ width: 390, height: 900 });
await page.goto(`${base}/archetypes/`);
const taps = await page.locator('#hs-archetypes .hs-arch-classes a').evaluateAll(items => items.map(item => item.getBoundingClientRect().height));
check(taps.every(height => height >= 44), 'Class crests are large enough to tap');
// Phone panel: compact crests, every rank and period in view instead of a scrolling row.
for (const width of [320, 390]) {
	await page.setViewportSize({ width, height: 900 });
	await page.waitForTimeout(150);
	check(await rows(page).first().locator('th + td').evaluate(cell =>
		cell.getBoundingClientRect().right <= cell.closest('.hs-arch-scroll').getBoundingClientRect().right
	), `Win rate is visible before scrolling at ${width}px`);
	check(await page.locator('.hs-arch-switch__group').first().locator('li').evaluateAll(items =>
		items.length !== 4 || items[2].offsetTop === items[3].offsetTop
	), `The last rank is not alone at ${width}px`);
	check(await page.locator('#hs-archetypes .hs-arch-switch li > :is(a, span)').evaluateAll(items =>
		items.length > 0 && items.every(item => item.offsetHeight >= 44)
	), `Rank and period controls retain phone touch targets at ${width}px`);
	const strip = await page.locator('#hs-archetypes .hs-arch-classes ul').evaluate(list => list.getBoundingClientRect().height);
	check(strip <= (width < 360 ? 340 : 290), `Class strip is compact at ${width}px: ${Math.round(strip)}px`);
	const crests = await page.locator('#hs-archetypes .hs-arch-classes a').evaluateAll(links => links.map(link => [link.querySelector('img, .hs-arch-classes__all')?.getBoundingClientRect().width || 0, link.getAttribute('title') || link.textContent.trim()]));
	check(crests.every(([size, name]) => size >= 30 && name !== ''), `Every class is a named crest at ${width}px`);
	const hidden = await page.locator('#hs-archetypes .hs-arch-switch ul').evaluateAll(lists => lists.filter(list => list.scrollWidth > list.clientWidth + 1 || [...list.querySelectorAll('li')].some(item => item.getBoundingClientRect().right > document.documentElement.clientWidth)).length);
	check(hidden === 0, `Every rank and period option is in view at ${width}px`);
}
await page.setViewportSize({ width: 390, height: 900 });
// The phone table shows the name, the win rate and one more number without any extra tap.
const shown = () => rows(page).evaluateAll(list => list.map(row => [...row.children].map((cell, i) => cell.checkVisibility() ? i : '').join('')).join());
const everyRow = columns => Array(fixture.standard).fill(columns).join();
check(await shown() === everyRow('123'), 'Name, win rate and popularity stand in every row: ' + await shown());
check(await rows(page).evaluateAll(list => list.every(row => {
	const lines = [...row.children].filter(cell => cell.checkVisibility()).map(cell => cell.getBoundingClientRect());
	return new Set(lines.map(box => Math.round(box.top))).size === 1 && lines.at(-1).right <= document.documentElement.clientWidth;
})), 'The numbers of a row share its line and fit the viewport');
await page.goto(`${base}/archetypes/?sort=games`);
check(await shown() === everyRow('124'), 'Sorting by games shows the games: ' + await shown());

// Search filters the rows in place: no request, no reload; the address keeps the query for sharing.
await page.setViewportSize({ width: 1440, height: 1000 });
await page.goto(`${base}/archetypes/`);
check(await page.locator('#hs-archetypes .hs-arch-table[data-hs-arch-sortable] tbody .hs-arch-thumb').count() === fixture.standard, 'Every row has its archetype art or crest');
check(await page.locator('#hs-archetypes .hs-arch-thumb img').evaluateAll(list => list.every(img => img.getAttribute('width') && img.getAttribute('height'))), 'Row images are sized');
check(await page.locator('#hs-archetypes .hs-arch-switch').getByText('Ранг', { exact: true }).count() === 0, 'No bare rank and period labels');
const searched = [];
page.on('request', request => { if (request.resourceType() === 'document' || request.resourceType() === 'fetch') searched.push(request.url()); });
await page.evaluate(() => { window.hsMarker = 'kept'; });
await page.locator('#hs-arch-q').fill('друид');
await page.waitForFunction(() => document.querySelectorAll('#hs-archetypes tbody tr.is-unmatched').length > 0);
// Names and class names are searched: «друид» finds Russian names and English-named Druid archetypes.
const found = await rows(page).filter({ visible: true }).evaluateAll(list => list.map(row => row.getAttribute('data-search') || ''));
check(found.length >= 2 && found.length < fixture.standard && found.every(text => text.includes('друид')), 'Search narrows the rows: ' + found.length);
await page.locator('#hs-arch-q').press('Enter');
await page.waitForTimeout(200);
check(searched.length === 0 && await page.evaluate(() => window.hsMarker) === 'kept' && /[?&]q=/.test(page.url()), 'Search needs no request or reload: ' + searched.join(', '));
await page.locator('#hs-arch-q').fill('');
await page.waitForFunction(() => document.querySelectorAll('#hs-archetypes tbody tr.is-unmatched').length === 0);
check(await rows(page).filter({ visible: true }).count() === fixture.standard, 'Clearing the search shows every row');
const served = await (await context.request.get(`${base}/archetypes/?q=${encodeURIComponent('друид')}`)).text();
check((served.match(/<tr data-class="[^"]*" data-search="[^"]*">/g) || []).length === found.length && (served.match(/class="is-unmatched"/g) || []).length === fixture.standard - found.length, 'The search address keeps every row and marks the others on the server');
// A page loaded with a search widens again when the field is cleared.
await page.goto(`${base}/archetypes/?q=${encodeURIComponent('друид')}`);
check(await page.locator('#hs-arch-q').inputValue() === 'друид' && await rows(page).filter({ visible: true }).count() === found.length, 'A search address opens narrowed');
await page.locator('#hs-arch-q').fill('');
await page.waitForFunction(() => document.querySelectorAll('#hs-archetypes tbody tr.is-unmatched').length === 0);
check(await rows(page).filter({ visible: true }).count() === fixture.standard && !/[?&]q=/.test(page.url()), 'Clearing a loaded search shows every row');
// A search survives a swap and still clears in place; the class filter works on top of it.
await page.locator('#hs-arch-q').fill('друид');
await page.waitForFunction(() => document.querySelectorAll('#hs-archetypes tbody tr.is-unmatched').length > 0);
let swaps = await swapsOf(page);
await page.locator('#hs-archetypes .hs-arch-switch').getByRole('link', { name: 'Легенда', exact: true }).click();
await afterSwap(page, swaps);
const legendAll = await rows(page).count();
check(/[?&]q=/.test(page.url()) && await page.locator('#hs-arch-q').inputValue() === 'друид' && await rows(page).filter({ visible: true }).count() < legendAll, 'A search stays applied after a rank swap');
await page.locator('#hs-arch-q').fill('');
await page.waitForFunction(() => document.querySelectorAll('#hs-archetypes tbody tr.is-unmatched').length === 0);
check(await rows(page).filter({ visible: true }).count() === legendAll && !/[?&]q=/.test(page.url()), 'Clearing a search after a swap shows every row');
await page.locator('#hs-arch-q').fill('жрец');
await page.waitForFunction(() => document.querySelectorAll('#hs-archetypes tbody tr.is-unmatched').length > 0);
await page.locator('#hs-arch-q').fill('');
await page.waitForFunction(() => document.querySelectorAll('#hs-archetypes tbody tr.is-unmatched').length === 0);
check(await rows(page).filter({ visible: true }).count() === legendAll, 'A second search after a swap also clears');
// A search address keeps its search through a filter swap: the server links carry it.
const druidQ = `q=${encodeURIComponent('друид')}`;
await page.goto(`${base}/archetypes/?${druidQ}`);
check(await page.locator('#hs-archetypes .hs-arch-switch a').evaluateAll((links, q) => links.every(link => link.href.includes(q)), druidQ), 'Filter links of a search address keep the search');
swaps = await swapsOf(page);
await page.locator('#hs-archetypes .hs-arch-switch').getByRole('link', { name: 'Топ легенды', exact: true }).click();
await afterSwap(page, swaps);
check(/rank=top/.test(page.url()) && page.url().includes(druidQ) && await page.locator('#hs-arch-q').inputValue() === 'друид' && await rows(page).filter({ visible: true }).count() < await rows(page).count(), 'A loaded search survives a rank swap');
// A typed search survives two swaps in a row: rank, then period from the links the first swap put in.
await page.goto(`${base}/archetypes/`);
await page.locator('#hs-arch-q').fill('друид');
await page.waitForFunction(() => document.querySelectorAll('#hs-archetypes tbody tr.is-unmatched').length > 0);
for (const name of ['Легенда', 'Неделя']) {
	swaps = await swapsOf(page);
	await page.locator('#hs-archetypes .hs-arch-switch').getByRole('link', { name, exact: true }).click();
	await afterSwap(page, swaps);
}
check(/period=week/.test(page.url()) && page.url().includes(druidQ) && await page.locator('#hs-arch-q').inputValue() === 'друид' && await rows(page).filter({ visible: true }).count() < await rows(page).count(), 'A typed search survives a rank and then a period swap');
// A class filter that leaves no row of the search shows the empty note; «all classes» hides it again.
const otherClass = await rows(page).evaluateAll(list => {
	const matched = new Set(list.filter(row => !row.classList.contains('is-unmatched')).map(row => row.getAttribute('data-class')));
	return list.map(row => row.getAttribute('data-class')).find(name => !matched.has(name)) || '';
});
const otherLink = page.locator(`#hs-archetypes .hs-arch-classes a[href*="class=${otherClass}"]`);
if (otherClass && await otherLink.count() === 1) {
	await otherLink.click();
	await page.waitForFunction(() => !document.querySelector('#hs-archetypes .is-filtering') && !document.querySelector('#hs-archetypes [data-hs-arch-nomatch]').hidden);
	check(await rows(page).filter({ visible: true }).count() === 0, 'A class without search results shows the empty note');
	await page.locator('#hs-archetypes .hs-arch-classes a[title="Все классы"]').click();
	await page.waitForFunction(() => document.querySelector('#hs-archetypes [data-hs-arch-nomatch]').hidden);
	check(await rows(page).filter({ visible: true }).count() > 0, '«All classes» brings the found rows back');
} else {
	check(false, 'The fixture has a class without druid rows: ' + otherClass);
}
// Typing during a slow swap: the field keeps what is typed and the address follows it.
await page.route(/rank=top/, async route => { await new Promise(resolve => setTimeout(resolve, 900)); await route.continue().catch(() => {}); });
swaps = await swapsOf(page);
await page.locator('#hs-archetypes .hs-arch-switch').getByRole('link', { name: 'Топ легенды', exact: true }).click();
await page.locator('#hs-arch-q').focus();
await page.locator('#hs-arch-q').fill('жрец');
await afterSwap(page, swaps);
await page.unroute(/rank=top/);
check(await page.locator('#hs-arch-q').inputValue() === 'жрец' && page.url().includes(`q=${encodeURIComponent('жрец')}`) && (await rows(page).filter({ visible: true }).evaluateAll(list => list.map(row => row.getAttribute('data-search') || ''))).every(text => text.includes('жрец')), 'Typing during a swap is kept: ' + page.url());
// A phone reads the hidden columns in a line of its own: under the name, over nothing else, inside the table.
await page.goto(`${base}/archetypes/`);
for (const width of [320, 390]) {
	await page.setViewportSize({ width, height: 900 });
	const lines = await rows(page).evaluateAll(list => list.filter(row => row.getBoundingClientRect().height).map(row => {
		const line = row.querySelector('.hs-arch-phone').getBoundingClientRect();
		const above = [row.querySelector('.hs-arch-name'), ...row.querySelectorAll('.hs-arch-table__num')].map(node => {
			const range = document.createRange();
			range.selectNodeContents(node);
			return range.getBoundingClientRect().bottom;
		});
		return { text: row.querySelector('.hs-arch-phone').textContent, free: line.top - Math.max(...above), right: row.getBoundingClientRect().right - line.right, height: line.height };
	}));
	check(lines.length > 5 && lines.every(line => /игр/.test(line.text) && line.height > 0 && line.free >= 0 && line.right >= 0), `The line under the name fits at ${width}px: ${JSON.stringify(lines.filter(line => line.free < 0 || line.right < 0).slice(0, 3))}`);
}
await page.setViewportSize({ width: 768, height: 900 });
check(await page.locator('#hs-archetypes .hs-arch-phone').filter({ visible: true }).count() === 0, 'Wider screens keep the columns and hide the line');
await page.setViewportSize({ width: 390, height: 900 });

await finish();
