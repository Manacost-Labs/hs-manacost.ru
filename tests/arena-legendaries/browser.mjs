// Arena legendary groups in a real browser: route, SEO tags, class filter, search, sorting, shared links,
// card preview and lightbox, keyboard, dark theme and widths.
import { reaches } from '../support/interaction.mjs';
import { openWhole, recordShifts, seenShifts } from '../support/first-paint.mjs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { headValue } from '../support/page-head.mjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/arena-legendaries/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const path = '/arena/legendary-groups/';
const shots = '.artifacts/arena-legendaries/screenshots';
mkdirSync(shots, { recursive: true });
const report = { errors: [], checks: [], notes: [], art: 0, api: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
const overflow = page => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
// A 1×1 PNG stands in for every card image: the test never depends on the art host.
const PIXEL = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');
// With a delay the art arrives after the first paint, so a box that changes shape with its image
// shows up as a layout shift every time, not only on a slow runner.
const stubArt = async (context, delay = 0) => {
	await context.route(/^https:\/\/(?:art\.hearthstonejson\.com|api\.hs-manacost\.ru\/v1\/renders)\//, async route => {
		report.art += 1;
		if (delay) {
			await new Promise(resolve => setTimeout(resolve, delay));
		}
		return route.fulfill({ status: 200, contentType: 'image/png', body: PIXEL });
	});
	await context.route(/^https:\/\/api\.kolodahearthstone\.com\//, route => { report.api.push(route.request().url()); return route.abort(); });
};

check(fixture.stats.groups === 7 && fixture.stats.changed === true && fixture.stats.error === '', 'Hourly job stored seven groups through the real client');
check(JSON.stringify(fixture.requests) === JSON.stringify(['https://api.kolodahearthstone.com/datasets/hsreplay_arena_legendaries']), 'One request, to the dataset only');
check(fixture.ids[0] === 'BE_287' && fixture.names[0] === "Г'уун", 'Most picked group first');

const browser = await launchFixtureBrowser({ headless: true });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
await stubArt(context, 600);
await context.addInitScript(recordShifts, '#hs-arena-legendaries');
const page = await context.newPage();
page.on('pageerror', e => report.errors.push(e.message));
const groups = page.locator('.hs-alg-group');
const names = () => groups.locator('h2').allTextContents();
const count = () => page.locator('[data-count]').textContent();

const response = await openWhole(page, `${base}${path}`);
check(response.status() === 200, 'Page answers 200');
check(await page.locator('script[src*="/hs-arena-legendaries/legendaries.js"][defer]').count() === 1, 'The page script is deferred, so openWhole() shows what it moves');
check((await page.title()).startsWith('Легендарные группы на Арене Hearthstone'), 'Page title');
check(await page.locator('h1').count() === 1 && (await page.locator('h1').textContent()).trim() === 'Легендарные группы на Арене', 'One page heading');
const bodyClass = await page.locator('body').getAttribute('class');
check(!bodyClass.includes('error404') && bodyClass.includes('hs-arena-legendaries-page'), 'Body class of the page, not a 404');
const robots = await headValue(page, 'meta[name="robots"]');
check(!String(robots).includes('noindex'), 'Page with groups is indexable');
const canonical = await headValue(page, 'link[rel="canonical"]', 'href');
// The canonical tag comes from IndexPilot on the real sites; the integration stack has no plugin that prints
// one for a virtual page. The filters are covered by the unit fixture and the tag by the staging check.
if (canonical) {
	check(canonical === `${base}${path}`, 'Canonical is the page itself: ' + canonical);
} else {
	report.notes.push('No canonical printer in the integration stack');
}
check(await page.locator('link[rel="preconnect"][href="https://art.hearthstonejson.com"]').count() >= 1, 'Early connection to the card art host');
const preload = page.locator('link[rel="preload"][as="image"][fetchpriority="high"]');
check(await preload.count() === 1 && (await preload.getAttribute('imagesrcset')).match(/arena-legendaries-1680\.webp\?ver=[0-9a-f]+ 1680w/) && await preload.getAttribute('imagesrcset') === await page.locator('.hs-cat-head__art').getAttribute('srcset'), 'The heading art is preloaded');
const ogImage = await headValue(page, 'meta[property="og:image"]');
if (ogImage) {
	check(ogImage.endsWith('/hs-arena-legendaries/share.jpg'), 'Page picture for social networks is the heading art as JPEG: ' + ogImage);
	const share = await context.request.get(ogImage);
	check(share.status() === 200 && share.headers()['content-type'].startsWith('image/jpeg'), 'The social picture is served');
} else {
	report.notes.push('No social tags printer in the integration stack');
}

// Heading band like the category pages: Arena art, crumbs, white title, counters, across the content width.
const band = page.locator('.hs-cat-head');
check(await band.locator('.hs-cat-head__crumbs a').first().textContent() === 'Главная' && await band.locator('[aria-current="page"]').textContent() === 'Легендарные группы', 'Crumbs in the band');
check(await band.locator('.hs-cat-head__art').evaluate(img => img.complete && img.naturalWidth >= 700 && new URL(img.currentSrc).pathname.startsWith('/wp-content/mu-plugins/hs-manacost-category-archive/heads/arena-legendaries-')), 'The page shows its own picture');
check(await band.locator('h1').evaluate(h1 => getComputedStyle(h1).color) === 'rgb(255, 255, 255)', 'White title on the dark band');
check((await band.locator('.hs-cat-head__stats').textContent()).includes('7 групп'), 'Group count in the band');
const bandBox = await band.boundingBox();
const gridBox = await page.locator('.hs-alg-grid').boundingBox();
check(bandBox.width >= gridBox.width && bandBox.y + bandBox.height <= gridBox.y, 'Band above the list, at least as wide');

// Server-rendered list; the controls hold their place from the first paint, so nothing jumps.
check(await groups.count() === 7 && (await names())[0] === "Г'уун", 'Seven groups, most picked first');
check(await page.locator('.hs-alg-bar').isVisible() && await page.locator('.hs-alg-tools').isVisible(), 'Filters shown');
await page.waitForFunction(() => document.getElementById('hs-arena-legendaries').classList.contains('is-enhanced'));
const shifts = await seenShifts(page);
report.notes.push(`Layout shift in the page block while loading: ${shifts.text}`);
// Controls that appear with the script shift the list by far more (0.2 on the live page), and so
// does a card box that takes the 1×1 stub's shape (0.0045); a web font swap in the heading may
// still move a line by a pixel or two.
check(shifts.sum < 0.002, `No layout shift in the page block while it loads: ${shifts.text}`);
check(await page.locator('.hs-alg-group').nth(6).evaluate(item => getComputedStyle(item).contentVisibility) === 'auto' && await page.locator('.hs-alg-group').nth(5).evaluate(item => getComputedStyle(item).contentVisibility) === 'visible', 'The first two rows render with the page, groups further down only when needed');
await page.waitForFunction(() => [...document.querySelectorAll('.hs-alg-grid img')].every(image => !image.complete || !image.classList.contains('is-loading')));
check(await page.locator('.hs-alg-group').first().locator('img.is-loading').count() === 0, 'Arrived images are shown');
check(await page.locator('.hs-links a[href$="/arena-decks/"]').count() === 1, 'A way on to the Arena decks after the list');
await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
await page.waitForFunction(() => [...document.querySelectorAll('.hs-alg-grid img')].every(image => image.complete && !image.classList.contains('is-loading')));
check(true, 'Every image down the list arrives and is shown');
await page.evaluate(() => window.scrollTo(0, 0));
const searchName = await page.locator('input[data-query]').evaluate(input => input.labels[0].textContent.trim());
check(searchName === 'Найти карту', 'The search field is named by its label only: ' + searchName);
check((await count()).trim() === 'Всего групп: 7', 'Group count');
const guun = groups.first();
check(await guun.locator('.hs-alg-tile').count() === 3 && (await guun.locator('.hs-alg-tile__name').allTextContents()).join('|') === 'Гематург|Кровь вампира|Кровавое отродье', 'Included cards cheapest first');
check(JSON.stringify(await guun.locator('dd').allTextContents()) === JSON.stringify(['60,8%', '94,7%']) && JSON.stringify(await guun.locator('dt').allTextContents()) === JSON.stringify(['Побед', 'Частота выбора']), 'Win rate and pick rate of the whole Arena');
check(await page.locator('[data-metric="offer"], [data-metric="score"]').count() === 0 && !(await page.locator('#hs-arena-legendaries').textContent()).includes('Оценка'), 'No offer rate or score on the page');
const serverFigures = await page.locator('.hs-alg-group dd').allTextContents();
check(await guun.locator('dd[data-metric="winrate"]').getAttribute('class') === 'is-good', 'Good win rate marked');
const columns = await page.locator('.hs-alg-group').evaluateAll(items => new Set(items.slice(0, 6).map(item => Math.round(item.getBoundingClientRect().top))).size);
check(columns === 2, 'Three groups per row on desktop');
check(await page.locator('.hs-alg-more, template[data-groups]').count() === 0, 'A list of one portion has nothing more to show');
await page.locator('#hs-arena-legendaries').screenshot({ path: `${shots}/page-1440.png` });

// Class filter: the class's own groups and neutral ones, with the class's figures.
await page.locator('.hs-alg-class[data-class="paladin"]').click();
check(await page.evaluate(() => document.querySelector('.hs-alg-grid').getAnimations({ subtree: true }).length) > 0, 'Groups glide to their places');
await page.waitForFunction(() => document.querySelector('.hs-alg-grid').getAnimations({ subtree: true }).every(animation => animation.playState === 'finished'));
// Ordered by the paladin pick rate (Финли 80.3% > К'Тун 67.0%), not the whole-Arena one (70.7% < 76.1%).
check(JSON.stringify(await names()) === JSON.stringify(['Радж', 'Сэр Финли Бесстрашный', "К'Тун, Око Империи"]), 'Paladin: its legendaries and neutral ones, ordered by the paladin figures');
check((await count()).trim() === 'Найдено: 3 группы из 7', 'Count of the filtered list');
check(await page.evaluate(() => location.hash) === '#class=paladin', 'Choice kept in the address');
// 50.15 is 50.1499… as a float: the script rounds half up like the server.
check(await groups.nth(2).locator('dd[data-metric="winrate"]').textContent() === '50,2%', 'Paladin figures (К\'Тун 50,2%, not 53,4% of the whole Arena), rounded like the server');
await page.evaluate(() => { location.hash = 'hs-alg-BE_004'; });
await page.waitForTimeout(100);
check(await page.locator('.hs-alg-class[data-class="paladin"]').getAttribute('aria-pressed') === 'true' && await groups.count() === 3, 'An anchor in the address keeps the chosen class');
await page.locator('.hs-alg-class[data-class="death-knight"]').click();
check(JSON.stringify(await names()) === JSON.stringify(["Г'уун", "К'Тун, Око Империи"]), 'Another class replaces the first one');
await page.locator('.hs-alg-class[data-class="death-knight"]').click();
check(await groups.count() === 7 && await page.locator('.hs-alg-class--all').getAttribute('aria-pressed') === 'true', 'Pressing the chosen class again shows every class');
check(JSON.stringify(await page.locator('.hs-alg-group dd').allTextContents()) === JSON.stringify(serverFigures), 'Back on every class the script prints exactly the server figures');

// Search by any card of a group.
await page.locator('input[data-query]').fill('КОБОЛЬД');
await page.waitForFunction(() => document.querySelectorAll('.hs-alg-group').length === 2);
check(JSON.stringify(await names()) === JSON.stringify(['Малыш Бурилли', 'Сэр Финли Бесстрашный']), 'Search finds included cards, ignoring case');
await page.locator('input[data-query]').fill('ёжик без карты');
await page.waitForFunction(() => document.querySelectorAll('.hs-alg-group').length === 0);
check(await page.locator('[data-empty]').isVisible(), 'Nothing found message');
await page.locator('[data-reset]').click();
await page.waitForFunction(() => document.querySelectorAll('.hs-alg-group').length === 7);
check(await page.locator('input[data-query]').inputValue() === '' && await page.evaluate(() => document.activeElement && document.activeElement.matches('input[data-query]')), 'Reset clears the search and returns to it');
await page.locator('input[data-query]').fill('финли');
await page.waitForFunction(() => document.querySelectorAll('.hs-alg-group').length === 1);
const clearButton = page.locator('[data-clear]');
check(await clearButton.isVisible(), 'Clear button appears with a query');
await clearButton.click();
await page.waitForFunction(() => document.querySelectorAll('.hs-alg-group').length === 7);
check(!(await clearButton.isVisible()) && await page.locator('input[data-query]').inputValue() === '', 'Clear button empties the search');
await page.locator('input[data-query]').fill('финли');
await page.waitForFunction(() => document.querySelectorAll('.hs-alg-group').length === 1);
await page.keyboard.press('Escape');
await page.waitForFunction(() => document.querySelectorAll('.hs-alg-group').length === 7);
check(await page.locator('input[data-query]').inputValue() === '', 'Escape empties the search');
await page.locator('h1').click();
await page.keyboard.press('/');
check(await page.evaluate(() => document.activeElement && document.activeElement.matches('input[data-query]')), '«/» jumps to the search');
await page.locator('h1').click();
await page.evaluate(() => { const other = document.createElement('input'); other.id = 'alg-other-field'; document.body.prepend(other); });
await page.locator('#alg-other-field').focus();
await page.keyboard.type('a/b');
check(await page.locator('#alg-other-field').inputValue() === 'a/b' && await page.locator('input[data-query]').inputValue() === '', '«/» still types in other fields');
await page.evaluate(() => document.getElementById('alg-other-field').remove());

// Sorting.
await page.locator('select[data-sort]').selectOption('winrate');
check((await names())[0] === "Г'уун", 'Highest win rate first');
await page.locator('[data-order="asc"]').click();
check((await names())[0] === 'Оплот Аззинота' && await groups.first().locator('dd[data-metric="winrate"]').textContent() === '0,0%' && await groups.first().locator('dd[data-metric="winrate"]').getAttribute('class') === 'is-weak', 'Lowest win rate first, marked weak');
check(await page.evaluate(() => location.hash) === '#sort=winrate&order=asc', 'Sorting kept in the address');

// A shared link restores the choice.
await page.goto('about:blank');
await page.goto(`${base}${path}#class=shaman&sort=winrate&q=${encodeURIComponent('финли')}`);
await page.waitForFunction(() => document.querySelectorAll('.hs-alg-group').length === 1);
check((await names())[0] === 'Сэр Финли Бесстрашный' && await page.locator('select[data-sort]').inputValue() === 'winrate' && await page.locator('input[data-query]').inputValue() === 'финли', 'Shared link opens the same view');
check(await page.locator('.hs-alg-class[data-class="shaman"]').getAttribute('aria-pressed') === 'true', 'Shared class pressed');

// Hover: the card under the pointer lifts a little.
await page.goto(`${base}${path}`);
await page.locator('.hs-alg-group__in').first().hover({ position: { x: 20, y: 20 } });
check(await reaches(page, () => new DOMMatrix(getComputedStyle(document.querySelector('.hs-alg-group__in')).transform).m42 < -2), 'The hovered card lifts');

// Card preview and lightbox.
await page.mouse.move(0, 0);
const tile = page.locator('.hs-alg-tile[data-card="BE_283"]');
await tile.hover();
const preview = page.locator('.hs-alg-preview');
await preview.waitFor({ state: 'visible' });
check(/^https:\/\/api\.hs-manacost\.ru\/v1\/renders\/BE_283\/normal_256\.webp\?v=\w+(?:#\w+)?$/.test(await preview.locator('img').getAttribute('src')), 'Hover shows the rendered card');
await page.keyboard.press('Escape');
check(!(await preview.isVisible()), 'Escape hides the preview');
await tile.click();
const lightbox = page.locator('dialog.hs-lightbox[open]');
await lightbox.waitFor();
check(true, 'A click opens the card in the site lightbox');
await page.keyboard.press('Escape');
await lightbox.waitFor({ state: 'detached' }).catch(() => lightbox.waitFor({ state: 'hidden' }));

// Keyboard path.
await page.locator('.hs-alg-class--all').focus();
await page.keyboard.press('Tab');
await page.keyboard.press('Enter');
check(await page.locator('.hs-alg-class[data-class="death-knight"]').getAttribute('aria-pressed') === 'true', 'Class chosen from the keyboard');
const outline = await page.evaluate(() => getComputedStyle(document.activeElement).outlineStyle);
check(outline === 'solid', 'Visible focus on the class button');
await page.keyboard.press('Enter');

// Dark theme keeps its own fills.
await page.evaluate(() => { try { localStorage.setItem('hs-color-scheme', 'dark'); } catch { /* private mode */ } });
await page.reload();
const dark = await page.evaluate(() => {
	const panel = getComputedStyle(document.querySelector('.hs-alg-group__in')).backgroundColor;
	return { theme: document.documentElement.dataset.hsTheme || '', panel };
});
check(dark.theme === 'dark', 'Dark theme applied from the saved choice');
check(!/rgb\(2[3-5]\d, 2[3-5]\d, 2[3-5]\d\)/.test(dark.panel), 'Dark theme keeps the card panel dark: ' + dark.panel);
await page.locator('#hs-arena-legendaries').screenshot({ path: `${shots}/page-dark-1440.png` });
await page.evaluate(() => { try { localStorage.removeItem('hs-color-scheme'); } catch { /* private mode */ } });
await page.reload();

// Reduced motion: the list changes at once.
const calm = await browser.newContext({ viewport: { width: 1440, height: 1000 }, reducedMotion: 'reduce' });
await stubArt(calm);
const calmPage = await calm.newPage();
await calmPage.goto(`${base}${path}`);
await calmPage.locator('.hs-alg-group__art').first().evaluate(img => { img.src = 'data:image/webp,invalid'; });
await calmPage.waitForFunction(() => {
	const art = document.querySelector('.hs-alg-group__art');
	return art.naturalWidth && art.src === document.querySelector('.hs-alg-group__card img').src;
});
check(true, 'Missing background reuses the visible card even with reduced motion');
await calmPage.locator('.hs-alg-class[data-class="paladin"]').click();
check(await calmPage.evaluate(() => document.getElementById('hs-arena-legendaries').getAnimations({ subtree: true }).length === 0 && document.querySelectorAll('.hs-alg-grid img.is-loading').length === 0), 'Reduced motion: no animation, no fading');
await calm.close();

// Without JavaScript: the full list, no controls that could not work.
const plain = await browser.newContext({ viewport: { width: 1440, height: 1000 }, javaScriptEnabled: false });
await stubArt(plain);
const plainPage = await plain.newPage();
await plainPage.goto(`${base}${path}`);
check(await plainPage.locator('.hs-alg-group').count() === 7 && !(await plainPage.locator('.hs-alg-bar').isVisible()) && !(await plainPage.locator('.hs-alg-tools').isVisible()), 'Without JavaScript: the whole list and no dead controls');
await plain.close();

// Widths.
for (const width of [320, 390, 768, 1024, 1440]) {
	await page.setViewportSize({ width, height: 900 });
	check(await overflow(page) <= 0, `No horizontal scroll at ${width}px`);
	check(await groups.first().locator('.hs-alg-group__panel').evaluate(panel => {
		const gap = panel.getBoundingClientRect().bottom - panel.lastElementChild.getBoundingClientRect().bottom;
		return gap >= 0 && gap <= 14;
	}), `Panel ends just below the cards at ${width}px`);
	if (width <= 390) {
		const tops = await page.locator('.hs-alg-group').evaluateAll(items => items.slice(0, 2).map(item => item.getBoundingClientRect().top));
		check(tops[1] > tops[0], `One group per row at ${width}px`);
	}
	await page.screenshot({ path: `${shots}/page-${width}.png`, fullPage: false });
}

// Redirects and other routes stay as they were.
const redirect = await context.request.get(`${base}/arena/legendary-groups`, { maxRedirects: 0 });
check(redirect.status() === 301 && new URL(redirect.headers().location, base).pathname === path, 'Path without the slash redirects');
const injected = await page.goto(`${base}/?hs_arena_legendaries=1`);
check(injected.status() === 200 && await page.locator('#hs-arena-legendaries').count() === 0, 'A query parameter cannot open the page elsewhere');
await page.goto(`${base}${path}page/2/`);
check(await page.locator('#hs-arena-legendaries').count() === 0, 'Deeper paths are not the page');

check(report.api.length === 0, 'The browser never calls the Data API');
check(report.art > 0, 'Card art requested from the art host');
check(report.errors.length === 0, 'No page errors: ' + report.errors.join('; '));
writeFileSync('.artifacts/arena-legendaries/report.json', JSON.stringify(report, null, 2));
await browser.close();
console.log(`arena-legendaries browser: ${report.checks.length} checks passed`);
