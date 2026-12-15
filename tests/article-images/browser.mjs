// «Картинка в тексте» in a real browser: an author places pictures with the image panel (mouse, keyboard,
// phone-width admin), saves and publishes; the published layouts are measured at 320–1440 px; «Итог»
// shows the article at phone width.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/article-images/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const shots = '.artifacts/article-images/screenshots';
mkdirSync(shots, { recursive: true });
const report = { errors: [], checks: [], reopened: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };
const near = (value, expected, slack = 2) => Math.abs(value - expected) <= slack;
const password = process.env.WP_IMAGES_AUTHOR_PASSWORD;

const LABEL = {
	left: 'Слева — текст обтекает справа',
	center: 'По центру — отдельной строкой',
	right: 'Справа — текст обтекает слева',
	row: 'В ряд — все картинки абзаца в одну строку',
	w25: '¼ — четверть ширины текста',
	w33: '⅓ — треть ширины текста',
	w100: '100% — во всю ширину текста, отдельной строкой',
	px: 'px — исходный размер в пикселях, как при вставке',
	keep: 'Телефон: как на ПК — рядом с текстом или в ряд, как на компьютере',
	stack: 'Телефон: крупнее — отдельной строкой или по две в ряд',
};
const ALT = 'Alt — описание картинки для поиска и незрячих читателей';
const ALT_MISSING = 'Alt — описания нет: добавьте, что на картинке';

const browser = await launchFixtureBrowser({ headless: true });

async function openEditor(width, post = fixture.draft) {
	const context = await browser.newContext({ viewport: { width, height: 1000 }, locale: 'ru-RU', reducedMotion: 'reduce' });
	context.setDefaultTimeout(60000);
	const page = await context.newPage();
	page.on('pageerror', e => report.errors.push(`${width}: ${e.message}`.slice(0, 300)));
	await page.goto(`${base}/wp-login.php`);
	await page.locator('#user_login').fill(fixture.author);
	await page.locator('#user_pass').fill(password);
	// Only the redirect matters here; the dashboard behind it may load slowly on a busy machine.
	await Promise.all([page.waitForURL(/\/wp-admin\//, { waitUntil: 'commit' }), page.locator('#wp-submit').click()]);
	await page.goto(`${base}/wp-admin/post.php?post=${post}&action=edit`);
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
/*
 * WordPress hides an inline toolbar while the page scrolls or the editor resizes, and keeps it hidden when the
 * selected picture has gone under the pinned editor toolbar (wordpress/plugin.js reposition()). A person then
 * brings the picture into view and clicks it again; so does this helper, and the report counts it.
 */
async function press(page, key) {
	const button = page.locator(`.hs-image-toolbar [aria-label="${LABEL[key]}"]`);
	if (!(await button.isVisible())) await button.waitFor({ state: 'visible', timeout: 2000 }).catch(() => {});
	if (!(await button.isVisible())) {
		report.reopened.push(`${key} after: ${report.checks.at(-1) || 'start'}`);
		await page.evaluate(() => {
			const editor = tinymce.get('content');
			editor.selection.getNode().scrollIntoView({ block: 'center' });
			editor.nodeChanged();
		});
	}
	await button.click();
	await page.waitForTimeout(50);
}

try {
	// ---------- Editor, computer ----------
	const { context, page } = await openEditor(1440);
	await page.evaluate(id => { window.hsWideId = id; }, fixture.pictures.wide.id);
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

	// Every visible label is part of the button's accessible name (WCAG 2.5.3).
	const names = await bar.locator('.mce-btn').evaluateAll(nodes => nodes.map(node => [node.querySelector('.mce-txt')?.textContent.trim() || '', node.getAttribute('aria-label') || node.querySelector('button')?.getAttribute('aria-label') || '']));
	check(names.every(([text, name]) => !text || name.includes(text)), `Visible labels are in the accessible names (${names.filter(([text]) => text).map(([text]) => text).join(', ')})`);

	// A real corner drag: the share gives way to pixels as the drag starts, and it is one undo step.
	const image0 = frame.locator('img').nth(0);
	await image0.click();
	const shownBefore = Math.round((await image0.boundingBox()).width);
	await frame.locator('#mceResizeHandlese').waitFor({ state: 'visible' });
	const handle = await frame.locator('#mceResizeHandlese').boundingBox();
	await page.mouse.move(handle.x + handle.width / 2, handle.y + handle.height / 2);
	await page.mouse.down();
	for (let step = 1; step <= 8; step++) await page.mouse.move(handle.x + handle.width / 2 - step * 10, handle.y + handle.height / 2 - step * 5);
	const ghost = await frame.locator('.mce-clonedresizable').evaluate(node => Math.round(node.getBoundingClientRect().width)).catch(() => null);
	await page.mouse.up();
	await page.waitForTimeout(100);
	const resized = await image0.evaluate(node => ({ cls: node.className, width: Number(node.getAttribute('width')), shown: Math.round(node.getBoundingClientRect().width) }));
	check(!/hs-img-w/.test(resized.cls) && resized.width < shownBefore && near(resized.shown, resized.width, 1), `Dragging a corner replaces the share with pixels (${shownBefore} → ${resized.width} px)`);
	check(ghost !== null && ghost < shownBefore, `The outline follows the mouse during the drag (${ghost} px)`);
	await page.evaluate(() => tinymce.get('content').undoManager.undo());
	check(/\bhs-img-w25\b/.test(await image0.getAttribute('class')), 'Undo brings the share back');
	await page.evaluate(() => tinymce.get('content').undoManager.redo());
	check(!/hs-img-w/.test(await image0.getAttribute('class')), 'Redo takes it away again');
	await image0.click();
	await press(page, 'right');
	await press(page, 'w25');

	// WordPress's own «Изменить» dialog keeps the panel's classes, adding and removing a caption.
	const dialogCaption = async text => {
		await image0.click();
		// The core «Изменить» button: its name depends on the admin language, its icon does not.
		await page.locator('.hs-image-toolbar .mce-btn:has(.dashicons-edit)').click();
		const modal = page.locator('.media-modal:visible');
		await modal.locator('#image-details-caption').fill(text);
		await modal.locator('.media-toolbar-primary .media-button').click();
		await modal.waitFor({ state: 'hidden' });
	};
	await dialogCaption('Подпись из окна WordPress');
	let dialog = await page.evaluate(() => {
		const body = tinymce.get('content').getBody();
		const dl = body.querySelector('dl.wp-caption:has(img.wp-image-' + window.hsWideId + ')');
		return dl && { box: dl.className, img: dl.querySelector('img').className };
	});
	check(dialog && /\balignright\b/.test(dialog.box) && /\bhs-img-w25\b/.test(dialog.img) && !/align/.test(dialog.img), `A caption added in «Изменить» takes the place, the picture keeps its size (${JSON.stringify(dialog)})`);
	await dialogCaption('');
	dialog = await image0.evaluate(node => ({ cls: node.className, caption: !!node.closest('.wp-caption') }));
	check(!dialog.caption && /\balignright\b/.test(dialog.cls) && /\bhs-img-w25\b/.test(dialog.cls), 'Removing the caption gives the place back to the picture with its size');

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

	// «В ряд» on one of three cards lines up the whole paragraph at a third each; a size then fits the row.
	const cards = frame.locator('img[width="200"]');
	await cards.nth(0).click();
	await press(page, 'row');
	const rowState = () => cards.evaluateAll(nodes => nodes.map(node => ({ cls: node.className, top: Math.round(node.getBoundingClientRect().top), share: Math.round(node.getBoundingClientRect().width / node.parentNode.getBoundingClientRect().width * 100) })));
	let row = await rowState();
	check(row.length === 3 && row.every(card => /\balignnone\b/.test(card.cls) && /\bhs-img-w33\b/.test(card.cls) && !/aligncenter/.test(card.cls)) && new Set(row.map(card => card.top)).size === 1, `«В ряд» puts three cards on one line at a third each (${row.map(card => card.share).join('/')}%)`);
	await cards.nth(1).click();
	await press(page, 'w25');
	row = await rowState();
	check(row.every(card => /\bhs-img-w25\b/.test(card.cls)), 'A size chosen on one card applies to its row');
	await page.evaluate(() => tinymce.get('content').undoManager.undo());
	row = await rowState();
	check(row.every(card => /\bhs-img-w33\b/.test(card.cls)), 'Undo restores the whole row in one step');

	// A row that gets text is a row no more: the mark goes while typing.
	const squares = frame.locator('img[width="120"]');
	await squares.nth(0).click();
	await press(page, 'row');
	const squareRow = () => squares.nth(0).evaluate(node => ({ row: node.parentNode.classList.contains('hs-img-row'), sizes: [...node.parentNode.querySelectorAll('img')].map(img => (img.className.match(/hs-img-w\d+/) || [''])[0]) }));
	let squaresState = await squareRow();
	check(squaresState.row && squaresState.sizes.every(name => name === 'hs-img-w50'), `Two pictures make a row of halves (${JSON.stringify(squaresState)})`);
	await page.evaluate(() => {
		const editor = tinymce.get('content');
		const block = editor.getBody().querySelector('img[width="120"]').parentNode;
		editor.selection.select(block, true);
		editor.selection.collapse(false);
		editor.focus();
	});
	await page.keyboard.type(' подпись');
	await page.waitForTimeout(100);
	squaresState = await squareRow();
	check(!squaresState.row, 'Text typed into a row removes the row mark');

	// «Alt»: marked while the description is empty, edited in place.
	const altButton = page.locator('.hs-image-toolbar .mce-btn.mce-hs-img-alt');
	const setAlt = async text => {
		await cards.nth(2).click();
		await altButton.click();
		const field = page.locator('.mce-window input.mce-textbox');
		await field.waitFor();
		await field.fill(text);
		await page.locator('.mce-window .mce-primary button').click();
		await page.locator('.mce-window').waitFor({ state: 'hidden' });
	};
	await cards.nth(2).click();
	check((await altButton.getAttribute('aria-label')) === ALT && !(await altButton.evaluate(node => node.classList.contains('mce-hs-img-alt-missing'))), 'A picture with a description: «Alt» is not marked');
	await setAlt('');
	check((await cards.nth(2).getAttribute('alt')) === '' && (await altButton.getAttribute('aria-label')) === ALT_MISSING && await altButton.evaluate(node => node.classList.contains('mce-hs-img-alt-missing')), 'An empty description marks «Alt» and says why');
	await setAlt('  Три карты   в ряд ');
	check((await cards.nth(2).getAttribute('alt')) === 'Три карты в ряд' && !(await altButton.evaluate(node => node.classList.contains('mce-hs-img-alt-missing'))), 'The description is saved trimmed and the mark goes');

	// The «Код» tab round trip keeps every class.
	const before = await page.evaluate(() => tinymce.get('content').getContent());
	await page.locator('#content-html').click();
	await page.locator('#content-tmce').click();
	await page.waitForFunction(() => !tinymce.get('content').isHidden());
	check((await page.evaluate(() => tinymce.get('content').getContent())) === before, '«Код» and back keeps the markup');
	check(/\[caption [^\]]*align="alignleft"[^\]]*\]<img [^>]*class="[^"]*hs-img-w33/.test(before), 'The caption shortcode keeps its alignment and the picture its size');
	await page.screenshot({ path: `${shots}/editor-placed-1440.png` });

	// Back in «Визуально» WordPress scrolls to the caret with a jQuery animation (editor.js); let it end, then go
	// up to «Сохранить», as a person would.
	const settled = () => page.waitForFunction(() => !window.jQuery || !window.jQuery('html, body').is(':animated'));
	await settled();
	await page.evaluate(() => window.scrollTo(0, 0));
	await settled();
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

	// ---------- An older article in the editor: headings keep their place until a picture gets a share ----------
	{
		const gate = await openEditor(1440, fixture.gate);
		const gateFrame = gate.page.frameLocator('#content_ifr');
		const clear = () => gateFrame.locator('h3').evaluate(node => getComputedStyle(node).clear);
		check((await clear()) === 'none', 'An older article in the editor: the heading layout is untouched');
		await gateFrame.locator('img').click();
		await press(gate.page, 'w33');
		check((await clear()) === 'both', 'Once a picture has a share, the next heading starts below it');
		await gate.context.close();
	}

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
					const img = n.tagName === 'FIGURE' ? n.querySelector('img') : n;
					return { share: Math.round(r.width / col.width * 100), width: Math.round(r.width), inner: Math.round(inner), top: Math.round(r.top - col.top), float: getComputedStyle(n).float, sizes: img.getAttribute('sizes') || '' };
				});
			}
			const picture = document.querySelector('p.hs-heading-case img')?.getBoundingClientRect();
			const heading = document.getElementById('hs-heading-after')?.getBoundingClientRect();
			const plainHeading = document.getElementById('hs-plain-heading');
			return {
				headings: { below: !!picture && !!heading && heading.top >= picture.bottom - 1, picture: picture && Math.round(picture.bottom), heading: heading && Math.round(heading.top), plainClear: plainHeading ? getComputedStyle(plainHeading).clear : null },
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
		const { overflow, css, blocks: b, headings } = await layout(fixture.layouts, width);
		check(css && overflow <= 0, `${width}: stylesheet loaded, no horizontal scroll`);
		check(b.left33[0].float === 'left' && near(b.left33[0].share, 33), `${width}: ⅓ beside the text (${b.left33[0].share}%)`);
		check(b.right25[0].float === 'right' && near(b.right25[0].share, 25), `${width}: ¼ on the right (${b.right25[0].share}%)`);
		check(b.center50[0].float === 'none' && near(b.center50[0].share, 50), `${width}: centred half`);
		check(new Set(b.row.map(i => i.top)).size === 1 && b.row.every(i => near(i.share, 32, 2)), `${width}: three ⅓ pictures share one row`);
		check(b.caption33[0].float === 'right' && near(b.caption33[0].share, 33) && near(b.caption33[0].inner, b.caption33[0].width, 1), `${width}: the caption box takes the size and the picture fills it`);
		check(near(b.full[0].share, 100), `${width}: full width`);
		check(b.row50[0].top === b.row50[1].top && b.row50.every(i => near(i.share, 48, 2)), `${width}: two halves share one row`);
		check(near(b.row75[0].share, 75), `${width}: ¾ in a row stands alone at three quarters`);
		check(near(b.captionrow[0].share, 50) && near(b.captionrow[0].inner, b.captionrow[0].width, 1), `${width}: a captioned half in a row`);
		check(b.legacy[0].float === 'right' && b.legacy[0].width <= 220, `${width}: a picture without the classes keeps the theme layout`);
		check(headings.below, `${width}: a heading after a picture starts below it (${JSON.stringify(headings)})`);
		if (width === 1440) {
			check(b.left33[0].sizes === '(max-width: 767px) 67vw, 356px' && b.full[0].sizes.endsWith('(max-width: 767px) 100vw, 1068px'), `sizes follow the share (${b.left33[0].sizes} | ${b.full[0].sizes})`);
			check(!b.legacy[0].sizes.includes('767px'), `A picture without the classes keeps WordPress's sizes (${b.legacy[0].sizes})`);
		}
	}

	for (const width of [390, 320]) {
		const { overflow, blocks: b, headings } = await layout(fixture.layouts, width);
		check(overflow <= 0, `${width}: no horizontal scroll`);
		check(headings.below, `${width}: a heading after a picture starts below it`);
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
		check(b.row50[1].top > b.row50[0].top && b.row50.every(i => i.share >= 95), `${width}: halves in a row take the whole line each`);
		check(near(b.row75[0].share, 100), `${width}: ¾ in a row fills the phone`);
		check(near(b.captionrow[0].share, 100) && near(b.captionrow[0].inner, b.captionrow[0].width, 1), `${width}: a captioned picture in a row fills the phone`);
	}

	const plain = await layout(fixture.plain, 1440);
	check(!plain.css, 'An article without the classes does not load the stylesheet');
	check(plain.headings.plainClear === 'none', `An older article keeps its headings as they were (${plain.headings.plainClear})`);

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
		const card = await page.locator('.hsog-cards li img').evaluate(node => getComputedStyle(node).float);
		check(card === (width === 390 ? 'none' : 'left'), `${width}: a picture in an ordinary list item keeps its old layout (${card})`);
		check(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth), `${width}: the guide has no horizontal scroll`);
		await page.screenshot({ path: `${shots}/guide-${width}.png`, fullPage: false, clip: { x: 0, y: Math.max(0, (await page.locator('.hsog-list').first().boundingBox()).y - 40), width, height: 420 } });
		await context.close();
	}

	check(report.errors.length === 0, `No page errors: ${report.errors.join(' | ')}`);
} finally {
	writeFileSync('.artifacts/article-images/browser-report.json', JSON.stringify(report, null, 2));
	await browser.close();
}
console.log(`Article images browser: ${report.checks.length} checks passed (panel re-opened after a hide: ${report.reopened.length ? report.reopened.join('; ') : 0})`);
