// Every kind of card library page at widths from 320 to 1440.
import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';
import { stubArt } from './support.mjs';
import { base, browser, check, finish, fixture, overflow, report, warpCard, warpPath } from './suite.mjs';

const sizes = await browser.newContext();
await stubArt(sizes, base);
const viewport = await sizes.newPage();
viewport.on('pageerror', e => report.errors.push(e.message));
// Widths: nothing wider than the screen.
const expectedFacts = {
	[fixture.card.path]: { 1024: 2, 1199: 2, 1200: 2, 1280: 2, 1440: 2 }, // Nine facts next to a tall card.
};
for (const path of ['/library/', fixture.card.path, '/library/battlegrounds/', '/library/battlegrounds/minions/', fixture.minion.path, warpPath, warpCard, '/library/?view=table']) {
	const widths = path === fixture.card.path ? [320, 390, 768, 1024, 1199, 1200, 1280, 1440] : [320, 390, 768, 1024, 1280, 1440];
	for (const width of widths) {
		await viewport.setViewportSize({ width, height: 900 });
		await viewport.goto(`${base}${path}`);
		if (path === '/library/' && width <= 390) {
			check(await viewport.locator('.hscl-modes').evaluate(nav => {
				const cached = nav.cloneNode(true);
				cached.removeAttribute('data-hs-modes');
				cached.querySelectorAll('[data-hs-mode]').forEach(item => item.removeAttribute('data-hs-mode'));
				nav.after(cached);
				const fits = [...cached.querySelectorAll('li > a')].every(link => {
					const box = link.getBoundingClientRect();
					const column = link.parentElement.getBoundingClientRect();
					return box.left >= column.left - 1 && box.right <= column.right + 1 &&
						link.scrollWidth <= link.clientWidth + 1 && box.height >= 44;
				});
				cached.remove();
				return fits;
			}), 'Cached format labels fit their columns at ' + width);
		}
		if (path === '/library/' && width === 390) {
			// The narrow masthead must not rewrap the period when the web font replaces Arial.
			const cyrillic = readFileSync('wordpress/mu-plugins/manacost-performance-optimizer/fonts/open-sans-400-cyrillic-v44.woff2');
			await viewport.locator('.hs-cat-head__stats').evaluate(async (el, bytes) => {
				const face = new FontFace('Fixture Open Sans', new Uint8Array(bytes));
				document.fonts.add(await face.load());
				el.style.fontFamily = '"Fixture Open Sans", Arial, sans-serif';
				await document.fonts.ready;
			}, [...cyrillic]);
			const facts = viewport.locator('.hs-cat-head__stats li');
			check(await facts.count() === 4, 'Format, count, scope and update time');
			const factRows = () => facts.evaluateAll(items => items.map(item => item.offsetTop - items[0].offsetTop));
			const loadedRows = await factRows();
			await viewport.locator('.hs-cat-head__stats').evaluate(el => el.style.fontFamily = 'Arial, sans-serif');
			const fallbackRows = await factRows();
			await viewport.locator('.hs-cat-head__stats').evaluate(el => el.style.removeProperty('font-family'));
			check(loadedRows[1] === 0 && loadedRows[2] > 0 && loadedRows[3] > loadedRows[2], 'Stable rows for the two long facts');
			assert.deepEqual(fallbackRows, loadedRows, 'Font swap keeps library stats in the same rows');
		}
		if (path === '/library/battlegrounds/' && width <= 390) {
			check(await viewport.locator('.hscl-overview a').first().evaluate(link => link.offsetHeight <= 90), 'Compact category links at ' + width);
		}
		if (width < 768 && await viewport.locator('.hscl-filter-toggle').count()) {
			const disclosure = viewport.locator('.hscl-filter-toggle');
			check(await disclosure.getAttribute('aria-expanded') === 'false' && await viewport.locator('.hscl-field select:visible, .hscl-links:visible').count() === 0, 'Extra filters collapsed at ' + width);
			await disclosure.press('Enter');
			check(await disclosure.getAttribute('aria-expanded') === 'true', 'Keyboard opens filters at ' + width);
		}
		if (path === '/library/battlegrounds/minions/' && [390, 1280].includes(width)) {
			const pool = viewport.locator('[aria-labelledby="hscl-pool"] a');
			for (const theme of ['light', 'dark']) {
				await viewport.evaluate(value => { document.documentElement.dataset.hsTheme = value; }, theme);
				await pool.first().focus();
				await viewport.keyboard.press('Tab');
				check(await pool.last().evaluate(a => {
					const css = getComputedStyle(a);
					return a.matches(':focus-visible') && css.outlineWidth === '2px' && css.outlineOffset === '2px';
				}), 'Archive keeps keyboard focus at ' + width + ' in ' + theme);
			}
			await viewport.evaluate(() => { delete document.documentElement.dataset.hsTheme; document.activeElement.blur(); });
		}
		if (path === warpPath && width === 320) {
			check(await viewport.locator('.hscl-field select[name="sort"]').evaluate(el => el.clientWidth >= 170), 'Room for the selected Battlegrounds sort');
		}
		if (path === '/library/' && width <= 390) {
			check(await viewport.locator('.hscl-icons--class a, .hscl-icons--cost a').evaluateAll(links =>
				links.length > 0 && links.every(link => link.offsetWidth >= 44 && link.offsetHeight >= 44)
			), 'Class and mana touch targets at ' + width);
		}
		if (path === fixture.card.path) {
			if (width >= 1024) {
				check(await viewport.locator('.hscl-media .hscl-gallery').evaluate(gallery => {
					const items = [...gallery.children].filter(item => item.offsetWidth);
					if (!items.some(item => item.matches('.hscl-token'))) return false;
					const area = gallery.getBoundingClientRect();
					const first = items[0].getBoundingClientRect();
					const last = items.at(-1).getBoundingClientRect();
					return Math.abs(first.top - last.top) < 1 && last.right - first.left > area.width * .85;
				}), 'Illustrations and related cards fill the row at ' + width);
			}
			check(await viewport.locator('.hscl-detail').evaluate(el => {
				const card = el.querySelector('figure').getBoundingClientRect();
				const img = el.querySelector('figure img');
				const art = img.getBoundingClientRect();
				// The new canvas expands around its center. Its layout box stays top-aligned.
				const scale = img.src.endsWith('#frame404') ? 450 / 404 : 1;
				const height = parseFloat(getComputedStyle(img).height);
				const top = art.top + (art.height - height) / 2;
				return el.querySelector('.hscl-extra').open && Math.abs(top - card.top) < 1 &&
					Math.abs(art.height - scale * height) < 1 &&
					Math.abs(art.left + art.right - card.left - card.right) < 2;
			}), 'Top aligned centered card and visible details at ' + width);
			const factsGeo = await viewport.locator('.hscl-detail--card').evaluate(el => {
				const facts = el.querySelector('.hscl-facts');
				const cols = getComputedStyle(facts).gridTemplateColumns.trim().split(/\s+/).length;
				const n = facts.querySelectorAll(':scope > div').length;
				const card = Math.round(el.querySelector('.hscl-detail__card').getBoundingClientRect().bottom);
				const info = Math.round(el.querySelector('.hscl-detail__info').getBoundingClientRect().bottom);
				return { cols, n, card, info, delta: info - card };
			});
			const expectedCols = width >= 1024 ? expectedFacts[path][width] : 2;
			check(
				factsGeo.cols === expectedCols && (width !== 1280 || Math.abs(factsGeo.delta) <= 60),
				`Card facts grid columns and height balance at ${width}: ${JSON.stringify(factsGeo)}`
			);
		}
		if (path === fixture.minion.path) {
			check(await viewport.locator('.hscl-related a').evaluateAll(tiles => {
				const archive = tiles.find(tile => tile.pathname === '/category/polya-srazhenij/');
				if (!archive?.querySelector('img')?.src.endsWith('/hs-expansions/art/season-7.webp')) return false;
				const widths = tiles.map(tile => tile.getBoundingClientRect().width);
				return Math.max(...widths) - Math.min(...widths) < 1;
			}), 'The Battlegrounds archive has its own illustration and the same width as its neighbours at ' + width);
			const cols = await viewport.locator('.hscl-detail__info .hscl-facts').evaluate(facts => getComputedStyle(facts).gridTemplateColumns.trim().split(/\s+/).length);
			check(cols === (width >= 1200 ? 3 : 2), 'Minion facts use ' + cols + ' columns at ' + width);
		}
		if (path === '/library/') {
			check(await viewport.locator('.hscl-icons ul').evaluateAll(rows => rows.length === 3 && rows.every(row =>
				[...row.children].every(li => li.getBoundingClientRect().top < row.getBoundingClientRect().top + 10))), 'Single-line filter groups at ' + width);
			await viewport.locator('.hscl-setpick summary').click();
			check(await viewport.locator('.hscl-setpick ul').evaluate(menu => {
				const rect = menu.getBoundingClientRect();
				return rect.left >= 0 && rect.right <= document.documentElement.clientWidth && menu.scrollWidth <= menu.clientWidth;
			}), 'Set menu fits at ' + width);
		}
		check(await overflow(viewport) <= 0, `No horizontal scroll at ${width}px on ${path}`);
	}
}
await sizes.close();

await finish();
