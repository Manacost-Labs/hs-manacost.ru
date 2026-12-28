// An archetype page: the way back to the list, decks, mulligan, matchups, touch, and the pages that lead here.
import { reaches } from '../support/interaction.mjs';
import { readFileSync } from 'node:fs';
import { afterSwap, base, browser, check, finish, fixture, head, overflow, page, rows, shots, swapsOf } from './suite.mjs';

// Back from an archetype page returns to the scrolled list position.
await page.setViewportSize({ width: 1440, height: 600 });
await page.goto(`${base}/archetypes/`);
await page.evaluate(() => window.scrollTo(0, 700));
await page.waitForTimeout(200);
const scrolled = await page.evaluate(() => window.scrollY);
check(await page.evaluate(() => history.scrollRestoration) === 'auto', 'The browser keeps its own scroll restoration');
await rows(page).nth(3).locator('a.hs-arch-name').click();
await page.waitForURL(/\/archetypes\/[a-z0-9-]+\/$/);
await page.goBack();
await page.waitForURL(`${base}/archetypes/`);
await page.waitForTimeout(400);
await reaches(page, y => Math.abs(scrollY - y) < 40, scrolled);
const restored = await page.evaluate(() => window.scrollY);
check(scrolled > 300 && Math.abs(restored - scrolled) < 40, `Back from an archetype page restores the list scroll: ${scrolled} -> ${restored}`);
// In-page back after a swap restores the scroll of that entry.
let swaps = await swapsOf(page);
await page.locator('#hs-archetypes .hs-arch-switch').getByRole('link', { name: 'Неделя', exact: true }).click({ noWaitAfter: true });
await afterSwap(page, swaps);
const listY = await page.evaluate(() => history.state && history.state.y);
const before = await page.evaluate(() => window.scrollY);
await page.evaluate(() => window.scrollTo(0, 0));
swaps = await swapsOf(page);
await page.goBack();
await afterSwap(page, swaps);
await page.waitForTimeout(200);
await reaches(page, y => Math.abs(scrollY - y) < 40, before);
const inPage = await page.evaluate(() => window.scrollY);
check(before > 100 && Math.abs(inPage - before) < 40, `In-page back restores the scroll of its entry: ${before} -> ${inPage} (state ${listY})`);
await page.setViewportSize({ width: 1440, height: 1000 });

// The fixture is offline. Supply a portrait at its native size for the geometry check.
// The touch scenario below still exercises an unavailable strip.
await page.route(/art\.hearthstonejson\.com\/v1\/tiles\//, route => route.fulfill({
	contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="256" height="59"><rect width="256" height="59" fill="#758"/></svg>',
}));
// A choice of the old switch must not override the new default.
await page.evaluate(() => localStorage.setItem('hs-decks-view-v2', 'cards'));
await page.goto(`${base}/archetypes/`);
await rows(page).first().locator('a.hs-arch-name').click();
await page.waitForURL(`${base}/archetypes/${fixture.top.slug}/`);
check((await page.locator('h1').textContent()).includes(fixture.top.name), 'Detail heading');
for (const id of ['hs-arch-ranks', 'hs-arch-decks', 'hs-arch-mulligan', 'hs-arch-matchups', 'hs-arch-history']) {
	check(await page.locator(`#${id}`).count() === 1, `Detail section ${id}`);
}
check(await page.locator('#hs-archetypes .hs-arch-section:empty, #hs-archetypes .hs-arch-table tbody:empty').count() === 0, 'No empty sections');
const meta = await head(page);
check(meta.canonical[0].endsWith(`/archetypes/${fixture.top.slug}/`) && !meta.robots.includes('noindex'), 'Detail canonical and indexable');
check((await page.title()).includes(fixture.top.name) && (await page.locator('.hs-cat-head__crumbs').textContent()).includes('Архетипы') && meta.schema.includes('"BreadcrumbList"') && meta.schema.includes('"about"'), 'Detail title, breadcrumbs and schema');
check(await page.locator('#hs-arch-site, a[href="#hs-arch-site"]').count() === 0 && await page.locator('#hs-archetypes a[href*="/deck-archetype/"]').count() === 0, 'Decks are embedded without duplicate archive links');
check(await page.locator(`#hs-archetypes a[href="${fixture.deck}"]`).count() === 0, 'Matching local posts do not replace imported builds');
// Table of contents jumps to a section.
await page.locator('#hs-archetypes .hs-arch-toc a[href="#hs-arch-matchups"]').click();
check(page.url().endsWith('#hs-arch-matchups'), 'Table of contents jumps to the section');
// Without a rendered Deckview image, the original linked card tiles remain available.
const builds = page.locator('#hs-arch-decks .hs-arch-builds .deck-card');
check(await page.locator('#hs-arch-decks .hs-arch-builds[data-hs-decks-embed]:not(.hs-view-list)').count() === 1 && await builds.count() >= 2, 'Builds open as feed cards by default, as the feed does');
check(await builds.first().evaluate(card => card.closest('.hs-view-deckview') &&
	getComputedStyle(card.parentElement).gridTemplateColumns.split(' ').length === 3), 'Desktop Deckview has three columns on archetype pages');
check(await builds.first().locator('.deck-image--cards .hs-alg-tiles .hs-alg-tile').count() >= 10 && await builds.first().locator('.deck-image--cards .hs-alg-tile').first().isVisible(), 'A build card lists its cards as card tiles');
check(await page.locator('#hs-archetypes .hs-alg-tile__cost:empty').count() === 0, 'Every card tile shows its mana cost');
check(await builds.first().locator('.deck-image--cards .hs-alg-tile').first().evaluate(row => {
	const art = row.querySelector('.hs-alg-tile__art');
	const name = row.querySelector('.hs-alg-tile__name');
	const share = art.offsetWidth / row.clientWidth;
	return art.src.includes('/v1/tiles/') && share >= .58 && share <= .66 &&
		art.offsetHeight === row.clientHeight && getComputedStyle(art).objectFit === 'cover' &&
		name.clientHeight >= name.scrollHeight && name.getBoundingClientRect().right <= row.getBoundingClientRect().right;
}), 'Compact deck rows preserve the panoramic portrait and keep the label inside the row');
check((await builds.first().locator('.deck-title').textContent()).includes('Самая популярная сборка') && /С картой «|Сборка \d/.test(await builds.nth(1).locator('.deck-title').textContent()), 'Builds are named');
check(await builds.first().locator('.deck-meta .deck-mode').textContent() === 'Стандарт' && /%/.test(await builds.first().locator('.deck-stat-winrate-value').textContent()), 'Build cards show the format and winrate');
const viewSwitch = page.getByRole('group', { name: 'Вид колод', exact: true });
check((await viewSwitch.getByRole('button').allTextContents()).join('|') === 'Картинки|Плитки|Список', 'The view switch has the feed order and labels');
// The full feed can temporarily load without the common palette during deployment.
check(await viewSwitch.evaluate(group => {
	return [group.className, 'hs-view-toggle'].every(classes => {
		const copy = group.cloneNode(true);
		copy.className = classes;
		copy.style.setProperty('--hs-filter-current', 'initial');
		group.after(copy);
		// The mark under the label of the pressed button gives the colour (hs-decks-front.css).
		const pressed = copy.querySelector('[aria-pressed="true"]'), other = copy.querySelector('[aria-pressed="false"]');
		const mark = getComputedStyle(pressed, '::before'), label = getComputedStyle(pressed).color;
		const readable = mark.content !== 'none' && mark.position === 'absolute' && mark.backgroundColor !== 'rgba(0, 0, 0, 0)' &&
			mark.backgroundColor !== label && label !== getComputedStyle(other).color &&
			getComputedStyle(other, '::before').content === 'none';
		copy.remove();
		return readable;
	});
}), 'Selected view stays legible when the shared colour is unavailable');
await page.locator('#hs-arch-decks .deck-code-field .copy-code-btn').first().click();
await page.locator('#hs-arch-decks .copy-code-btn.copy-success').first().waitFor();
check((await page.evaluate(() => navigator.clipboard.readText())).startsWith('AAE'), 'Deck code is on the clipboard');
// The frame budget of the view switch and the lightbox is measured in a container of its own: tests/archetypes/perf.mjs.
const listButton = viewSwitch.getByRole('button', { name: 'Список' });
await listButton.press('Enter');
check(await listButton.evaluate(button => button === document.activeElement && button.getAttribute('aria-pressed') === 'true'
	&& getComputedStyle(button).outlineStyle !== 'none'), 'Keyboard selection remains focused and visibly pressed');
// The cards switch one per frame from the next frame on (archetypes.js); wait for the first one.
await page.waitForFunction(() => !document.querySelector('#hs-arch-decks .hs-arch-builds .deck-card.is-staged'));
check(await page.locator('#hs-arch-decks .deck-list-row').first().isVisible() && await page.locator('#hs-arch-decks .deck-list-row .deck-list-curve').count() >= 2 && !(await page.locator('#hs-arch-decks .deck-image--cards').first().isVisible()), 'The list view shows feed rows with a mana curve');
check(await page.locator('#hs-arch-decks .hs-arch-builds.hs-view-list').count() === 1 && await page.evaluate(() => localStorage.getItem('hs-decks-view-v3')) === 'list', 'One switch sets every archetype deck block and remembers the choice');
await page.waitForFunction(() => !document.querySelector('#hs-archetypes .deck-card.is-staged'));
check(await page.locator('#hs-arch-decks .deck-list-row').evaluateAll(list => list.every(row => row.getBoundingClientRect().height > 0)), 'Every row is shown once the switch has gone through the cards');
await page.reload();
await page.waitForTimeout(500);
check(await page.locator('#hs-arch-decks .hs-arch-builds.hs-view-list').count() === 1 && await page.locator('#hs-arch-decks [data-view="list"]').getAttribute('aria-pressed') === 'true', 'The remembered view is applied on load');
await page.locator('#hs-arch-decks [data-view="cards"]').click();
await page.waitForFunction(() => !document.querySelector('#hs-arch-decks .deck-card.is-staged'));
check(await page.locator('#hs-arch-decks .deck-image--cards').first().isVisible(), 'The switch returns to cards');

check(await builds.first().evaluate(card => getComputedStyle(card, '::before').content === 'none' &&
	getComputedStyle(document.querySelector('.hs-arch-summary'), '::before').content === 'none' &&
	getComputedStyle(document.querySelector('#hs-arch-decks .hs-arch-section__head')).backgroundImage === 'none'), 'No stripes on the summary, heading or deck');
const pager = page.locator('#hs-arch-decks .hs-arch-all');
await page.locator('#hs-arch-decks [data-view="list"]').click();
await pager.evaluate(nav => {
	window.pagerDocument = true;
	const next = nav.querySelector('[data-step="1"]');
	next.click();
	next.click();
});
await page.waitForURL(/builds=3#/);
check(await page.evaluate(() => window.pagerDocument) && await builds.count() === 1 && await builds.first().locator('.deck-list-row').isVisible(), 'Two quick clicks reach the last page in place and preserve list mode');
await page.goBack();
await page.waitForFunction(() => document.querySelectorAll('#hs-arch-decks .deck-card').length === 6);
check(!page.url().includes('builds=') && await page.evaluate(() => window.pagerDocument), 'Back restores the initial page without reloading');
await pager.locator('[data-step="1"]').click();
await page.waitForURL(/builds=2#/);
const restoredBuilds = await pager.evaluate(nav => new Promise(resolve => {
	window.addEventListener('popstate', () => {
		nav.querySelector('[data-step="1"]').click();
		resolve(nav.dataset.page === '2' && new URL(location.href).searchParams.get('builds') === '2');
	}, { once: true });
	history.back();
}));
check(restoredBuilds, 'Next immediately after Back keeps the visible builds and URL in sync');
await page.locator('#hs-arch-decks [data-view="cards"]').click();

// Mulligan: card tiles with Russian names and the change beside them; a tile opens the site lightbox.
const cardNames = await page.locator('#hs-arch-mulligan .hs-alg-tile__name').allTextContents();
check(cardNames.length > 10 && cardNames.includes('Озарение') && !cardNames.includes('Innervate'), 'Mulligan card names are Russian, also where the API lacks them');
check(await page.locator('#hs-arch-mulligan .hs-arch-mull li > .hs-alg-tile + .hs-arch-mull__n').count() >= 2 && await page.locator('#hs-arch-mulligan .hs-arch-table--cards tbody th .hs-alg-tile').count() > 10, 'Mulligan lists and the card table use card tiles, the numbers outside them');
const tile = page.locator('#hs-arch-mulligan .hs-arch-mull .hs-alg-tile').first();
const tileBox = await tile.evaluate(node => { const style = getComputedStyle(node); return { height: node.getBoundingClientRect().height, display: style.display, gem: getComputedStyle(node.querySelector('.hs-alg-tile__cost')).backgroundColor }; });
check(tileBox.display === 'flex' && tileBox.height === 28 && tileBox.gem !== 'rgba(0, 0, 0, 0)', 'Tiles take the shared tile style: ' + JSON.stringify(tileBox));
await tile.scrollIntoViewIfNeeded();
const sharedTile = node => {
	const style = getComputedStyle(node);
	return node.classList.contains('hs-card-tooltip') && style.display === 'flex' && style.fontStyle === 'normal' &&
		style.backgroundColor === 'rgb(25, 33, 44)' && style.borderWidth === '1px' && node.clientHeight === 26;
};
for (const target of [tile, page.locator('.hs-arch-table--cards .hs-alg-tile').first()]) {
	await target.hover();
	check(await target.evaluate(sharedTile), 'Mouse preview preserves the shared tile');
	await page.locator('.hs-tooltip-box.is-visible').first().waitFor();
	await page.keyboard.press('Escape');
	await page.locator('.hs-tooltip-box.is-visible').first().waitFor({state: 'hidden'});
}
await tile.focus();
await page.keyboard.press('Tab');
check(await page.locator('#hs-arch-mulligan .hs-alg-tile:focus-visible').evaluate(sharedTile), 'Keyboard preview preserves the shared tile');
await page.keyboard.press('Escape');
await tile.click();
await page.waitForFunction(() => /\/renders\/[A-Za-z0-9_]+\/normal_512\.webp\?v=/.test(document.querySelector('dialog[open] .hs-lightbox__image')?.getAttribute('src') || ''), null, { timeout: 15000 });
check(await page.locator('#image-modal:visible').count() === 0 && new URL(page.url()).pathname === `/archetypes/${fixture.top.slug}/`, 'A tile opens the full card in the site lightbox, not a new page');
await page.keyboard.press('Escape');
await page.waitForFunction(() => !document.querySelector('dialog[open].hs-lightbox'));

// Touch, and the card CDN out of reach (as from Russia): tiles keep their colour without broken images.
// Embedded decks send no feed views and keep the feed paging off.
const touch = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });
const tapPage = await touch.newPage();
await tapPage.route(/art\.hearthstonejson\.com\/v1\/(?:tiles|256x)\//, route => route.abort());
const feedViews = [];
tapPage.on('request', request => { if (/admin-ajax\.php/.test(request.url()) && /deck_view/.test(request.postData() || '')) feedViews.push(request.postData()); });
await tapPage.goto(`${base}/archetypes/${fixture.top.slug}/`);
// Some 256×59 strips have a white band through column 88. Check the painted pixels
// against the dark tile itself, including the seam between two rows on a white page.
async function checkDeckSeams(screen, list) {
	const sample = await screen.context().newPage();
	await sample.setContent('<meta name="viewport" content="width=device-width">' + await list.evaluate(ul => {
		const copy = ul.cloneNode(false);
		copy.style.width = 'min(100%, 328px)';
		const row = ul.querySelector('.hs-alg-tile__count').closest('li').cloneNode(true);
		row.querySelector('.hs-alg-tile__name').textContent = '';
		const art = row.querySelector('img.hs-alg-tile__art');
		art.loading = 'eager';
		art.style.removeProperty('visibility');
		art.src = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="256" height="59"><rect width="90" height="59" fill="white"/><rect x="90" width="166" height="59" fill="red"/></svg>');
		const single = row.cloneNode(true);
		single.querySelector('.hs-alg-tile__count').remove();
		copy.append(row, single);
		return copy.outerHTML;
	}));
	await sample.addStyleTag({ content: readFileSync('wordpress/mu-plugins/hs-card-tile/tile.css', 'utf8') });
	const deck = sample.locator('ul.hs-alg-tiles');
	const png = await deck.screenshot({ animations: 'disabled' });
	const clean = await deck.evaluate(async (ul, data) => {
		const image = await createImageBitmap(new Blob([new Uint8Array(data)], { type: 'image/png' }));
		const ctx = document.createElement('canvas').getContext('2d');
		ctx.canvas.width = image.width;
		ctx.drawImage(image, 0, 0);
		const pixel = (x, y) => ctx.getImageData(x, y, 1, 1).data;
		const height = ul.firstElementChild.offsetHeight;
		return pixel(60, height)[0] < 50 && [...ul.children].every(row => {
			const y = row.offsetTop - ul.offsetTop + height / 2;
			const end = (row.querySelector('.hs-alg-tile__count')?.getBoundingClientRect().left ??
				row.getBoundingClientRect().right) - ul.getBoundingClientRect().left;
			// A wide fade, no white band and the bright end of the picture clear of the counter.
			const artEnd = row.querySelector('img').getBoundingClientRect().right - ul.getBoundingClientRect().left;
			return Math.abs(artEnd - end) <= 1 && pixel(end - row.clientWidth * .4, y)[0] < 50 &&
				pixel(end - row.clientWidth * .32, y)[0] > 55 && pixel(end - 5, y)[0] > 210 &&
				pixel(end - row.clientWidth * .32, y)[1] < 50;
		});
	}, Array.from(png));
	await sample.close();
	check(clean, 'Wide art without white seams, with and without a copy count');
}
const deckRowsFit = list => {
	const rows = [...list.querySelectorAll('.hs-alg-tile')];
	const touch = matchMedia('(pointer: coarse)').matches;
	return rows.length >= 10 && list.offsetHeight <= rows.length * (touch ? 33 : 29) &&
		rows.every(row => {
			const name = row.querySelector('.hs-alg-tile__name');
			return row.offsetHeight === (touch ? 32 : 28) && name.offsetHeight <= row.clientHeight &&
				parseFloat(getComputedStyle(name).fontSize) >= 13;
		});
};
for (const [screen, width, height] of [[page, 1366, 768], [page, 540, 720], [tapPage, 768, 1024], [tapPage, 320, 640], [tapPage, 390, 844]]) {
	await screen.setViewportSize({ width, height });
	const list = screen.locator('#hs-arch-decks .deck-image--cards .hs-alg-tiles').first();
	await list.scrollIntoViewIfNeeded();
	if (width === 1366 || width === 390) await checkDeckSeams(screen, list);
	check(await list.evaluate(deckRowsFit) && await overflow(screen) <= 0, 'Dense, legible deck without horizontal overflow at ' + width);
}
await page.setViewportSize({ width: 1440, height: 1000 });
const tapTile = tapPage.locator('#hs-arch-mulligan .hs-arch-mull .hs-alg-tile').first();
await tapTile.scrollIntoViewIfNeeded();
// A failed strip retries once. Wait for the visible card to finish both attempts, even on a busy runner.
await tapPage.waitForFunction(img => img.complete && !img.naturalWidth && img.src.includes('/256x/')
	&& getComputedStyle(img).visibility === 'hidden', await tapTile.locator('img.hs-alg-tile__art').elementHandle());
await tapPage.waitForFunction(() => [...document.querySelectorAll('#hs-archetypes img.hs-alg-tile__art')]
	.every(img => !img.complete || img.naturalWidth || getComputedStyle(img).visibility === 'hidden'));
check(await tapTile.locator('.hs-alg-tile__name').isVisible(), 'Unreachable tile art leaves no broken image');
await tapTile.tap();
await tapPage.waitForFunction(() => !!document.querySelector('dialog[open].hs-lightbox'), null, { timeout: 15000 });
check(!await tapPage.evaluate(() => !!document.querySelector('.hs-tooltip-box.is-visible')), 'A tap opens the lightbox and no tooltip');
await tapPage.keyboard.press('Escape');
const embedded = await tapPage.locator('#hs-arch-decks .deck-card').count();
check(await tapPage.locator('#hs-arch-decks .hs-view-btn').evaluateAll(buttons => buttons.length === 3 && buttons.every(button =>
	button.offsetHeight >= 44 && button.offsetWidth >= 44 && button.scrollWidth <= button.clientWidth)), 'All deck view buttons fit their touch targets');
await tapPage.locator('#hs-arch-decks').scrollIntoViewIfNeeded();
await tapPage.waitForTimeout(400);
const paged = await tapPage.evaluate(() => document.querySelectorAll('#hs-archetypes .deck-card[style*="display"]').length);
// Leaving the page flushes the feed's queued views (sendBeacon on pagehide).
await tapPage.goto('about:blank');
await tapPage.waitForTimeout(300);
check(embedded > 0 && paged === 0 && feedViews.length === 0, 'Embedded decks send no feed views and keep the feed paging off: ' + JSON.stringify({ embedded, paged, feedViews }));
await touch.close();

// Matchups: a heat grid against classes, ordered in place; a sortable, foldable table against archetypes.
const heat = page.locator('#hs-arch-heat-list > li');
check(await heat.count() >= 5 && await page.locator('#hs-arch-heat-list .hs-arch-crest').count() === await heat.count(), 'Class matchups are crest cells');
const heatColour = await heat.evaluateAll(cells => cells.map(cell => [cell.dataset.wr, getComputedStyle(cell).backgroundColor]));
check(new Set(heatColour.map(([, colour]) => colour)).size > 2, 'Heat cells are coloured by winrate');
check(await page.locator('[data-hs-arch-order]').count() === 0, 'No redundant sort controls');
const versus = page.locator('#hs-arch-matchups .hs-arch-table--versus tbody tr');
check(await versus.count() === fixture.standard - 1 && await versus.filter({ visible: true }).count() === 12, 'Archetype matchups show twelve rows first');
await page.locator('#hs-arch-matchups [data-hs-arch-unfold]').click();
check(await versus.filter({ visible: true }).count() === fixture.standard - 1, 'All archetype matchups unfold in place');
await page.locator('#hs-arch-matchups .hs-arch-table--versus thead button', { hasText: 'Винрейт' }).click();
const versusWr = await versus.evaluateAll(list => list.map(row => parseFloat(row.children[1].getAttribute('data-value'))));
check(versusWr.every((value, index) => index === 0 || versusWr[index - 1] >= value) || versusWr.every((value, index) => index === 0 || versusWr[index - 1] <= value), 'Archetype matchups sort by winrate');

// Related: other archetypes of the class as rows with art and numbers.
const siblings = page.locator('#hs-arch-siblings .hs-arch-rows > li');
check(await siblings.count() >= 1 && await page.locator(`#hs-arch-siblings a[href$="/archetypes/${fixture.top.slug}/"]`).count() === 0, 'Other archetypes of the class exclude the current one');
check(await page.locator('#hs-arch-siblings .hs-arch-thumb').count() === await siblings.count() && /%/.test(await siblings.first().locator('.hs-arch-rows__wr').textContent()), 'Sibling rows have art and a winrate');
check(await page.locator('#hs-archetypes .deck-card:not(.deck-card--embed)').count() === 0, 'Only provider rows on the detail page');
await page.screenshot({ path: `${shots}/detail-1440.png`, fullPage: true });
// Wild detail: no mulligan or class data; archetype matchups and builds stay.
await page.goto(`${base}/archetypes/wild/${fixture.wildTop}/`);
check(await page.locator('#hs-arch-mulligan, #hs-arch-heat-list').count() === 0 && await page.locator('#hs-arch-decks').count() === 1 && await page.locator('#hs-arch-matchups .hs-arch-table--versus').count() === 1, 'Wild detail leaves out sections without data');

const mapped = await page.goto(fixture.term);
check(mapped.request().redirectedFrom() && new URL(page.url()).pathname === `/archetypes/${fixture.top.slug}/`, 'Mapped term resolves directly to the single archetype page');
// Feed deck cards: «Об архетипе» is the site's own archetype page with its art, never HearthPulse.
await page.goto(fixture.deck);
const archetypeBox = page.locator(`.deck-archetype-link--site[href$="/archetypes/${fixture.top.slug}/"]`);
check(await archetypeBox.count() === 1 && await archetypeBox.getAttribute('target') === null && (await archetypeBox.textContent()).includes(fixture.top.name) && await archetypeBox.locator('img.deck-archetype-link-art').count() === 1, 'The deck card links its archetype page on the site');
for (const width of [390, 1080]) {
	await page.setViewportSize({ width, height: 850 });
	const filled = await archetypeBox.locator('.deck-archetype-link-frame').evaluate(frame => {
		const style = getComputedStyle(frame);
		const image = frame.querySelector('img').getBoundingClientRect();
		const box = frame.getBoundingClientRect();
		return box.width === 40 && box.height === 40 && style.borderRadius === '50%' && style.overflow === 'hidden' &&
			style.borderTopWidth === '2px' && image.width >= 54 && image.height >= 54 &&
			Math.abs(image.left + image.width / 2 - box.left - box.width / 2) < 1 &&
			Math.abs(image.top + image.height / 2 - box.top - box.height / 2) < 1;
	});
	check(filled, 'Deck archetype artwork fills the ring at ' + width);
}
for (const url of [fixture.term, fixture.deck]) {
	await page.goto(url);
	check(await page.locator('a[href*="hearthpulse"]').count() === 0 && !/HearthPulse/.test(await page.locator('main, #td-outer-wrap').first().textContent()), 'No deck card links to HearthPulse: ' + url);
}

await finish();
