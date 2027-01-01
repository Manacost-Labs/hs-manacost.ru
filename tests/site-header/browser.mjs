// New site header in a real browser on the integration WordPress: the old menu is replaced, the five dropdowns open
// by button, keyboard and pointer rest, the phone panel walks its levels, the current section is marked and no width
// from 320 to 1920 scrolls sideways. The integration theme is Newspaper's small fallback, so this checks behaviour;
// the production look is checked on staging.
import { reaches } from '../support/interaction.mjs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const fixture = JSON.parse(readFileSync('.artifacts/site-header/fixture.json', 'utf8'));
const shots = '.artifacts/site-header/screenshots';
mkdirSync(shots, { recursive: true });
const report = { errors: [], checks: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };

const browser = await launchFixtureBrowser({ headless: true });
// The disposable WordPress has no production uploads. Keep the same logo in the layout checks.
const logoURL = `${base}/wp-content/uploads/2026/01/unnamed.png`;
const serveLogo = route => route.fulfill({ path: 'public/pwa-icons/icon-192.png', contentType: 'image/png' });
async function open(url, width, height, mobile = false) {
	const context = await browser.newContext({ viewport: { width, height }, isMobile: mobile, hasTouch: mobile });
	const page = await context.newPage();
	await page.route(logoURL, serveLogo);
	page.on('pageerror', e => report.errors.push(`${width}: ${e.message}`));
	const response = await page.goto(url);
	check(response.status() === 200, `${url} answers 200 at ${width}px`);
	check(await page.locator('.td-header-wrap + .manacost-telegram-news:visible').count() === 1 && await page.locator('.manacost-telegram-news').count() === 1, 'Telegram directly below the menu at ' + width);
	return { context, page };
}
const states = page => page.evaluate(() => Object.fromEntries([...document.querySelectorAll('.hs-hdr__section')].map(li => [li.dataset.hsSection, li.querySelector('.hs-hdr__caret')?.getAttribute('aria-expanded') === 'true' && !li.querySelector('.hs-hdr__dd').hidden])));
const openOnes = async page => Object.entries(await states(page)).filter(([, v]) => v).map(([k]) => k).join(',');
// The pointer opens and closes sections by timers. On a busy runner they fire late.
const settles = async (page, sections) => {
	for (let waited = 0; waited < 5000 && await openOnes(page) !== sections; waited += 50) await page.waitForTimeout(50);
	return await openOnes(page) === sections;
};

// The first download can fail after both versions of the mark have joined it.
for (const mode of ['slow', 'reset', 'offline']) {
	const phone = await browser.newPage({ viewport: { width: 390, height: 844 }, isMobile: true });
	const logos = phone.locator('.hs-hdr__logo img, .site-masthead-mark img');
	let requests = 0;
	await phone.route(logoURL, async route => {
		const attempt = ++requests;
		await phone.locator('.hs-hdr__logo img').waitFor({ state: 'attached' });
		if (mode === 'offline' && attempt === 2) {
			// A logo parsed while the retry is in flight must not start a third download.
			await phone.locator('.hs-hdr__logo img').evaluate(image => image.replaceWith(image.cloneNode()));
		}
		if (mode === 'offline' || (mode === 'reset' && attempt === 1)) return route.abort('connectionreset');
		await serveLogo(route);
	});
	await phone.goto(base + '/');
	check(await logos.count() === 2, 'The fixture renders both logos');
	check(await phone.locator('.hs-hdr__logo').isVisible(), 'The home link is available on the phone');
	if (mode !== 'offline') {
		await logos.evaluateAll(images => Promise.all(images.map(image => image.decode())));
		check(await logos.evaluateAll(images => images.every(image => image.naturalWidth === 192)), `Both logos decode after ${mode}`);
	}
	check(requests === (mode === 'slow' ? 1 : 2), `Only a failed shared download retries once (${mode})`);
	await phone.close();
}

// One dark grey ground at every width, over the navy that the theme's own option prints on production.
for (const [width, surfaces] of [[1440, '.hs-hdr__dd'], [900, '.hs-hdr__bar, .hs-hdr__quick, .hs-hdr__panel'], [390, '.hs-hdr__bar, .hs-hdr__quick, .hs-hdr__panel']]) {
	const { context: groundContext, page: ground } = await open(`${base}/`, width, 900);
	await ground.addStyleTag({ content: '.td-header-wrap .td-header-menu-wrap-full,.td-header-menu-wrap.td-affix{background-color:#002844}' });
	await ground.evaluate(() => document.querySelector('.td-header-menu-wrap').classList.add('td-affix'));
	const painted = await ground.locator(`.td-header-menu-wrap-full, .td-header-menu-wrap.td-affix, ${surfaces}`).evaluateAll(items => items.map(item => getComputedStyle(item).backgroundColor));
	check(painted.length > 2 && painted.every(color => color === 'rgb(34, 34, 34)'), `The bar, its pinned copy and the menus are dark grey at ${width}`);
	await groundContext.close();
}

// Desktop.
let { context, page } = await open(`${base}/`, 1440, 900);
check(await page.locator('body.hs-hdr2').count() === 1, 'Body carries hs-hdr2');
check(await page.locator('#td-header-menu #hs-hdr').count() === 1, 'The header sits in the theme bar');
check(await page.locator('ul.sf-menu, ul.td-mobile-main-menu').count() === 0, 'The old desktop and phone menus are gone');
check(await page.locator('link#hs-manacost-site-header-css[data-no-minify]').count() === 1, 'Header stylesheet is enqueued, kept out of minification');
check(/site-header\.css\?ver=\d+\.\d+\.\d+-[0-9a-f]{8}$/.test(await page.locator('link#hs-manacost-site-header-css').getAttribute('href')), 'Stylesheet version follows its content');
check(await page.locator('head script#hs-site-header').count() === 1, 'Header script is inlined in <head>');
check(await page.locator('.hs-hdr__section').count() === 5 && await page.locator('.hs-hdr__caret').count() === 5, 'Five sections, each with an arrow');
check(!(await page.content()).includes('Трекер'), 'No tracker button');
const hrefs = await page.locator('#hs-hdr a[href]').evaluateAll(as => as.map(a => a.getAttribute('href')));
check(hrefs.every(h => h.startsWith(base + '/') || h.startsWith('https://t.me/')), 'Every link is a real address on this host or Telegram');
check(await openOnes(page) === '', 'All dropdowns start closed');
check(await page.locator('#hs-hdr-dd-bg .hs-hdr__figure img[loading="lazy"]').count() === 8, 'Four figures of two lazy pictures while closed');
check(await page.locator('#hs-hdr svg').count() === 0, 'No inline SVG in the header');
check(await page.locator('#hs-hdr .hs-hdr__home .hs-hdr__i, #hs-hdr .hs-hdr__caret .hs-hdr__i, #hs-hdr .hs-hdr__tools .hs-hdr__tool .hs-hdr__i').evaluateAll(icons => icons.length > 4 && icons.every(i => {
	const s = getComputedStyle(i);
	return (s.maskImage || s.webkitMaskImage || '').startsWith('url("data:image/svg+xml') && i.offsetWidth >= 18;
})), 'Bar controls are drawn as masks');

// The bar: every dropdown shows its arrow at any width. A colour picture stands before every name from 1141px; the
// narrower bar has the trophy alone. Nothing overlaps at any width. The stand's bar is as wide as the window, the site's
// box is 1124px from 1141px on and the home page's 1120px with side pictures: `need` is the room that the bar takes there, with the cabinet button (46px) added.
for (const [width, touch] of [[1019, false], [1140, false], [1141, false], [1199, false], [1440, false], [1024, true], [1141, true], [1280, true], [1366, true]]) {
	const barContext = await browser.newContext({ viewport: { width, height: 800 }, hasTouch: touch, isMobile: touch });
	const barPage = await barContext.newPage();
	await barPage.route('**/*.{png,jpg,jpeg}', route => route.fulfill({ path: 'public/pwa-icons/icon-192.png', contentType: 'image/png' }));
	await barPage.goto(`${base}/`, { waitUntil: 'domcontentloaded' });
	const bar = await barPage.evaluate(() => {
		const parts = [...document.querySelectorAll('.hs-hdr__home, .hs-hdr__sections > li, .hs-hdr__tools > *')].map(el => el.getBoundingClientRect());
		const box = document.querySelector('.hs-hdr__bar').getBoundingClientRect();
		const pictures = [...document.querySelectorAll('.hs-hdr__sections .hs-hdr__i-color')].filter(el => el.offsetWidth);
		const carets = [...document.querySelectorAll('.hs-hdr__caret')];
		const last = document.querySelector('.hs-hdr__sections > li:last-child').getBoundingClientRect().right;
		return {
			need: Math.round(box.width - document.querySelector('.hs-hdr__tools').getBoundingClientRect().left + last + (document.querySelector('.hs-hdr__account') ? 0 : 46)),
			apart: parts.every((r, i) => i === 0 || r.left >= parts[i - 1].right - 0.5), inside: parts.every(r => r.left >= box.left && r.right <= box.right + 0.5),
			pictures: pictures.length, drawn: pictures.every(el => getComputedStyle(el).backgroundImage.startsWith('url("data:image/svg+xml') && el.offsetWidth === 28), carets: carets.filter(el => getComputedStyle(el).opacity === '1' && el.offsetWidth >= 24 && el.querySelector('.hs-hdr__i').offsetWidth === 18).length,
		};
	});
	check(bar.apart && bar.inside && bar.drawn && bar.pictures === (width >= 1141 ? 6 : 1) && bar.carets === 5 && (width < 1141 || bar.need <= 1120), `Bar at ${width}px${touch ? ', touch' : ''}: ${JSON.stringify(bar)}`);
	if (width >= 1141 && !touch) {
		await barPage.locator('.hs-hdr__section .hs-hdr__label').first().focus();
		await barPage.keyboard.press('Tab');
		check(await barPage.evaluate(() => document.activeElement.matches('.hs-hdr__caret') && getComputedStyle(document.activeElement).outlineStyle !== 'none'), `The arrow takes keyboard focus at ${width}px`);
	}
	await barPage.screenshot({ path: `${shots}/bar-${width}${touch ? '-touch' : ''}.png`, clip: { x: 0, y: 0, width, height: 420 } });
	await barContext.close();
}

await page.click('[data-hs-section="bg"] .hs-hdr__caret');
check(await openOnes(page) === 'bg', 'The arrow opens its dropdown');
const cards = await page.locator('#hs-hdr-dd-bg .hs-hdr__card').evaluateAll(cs => cs.map(c => ({ href: c.href, text: c.textContent, shown: !c.hidden })));
check(cards.length === 2 && cards[0].text.includes('Свежий разбор для шапки') && cards[1].text.includes('Прошлый разбор для шапки'), 'BG card: the newest fresh article, then its stand-in');
check(cards.filter(c => c.shown).length === 1, 'BG dropdown shows one card');
check(await page.locator('#hs-hdr-dd-bg .hs-hdr__group--card .hs-hdr__figures').count() === 0, 'No tool while articles are fresh');
await page.waitForFunction(() => [...document.querySelectorAll('#hs-hdr-dd-bg .hs-hdr__figure img')].every(img => img.complete && img.naturalWidth > 0), null, { timeout: 10000 }).catch(() => {});
check(await page.locator('#hs-hdr-dd-bg .hs-hdr__figure img').evaluateAll(imgs => imgs.length === 8 && imgs.every(img => img.complete && img.naturalWidth > 0)), 'The open dropdown shows its pictures');
await page.screenshot({ path: `${shots}/desktop-bg.png` });
await page.click('[data-hs-section="bg"] .hs-hdr__caret');
check(await openOnes(page) === '', 'The arrow closes it again');

await page.locator('[data-hs-section="guides"] .hs-hdr__label').focus();
await page.keyboard.press('Tab');
check(await page.evaluate(() => document.activeElement.getAttribute('aria-controls')) === 'hs-hdr-dd-guides', 'Tab moves from the name to its arrow');
check(await page.evaluate(() => getComputedStyle(document.activeElement).outlineStyle) === 'solid', 'The focused arrow shows a focus ring');
await page.keyboard.press('Enter');
check(await openOnes(page) === 'guides', 'Enter opens the dropdown');
await page.keyboard.press('Tab');
check(await page.evaluate(() => !!document.activeElement.closest('#hs-hdr-dd-guides')), 'Tab walks into the open dropdown');
await page.keyboard.press('Escape');
check(await openOnes(page) === '' && await page.evaluate(() => document.activeElement.getAttribute('aria-controls')) === 'hs-hdr-dd-guides', 'Esc closes and returns focus to the arrow');

const label = await page.locator('[data-hs-section="arena"] .hs-hdr__label').boundingBox();
await page.mouse.move(5, label.y + 10);
await page.mouse.move(1400, label.y + 10, { steps: 6 });
check(await openOnes(page) === '', 'Passing the pointer along the bar opens nothing');
await page.mouse.move(label.x + 10, label.y + 10);
check(await settles(page, 'arena'), 'Resting on a section opens it');
await page.click('[data-hs-section="arena"] .hs-hdr__caret');
check(await openOnes(page) === 'arena', 'A click on the arrow right after it opened keeps it open');
await page.mouse.click(5, 880);
check(await openOnes(page) === '', 'A click outside closes it');
// Cross another section and leave before its switch timer can fire.
await page.hover('[data-hs-section="arena"] .hs-hdr__label');
await page.waitForSelector('[data-hs-section="arena"].is-open');
await page.evaluate(() => {
	const a = document.querySelector('[data-hs-section="arena"] .hs-hdr__label');
	const b = document.querySelector('[data-hs-section="bg"] .hs-hdr__label');
	for (const [node, type, relatedTarget] of [[a, 'pointerout', b], [b, 'pointerover', a], [b, 'pointerout', document.body]]) {
		node.dispatchEvent(new PointerEvent(type, { bubbles: true, pointerType: 'mouse', relatedTarget }));
	}
});
await page.waitForTimeout(350);
check(await settles(page, ''), 'Leaving during the brief switch delay closes the original section');
await page.mouse.move(5, 880);
// Esc after the pointer opened a dropdown closes it and leaves focus where the reader was.
await page.evaluate(() => { const i = document.createElement('input'); i.id = 'hs-test-field'; document.body.prepend(i); i.focus(); });
const arenaLabel = await page.locator('[data-hs-section="arena"] .hs-hdr__label').boundingBox();
await page.mouse.move(arenaLabel.x + 10, arenaLabel.y + 10);
await settles(page, 'arena');
await page.keyboard.press('Escape');
check(await openOnes(page) === '' && await page.evaluate(() => document.activeElement.id) === 'hs-test-field', 'Esc closes a hovered dropdown without taking focus from a field');
await page.mouse.move(5, 880);
// The header's search button opens the theme's search box and, clicked again, closes it.
// (The integration theme lacks part of the search markup, so hs-manacost-search leaves it unwired there; the real
// theme is checked on staging.)
const searchBox = page.locator('.td-drop-down-search:has(#td-header-search)');
if (await page.locator('#td-header-search-button[aria-expanded]').count()) {
	await page.click('#hs-hdr .hs-hdr__search');
	await page.waitForTimeout(150);
	check(await searchBox.evaluate(el => el.classList.contains('td-drop-down-search-open')) && await page.locator('#hs-hdr .hs-hdr__search').getAttribute('aria-expanded') === 'true', 'The search button opens the search box and says so');
	await page.click('#hs-hdr .hs-hdr__search');
	await page.waitForTimeout(150);
	check(!(await searchBox.evaluate(el => el.classList.contains('td-drop-down-search-open'))) && await page.locator('#hs-hdr .hs-hdr__search').getAttribute('aria-expanded') === 'false', 'A second click closes it');
} else {
	report.skipped = (report.skipped || []).concat('search toggle: theme search not wired in the integration theme');
}
// The way from a section down to the far corner of its dropdown crosses the next section's name: it stays open.
const decks = await page.locator('[data-hs-section="decks"] .hs-hdr__label').boundingBox();
await page.mouse.move(decks.x + decks.width / 2, decks.y + decks.height / 2);
await settles(page, 'decks');
const decksBox = await page.locator('#hs-hdr-dd-decks').boundingBox();
await page.mouse.move(decksBox.x + decksBox.width - 20, decksBox.y + decksBox.height - 20, { steps: 10 });
await page.waitForTimeout(300);
check(await openOnes(page) === 'decks', 'A diagonal into the open dropdown does not switch to the next section');
// A name without a dropdown closes the open one instead of leaving it over the page.
await page.hover('.hs-hdr__lead .hs-hdr__label');
check(await settles(page, ''), 'Resting on «Лента колод» closes the open dropdown');
await page.hover('[data-hs-section="decks"] .hs-hdr__label');
await settles(page, 'decks');
const bgLabel = await page.locator('[data-hs-section="bg"] .hs-hdr__label').boundingBox();
await page.mouse.move(bgLabel.x + bgLabel.width / 2, bgLabel.y + bgLabel.height / 2, { steps: 4 });
check(await settles(page, 'bg'), 'Moving on to the next section switches to it');
await page.mouse.click(5, 880);
const opacityOnOpen = section => page.evaluate(id => {
	document.querySelector(`[data-hs-section="${id}"] .hs-hdr__caret`).click();
	return Number(getComputedStyle(document.getElementById(`hs-hdr-dd-${id}`)).opacity);
}, section);
check(await opacityOnOpen('meta') < 1, 'A dropdown fades in when it opens');
await page.mouse.click(5, 880);
await page.emulateMedia({ reducedMotion: 'reduce' });
check(await opacityOnOpen('decks') === 1, 'With reduced motion it appears at once');
await context.close();

// Every followed link is counted once, by its part of the menu and its page alone.
{
	const { context: countContext, page: counted } = await open(`${base}/`, 1440, 900);
	const followed = async (selector, button = 'left') => {
		await counted.evaluate(() => { window.hsEvents = []; window.plausible = (...args) => window.hsEvents.push(args); });
		await counted.locator(selector).first().click({ button, force: true });
		return counted.evaluate(() => window.hsEvents);
	};
	await counted.evaluate(() => document.addEventListener('click', e => { if (e.target.closest('a')) e.preventDefault(); }));
	await counted.evaluate(() => document.addEventListener('auxclick', e => e.preventDefault()));
	for (const [open, selector, place, to] of [
		['', '.hs-hdr__lead .hs-hdr__label', 'bar', '/hearthstone-top-decks/'],
		['', '.hs-hdr__secondary a[href$="/library/"]', 'second-row', '/library/'],
		['decks', '#hs-hdr-dd-decks .hs-hdr__crest[href$="/mag/"]', 'dropdown-decks', '/hearthstone-top-decks/mag/'],
		['meta', '#hs-hdr-dd-meta a[href$="/patches/"]', 'dropdown-meta', '/patches/'],
	]) {
		if (open) await counted.evaluate(id => { const li = document.querySelector(`[data-hs-section="${id}"]`); if (!li.classList.contains('is-open')) li.querySelector('.hs-hdr__caret').click(); }, open);
		const events = await followed(selector);
		check(events.length === 1 && events[0][0] === 'menu_click' && events[0][1].props.place === place && events[0][1].props.to === to && events[0][1].interactive === false && Object.keys(events[0][1].props).length === 2, `Counted: ${place} ${to}: ${JSON.stringify(events)}`);
	}
	// The open dropdown lies over the second row.
	await counted.keyboard.press('Escape');
	check((await followed('.hs-hdr__secondary a', 'middle')).length === 1, 'A link opened in a new tab by the wheel is counted');
	check((await followed('.hs-hdr__secondary a', 'right')).length === 0, 'A context menu is not a followed link');
	check((await followed('[data-hs-section="bg"] .hs-hdr__caret')).length === 0, 'Opening a dropdown is not a followed link');
	await counted.keyboard.press('Escape');
	await counted.evaluate(() => { window.plausible = () => { throw new Error('tracker'); }; });
	await counted.locator('.hs-hdr__secondary a').first().click();
	await counted.evaluate(() => { delete window.plausible; });
	await counted.locator('.hs-hdr__secondary a').first().click();
	await countContext.close();
}

// The crests: eleven in one row at every desktop width, no name cut or laid over its neighbour.
for (const width of [1019, 1100, 1140, 1141, 1440]) {
	const { context: crestContext, page: crests } = await open(`${base}/`, width, 800);
	for (const id of ['decks', 'guides', 'arena']) {
		await crests.evaluate(name => document.querySelector(`[data-hs-section="${name}"] .hs-hdr__caret`).click(), id);
		const row = await crests.evaluate(name => {
			const dd = document.getElementById(`hs-hdr-dd-${name}`), box = dd.getBoundingClientRect();
			const names = [...dd.querySelectorAll('.hs-hdr__crest .hs-hdr__text')].map(el => el.getBoundingClientRect());
			const links = [...dd.querySelectorAll('.hs-hdr__line .hs-hdr__link, .hs-hdr__banners .hs-hdr__figure')].map(el => el.getBoundingClientRect());
			return {
				crests: names.length, rows: new Set([...dd.querySelectorAll('.hs-hdr__crest')].map(el => Math.round(el.getBoundingClientRect().top))).size,
				apart: names.every((r, i) => r.left >= box.left && r.right <= box.right && (i === 0 || r.left >= names[i - 1].right)),
				line: new Set(links.map(r => Math.round(r.top))).size, tall: links.every(r => r.height >= 44), fits: dd.scrollWidth <= dd.clientWidth,
			};
		}, id);
		check(row.crests === (id === 'arena' ? 0 : 11) && (id === 'arena' || row.rows === 1) && row.apart && row.line === 1 && row.tall && row.fits, `«${id}» at ${width}px: ${JSON.stringify(row)}`);
		await crests.screenshot({ path: `${shots}/${id}-${width}.png` });
	}
	await crestContext.close();
}

// Current section on an article of a BG category.
({ context, page } = await open(fixture.url, 1440, 900));
check(await page.locator('.hs-hdr__section.is-current').evaluateAll(li => li.map(l => l.dataset.hsSection).join()) === 'bg', 'An article of «Поля сражений» marks that section');
// The page links to the newest article (and not to the stand-in): the card gives way to the next one.
await page.evaluate(([newest, next]) => {
	document.querySelectorAll('a[href]').forEach(a => { if (!a.closest('#hs-hdr') && a.href === next) a.remove(); });
	const a = document.createElement('a');
	a.href = newest;
	a.textContent = 'newest';
	document.body.append(a);
}, [cards[0].href, cards[1].href]);
await page.evaluate(() => document.querySelector('[data-hs-section="bg"] .hs-hdr__caret').click());
check(await page.locator('#hs-hdr-dd-bg .hs-hdr__card:not([hidden])').evaluateAll(cs => cs.length === 1 && cs[0].textContent.includes('Прошлый разбор для шапки')), 'A card the page already shows gives way to the next fresh article');
await context.close();

// Figures: two pictures a tile, fetched when their menu opens. The hero stands over the top edge of its tile, covers no
// words above it and leaves neither the other sides nor the menu; the scene keeps the hero's scale; the name is inside.
// Two a row, one full row under the crests of a wide dropdown and on a tablet; an odd last one takes the whole row of a phone.
for (const [width, perRow] of [[1440, 2], [1019, 2], [768, 4], [599, 2], [390, 2], [320, 2]]) {
	const desktop = width >= 1019;
	const { context: figureContext, page: figures } = await open(`${base}/`, width, 900, !desktop);
	const fetched = new Set();
	figures.on('request', r => { if (r.url().includes('/hs-manacost-site-header/figures/')) fetched.add(r.url()); });
	if (!desktop) {
		await figures.click('.hs-hdr__menu');
	}
	for (const id of ['meta', 'bg', 'decks', 'guides']) {
		const menu = `#hs-hdr-${desktop ? 'dd' : 'lv'}-${id}`;
		// Phones have «Потасовки» on the first level.
		const count = !desktop && id === 'guides' ? 3 : 4;
		const row = Math.min(count, desktop && ['decks', 'guides'].includes(id) ? 4 : perRow);
		const before = fetched.size;
		await figures.click(desktop ? `[data-hs-section="${id}"] .hs-hdr__caret` : `[data-hs-open="${id}"]`);
		await figures.waitForFunction(root => [...document.querySelectorAll(`${root} .hs-hdr__figure img`)].every(img => img.complete && img.naturalWidth === 490), menu, { timeout: 10000 }).catch(() => {});
		await figures.evaluate(root => document.querySelector(`${root} .hs-hdr__figure`).scrollIntoView({ block: 'center' }), menu);
		await figures.waitForTimeout(400);
		const drawn = await figures.locator(`${menu} .hs-hdr__figure`).evaluateAll((items, root) => {
			const box = document.querySelector(root).getBoundingClientRect();
			const tiles = items.map(item => item.getBoundingClientRect());
			const back = document.querySelector(`${root} .hs-hdr__back`), bar = back?.getBoundingClientRect();
			const words = [...document.querySelectorAll(`${root} .hs-hdr__text, ${root} .hs-hdr__gtitle`)].filter(el => !el.closest('.hs-hdr__figure') && el.offsetWidth > 1).map(el => {
				const range = document.createRange();
				range.selectNodeContents(el);
				return range.getBoundingClientRect();
			});
			// Whether the hero itself, not the transparent part of its picture, lies over the words.
			const covers = (img, hero, word) => {
				const left = Math.max(hero.left, word.left), top = Math.max(hero.top, word.top), wide = Math.min(hero.right, word.right) - left, high = Math.min(hero.bottom, word.bottom) - top;
				if (wide < 1 || high < 1) return false;
				const canvas = Object.assign(document.createElement('canvas'), { width: Math.ceil(hero.width), height: Math.ceil(hero.height) }), pen = canvas.getContext('2d');
				pen.drawImage(img, 0, 0, hero.width, hero.height);
				return pen.getImageData(left - hero.left, top - hero.top, wide, high).data.some((value, at) => at % 4 === 3 && value > 64);
			};
			return {
				perRow: tiles.filter(tile => Math.round(tile.top) === Math.round(tiles[0].top)).length,
				// Pictures far below the heading leave it alone, and it may be scrolled away.
				back: !back || tiles[0].top - bar.bottom > 60 || document.elementFromPoint(bar.right - 4, bar.bottom - 2)?.closest('button') === back,
				sideways: document.documentElement.scrollWidth > innerWidth || document.querySelector(root).scrollWidth > document.querySelector(root).clientWidth,
				tiles: items.map((item, i) => {
					const tile = tiles[i], hero = item.querySelector('.hs-hdr__figure-art img').getBoundingClientRect(), name = item.querySelector('.hs-hdr__text').getBoundingClientRect();
					const wide = tile.width > tiles[0].width * 1.5;
					return {
						loaded: [...item.querySelectorAll('img')].map(img => `${img.naturalWidth}x${img.naturalHeight}`).join() === '490x268,490x328',
						over: hero.top < tile.top - 15 && hero.top > box.top,
						clear: words.every(word => !covers(item.querySelector('.hs-hdr__figure-art img'), hero, word)),
						// The hero below reaches over the row gap with transparent pixels: every edge of a tile still opens its own link.
						pressed: [[0.5, 5], [0.9, 5], [0.7, tile.height - 5], [0.1, tile.height - 5]].every(([x, y]) => document.elementFromPoint(tile.left + tile.width * x, tile.top + y)?.closest('a') === item),
						shape: wide ? i === items.length - 1 && i % 2 === 0 && Math.abs(tile.height - tiles[0].height) <= 2 : tile.width / tile.height <= 490 / 268 + 0.01 && Math.abs(tile.width - tiles[0].width) <= 1,
						full: i < items.length - 1 || Math.abs(tile.right - item.closest('ul').getBoundingClientRect().right) <= 1,
						named: name.left >= tile.left && name.right <= tile.right && name.top > tile.top && name.bottom <= tile.bottom,
					};
				}),
			};
		}, menu);
		check(drawn.tiles.length === count && drawn.perRow === row && drawn.back && !drawn.sideways && drawn.tiles.every(tile => Object.values(tile).every(Boolean)), `Figures of ${id} at ${width}px: ${JSON.stringify(drawn)}`);
		check(fetched.size === before + count * 2, `Pictures of ${id} at ${width}px are fetched when it opens, each once: ${before}, then ${fetched.size}`);
		check(await figures.locator(`${menu} .hs-hdr__figure`).first().evaluate(item => getComputedStyle(item, '::after').opacity) === '0', `No figure is framed when ${id} opens at ${width}px`);
		await figures.screenshot({ path: `${shots}/figures-${id}-${width}.png` });
		if (!desktop) {
			await figures.locator(`${menu} .hs-hdr__figure`).first().evaluate(item => item.setAttribute('aria-current', 'page'));
			check(await reaches(figures, root => getComputedStyle(document.querySelector(`${root} .hs-hdr__figure`), '::after').opacity === '1', menu), `The figure of the current page keeps its gold frame in ${id}`);
			await figures.click(`${menu} .hs-hdr__back`);
		} else if (id === 'meta') {
			// While the pictures are on their way (hs-smooth-loading marks them so), only the scene has a ground.
			const ground = await figures.locator(`${menu} .hs-hdr__figure`).first().evaluate(item => [...item.querySelectorAll('img')].map(img => {
				const classes = img.className;
				img.setAttribute('data-hs-skeleton', '');
				img.className += ' lazyloading';
				const { backgroundColor, animationName } = getComputedStyle(img);
				img.removeAttribute('data-hs-skeleton');
				img.className = classes;
				return backgroundColor !== 'rgba(0, 0, 0, 0)' || animationName !== 'none';
			}));
			check(ground.join() === 'true,false', `Loading ground of the scene and of the hero: ${ground}`);
			await figures.focus('[data-hs-section="meta"] .hs-hdr__caret');
			await figures.keyboard.press('Tab');
			check(await figures.evaluate(root => document.activeElement === document.querySelector(`${root} .hs-hdr__figure`), menu), 'Tab goes from the arrow to the first figure');
			check(await reaches(figures, () => getComputedStyle(document.activeElement, '::after').opacity === '1'), 'The focused figure shows its gold frame');
		}
	}
	await figureContext.close();
}

// Arena class pictures: twelve tiles above the line of links; no picture is fetched until the dropdown opens, the tiles keep
// their shape while the pictures arrive, the keyboard reaches them with a visible frame; light and dark.
const CLASS_ART = /\/hs-manacost-site-header\/classes\/[a-z]+\.webp/;
for (const scheme of ['light', 'dark']) {
	const arenaContext = await browser.newContext({ viewport: { width: 1440, height: 900 } });
	if (scheme === 'dark') {
		await arenaContext.addInitScript(() => localStorage.setItem('hs-color-scheme', 'dark'));
	}
	const arena = await arenaContext.newPage();
	await arena.route(logoURL, serveLogo);
	arena.on('pageerror', e => report.errors.push(`arena ${scheme}: ${e.message}`));
	const art = [];
	arena.on('request', request => { if (CLASS_ART.test(request.url())) art.push(request.url()); });
	await arena.goto(`${base}/`);
	await arena.waitForLoadState('load');
	await arena.waitForTimeout(300);
	const tiles = arena.locator('#hs-hdr-dd-arena .hs-hdr__hero');
	check(await tiles.count() === 12, `Twelve class pictures in the Arena dropdown (${scheme})`);
	check(art.length === 0, `No class picture is fetched before the dropdown opens (${scheme})`);
	check(await arena.locator('#hs-hdr-dd-arena > .hs-hdr__group--heroes + .hs-hdr__group--line').count() === 1, 'The pictures sit above the line of links');
	const arenaCaret = arena.locator('[data-hs-section="arena"] .hs-hdr__caret');
	await arenaCaret.focus();
	await arena.keyboard.press('Enter');
	check(await openOnes(arena) === 'arena', `Enter opens the Arena dropdown (${scheme})`);
	const shapeAtOpen = await tiles.evaluateAll(items => items.map(item => Math.round(item.getBoundingClientRect().height)));
	await arena.waitForFunction(() => [...document.querySelectorAll('#hs-hdr-dd-arena .hs-hdr__hero img')].every(img => img.complete && img.naturalWidth === 288), null, { timeout: 10000 }).catch(() => {});
	check(await arena.locator('#hs-hdr-dd-arena .hs-hdr__hero img').evaluateAll(imgs => imgs.every(img => img.complete && img.naturalWidth === 288 && img.naturalHeight === 144)), `The open dropdown shows all twelve pictures (${scheme})`);
	check(new Set(art).size === 12, `Each picture is fetched once, on open (${scheme}): ${new Set(art).size}`);
	const shapeLoaded = await tiles.evaluateAll(items => items.map(item => Math.round(item.getBoundingClientRect().height)));
	check(JSON.stringify(shapeAtOpen) === JSON.stringify(shapeLoaded) && shapeLoaded.every(h => h >= 60), 'Tiles keep their shape while the pictures arrive');
	const layout = await tiles.evaluateAll(items => {
		const boxes = items.map(item => item.getBoundingClientRect());
		return { rows: new Set(boxes.map(b => Math.round(b.top))).size, perRow: boxes.filter(b => Math.round(b.top) === Math.round(boxes[0].top)).length };
	});
	check(layout.rows === 2 && layout.perRow === 6, `Six pictures a row on desktop: ${JSON.stringify(layout)}`);
	check(await tiles.evaluateAll(items => items.every(item => {
		const text = item.querySelector('.hs-hdr__text');
		const r = text.getBoundingClientRect();
		const t = item.getBoundingClientRect();
		return text.textContent.trim().length > 2 && r.left >= t.left && r.right <= t.right + 0.5 && r.bottom <= t.bottom + 0.5 && getComputedStyle(item).color === 'rgb(255, 255, 255)';
	})), 'Every class name is written inside its picture in white');
	await arena.keyboard.press('Tab');
	check(await arena.evaluate(() => document.activeElement.matches('#hs-hdr-dd-arena .hs-hdr__hero') && document.activeElement.getAttribute('href').endsWith('/arena/card-tier-list/death-knight/')), 'Tab goes to the first class picture');
	check(await reaches(arena, () => getComputedStyle(document.activeElement, '::after').opacity === '1'), 'The focused picture shows its gold frame');
	await arena.keyboard.press('Tab');
	check(await arena.evaluate(() => document.activeElement.getAttribute('href').endsWith('/arena/card-tier-list/demon-hunter/')), 'Tab walks the pictures in order');
	// The dark pass of manacost-color-scheme leaves the header alone: its pictures stay as drawn, nothing is painted under them.
	check(await arena.locator('#hs-hdr-dd-arena .hs-hdr__line .hs-hdr__i').evaluateAll(icons => icons.length > 3 && icons.every(icon => {
		const style = getComputedStyle(icon);
		return style.backgroundImage.startsWith('url("data:image/svg+xml') && style.backgroundColor === 'rgba(0, 0, 0, 0)' && !icon.style.backgroundColor;
	})), `Arena link icons keep their own colour (${scheme})`);
	await arena.mouse.move(5, 880);
	await arena.waitForTimeout(300);
	await arena.screenshot({ path: `${shots}/arena-desktop-${scheme}.png` });
	await arenaContext.close();
}

// Phone.
({ context, page } = await open(`${base}/`, 390, 844, true));
check(await page.locator('.hs-hdr__logo img').evaluate(image => image.naturalWidth === 192), 'The phone layout shows a decoded logo');
await page.click('.hs-hdr__menu');
check(await page.locator('.hs-hdr__menu').getAttribute('aria-expanded') === 'true' && await page.locator('#hs-hdr-panel').isVisible(), '«Меню» opens the panel');
check(await page.evaluate(() => document.documentElement.classList.contains('hs-hdr-open')), 'The page behind is locked');
check(await reaches(page, () => {
	const bars = document.querySelectorAll('.hs-hdr__burger > span');
	return getComputedStyle(bars[0]).transform !== 'none' && getComputedStyle(bars[1]).opacity === '0';
}), 'The three bars fold into a cross');
await page.screenshot({ path: `${shots}/phone-panel.png` });
await page.click('[data-hs-open="bg"]');
check(await page.locator('#hs-hdr-lv-bg').isVisible() && await page.locator('[data-hs-level="root"]').isHidden(), 'A section opens its own level');
check(await page.evaluate(() => document.activeElement.classList.contains('hs-hdr__ltitle')), 'Focus moves to the level title');
await page.screenshot({ path: `${shots}/phone-bg.png` });
await page.click('#hs-hdr-lv-bg .hs-hdr__back');
check(await page.evaluate(() => document.activeElement.getAttribute('data-hs-open')) === 'bg', '«Назад» returns to the first level, focus on the section');
for (const id of ['decks', 'meta', 'arena', 'guides']) {
	await page.click(`[data-hs-open="${id}"]`);
	// The level slides in from the right.
	check(await reaches(page, level => {
		const rows = [...document.querySelectorAll(`#hs-hdr-lv-${level} a`)].map(a => a.getBoundingClientRect());
		return rows.length > 5 && rows.every(r => r.height >= 44 && r.left >= 0 && r.right <= innerWidth);
	}, id), `Phone «${id}»: every link is easy to tap and in view`);
	await page.evaluate(() => { window.hsEvents = []; window.plausible = (...args) => window.hsEvents.push(args); });
	await page.locator(`#hs-hdr-lv-${id} a`).first().evaluate(a => { a.addEventListener('click', e => e.preventDefault(), { once: true }); a.click(); });
	check(await page.evaluate(() => window.hsEvents.map(e => e[1].props.place).join()) === `panel-${id}`, `Counted: panel-${id}`);
	await page.waitForTimeout(250);
	await page.screenshot({ path: `${shots}/phone-${id}.png` });
	await page.click(`#hs-hdr-lv-${id} .hs-hdr__back`);
}
check(await page.evaluate(() => {
	window.hsEvents = [];
	const card = document.createElement('div');
	card.className = 'hs-ad-menu';
	card.innerHTML = '<a href="/ad-go/1/">ad</a>';
	card.firstChild.addEventListener('click', e => e.preventDefault());
	document.querySelector('[data-hs-level="root"]').append(card);
	card.firstChild.click();
	card.remove();
	return window.hsEvents.length === 0;
}), 'The partner card in the panel is an ad, not a menu link');
await page.evaluate(() => { delete window.plausible; });
await page.keyboard.press('Escape');
check(await page.locator('#hs-hdr-panel').isHidden() && await page.evaluate(() => document.activeElement.classList.contains('hs-hdr__menu')), 'Esc closes the panel, focus on «Меню»');
await page.click('.hs-hdr__menu');
await page.keyboard.press('Shift+Tab');
check(await page.locator('#hs-hdr-panel').isVisible() && await page.evaluate(() => !!document.activeElement.closest('#hs-hdr .hs-hdr__bar')), 'Shift+Tab from the first item goes back to the bar, the panel stays open');
await page.locator('#hs-hdr-panel [data-hs-level="root"] .hs-hdr__pfoot a').last().focus();
await page.keyboard.press('Tab');
check(await page.locator('#hs-hdr-panel').isHidden(), 'Tab past the end of the panel closes it');
// Things under the shade that the document cannot stop: an ad frame and a button with its own handler.
await page.click('.hs-hdr__menu');
const under = await page.evaluate(() => {
	const edge = Math.ceil(document.querySelector('#hs-hdr-panel').getBoundingClientRect().bottom);
	window.hsUnderShade = 0;
	const frame = document.createElement('iframe');
	frame.srcdoc = '<body style="margin:0;background:#c00">ad</body>';
	frame.style.cssText = 'position:fixed;left:0;bottom:0;width:100%;height:40px;border:0;z-index:9995';
	const button = document.createElement('button');
	button.textContent = 'own handler';
	button.style.cssText = `position:fixed;left:0;top:${edge + 4}px;width:100%;height:16px;z-index:9995`;
	button.addEventListener('click', () => { window.hsUnderShade++; });
	document.body.append(frame, button);
	return edge + 12;
});
// Here the bar stands 143px below the top (this theme's own title); on the site it is the first thing on the screen.
check(under < 804, `The open panel leaves a place to tap beside it: ${under}px`);
const before = page.url();
check(await page.evaluate(y => [820, y].every(top => document.elementFromPoint(200, top).closest('.hs-hdr__shade')), under), 'The shade covers the page: an ad frame and buttons under it get no tap');
check(await page.locator('.hs-hdr__shade').evaluate(el => getComputedStyle(el).cursor) === 'pointer', 'The shade looks clickable, so iOS Safari delivers its tap');
await page.mouse.click(200, under);
check(await page.locator('#hs-hdr-panel').isHidden() && page.url() === before && await page.evaluate(() => window.hsUnderShade) === 0, 'A tap on the shade closes the panel and reaches nothing under it');
await page.click('.hs-hdr__menu');
await page.mouse.click(200, 820);
check(await page.locator('#hs-hdr-panel').isHidden(), 'A tap on the shade over the ad frame closes the panel too');
await context.close();

// Phone: the Arena level shows the class pictures three a row, fetched when the level opens, no sideways scroll.
({ context, page } = await open(`${base}/`, 390, 844, true));
const phoneArt = [];
page.on('request', request => { if (CLASS_ART.test(request.url())) phoneArt.push(request.url()); });
await page.click('.hs-hdr__menu');
await page.waitForTimeout(300);
check(phoneArt.length === 0, 'The phone panel fetches no class picture before the Arena level opens');
await page.click('[data-hs-open="arena"]');
check(await page.locator('#hs-hdr-lv-arena').isVisible(), 'The Arena level opens');
await page.waitForTimeout(400);
await page.waitForFunction(() => [...document.querySelectorAll('#hs-hdr-lv-arena .hs-hdr__hero img')].every(img => img.complete && img.naturalWidth === 288), null, { timeout: 10000 }).catch(() => {});
const phoneTiles = await page.locator('#hs-hdr-lv-arena .hs-hdr__hero').evaluateAll(items => {
	const boxes = items.map(item => item.getBoundingClientRect());
	return { count: items.length, perRow: boxes.filter(b => Math.round(b.top) === Math.round(boxes[0].top)).length, inView: boxes.every(b => b.left >= 0 && b.right <= innerWidth + 0.5), boxes: boxes.slice(0, 3).map(b => [Math.round(b.left), Math.round(b.right)]), loaded: items.every(item => item.querySelector('img').complete && item.querySelector('img').naturalWidth === 288) };
});
check(phoneTiles.count === 12 && phoneTiles.perRow === 3 && phoneTiles.inView && phoneTiles.loaded, `Phone: twelve pictures, three a row, all in view and loaded: ${JSON.stringify(phoneTiles)}`);
check(await page.evaluate(() => [document.documentElement, document.getElementById('hs-hdr-panel'), document.getElementById('hs-hdr-lv-arena')].every(el => el.scrollWidth <= el.clientWidth)), 'Phone Arena level does not scroll sideways');
check(await page.locator('#hs-hdr-lv-arena .hs-hdr__hero').evaluateAll(items => items.every(item => getComputedStyle(item, '::after').opacity === '0')), 'Phone: no picture stays framed after the tap that opened the level');
await page.screenshot({ path: `${shots}/arena-phone.png` });
await context.close();

// A page where the theme bar did not get the new header (another plugin answered first): the theme's own phone
// toggle comes back instead of leaving the phone with no menu.
context = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
page = await context.newPage();
await page.route(`${base}/`, async route => {
	const res = await route.fetch();
	route.fulfill({ response: res, body: (await res.text()).replace('id="hs-hdr"', 'id="hs-hdr-gone"') });
});
await page.goto(`${base}/`);
check(await page.evaluate(() => !document.body.classList.contains('hs-hdr2')) && await page.locator('#td-top-mobile-toggle').isVisible(), 'Without the new header in the page the theme keeps its phone menu');
await context.close();

// No sideways scroll at the brief's widths.
for (const [w, h, m] of [[320, 640, true], [390, 844, true], [768, 1024, true], [1019, 768, false], [1024, 768, false], [1100, 800, false], [1140, 800, false], [1141, 800, false], [1440, 900, false], [1920, 1080, false]]) {
	({ context, page } = await open(`${base}/`, w, h, m));
	check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `No horizontal scroll at ${w}px`);
	if (m) {
		check(await page.locator('.hs-hdr__quick a').evaluateAll(as => as.length === 4 && as.every(a => a.getBoundingClientRect().right <= innerWidth + 0.5 && a.offsetHeight >= 44)), `All four quick links are in view at ${w}px`);
	}
	if (!m) {
		// The theme boxes the bar at 980px below 1141px: «Лента колод» and the five sections must end before VIP.
		check(await page.evaluate(() => {
			// This WordPress has no reader's cabinet; its button takes room on the live site.
			const row = document.querySelector('#hs-hdr .hs-hdr__tools');
			if (!row.querySelector('.hs-hdr__account')) {
				row.append(Object.assign(document.createElement('a'), { className: 'hs-hdr__tool hs-hdr__account' }));
			}
			const tools = row.getBoundingClientRect();
			const items = [...document.querySelectorAll('#hs-hdr .hs-hdr__sections > li')].map(li => li.getBoundingClientRect());
			return items.length === 6 && items.every((r, i) => r.right <= tools.left + 0.5 && (i === 0 || r.left >= items[i - 1].right - 0.5) && r.top === items[0].top);
		}), `The bar fits in one row before the tools at ${w}px`);
	}
	await page.screenshot({ path: `${shots}/closed-${w}.png` });
	await context.close();
}

// The integration theme omits the mobile overlay. Reproduce its delayed visibility transition.
const searchPhone = await browser.newPage({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
searchPhone.on('pageerror', e => report.errors.push(e.message));
await searchPhone.setContent(`<meta name="viewport" content="width=device-width, initial-scale=1">
	<style>
		.td-search-wrap-mob .td-drop-down-search { visibility: hidden; opacity: 0 }
		.td-search-opened .td-drop-down-search { visibility: visible !important; opacity: 1; transition: all .5s ease .3s }
	</style>
	<nav id="hs-hdr"><a class="hs-hdr__crest" href="/hearthstone-top-decks/mag/"><span class="hs-nav-ico hs-nav-ico--cls-mage"></span>Маг</a></nav>
	<button id="td-header-search-button-mob">Поиск</button>
	<div class="td-search-wrap-mob"><div class="td-drop-down-search">
		<form><input id="td-header-search-mob" type="text"><div id="td-aj-search-mob"></div></form>
	</div></div>`);
await searchPhone.addStyleTag({ path: 'wordpress/mu-plugins/hs-manacost-search/search.css' });
await searchPhone.evaluate(() => { window.hsSearch = { endpoint: 'https://search.invalid/suggest' }; });
await searchPhone.addScriptTag({ path: 'wordpress/mu-plugins/hs-manacost-search/search.js' });
await searchPhone.locator('#td-header-search-button-mob').press('Enter');
check(await searchPhone.evaluate(() => document.activeElement.id === 'td-header-search-mob'), 'Focus mobile search before the fade completes');
await searchPhone.route('https://search.invalid/**', route => {
	const q = new URL(route.request().url()).searchParams.get('q');
	const posts = q.toLowerCase() === 'маг' ? [{ title: 'Гайд по Магу', url: '/guide/' }] : [];
	const decks = [{ title: 'Темпо Маг', url: '/deck/' }];
	return route.fulfill({ json: { ready: true, q, posts, decks, counts: { posts: posts.length, decks: 1 }, all_url: '/?s=mag' }, headers: { 'Access-Control-Allow-Origin': '*' } });
});
const field = searchPhone.getByRole('combobox');
await field.fill('Mage');
await searchPhone.locator('a[href="/library/?class=mage"]').waitFor({ timeout: 2000 });
check(await searchPhone.getByText('Колоды: Маг').isVisible(), 'An English class query opens the Russian deck catalogue');
await field.fill('маг');
await searchPhone.getByText('Гайд по Магу').waitFor({ timeout: 3000 });
check(await searchPhone.getByText('Темпо Маг').isVisible(), 'Both kinds of matches appear on first input');
await searchPhone.getByRole('button', { name: /Колоды 1/ }).click();
check(!await searchPhone.getByText('Гайд по Магу').count(), 'Only decks after filtering');
await field.fill('Маг & лёд');
await searchPhone.locator('a[href*="library/wild/"]').filter({ hasText: 'Карты' }).waitFor({ timeout: 3000 });
await searchPhone.waitForFunction(() => document.querySelector('a[href*="library/wild/"]')?.getAttribute('href').endsWith(encodeURIComponent('Маг & лёд')));
check(await searchPhone.getByText('Темпо Маг').isVisible(), 'Deck-only results stay visible');
check((await searchPhone.getByText('Герои БГ').getAttribute('href')) === '/battleground/heroes/#q=' + encodeURIComponent('Маг & лёд'), 'Keep the typed hero query');
await field.press('ArrowDown');
check(await field.getAttribute('aria-activedescendant'), 'Suggestions respond to keyboard navigation');
await searchPhone.route('https://search.invalid/**', route => route.abort());
await field.fill('запасной поиск');
await searchPhone.getByText('Искать на сайте').waitFor({ timeout: 2000 });
check((await searchPhone.getByText('Искать на сайте').getAttribute('href')) === '/?s=' + encodeURIComponent('запасной поиск'), 'Full search survives a failed suggestion request');
await searchPhone.keyboard.press('Escape');
check(await searchPhone.evaluate(() => !document.body.classList.contains('td-search-opened')), 'Escape closes mobile search immediately');
await searchPhone.close();

// Scrolling down, the bar stops at the edge of the screen instead of leaving it and jumping back. Real theme script and
// styles: the integration theme does not load them.
for (const { width, admin, motion } of [{ width: 1440, admin: 0 }, { width: 1440, admin: 32 }, { width: 1440, admin: 32, motion: 'reduce' }, { width: 390, admin: 0 }]) {
	const name = `${width}px${admin ? ', admin bar' : ''}${motion ? ', reduced motion' : ''}`;
	const pinning = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: motion || 'no-preference' });
	pinning.on('pageerror', e => report.errors.push(`pinning ${name}: ${e.message}`));
	const read = path => readFileSync(path, 'utf8');
	const menu = 'wordpress/mu-plugins/hs-manacost-nav-menu/';
	const above = 390 === width ? 0 : 174;
	await pinning.goto(`${base}/wp-includes/js/jquery/jquery.min.js`);
	await pinning.setContent(`<!DOCTYPE html><html><head><style>${read('wordpress/plugins/td-standard-pack/Newspaper/assets/css/td_standard_pack_main.css')}</style><style>${read(menu + 'shared.css')}</style>
		<style>body{margin:0}#wpadminbar{position:fixed;top:0;width:100%;height:${admin}px;z-index:99999}</style><script>${read(menu + 'header.js')}</script></head>
		<body class="${admin ? 'admin-bar' : ''}" style="padding-top:${admin}px">${admin ? '<div id="wpadminbar"></div>' : ''}
		<div class="td-header-wrap"><div style="height:${above}px"></div><div class="td-header-menu-wrap-full" style="position:relative"><div class="td-header-menu-wrap"><div style="height:96px"></div></div></div></div>
		<div style="height:4000px"></div>
		<script src="${base}/wp-includes/js/jquery/jquery.min.js"></script><script>window.tds_snap_menu='snap';window.hsSmartSnap=1;window.tds_more_articles_on_post_pages_distance_from_top=0;</script>
		<script>${read('wordpress/plugins/td-composer/legacy/Newspaper/js/tagdiv_theme.min.js')}</script></body></html>`);
	const steps = await pinning.evaluate(async ({ from, phone }) => {
		const bar = document.querySelector('.td-header-menu-wrap'), frame = bar.parentNode, seen = [];
		const move = async y => {
			scrollTo({ top: y, behavior: 'instant' });
			await new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done)));
			seen.push({ y, top: bar.getBoundingClientRect().top, natural: frame.getBoundingClientRect().top, pinned: bar.classList.contains('td-affix') });
		};
		for (let y = Math.max(from - 20, 0); y <= from + 60; y += 4) await move(y);
		const down = seen.splice(0);
		if (phone) return { down };
		await Promise.all(bar.getAnimations().map(move => move.finished));
		const rest = bar.getBoundingClientRect().top;
		for (let y = from + 60; y >= from - 20; y -= 4) await move(y);
		const up = seen.splice(0);
		// One wheel turn far past the edge: the bar comes down from above, not at once.
		scrollTo({ top: from + 900, behavior: 'instant' });
		await new Promise(done => requestAnimationFrame(done));
		const glide = bar.getAnimations().length;
		await Promise.all(bar.getAnimations().map(move => move.finished));
		return { down, rest, up, glide, landed: bar.getBoundingClientRect().top };
	}, { from: above, phone: 390 === width });
	const sofar = JSON.stringify(steps.down.map(s => [s.y, Math.round(s.top)]));
	check(steps.down.every(s => s.natural >= admin || s.pinned), `Pinned as soon as it reaches the edge (${name}) ${sofar}`);
	check(steps.down.slice(1).every((s, i) => s.top - steps.down[i].top <= 5), `No jump back down while scrolling down (${name}) ${sofar}`);
	if (390 !== width) {
		check(steps.down.every(s => s.top >= admin - 5) && steps.rest === admin, `Never leaves the screen (${name}) ${sofar}`);
		check(steps.up.every(s => Math.abs(s.top - Math.max(s.natural, admin)) < 1), `Lets go at the same place on the way up (${name})`);
		check(steps.landed === admin && (motion ? 0 === steps.glide : steps.glide > 0), `A long scroll step ends in a glide (${name})`);
	}
	await pinning.close();
}

// Cold stylesheet request from a cached page that still has the single pre-split URL.
const cached = await browser.newPage({ viewport: { width: 390, height: 844 }, reducedMotion: 'reduce' });
await cached.setContent(`<link rel="stylesheet" href="${base}/wp-content/mu-plugins/hs-manacost-nav-menu/nav-menu.css?ver=1.0.0-912298ef">
	<div class="td-header-wrap"><div class="td-header-menu-wrap td-affix hs-hdr-away">
	<span class="hs-nav-ico hs-nav-ico--cls-mage"></span><span class="hs-nav-ico hs-nav-ico--home"></span>
	</div></div>`);
check(await cached.evaluate(() => {
	const icon = name => getComputedStyle(document.querySelector('.hs-nav-ico--' + name), '::before');
	return icon('cls-mage').backgroundImage.includes('class-crests.webp') && icon('home').maskImage.includes('data:image/svg+xml')
		&& document.querySelector('.hs-hdr-away').getBoundingClientRect().bottom <= 0;
}), 'The previous stylesheet URL keeps the crests, legacy icons and sticky bar together');
await cached.close();

check(report.errors.length === 0, 'No page errors: ' + report.errors.join(' | '));
await browser.close();
writeFileSync('.artifacts/site-header/report.json', JSON.stringify(report, null, 2));
console.log(`site-header browser: PASS (${report.checks.length} checks)`);
