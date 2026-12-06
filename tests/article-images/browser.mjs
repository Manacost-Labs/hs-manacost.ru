// «Картинка в тексте» in a real browser: an author places pictures with the image panel (mouse, keyboard,
// phone-width admin), saves and publishes; the published layouts are measured at 320–1440 px; «Итог»
// shows the article at phone width.
import { chromium } from 'playwright';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/article-images/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const shots = '.artifacts/article-images/screenshots';
mkdirSync(shots, { recursive: true });
const report = { errors: [], checks: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
const near = (value, expected, slack = 2) => Math.abs(value - expected) <= slack;
const password = process.env.WP_IMAGES_AUTHOR_PASSWORD;

const LABEL = {
	left: 'Слева — текст обтекает справа',
	center: 'По центру — отдельной строкой',
	right: 'Справа — текст обтекает слева',
	row: 'В ряд — с соседними картинками в одной строке',
	w25: 'Четверть ширины текста',
	w33: 'Треть ширины текста',
	w100: 'Во всю ширину текста (отдельной строкой)',
	px: 'Исходный размер — пиксели, как при вставке',
	keep: 'На телефоне — как на компьютере: рядом с текстом или в ряд',
	stack: 'На телефоне — отдельной строкой и крупнее',
};

const browser = await chromium.launch({ headless: true });

async function openEditor(width) {
	const context = await browser.newContext({ viewport: { width, height: 1000 }, locale: 'ru-RU', reducedMotion: 'reduce' });
	context.setDefaultTimeout(60000);
	const page = await context.newPage();
	page.on('pageerror', e => report.errors.push(`${width}: ${e.message}`.slice(0, 300)));
	await page.goto(`${base}/wp-login.php`);
	await page.locator('#user_login').fill(fixture.author);
	await page.locator('#user_pass').fill(password);
	await Promise.all([page.waitForURL(/\/wp-admin\//), page.locator('#wp-submit').click()]);
	await page.goto(`${base}/wp-admin/post.php?post=${fixture.draft}&action=edit`);
	await page.waitForFunction(() => window.tinymce?.get('content')?.initialized);
	return { context, page };
}

// Classes of the selected picture and of its caption box, and its width as a share of its paragraph.
const state = page => page.evaluate(() => {
	const editor = tinymce.get('content');
	const img = editor.selection.getNode();
	const caption = editor.dom.getParent(img, '.wp-caption');
	const box = caption || img;
	const column = editor.dom.getParent(box, 'p,div.mceTemp') || editor.getBody();
	return {
		tag: img.nodeName,
		img: img.className,
		caption: caption ? caption.className : null,
		share: Math.round(box.getBoundingClientRect().width / column.getBoundingClientRect().width * 100),
		float: editor.getWin().getComputedStyle(box).float,
	};
});
const pressed = (page, key) => page.locator(`.hs-image-toolbar [aria-label="${LABEL[key]}"]`).evaluate(node => node.closest('.mce-btn').classList.contains('mce-active'));
const disabled = (page, key) => page.locator(`.hs-image-toolbar [aria-label="${LABEL[key]}"]`).evaluate(node => node.closest('.mce-btn').classList.contains('mce-disabled'));
async function press(page, key) {
	await page.locator(`.hs-image-toolbar [aria-label="${LABEL[key]}"]`).click();
	await page.waitForTimeout(50);
}

try {
	// ---------- Editor, computer ----------
	const { context, page } = await openEditor(1440);
	const frame = page.frameLocator('#content_ifr');
	const bar = page.locator('.hs-image-toolbar');

	await frame.locator('img').nth(0).click();
	await bar.waitFor({ state: 'visible' });
	check(await page.locator('.mce-inline-toolbar-grp:visible').count() === 1, 'Clicking a picture opens the image panel instead of the four core buttons');
	check((await bar.getAttribute('aria-label')) === 'Картинка в тексте', 'The panel has an accessible name');
	await page.screenshot({ path: `${shots}/editor-panel-1440.png` });

	await press(page, 'right');
	let s = await state(page);
	check(/\balignright\b/.test(s.img) && /\bhs-img-w33\b/.test(s.img) && s.float === 'right' && near(s.share, 33), `A wide picture moved beside the text gets a third of the column (${s.share}%)`);
	check(await pressed(page, 'right') && await pressed(page, 'w33'), 'Place and size show as pressed');

	await press(page, 'w25');
	s = await state(page);
	check(/\bhs-img-w25\b/.test(s.img) && !/\bhs-img-w33\b/.test(s.img) && near(s.share, 25), `«¼» sets a quarter of the column (${s.share}%)`);
	check(await pressed(page, 'keep') && !(await pressed(page, 'stack')), 'A quarter beside the text keeps wrapping on a phone by default');

	await press(page, 'stack');
	check(/\bhs-img-m-stack\b/.test((await state(page)).img) && await pressed(page, 'stack'), '«крупнее» stores the phone choice');
	await press(page, 'keep');
	check(!/hs-img-m-/.test((await state(page)).img), 'Choosing the default again leaves no phone class');

	await press(page, 'w100');
	s = await state(page);
	check(/\baligncenter\b/.test(s.img) && /\bhs-img-w100\b/.test(s.img) && !/\balignright\b/.test(s.img), 'Full width puts the picture on its own row');
	check(await disabled(page, 'keep') && await disabled(page, 'stack'), 'A full-width picture has no phone choice');

	await page.keyboard.press('Control+z');
	await page.waitForTimeout(100);
	s = await state(page);
	check(/\balignright\b/.test(s.img) && /\bhs-img-w25\b/.test(s.img) && !/hs-img-w100/.test(s.img), 'Undo restores the previous place and size in one step');

	// Keyboard: Alt+F8 reaches the panel, arrows move, Enter presses.
	await frame.locator('img').nth(0).click();
	await page.keyboard.press('Alt+F8');
	await page.waitForFunction(() => document.activeElement?.closest('.hs-image-toolbar'));
	check(true, 'Alt+F8 moves focus into the image panel');
	const focused = () => page.evaluate(() => document.activeElement?.getAttribute('aria-label'));
	for (let step = 0; step < 6 && (await focused()) !== LABEL.center; step++) await page.keyboard.press('ArrowRight');
	check((await focused()) === LABEL.center, 'Arrow keys move between the panel buttons');
	await page.keyboard.press('Enter');
	await page.waitForTimeout(100);
	check(/\baligncenter\b/.test((await state(page)).img), 'Enter on «По центру» centres the picture');

	// Resizing by the corner keeps pixels: the share is dropped.
	await page.evaluate(() => {
		const editor = tinymce.get('content');
		const img = editor.getBody().querySelector('img');
		editor.fire('ObjectResized', { target: img, width: 320, height: 160 });
	});
	check(!/hs-img-w/.test(await frame.locator('img').nth(0).getAttribute('class')), 'Dragging a corner replaces the share with pixels');
	await frame.locator('img').nth(0).click();
	await press(page, 'right');
	await press(page, 'w25');

	// The captioned picture: the place goes on the caption box, the size on the picture.
	await frame.locator('.wp-caption img').click();
	await bar.waitFor({ state: 'visible' });
	await press(page, 'left');
	await press(page, 'w33');
	s = await state(page);
	check(/\balignleft\b/.test(s.caption) && /\bhs-img-w33\b/.test(s.img) && !/align/.test(s.img) && s.float === 'left' && near(s.share, 33, 3), `A caption box floats left at a third (${s.share}%)`);

	// The small legacy icon: pixels stay, and the phone choice can keep it beside the text.
	await frame.locator('img.alignleft:not(.hs-img-w33)').last().click();
	check(await pressed(page, 'left') && await pressed(page, 'px') && !(await pressed(page, 'keep')) && await pressed(page, 'stack'), 'A pixel-sized float shows the theme\'s phone default (own row)');
	await press(page, 'keep');
	check(/\bhs-img-m-keep\b/.test((await state(page)).img), '«как на ПК» keeps a pixel-sized float beside the text on phones');

	// The «Код» tab round trip keeps every class.
	const before = await page.evaluate(() => tinymce.get('content').getContent());
	await page.locator('#content-html').click();
	await page.locator('#content-tmce').click();
	await page.waitForFunction(() => !tinymce.get('content').isHidden());
	check((await page.evaluate(() => tinymce.get('content').getContent())) === before, '«Код» and back keeps the markup');
	check(/\[caption [^\]]*align="alignleft"[^\]]*\]<img [^>]*class="[^"]*hs-img-w33/.test(before), 'The caption shortcode keeps its alignment and the picture its size');
	await page.screenshot({ path: `${shots}/editor-placed-1440.png` });

	await page.locator('#save-post').click();
	await page.waitForURL(/message=/);
	await page.waitForFunction(() => window.tinymce?.get('content')?.initialized);
	check(true, 'The author saves the draft');
	writeFileSync('.artifacts/article-images/editor-content.html', await page.evaluate(() => tinymce.get('content').getContent()));

	// «Итог» at phone width, remembered on the next visit.
	await page.locator('#content-final').click();
	await page.locator('.hs-editor-final__width[data-width="390"]').click();
	const finalFrame = page.frameLocator('.hs-editor-final__frame');
	await finalFrame.locator('.td-post-content img').first().waitFor();
	const finalWidth = await page.locator('.hs-editor-final__frame').evaluate(node => ({ frame: Math.round(node.getBoundingClientRect().width), view: node.contentDocument.documentElement.clientWidth }));
	check(finalWidth.view === 390 && finalWidth.frame <= 392, `«Итог» shows the article at phone width (${JSON.stringify(finalWidth)})`);
	const finalFloat = await finalFrame.locator('.td-post-content img.hs-img-w25').first().evaluate(node => getComputedStyle(node).float);
	check(finalFloat === 'right', 'In the phone preview a quarter-width picture still sits beside the text');
	await page.screenshot({ path: `${shots}/final-phone-1440.png` });
	// Leave without the «unsaved changes» prompt: «Итог» has already saved the draft.
	await page.evaluate(() => {
		window.onbeforeunload = null;
		window.jQuery?.(window).off('beforeunload');
	});
	await page.reload();
	await page.waitForFunction(() => window.tinymce?.get('content')?.initialized);
	check((await page.locator('.hs-editor-final__width[data-width="390"]').getAttribute('aria-pressed')) === 'true', 'The phone width is remembered');
	await page.locator('#content-final').click();
	await page.locator('.hs-editor-final__width[data-width=""]').click();
	check((await page.locator('.hs-editor-final__frame').evaluate(node => node.style.width)) === '', '«Компьютер» returns the full width');
	await context.close();

	// ---------- Editor on a phone ----------
	const phone = await openEditor(390);
	await phone.page.frameLocator('#content_ifr').locator('img').nth(0).click();
	const phoneBar = phone.page.locator('.hs-image-toolbar');
	await phoneBar.waitFor({ state: 'visible' });
	const box = await phoneBar.boundingBox();
	check(box.x >= 0 && box.x + box.width <= 390, `The panel fits a 390 px screen (${Math.round(box.x)}–${Math.round(box.x + box.width)})`);
	const smallest = await phoneBar.locator('button').evaluateAll(nodes => Math.min(...nodes.filter(n => n.offsetParent).map(n => Math.min(n.getBoundingClientRect().width, n.getBoundingClientRect().height))));
	check(smallest >= 24, `Panel buttons stay tappable (${Math.round(smallest)} px)`);
	await press(phone.page, 'w33');
	check(/\bhs-img-w33\b/.test((await state(phone.page)).img), 'Sizes work by tap, where corner handles do not');
	await phone.page.screenshot({ path: `${shots}/editor-panel-390.png` });
	await phone.page.evaluate(() => tinymce.get('content').undoManager.undo());
	await phone.context.close();

	// ---------- Published layouts ----------
	const layout = async (url, width) => {
		const context = await browser.newContext({ viewport: { width, height: 900 } });
		const page = await context.newPage();
		page.on('pageerror', e => report.errors.push(`front ${width}: ${e.message}`.slice(0, 300)));
		await page.goto(url, { waitUntil: 'load' });
		const data = await page.evaluate(() => {
			const blocks = {};
			for (const block of document.querySelectorAll('.hs-test-block')) {
				const col = block.getBoundingClientRect();
				blocks[block.dataset.block] = [...block.querySelectorAll('img, figure')].filter(n => n.tagName === 'FIGURE' || !n.closest('figure')).map(n => {
					const r = n.getBoundingClientRect();
					const inner = n.tagName === 'FIGURE' ? n.querySelector('img').getBoundingClientRect().width : r.width;
					return { share: Math.round(r.width / col.width * 100), width: Math.round(r.width), inner: Math.round(inner), top: Math.round(r.top - col.top), float: getComputedStyle(n).float };
				});
			}
			return {
				overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
				css: !!document.querySelector('link[href*="hs-article-images/images.css"]'),
				blocks,
			};
		});
		await page.screenshot({ path: `${shots}/layouts-${width}.png`, fullPage: true });
		await context.close();
		return data;
	};

	for (const width of [1440, 1024, 768]) {
		const { overflow, css, blocks: b } = await layout(fixture.layouts, width);
		check(css && overflow <= 0, `${width}: stylesheet loaded, no horizontal scroll`);
		check(b.left33[0].float === 'left' && near(b.left33[0].share, 33), `${width}: ⅓ beside the text (${b.left33[0].share}%)`);
		check(b.right25[0].float === 'right' && near(b.right25[0].share, 25), `${width}: ¼ on the right (${b.right25[0].share}%)`);
		check(b.center50[0].float === 'none' && near(b.center50[0].share, 50), `${width}: centred half`);
		check(new Set(b.row.map(i => i.top)).size === 1 && b.row.every(i => near(i.share, 32, 2)), `${width}: three ⅓ pictures share one row`);
		check(b.caption33[0].float === 'right' && near(b.caption33[0].share, 33) && near(b.caption33[0].inner, b.caption33[0].width, 1), `${width}: the caption box takes the size and the picture fills it`);
		check(near(b.full[0].share, 100), `${width}: full width`);
		check(b.legacy[0].float === 'right' && b.legacy[0].width <= 220, `${width}: a picture without the classes keeps the theme layout`);
	}

	for (const width of [390, 320]) {
		const { overflow, blocks: b } = await layout(fixture.layouts, width);
		check(overflow <= 0, `${width}: no horizontal scroll`);
		check(b.left33[0].float === 'left' && near(b.left33[0].share, 40), `${width}: ⅓ keeps wrapping, a little larger (${b.left33[0].share}%)`);
		check(b.right25[0].float === 'right' && near(b.right25[0].share, 32), `${width}: ¼ keeps wrapping (${b.right25[0].share}%)`);
		check(near(b.center50[0].share, 100), `${width}: a centred half fills the phone`);
		check(b.row[0].top === b.row[1].top && b.row[2].top > b.row[0].top && b.row.every(i => i.share >= 40 && i.share <= 50), `${width}: a row of ⅓ shows two per line`);
		check(b.right50[0].float === 'none' && near(b.right50[0].share, 100), `${width}: half beside the text gets its own row`);
		check(b.keep50[0].float === 'left' && near(b.keep50[0].share, 50), `${width}: «как на ПК» keeps a half beside the text`);
		check(b.stack25[0].float === 'none' && near(b.stack25[0].share, 50), `${width}: «крупнее» gives a quarter its own row at half`);
		check(b.caption33[0].float === 'right' && near(b.caption33[0].share, 40) && near(b.caption33[0].inner, b.caption33[0].width, 1), `${width}: the caption box keeps wrapping and the picture fills it`);
		check(b.legacy[0].float === 'none', `${width}: a picture without the classes keeps the theme's phone layout`);
		check(b.keeppixels[0].float === 'left' && b.keeppixels[0].width <= 120 && b.keeppixels[0].share <= 50, `${width}: a pixel picture kept beside the text keeps its pixels`);
	}

	const plain = await layout(fixture.plain, 1440);
	check(!plain.css, 'An article without the classes does not load the stylesheet');

	// ---------- Archive guide contents ----------
	for (const width of [390, 1440]) {
		const context = await browser.newContext({ viewport: { width, height: 900 } });
		const page = await context.newPage();
		await page.goto(fixture.guide, { waitUntil: 'load' });
		const guide = await page.locator('.hsog-list li').first().evaluate(li => {
			const img = li.querySelector('img');
			const link = li.querySelector('a');
			return { float: getComputedStyle(img).float, imgTop: Math.round(img.getBoundingClientRect().top), linkTop: Math.round(link.getBoundingClientRect().top), liTop: Math.round(li.getBoundingClientRect().top), share: Math.round(img.getBoundingClientRect().width / li.getBoundingClientRect().width * 100) };
		});
		check(guide.float === 'right' && guide.linkTop - guide.liTop < 20, `${width}: the contents picture stays beside the list and «—» stays with its link (${JSON.stringify(guide)})`);
		check(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth), `${width}: the guide has no horizontal scroll`);
		await page.screenshot({ path: `${shots}/guide-${width}.png`, fullPage: false, clip: { x: 0, y: Math.max(0, (await page.locator('.hsog-list').boundingBox()).y - 40), width, height: 420 } });
		await context.close();
	}

	check(report.errors.length === 0, `No page errors: ${report.errors.join(' | ')}`);
} finally {
	writeFileSync('.artifacts/article-images/browser-report.json', JSON.stringify(report, null, 2));
	await browser.close();
}
console.log(`Article images browser: ${report.checks.length} checks passed`);
