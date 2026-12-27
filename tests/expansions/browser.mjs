// Hearthstone expansions page in a real browser: route, SEO tags, cards and tag links, hover and keyboard
// states, reduced motion, year links, dark theme and widths.
import { aside } from '../../ops/performance/side-by-side.mjs';
import { loginToAdmin } from '../support/integration-login.mjs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { headValue } from '../support/page-head.mjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/expansions/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const path = '/expansions/';
const shots = '.artifacts/expansions/screenshots';
mkdirSync(shots, { recursive: true });
const report = { errors: [], checks: [], notes: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
const overflow = page => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
// Scale of an element's computed transform (1 when none).
const scale = locator => locator.evaluate(el => {
	const t = getComputedStyle(el).transform;
	return t === 'none' ? 1 : new DOMMatrixReadOnly(t).a;
});
const opacity = locator => locator.evaluate(el => Number(getComputedStyle(el).opacity));
// Waits for a transition to reach its end state instead of a fixed time (the CI runner has one CPU).
const until = async (fn, name) => {
	for (let i = 0; i < 60; i++) {
		if (await fn()) {
			return true;
		}
		await new Promise(resolve => setTimeout(resolve, 50));
	}
	assert.fail('Timed out waiting: ' + name);
};
const near = (value, target) => Math.abs(value - target) < 0.01;

check(fixture.links && Object.keys(fixture.links).sort().join() === '15-sezon-polej-srazhenij,exo-beskonechnosti,kataklizm', 'Only the tags with a post are linked: ' + JSON.stringify(fixture.links));

const browser = await launchFixtureBrowser({ headless: true });
// Three parts have pages of their own: the gallery with the seasons and tags, Firefox and the sizes of the patch cards.
// On a stand with processors to spare they run beside the main one, the patches.
const gallery = aside(async () => {
	const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
	const page = await context.newPage();
	page.on('pageerror', e => report.errors.push(e.message));

	const redirect = await context.request.get(`${base}/expansions?utm_source=vk`, { maxRedirects: 0 });
	check(redirect.status() === 301 && redirect.headers().location.endsWith('/expansions/?utm_source=vk'), 'Missing slash redirects permanently with campaign tags');

	const response = await page.goto(`${base}${path}`);
	check(response.status() === 200, 'Page answers 200');
	check((await page.title()).startsWith('Все дополнения Hearthstone по годам'), 'Page title: ' + await page.title());
	check(await page.locator('h1').count() === 1 && (await page.locator('h1').textContent()).trim() === 'Дополнения Hearthstone', 'One page heading');
	const bodyClass = await page.locator('body').getAttribute('class');
	check(!bodyClass.includes('error404') && bodyClass.includes('hs-expansions-page'), 'Body class of the page, not a 404');
	const robots = await headValue(page, 'meta[name="robots"]');
	check(!String(robots).includes('noindex'), 'Indexable on the integration host');
	const canonical = await headValue(page, 'link[rel="canonical"]', 'href');
	if (canonical) {
		check(canonical === `${base}${path}`, 'Canonical is the page itself: ' + canonical);
	} else {
		report.notes.push('No canonical printer in the integration stack');
	}
	const preload = page.locator('link[rel="preload"][as="image"][fetchpriority="high"]');
	check(await preload.count() === 1 && (await preload.getAttribute('href')).endsWith('/hs-expansions/band/reign-of-the-black-empire-700.webp') && (await preload.getAttribute('imagesrcset')).includes('reign-of-the-black-empire-1400.webp 1400w'), 'The header art is preloaded');
	const bandArt = page.locator('.hs-exp-band__art');
	check(await bandArt.count() === 1 && await bandArt.evaluate(img => img.complete && img.naturalWidth >= 700 && new URL(img.currentSrc).pathname.includes('/hs-expansions/band/reign-of-the-black-empire-')), 'The newest set\'s art loads in the header');
	const style = page.locator('link[rel="stylesheet"][href*="/hs-expansions/expansions.css"]');
	check(await style.count() === 1, 'Scoped stylesheet on the page');
	check(await page.locator('script[src*="hs-expansions"]').count() === 0, 'No page script');

	// Band, year links and sections.
	check(await page.locator('.hs-exp-band__crumbs a').first().textContent() === 'Главная' && await page.locator('.hs-exp-band [aria-current="page"]').textContent() === 'Дополнения', 'Crumbs in the band');
	check(await page.locator('.hs-exp-band h1').evaluate(h1 => getComputedStyle(h1).color) === 'rgb(255, 255, 255)', 'White title on the dark band');
	check(await page.locator('.hs-exp-year').count() === 12 && await page.locator('.hs-exp-years a').count() === 12, 'Twelve years, twelve year links');
	const cards = page.locator('.hs-exp-card');
	check(await cards.count() === 40, '40 cards');
	const caverns = page.locator('.hs-exp-card', { has: page.locator('.hs-exp-card__wordmark') });
	check(await caverns.count() === 1 && (await caverns.locator('.hs-exp-card__title').textContent()) === 'Пещеры Времени' && (await caverns.locator('.hs-exp-card__kind').textContent()) === 'Вольный набор', 'Caverns of Time: set icon, name as text, «Вольный набор»');
	check(JSON.stringify(await page.locator('.hs-exp-year').first().locator('.hs-exp-card__logo').evaluateAll(imgs => imgs.map(img => img.alt))) === JSON.stringify(['Власть Темной Империи', 'Побег из Аметистовой крепости', 'Катаклизм']), 'Newest year first, newest set first');
	const links = page.locator('a.hs-exp-card__in');
	check(await links.count() === 1 && (await links.getAttribute('href')).endsWith('/tag/kataklizm/'), 'Only Cataclysm links to its tag; a tag without posts and missing tags are not links');
	const tag = await context.request.get(await links.getAttribute('href'));
	check(tag.status() === 200, 'The linked tag page answers 200');
	check((await cards.nth(2).locator('.hs-exp-card__meta').innerText()).replace(/\s+/g, ' ').trim() === 'Дополнение 17 марта 2026', 'Kind and release day');
	check(await cards.locator('.hs-exp-card__kind', { hasText: 'Приключение' }).count() === 5, 'Five adventures');
	// Mini-sets and class sets: a smaller card under their expansion.
	const minis = page.locator('.hs-exp-mini');
	check(await minis.count() === 18 && await page.locator('.hs-exp-card.has-extra').count() === 18, '18 mini-cards, each under its expansion');
	for (const name of ['В розыске', 'Исцеление Азерота']) {
		const group = minis.filter({ hasText: name });
		check(await group.getByText('Классовые наборы', { exact: true }).isVisible(), 'Russian class set label for ' + name);
		check(await group.evaluate(card => card.querySelector('.hs-exp-mini__logo').src ===
			card.closest('li').querySelector('.hs-exp-card__logo').src), 'Russian wordmark of the matching expansion for ' + name);
	}
	check(await minis.evaluateAll(items => items.every(card => card.innerText.includes('Классовые наборы') ||
		new URL(card.querySelector('.hs-exp-mini__logo').src).pathname.includes('/hs-expansions/mini-logos/'))), 'Other mini-sets keep their own logos');
	const echo = page.locator('a.hs-exp-mini');
	check(await echo.count() === 1 && (await echo.getAttribute('href')).endsWith('/tag/exo-beskonechnosti/'), 'A mini-card links to its own tag when the tag has posts');
	check((await echo.innerText()).replace(/\u2060/g, '').replace(/\s+/g, ' ').includes('«Эхо Бесконечности» 13 января 2026') && (await echo.locator('.hs-exp-mini__logo').getAttribute('alt')) === 'Мини-набор', 'Mini-set logo, name and day');
	// The accessible name the browser computes, with and without the stylesheet's layout.
	const echoLink = page.getByRole('link', { name: /^Мини-набор «\u2060?Эхо Бесконечности\u2060?» 13 января 2026$/ });
	check(await echoLink.count() === 1 && (await echoLink.getAttribute('href')).endsWith('/tag/exo-beskonechnosti/'), 'The mini-card link is named «Мини-набор «Эхо Бесконечности» 13 января 2026»');
	check(await page.getByRole('link', { name: /^Катаклизм Дополнение 17 марта 2026$/ }).count() === 1, 'The card link is named «Катаклизм Дополнение 17 марта 2026»');
	check((await context.request.get(await echo.getAttribute('href'))).status() === 200, 'The linked mini-set tag page answers 200');

	// Images: the first row at once, the rest lazily, every file arrives.
	const eager = await page.locator('.hs-exp-card img[loading="eager"]').count();
	check(eager === 10, 'Art and logo of the first three cards and their mini-cards load at once: ' + eager);
	await page.evaluate(async () => {
		for (let y = 0; y < document.documentElement.scrollHeight; y += 600) {
			window.scrollTo(0, y);
			await new Promise(resolve => setTimeout(resolve, 60));
		}
	});
	await page.waitForFunction(() => [...document.querySelectorAll('#hs-expansions img')].every(img => img.complete && img.naturalWidth > 0), null, { timeout: 20000 });
	check(true, 'Every art and logo file arrives');
	const remote = await page.locator('#hs-expansions img').evaluateAll((imgs, origin) => imgs.map(img => img.currentSrc).filter(src => !src.startsWith(origin + '/wp-content/mu-plugins/hs-expansions/')), base);
	check(remote.length === 0, 'Art and logos come from the plugin folder: ' + remote.slice(0, 3).join(' | '));
	await page.evaluate(() => window.scrollTo(0, 0));

	// Card shape and logo size.
	const cataclysm = links.first();
	const box = await cataclysm.boundingBox();
	check(Math.abs(box.width / box.height - 13 / 8) < 0.03, `Card keeps 13:8: ${box.width}x${box.height}`);
	const logoBox = await cataclysm.locator('.hs-exp-card__name').boundingBox();
	check(logoBox.height / box.height >= 0.65 && logoBox.width / box.width >= 0.85, 'The logo area fills most of the card');
	const drawn = await cataclysm.locator('.hs-exp-card__logo').evaluate(img => {
		const r = img.getBoundingClientRect();
		const ratio = img.naturalWidth / img.naturalHeight;
		return Math.min(r.width, r.height * ratio) / img.closest('.hs-exp-card__in').getBoundingClientRect().width;
	});
	check(drawn >= 0.55, `The Cataclysm logo is drawn at ${Math.round(drawn * 100)}% of the card width`);
	check((await cataclysm.locator('.hs-exp-card__logo').evaluate(img => getComputedStyle(img).filter)).includes('drop-shadow'), 'The logo has a shadow');
	const columns = async () => page.locator('.hs-exp-grid').first().evaluate(grid => getComputedStyle(grid).gridTemplateColumns.split(' ').length);
	check(await columns() === 3, 'Three cards in a row on a wide screen');
	await page.screenshot({ path: `${shots}/desktop.png` });

	// Hover: the art darkens, the logo comes forward, the card lifts.
	const shade = cataclysm.locator('.hs-exp-card__shade');
	const logo = cataclysm.locator('.hs-exp-card__logo');
	check(await opacity(shade) === 0 && await scale(logo) === 1, 'Resting card');
	await cataclysm.hover();
	await until(async () => await opacity(shade) === 1 && near(await scale(logo), 1.12), 'card hover');
	check(true, 'Hover darkens the art and brings the logo forward');
	check(await scale(cataclysm) > 1, 'Hover lifts the card');
	const logoTop = await cataclysm.locator('.hs-exp-card__logo').evaluate(img => img.getBoundingClientRect().top - img.closest('.hs-exp-card__in').getBoundingClientRect().top);
	check(logoTop >= 0, 'The raised logo stays inside the card: ' + logoTop);
	await page.screenshot({ path: `${shots}/hover.png`, clip: { x: 0, y: Math.max(0, box.y - 40), width: 1440, height: box.height + 80 } });
	const plain = cards.nth(0).locator('.hs-exp-card__in');
	await plain.hover();
	await until(async () => await opacity(shade) === 0, 'previous card at rest');
	check(await opacity(plain.locator('.hs-exp-card__shade')) === 0 && await scale(plain.locator('.hs-exp-card__logo')) === 1, 'A card that is not a link does not pretend to be one');
	await echo.scrollIntoViewIfNeeded();
	await echo.hover();
	await until(async () => await opacity(echo.locator('.hs-exp-mini__shade')) === 1 && near(await scale(echo.locator('.hs-exp-mini__badge')), 1.1), 'mini-card hover');
	check(true, 'A linked mini-card darkens and brings its logo forward on hover');
	await page.screenshot({ path: `${shots}/mini-hover.png` });
	await page.mouse.move(0, 0);
	await page.evaluate(() => window.scrollTo(0, 0));
	await until(async () => await opacity(shade) === 0, 'rest');

	// Keyboard: the same state on focus, with a visible outline.
	await page.locator('.hs-exp-years a').last().focus();
	await page.keyboard.press('Shift+Tab');
	for (let i = 0; i < 40 && !(await cataclysm.evaluate(el => el === document.activeElement)); i++) {
		await page.keyboard.press('Tab');
	}
	check(await cataclysm.evaluate(el => el === document.activeElement && el.matches(':focus-visible')), 'The linked card is reached from the keyboard');
	await until(async () => await opacity(shade) === 1 && near(await scale(logo), 1.12), 'card focus');
	check(true, 'Focus shows the hover state');
	check(await cataclysm.evaluate(el => getComputedStyle(el).outlineStyle) === 'solid', 'Visible focus outline');
	const name = await cataclysm.evaluate(el => el.textContent.replace(/\s+/g, ' ').trim() + ' | ' + el.querySelector('img.hs-exp-card__logo').alt);
	check(name.includes('Катаклизм') && name.includes('17 марта 2026'), 'The link names the set and its day: ' + name);
	// The linked mini-card is the next stop on the keyboard path that is a link down the page.
	for (let i = 0; i < 20 && !(await echo.evaluate(el => el === document.activeElement)); i++) {
		await page.keyboard.press('Tab');
	}
	check(await echo.evaluate(el => el === document.activeElement && el.matches(':focus-visible')), 'The linked mini-card is reached from the keyboard');
	await until(async () => await opacity(echo.locator('.hs-exp-mini__shade')) === 1 && near(await scale(echo.locator('.hs-exp-mini__badge')), 1.1) && await scale(echo) > 1, 'mini-card focus');
	check(await echo.evaluate(el => getComputedStyle(el).outlineStyle) === 'solid', 'Focus on a mini-card shows the hover state and an outline');

	// Year links scroll to their section below the top edge.
	await page.locator('.hs-exp-years a[href="#god-2019"]').click();
	await page.waitForTimeout(300);
	const yearTop = await page.locator('#god-2019').evaluate(el => el.getBoundingClientRect().top);
	check(yearTop >= 0 && yearTop < 200, 'A year link scrolls to its year: ' + yearTop);

	// Reduced motion: the darkening stays, nothing moves.
	await page.emulateMedia({ reducedMotion: 'reduce' });
	await page.evaluate(() => window.scrollTo(0, 0));
	await page.mouse.move(0, 0);
	await cataclysm.hover();
	await until(async () => await opacity(shade) === 1, 'reduced-motion hover');
	check(await scale(logo) === 1 && await scale(cataclysm) === 1, 'With reduced motion only the darkening stays');
	await echo.scrollIntoViewIfNeeded();
	await echo.hover();
	await until(async () => await opacity(echo.locator('.hs-exp-mini__shade')) === 1, 'reduced-motion mini hover');
	check(await scale(echo.locator('.hs-exp-mini__badge')) === 1 && await scale(echo) === 1, 'Mini-cards also keep only the darkening with reduced motion');
	await page.mouse.move(0, 0);
	await page.emulateMedia({ reducedMotion: null });

	// Widths: no horizontal scroll and the expected columns.
	for (const [width, cols] of [[320, 1], [390, 1], [600, 2], [768, 2], [1024, 3], [1440, 3]]) {
		await page.setViewportSize({ width, height: 900 });
		await page.waitForTimeout(150);
		check(await overflow(page) <= 0, `No horizontal scroll at ${width}px`);
		check(await columns() === cols, `${cols} column(s) at ${width}px`);
		const meta = await cards.first().locator('.hs-exp-card__meta').boundingBox();
		const card = await cards.first().locator('.hs-exp-card__in').boundingBox();
		check(meta.y + meta.height <= card.y + card.height && meta.x >= card.x, `Kind and day stay inside the card at ${width}px`);
		// Every mini-card keeps its kind, name and day inside its box, and no word sticks out sideways.
		const spill = await page.locator('.hs-exp-mini').evaluateAll(minis => minis.filter(mini => {
			const box = mini.getBoundingClientRect();
			return [...mini.querySelectorAll('.hs-exp-mini__logo, .hs-exp-mini__kind, .hs-exp-mini__name, .hs-exp-mini__date')].some(part => {
				const r = part.getBoundingClientRect();
				return r.top < box.top - 0.5 || r.bottom > box.bottom + 0.5 || r.left < box.left - 0.5 || r.right > box.right + 0.5 || part.scrollWidth > part.clientWidth + 1;
			});
		}).map(mini => mini.querySelector('.hs-exp-mini__name').textContent));
		check(spill.length === 0, `Mini-card text stays inside at ${width}px: ` + spill.join(', '));
		await page.screenshot({ path: `${shots}/width-${width}.png` });
	}

	// Dark theme: the band and the cards stay dark, the year titles turn light.
	await page.setViewportSize({ width: 1440, height: 1000 });
	await page.evaluate(() => { try { localStorage.setItem('hs-color-scheme', 'dark'); } catch (e) {} });
	await page.reload();
	const dark = await page.evaluate(() => document.documentElement.getAttribute('data-hs-theme'));
	check(dark === 'dark', 'The site dark theme applies: ' + dark);
	const title = await page.locator('.hs-exp-year__title').first().evaluate(el => getComputedStyle(el).color);
	check(title !== 'rgb(23, 37, 44)', 'Year titles change colour in the dark theme: ' + title);
	const cardBg = await cards.first().locator('.hs-exp-card__in').evaluate(el => getComputedStyle(el).backgroundColor);
	check(cardBg === 'rgb(20, 17, 15)', 'Card background is not repainted: ' + cardBg);
	check(await page.locator('#hs-expansions [data-hs-light-style]').count() === 0, 'The dark theme repaints nothing inside the page');
	await page.screenshot({ path: `${shots}/dark.png` });

	// The Battlegrounds seasons page: same gallery, its own route, header, cards and SEO.
	await page.evaluate(() => { try { localStorage.removeItem('hs-color-scheme'); } catch (e) {} });
	const seasonsRedirect = await context.request.get(`${base}/battleground/seasons`, { maxRedirects: 0 });
	check(seasonsRedirect.status() === 301 && seasonsRedirect.headers().location.endsWith('/battleground/seasons/'), 'Seasons path without the slash redirects permanently');
	const seasonsResponse = await page.goto(`${base}/battleground/seasons/`);
	check(seasonsResponse.status() === 200 && (await page.title()).startsWith('Все сезоны Полей сражений Hearthstone'), 'Seasons page answers 200 with its title');
	check((await page.locator('h1').textContent()).trim() === 'Сезоны Полей сражений' && await page.locator('body.hs-expansions-page--seasons').count() === 1, 'Seasons heading and body class');
	check(await page.locator('.hs-exp-card').count() === 16 && await page.locator('.hs-exp-year').count() === 6, 'Sixteen season cards in six years');
	check(await page.locator('.hs-exp-card__icon[src*="/hs-expansions/icons/battlegrounds.webp"]').count() === 16, 'The Battlegrounds logo on every season');
	const season15 = page.locator('a.hs-exp-card__in');
	check(await season15.count() === 1 && (await season15.getAttribute('href')).endsWith('/tag/15-sezon-polej-srazhenij/'), 'A season with posts links to its tag');
	check(await page.getByRole('link', { name: /^15-й сезон Начало сезона 1 декабря 2026$/ }).count() === 1, 'The season link is named «15-й сезон Начало сезона 1 декабря 2026»');
	check(await page.locator('.hs-exp-band__art').evaluate(img => img.complete && img.naturalWidth >= 700 && new URL(img.currentSrc).pathname.includes('/band/season-15-')), 'The newest season\'s art loads in the header');
	await page.evaluate(async () => { for (let y = 0; y < document.documentElement.scrollHeight; y += 600) { window.scrollTo(0, y); await new Promise(r => setTimeout(r, 60)); } });
	await page.waitForFunction(() => [...document.querySelectorAll('#hs-expansions img')].every(img => img.complete && img.naturalWidth > 0), null, { timeout: 20000 });
	check(true, 'Every season image arrives');
	for (const width of [320, 768, 1440]) {
		await page.setViewportSize({ width, height: 900 });
		await page.waitForTimeout(150);
		check(await overflow(page) <= 0, `No horizontal scroll on the seasons page at ${width}px`);
		await page.screenshot({ path: `${shots}/seasons-${width}.png` });
	}
	await page.setViewportSize({ width: 1440, height: 1000 });

	// Tag pages of sets, mini-sets and seasons show their own header art.
	for (const [slug, band] of [['kataklizm', 'cataclysm'], ['exo-beskonechnosti', 'mini-across-the-timeways'], ['15-sezon-polej-srazhenij', 'season-15']]) {
		const tagResponse = await page.goto(`${base}/tag/${slug}/`);
		const art = page.locator('.hs-cat-head__art');
		const seen = { status: tagResponse.status(), count: await art.count(), src: await art.first().getAttribute('src', { timeout: 1000 }).catch(() => null), body: (await page.locator('body').getAttribute('class')).slice(0, 160) };
		check(seen.status === 200 && seen.count === 1 && String(seen.src).includes(`/hs-expansions/band/${band}-700.webp`), `Tag ${slug} shows its own art: ` + JSON.stringify(seen));
		check(await art.evaluate(img => img.complete && img.naturalWidth > 0), `The art of tag ${slug} loads`);
		if (slug === 'kataklizm') {
			await page.screenshot({ path: `${shots}/tag-kataklizm.png` });
		}
	}
	await context.close();
});
// Firefox drops the height reserved for a card outside the screen if its cell is a query container.
const firefoxes = aside(async () => {
	const firefox = await launchFixtureBrowser({ headless: true, engine: 'firefox' });
	const reader = await firefox.newPage({ viewport: { width: 1440, height: 900 } });
	await reader.goto(base + '/patches/35.6.2/');
	await reader.waitForTimeout(500);
	const heights = await reader.locator('#hs-patches .hp-change').evaluateAll(cells => cells.map(cell => Math.round(cell.getBoundingClientRect().height)));
	check(heights.length === 23 && Math.min(...heights) > 300, 'Cards outside the screen keep their height in Firefox: ' + heights);
	await firefox.close();
});

// Patch data is local. Flat magenta cards stand in for the picture server on its real canvases:
// a Battlegrounds card fills the picture, a constructed one sits below a transparent gutter,
// into which legendary art rises (CORE_GIL_836 plays one).
const flat = (width, height, [x, y, w, h], fill) => ({ contentType: 'image/svg+xml', body: `<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}"><rect x="${x}" y="${y}" width="${w}" height="${h}" fill="${fill}"/></svg>` });
const standIns = page => page.route('https://api.hs-manacost.ru/v1/renders/**', route => {
	const [, id, kind] = /\/renders\/(\w+)\/(normal|golden)_512\.webp/.exec(route.request().url());
	const height = kind === 'golden' ? 725 : 705;
	const constructed = id === 'CORE_GIL_836' ? [35, 50, 459, 680] : [26, 109, 445, 620];
	return route.fulfill(id.startsWith('BG') ? flat(512, height, [0, 0, 512, height], '#f0f') : flat(512, 776, constructed, '#f0f'));
});
// Pixels of an element as the reader sees it.
const pixels = async locator => locator.page().evaluateHandle(async png => {
	const image = await createImageBitmap(new Blob([Uint8Array.from(atob(png), char => char.charCodeAt(0))], { type: 'image/png' }));
	const ctx = new OffscreenCanvas(image.width, image.height).getContext('2d');
	ctx.drawImage(image, 0, 0);
	return ctx.getImageData(0, 0, image.width, image.height);
}, (await locator.screenshot({ animations: 'disabled' })).toString('base64'));
// Edges of the flat cards really painted inside an element: magenta from the server, cyan from the plugin.
const painted = async locator => (await pixels(locator)).evaluate(({ data, width }) => {
	const cards = {};
	for (let i = 0; i < data.length; i += 4) {
		const key = data[i + 2] < 250 ? '' : data[i] > 250 && data[i + 1] < 5 ? 'api' : data[i] < 5 && data[i + 1] > 250 ? 'local' : '';
		if (!key) continue;
		const x = i / 4 % width, y = Math.floor(i / 4 / width);
		const card = cards[key] ||= { left: x, top: y, right: x, bottom: y };
		card.left = Math.min(card.left, x);
		card.right = Math.max(card.right, x);
		card.bottom = y;
	}
	return cards;
});
const sameSize = ({ api, local }) => [['left', 'right'], ['top', 'bottom']].every(([from, to]) => Math.abs((api[to] - api[from]) / (local[to] - local[from]) - 1) < .05);
const decoded = locator => locator.evaluateAll(images => Promise.all(images.map(img => img.decode())));

// The two picture sources have different margins, the cards inside them must not. The viewer
// shows the same frame as the cell on every screen.
const sizes = aside(async () => {
	const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
	page.on('pageerror', e => report.errors.push(e.message));
	await standIns(page);
	const archive = page.locator('#hs-patches');
	const viewer = page.locator('.hs-lightbox[open]');
	const localCards = '**/hs-expansions/patches/cards/*.webp';
	await page.route(localCards, route => route.fulfill(flat(448, 603, [18, 18, 412, 567], '#0ff')));
	// Where the timewarp cost sits on the local card, as shares of its width and height.
	const costSpot = async (root, { local }) => {
		const [box, coin] = [await root.boundingBox(), await root.locator('.hp-coin').boundingBox()];
		return [(coin.x - box.x - local.left) / (local.right - local.left), (coin.y - box.y - local.top) / (local.bottom - local.top)];
	};
	for (const [patch, id] of [['34.4.2','BG34_Giant_031'],['35.6.2','BG33_323'],['36.0.3','JAIL_733']]) {
		await page.goto(`${base}/patches/${patch}/#card-${id}`);
		const cell = archive.locator('#card-' + id);
		const pair = viewer.locator('.hs-lightbox__pair');
		const warped = id === 'BG34_Giant_031';
		for (const [width, height] of [[1440,900],[768,1024],[390,844],[844,390]]) {
			const at = `${id} at ${width}: `;
			await page.setViewportSize({width,height});
			await decoded(cell.locator('.hp-face img'));
			const cards = await painted(cell);
			const free = await cell.evaluate(box => {
				const top = box.getBoundingClientRect().top;
				return (box.querySelector('.hp-versions')?.getBoundingClientRect().bottom ?? top) - top;
			});
			check(sameSize(cards) && Math.abs(cards.api.top + cards.api.bottom - cards.local.top - cards.local.bottom) <= 6, 'Both cards have one size and height, ' + at + JSON.stringify(cards));
			check(cards.api.left > 0 && cards.api.top >= free && cards.api.right < cards.local.left, 'The card is whole and below the version switch, ' + at + free);
			await cell.locator('.hp-pair').click();
			await viewer.waitFor();
			await decoded(viewer.locator('.hs-lightbox__pair-image'));
			const large = await painted(pair);
			check(sameSize(large), 'Both cards have one size in the viewer, ' + at + JSON.stringify(large));
			if (warped) {
				// A server picture already shows the cost, only the local one gets a coin.
				check(await cell.locator('.hp-coin').count() === 1 && await viewer.locator('.hp-coin').count() === 1, 'One added timewarp cost, ' + at);
				const [small, big] = [await costSpot(cell, cards), await costSpot(pair, large)];
				check(small.every((share, i) => Math.abs(share - big[i]) < .03), 'The timewarp cost keeps its place in the viewer, ' + at + [small, big]);
			}
			await page.keyboard.press('Escape');
			await viewer.waitFor({state:'hidden'});
		}
	}
	await page.setViewportSize({width:1440,height:900});
	await page.goto(base + '/patches/36.0.3/#card-CORE_GIL_836');
	await archive.locator('#card-CORE_GIL_836 .hp-pair').click();
	await viewer.waitFor();
	await decoded(viewer.locator('.hs-lightbox__pair-image'));
	const legendary = await painted(viewer.locator('.hs-lightbox__pair'));
	const captions = await viewer.locator('.hs-lightbox__pair').evaluate(pair => [...pair.querySelectorAll('figcaption')].map(label => label.getBoundingClientRect().bottom - pair.getBoundingClientRect().top));
	check(captions.length === 2 && Math.abs(captions[0] - captions[1]) < 2 && legendary.api.top >= captions[0], 'Legendary art stays below level captions: ' + [legendary.api.top, ...captions]);
	await page.keyboard.press('Escape');
	await viewer.waitFor({state:'hidden'});
	// Safari 15 and Firefox 120 skip the block with container units and :has().
	const styles = '**/hs-expansions/patches.css*';
	await page.route(styles, async route => {
		const response = await route.fetch();
		return route.fulfill({ response, body: (await response.text()).replace('@supports (width:1cqw)', '@supports (width:1none)') });
	});
	await page.goto(base + '/patches/35.6.2/#card-BG33_323');
	// The last two sizes are a phone of that age, upright and on its side, with the browser bars on.
	for (const [width, height] of [[1440,900],[768,1024],[375,553],[667,331]]) {
		await page.setViewportSize({width,height});
		await archive.locator('#card-BG33_323 .hp-pair').click();
		await viewer.waitFor();
		await decoded(viewer.locator('.hs-lightbox__pair-image'));
		const comparison = viewer.locator('.hs-lightbox__pair');
		const old = await painted(comparison);
		const whole = Math.abs((old.api.bottom - old.api.top) / (old.api.right - old.api.left) - 705 / 512) < .05;
		// Above its top edge the buttons would cover the captions.
		const inside = await comparison.evaluate(pair => getComputedStyle(pair.firstElementChild).containerType === 'normal' && [...pair.querySelectorAll('figcaption')].every(label => label.getBoundingClientRect().top >= pair.getBoundingClientRect().top - 1));
		check(whole && sameSize(old) && inside, 'Older browsers show both cards whole and the captions clear at ' + width + ': ' + JSON.stringify([inside, old]));
		await page.keyboard.press('Escape');
		await viewer.waitFor({state:'hidden'});
	}
	await page.context().close();
});

const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
const page = await context.newPage();
page.on('pageerror', e => report.errors.push(e.message));
await standIns(page);
const archiveResponse = await page.goto(base + '/patches/');
check(archiveResponse.status() === 200 && await page.locator('#hs-patches a[href*="/patches/"]').count() > 160, 'Only client patches have comparisons');
const archive = page.locator('#hs-patches');
const tiles = archive.locator('.hs-exp-card__in');
check(await tiles.count() === 326 && await archive.locator('.hs-exp-card__in:visible').count() === 43 && !await archive.locator('.hp-controls').isVisible(), 'Tile gallery first');
await archive.getByRole('link',{name:'2014',exact:true}).click();
check(await archive.locator('.hs-exp-card__in:visible').count() === 14 && await archive.locator('a[href$="Patch_1.0.0.4944"]').isVisible(), 'Opening year of release');
await archive.locator('a[href$="/patches/1.2.0.6485/"]').click();
await archive.locator('.hp-cards .hp-change').first().waitFor();
check(await archive.locator('.hp-cards .hp-change').count() === 2 && !await archive.locator('[data-hs-modes]').isVisible(), 'Two comparisons before formats existed');
await archive.locator('.hp-back').click();
await archive.getByRole('link',{name:'2025',exact:true}).click();
await archive.locator('.hs-exp-card__in:visible').first().click();
await archive.locator('.hp-cards .hp-change').first().waitFor();
check((await page.locator('#hp-source').getAttribute('href')).startsWith(base + '/obnovlenie-34-2-2-'), 'Historical Manacost article');
await archive.locator('.hp-back').click();
await archive.getByRole('link',{name:'2026',exact:true}).click();
await tiles.first().hover();
await until(async () => await opacity(tiles.first().locator('.hs-exp-card__shade')) === 1, 'tile hover');
check(await tiles.first().locator('.hs-exp-card__shade').evaluate(el => getComputedStyle(el).opacity === '1'), 'Native tile shade');
check(await tiles.first().locator('.hs-exp-card__logo').evaluate(el => new DOMMatrix(getComputedStyle(el).transform).a > 1), 'Version grows on hover');
await tiles.first().click();
const search = archive.getByRole('searchbox');
await archive.locator('.hp-find').click();
const first = archive.locator('.hp-change').first();
await first.waitFor();
check(await page.locator('.td-header-wrap + .manacost-telegram-news:visible').count() === 1 && await page.locator('.manacost-telegram-news').count() === 1 && await page.locator('#hs-expansions .manacost-telegram-news').count() === 0, 'One Telegram strip under the site menu and outside patch content');
check((await page.title()).includes('37.2.2') && await page.locator('h1').count() === 1, 'Patch title and heading');
check(await archive.locator('.hp-copy').count() === 0, 'No editorial controls for visitors');
check(await archive.locator('.hp-cards:visible').count() === 1 && await archive.locator('.hp-note:visible, .hp-panel p:visible').count() === 0, 'One selected patch, no copy above cards');
check((await page.locator('#hp-source').getAttribute('href')).includes('24323167'), 'Banner opens the selected Blizzard release');
await first.locator('.hp-face img').evaluateAll(async images => Promise.all(images.map(img => img.decode())));
check(await first.locator('.hp-face img').count() === 2, 'Two complete historical renders');
check(await archive.getByRole('button', {name:'Ещё карты'}).count() === 0, 'No manual paging');
check(await archive.locator('.hp-change').count() > 6, 'All results are in the DOM before scrolling');
await search.fill('Сильвар-серфер');
check(await archive.locator('.hp-change').count() === 1 && (await archive.locator('.hp-face').first().getAttribute('aria-label')).includes('Атака 2') && (await archive.locator('.hp-face').last().getAttribute('aria-label')).includes('Атака 3'), 'Russian patch search and verified stats');
await archive.getByRole('button', {name: 'Золотая', exact: true}).press('Enter');
check((await archive.locator('.hp-face').first().getAttribute('aria-label')).includes('Здоровье 8') && (await archive.locator('.hp-face').last().getAttribute('aria-label')).includes('Здоровье 10'), 'Golden stats come from their own snapshot');
const golden = archive.locator('.hp-pair img');
await golden.last().evaluate(img => img.decode());
check(await golden.first().getAttribute('src') !== await golden.last().getAttribute('src'), 'Separate pre- and post-patch golden renders');
await page.keyboard.press('Tab');
check(await archive.locator('.hp-pair:focus-visible').evaluate(pair => {
	const { outlineOffset, outlineWidth } = getComputedStyle(pair);
	return pair.getBoundingClientRect().left - parseFloat(outlineOffset) - parseFloat(outlineWidth) >= pair.closest('.hp-change').getBoundingClientRect().left;
}), 'The cell does not cut the focus ring of its cards');
await archive.locator('.hp-pair').click();
const viewer = page.locator('.hs-lightbox[open]');
check(await viewer.isVisible() && await viewer.locator('.hs-lightbox__pair-image').count() === 2, 'Shared golden comparison');
for (const [i,health] of [[0,8],[1,10]]) {
	check((await viewer.locator('.hs-lightbox__pair-image').nth(i).getAttribute('alt')).includes('Здоровье ' + health), 'Accessible golden stats');
}
await page.keyboard.press('Escape');
await viewer.waitFor({state:'hidden'});
await archive.getByRole('button', {name:'Обычная', exact:true}).click();
check(await archive.locator('.hp-versions button[aria-pressed=true]').innerText() === 'Обычная' && !(await archive.locator('.hp-pair').innerText()).includes('Описание'), 'Switch back without text placeholders');
await search.fill('Нет такой карты 0000');
check(await archive.getByText('Карт не найдено').isVisible(), 'Empty search');
await search.fill('');
for (const width of [320, 375, 390, 568, 768, 900, 1024, 1440]) {
	await page.setViewportSize({width, height: 900});
	check(await overflow(page) <= 0, 'Patch archive fits at ' + width);
}
await page.setViewportSize({width:320,height:780});
check(await archive.locator('[data-hs-mode]:visible').count() === 2, 'Only Standard and Battlegrounds have distinct changes');
await archive.locator('[data-field=tribes][value=beast]').click();
check(await archive.locator('[data-field=tribes][value=beast]').getAttribute('aria-pressed') === 'true', 'Mobile tribe selection');
check(await archive.locator('.hp-change[data-game=hs]').count() === 0 && await overflow(page) <= 0, 'Mobile mode picker');
await page.setViewportSize({width:1440,height:900});
await archive.locator('[data-hs-mode="standard"]').click();
check(await archive.locator('.hp-change[data-game=hs]').count() > 0 && await archive.locator('.hp-change[data-game=bg]').count() === 0, 'Constructed filter');
await archive.locator('[data-field=classes]').first().click();
check(await archive.locator('.hp-change').count() < 4, 'Class reduces the list');
check(await archive.locator('[data-hs-mode=wild], [data-hs-mode=arena]').evaluateAll(nodes => nodes.every(node => !node.getClientRects().length)), 'No duplicate Wild or link-only Arena');
await archive.locator('[data-hs-mode="bg"]').click();
await archive.locator('.hp-back').click();
await tiles.first().waitFor();
check(await tiles.first().isVisible(), 'Return to selected tile');
const fixes = archive.locator('#year-2026 .hs-exp-card__in[href*="/obnovlenie-"]');
check(await fixes.count() === 19, 'Every server hotfix has a Manacost destination');
const hotfix = fixes.first();
const destination = await hotfix.getAttribute('href');
check(destination.startsWith(base + '/obnovlenie-37-2-1-'), 'Latest hotfix links to its own article');
await page.route(destination, route => route.fulfill({ contentType: 'text/html', body: '<!doctype html><style>@view-transition { navigation: auto; }</style><p>37.2.1</p>' }), { times: 1 });
await hotfix.click();
await page.waitForURL(destination);
await page.evaluate(() => document.activeViewTransition?.finished);
await page.goto(base + '/patches/');
await tiles.first().waitFor();
await page.route('**/patches/34.4.2.json?*', route => route.fulfill({status: 503}), {times: 1});
await archive.locator('a[href$="/patches/34.4.2/"]').click();
await archive.locator('[data-version="34.4.2"] .hp-change').first().waitFor();
check(await archive.locator('.hp-cards').count() === 1, 'Standalone snapshot without JSON fetch');
await page.goto(base + '/patches/#patch-34.4.2/BG34_Giant_328');
const prices = archive.locator('.hp-face .hp-coin');
await prices.last().waitFor();
check((await prices.first().getAttribute('style')).includes('chronum-2.webp') && (await prices.last().getAttribute('style')).includes('chronum-1.webp'), 'Timewarp cost appears on both minions');
await archive.locator('.hp-face').first().click();
await viewer.waitFor();
check(await viewer.locator('.hp-cheaper').isVisible(), 'Chronum follows the selected face in the lightbox');
await page.keyboard.press('Escape');
await viewer.waitFor({state:'hidden'});

// The pictures of the normal version differ here, although the card itself did not change.
await page.goto(base + '/patches/34.6/#card-BG27_005');
const changed = archive.locator('#card-BG27_005 .hp-face img');
await changed.last().waitFor();
check(await archive.locator('.hp-versions button[aria-pressed=true]').innerText() === 'Золотая' && await changed.first().getAttribute('src') !== await changed.last().getAttribute('src'), 'A golden-only change opens on the golden version');

// A cold picture may time out. It arrives without a click, and the page does not jump.
const cold = 'https://api.hs-manacost.ru/v1/renders/BG33_156/**';
await page.route(cold, route => route.fulfill({status: 504}));
await page.goto(base + '/patches/35.6/#card-BG33_156');
await archive.locator('#card-BG33_156 .hp-retry').waitFor();
const frame = () => archive.locator('#card-BG33_156 .hp-face').evaluate(face => face.getBoundingClientRect().height);
const waiting = await frame();
await page.unroute(cold);
await page.waitForFunction(() => document.querySelector('#card-BG33_156 .hp-face img')?.naturalWidth);
check(Math.abs(waiting - await frame()) < 1, 'A picture that failed loads by itself into the same place: ' + waiting);

// Square covers have white side margins. They must not show as bars in the header.
const header = page.locator('.hp-banner .td-container');
await decoded(header.locator('img'));
for (const width of [1440, 390]) {
	await page.setViewportSize({width,height:900});
	const reds = await (await pixels(header)).evaluate(({ data, width, height }) => [.04, .11, .89, .96].map(part => data[(Math.floor(height / 2) * width + Math.floor(part * width)) * 4]));
	check(reds.every(red => red < 24), `No light bars beside the header art at ${width}: ` + reds);
}
await page.setViewportSize({width:1440,height:900});
await page.goto(base + '/patches/#patch-36.0');
const singles = archive.locator('.hp-change:has(.hp-added)');
await singles.nth(3).waitFor();
for (const [width, columns] of [[1440,4],[840,3],[390,1]]) {
	await page.setViewportSize({width,height:900});
	const row = await singles.evaluateAll(items => items.filter(item => item.offsetTop === items[0].offsetTop).length);
	check(row === columns && await overflow(page) <= 0, 'Single card columns at ' + width);
}
await page.setViewportSize({width:1440,height:900});
await page.goto(base + '/patches/2.0.0.7234/');
const widths = await archive.locator('.hp-change').evaluateAll(rows => rows.slice(2,5).map(row => row.querySelector('.hp-face').getBoundingClientRect().width));
check(widths.length === 3 && Math.max(...widths) - Math.min(...widths) < 2, 'Same frame width for Flare and both single cards');
await page.goto(base + '/patches/30.0.3.205031/#card-VAC_413');
await search.fill('Следопыт Гилли');
check(await archive.locator('.hp-change').count() === 1 && await archive.locator('.hp-pair[data-link$="#card-VAC_413"]').isVisible(), 'Cyrillic search finds Gilly despite the Latin C in the snapshot');
await page.goto(base + '/patches/#patch-35.0/SC_754');
await archive.locator('[data-hs-mode="wild"][aria-pressed=true]').waitFor();
await search.fill('');
check(await archive.locator('.hp-change').count() >= 6, 'Wild results expand after clearing a link search');
check(await archive.locator('.hp-change').count() > 0, 'Wild-only card opens in its historical format');
await page.goto(base + '/patches/#patch-35.6.2/TIME_446');
await archive.locator('.hp-face img').last().waitFor();
check(await archive.locator('[data-hs-mode="standard"]').getAttribute('aria-pressed') === 'true', 'Standard card shared link');
const selectedGold = archive.locator('.hp-versions button:last-child[aria-pressed=true]').first();
await page.goto(base + '/patches/#patch-37.2.2/BG37_035/gold');
await selectedGold.waitFor();
check(await search.inputValue() === 'Бесстрашная авантюристка', 'Shared link selects card and golden version');
// The dark theme repaints light fills of inserted nodes. The probe tells that its pass is over.
await page.evaluate(() => { try { localStorage.setItem('hs-color-scheme', 'dark'); } catch (e) {} });
await page.reload();
await selectedGold.waitFor();
await archive.evaluate(root => root.insertAdjacentHTML('beforeend', '<p id="probe" style="background:#fff">.</p>'));
await page.locator('#probe[data-hs-light-style]').waitFor();
check(await archive.locator('[data-hs-light-style]:not(#probe)').count() === 0, 'The selected golden version stays visible in the dark theme');
await page.evaluate(() => { try { localStorage.removeItem('hs-color-scheme'); } catch (e) {} });
await page.goto(fixture.article);
const article = page.locator('.hp-article .hp-grid').first();
await article.waitFor();
check(JSON.stringify(await page.locator('.hp-article .hp-grid').evaluateAll(grids => grids.map(grid => grid.childElementCount))) === '[4,1,1]', 'Enter separates changes, spaces group them');
check(await article.locator('.hp-change').count() === 4, 'Adjacent shortcodes share one grid');
for (const [width, columns] of [[320,1],[390,1],[620,2],[740,2],[990,2],[1200,2]]) {
	await article.evaluate((grid, w) => { grid.parentElement.style.cssText = 'width:'+w+'px;max-width:none'; },width);
	const count = await article.evaluate(grid => new Set(Array.from(grid.children, el => el.offsetLeft)).size);
	check(count === columns && await article.evaluate(grid => grid.scrollWidth <= grid.clientWidth), 'Article columns at ' + width);
}
const card = article.locator('.hp-pair').first();
await card.press('Enter');
check(await viewer.locator('.hs-lightbox__pair-image').count() === 2, 'Article uses shared viewer');
await page.keyboard.press('Escape');
await viewer.waitFor({state:'hidden'});
check(await card.evaluate(el => document.activeElement === el), 'Article lightbox restores focus');
await loginToAdmin(page,base,env.WP_TEST_ADMIN_USER,env.WP_TEST_ADMIN_PASSWORD);
await page.goto(base + '/patches/');
await tiles.first().click();
await archive.locator('.hp-copy').first().waitFor();
for (const width of [390, 1440]) {
	await page.setViewportSize({width,height:900});
	check(await archive.locator('.hp-change').evaluateAll(cells => cells.length > 6 && cells.every(cell => cell.querySelector('.hp-copy').getBoundingClientRect().top >= cell.querySelector('.hp-pair').getBoundingClientRect().bottom)), 'The shortcode button stays below the cards at ' + width);
}
await context.grantPermissions(['clipboard-write','clipboard-read'],{origin:base});
await archive.locator('.hp-find').click();
await archive.getByRole('searchbox').fill('Сильвар-серфер');
await archive.locator('.hp-copy').click();
check(await page.evaluate(() => navigator.clipboard.readText()) === '[hs_patch version="37.2.2" card="BG32_235"]', 'Copy exact shortcode for article');

await gallery();
await sizes();
check(report.errors.length === 0, 'No page errors: ' + report.errors.join(' | '));
await browser.close();
await firefoxes();

writeFileSync('.artifacts/expansions/report.json', JSON.stringify(report, null, 2));
console.log(`expansions browser: PASS (${report.checks.length} checks)`);
