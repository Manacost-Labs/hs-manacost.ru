// The image panel's decisions without a browser: image-toolbar.js runs against a small fake TinyMCE, and every
// button is pressed on fake pictures. Prints PASS or throws.
import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';
import vm from 'node:vm';

const source = readFileSync(new URL('../../wordpress/mu-plugins/hs-article-images/image-toolbar.js', import.meta.url), 'utf8');

function element(nodeName, className, attrs = {}) {
	const node = {
		nodeName,
		className,
		attrs: { ...attrs },
		parentNode: null,
		shown: 0,
		style: {},
		textContent: '',
		children: [],
		getBoundingClientRect: () => ({ width: node.shown, height: Math.round(node.shown / 2) }),
		getElementsByTagName: () => node.children,
		getAttribute: name => (name === 'class' ? node.className : (node.attrs[name] ?? null)),
		setAttribute(name, value) {
			if (name === 'class') node.className = String(value);
			else node.attrs[name] = String(value);
		},
		removeAttribute(name) {
			if (name === 'class') node.className = '';
			else delete node.attrs[name];
		},
	};
	return node;
}

function editorWith(img) {
	const buttons = {};
	const handlers = {};
	const editor = {
		buttons,
		readonly: false,
		dom: {
			getAttrib: (node, name) => node.attrs?.[name] || '',
			getParent(node, selector) {
				for (let parent = node.parentNode; parent; parent = parent.parentNode) {
					if (selector === '.wp-caption' && / wp-caption /.test(` ${parent.className} `)) return parent;
					if ((selector === 'p' || selector.startsWith('p,')) && parent.nodeName === 'P') return parent;
				}
				return null;
			},
		},
		selection: { getNode: () => img, select: () => {} },
		windowManager: { open: config => { editor.lastWindow = config; } },
		undoManager: { transact: fn => fn() },
		getBody: () => ({ clientWidth: 700, querySelectorAll: () => [] }),
		addButton: (name, config) => { buttons[name] = config; },
		on: (event, fn) => { (handlers[event] ||= []).push(fn); },
		once: (event, fn) => { (handlers[event] ||= []).push(fn); },
		fire: (event, data) => (handlers[event] || []).forEach(fn => fn(data)),
		nodeChanged: () => editor.fire('NodeChange', { element: img }),
		wp: { _createToolbar: () => ({ $el: { addClass() { return this; }, attr() { return this; } }, reposition() {} }) },
	};
	return editor;
}

let plugin = null;
const tinymce = { PluginManager: { add: (name, fn) => { plugin = fn; } } };
vm.runInNewContext(source, { window: { tinymce }, Array, Math });
assert.ok(plugin, 'plugin registered');

// One editor per scenario; the buttons report their pressed/disabled state after each change.
function setup(img) {
	const editor = editorWith(img);
	plugin(editor);
	const state = {};
	for (const [name, config] of Object.entries(editor.buttons)) {
		const button = {
			active: value => { state[name] = { ...state[name], active: value }; },
			disabled: value => { state[name] = { ...state[name], disabled: value }; },
			classes: { toggle: (cls, on) => { state[name] = { ...state[name], [cls]: on }; } },
			getEl: () => ({ setAttribute: (attr, value) => { state[name] = { ...state[name], [attr]: value }; } }),
		};
		config.onPostRender?.call(button);
	}
	const press = name => editor.buttons[name].onclick();
	editor.fire('preinit');
	editor.nodeChanged();
	return { editor, state, press };
}

const paragraph = element('P', '');
paragraph.clientWidth = 700;
paragraph.textContent = 'Текст абзаца рядом с картинкой.';

// A wide picture moved beside the text gets a third; a small one keeps its pixels.
{
	const img = element('IMG', 'aligncenter size-large wp-image-5', { width: '800' });
	img.parentNode = paragraph;
	img.shown = 700;
	const { state, press } = setup(img);
	press('hs_img_right');
	assert.equal(img.className, 'size-large wp-image-5 alignright hs-img-w33');
	assert.ok(state.hs_img_right.active && state.hs_img_w33.active && !state.hs_img_center.active);
	// ⅓ beside the text keeps wrapping on a phone by default.
	assert.ok(state.hs_img_phone_keep.active && !state.hs_img_phone_stack.active && !state.hs_img_phone_keep.disabled);
	press('hs_img_phone_stack');
	assert.match(img.className, /\bhs-img-m-stack\b/);
	press('hs_img_phone_keep');
	assert.doesNotMatch(img.className, /hs-img-m-/, 'the default leaves no phone class');
	// ¾ and 100% put the picture on its own row; 100% has no phone choice.
	press('hs_img_w75');
	assert.match(img.className, /\baligncenter\b/);
	assert.doesNotMatch(img.className, /\balignright\b/);
	assert.ok(!state.hs_img_phone_keep.active && state.hs_img_phone_stack.active, 'a centred ¾ grows on a phone');
	press('hs_img_w100');
	assert.ok(state.hs_img_phone_keep.disabled && state.hs_img_phone_stack.disabled);
	// A full-width picture moved beside the text shrinks to a third.
	press('hs_img_left');
	assert.match(img.className, /\balignleft\b.*\bhs-img-w33\b|\bhs-img-w33\b.*\balignleft\b/);
	press('hs_img_wpx');
	assert.doesNotMatch(img.className, /hs-img-w/);
	assert.ok(state.hs_img_wpx.active);
}
{
	const img = element('IMG', 'alignleft', { width: '48' });
	img.parentNode = paragraph;
	img.shown = 48;
	const { state, press } = setup(img);
	press('hs_img_right');
	assert.equal(img.className, 'alignright', 'a small picture keeps its pixels');
	// A pixel float stacks on a phone by default (the theme); «как на ПК» keeps it beside the text.
	assert.ok(!state.hs_img_phone_keep.active && state.hs_img_phone_stack.active);
	press('hs_img_phone_keep');
	assert.match(img.className, /\bhs-img-m-keep\b/);
	// Centred in pixels, a phone shows the same: no choice.
	press('hs_img_center');
	assert.ok(state.hs_img_phone_keep.disabled);
}
// In a row: ¼ grows to two per line by default; «как на ПК» keeps the computer row.
{
	const img = element('IMG', 'alignnone hs-img-w25');
	img.parentNode = paragraph;
	const { state, press } = setup(img);
	assert.ok(state.hs_img_row.active && !state.hs_img_phone_keep.active && state.hs_img_phone_stack.active);
	press('hs_img_phone_keep');
	assert.match(img.className, /\bhs-img-m-keep\b/);
}
// «В ряд» on a paragraph of pictures lines them all up at the share that fits; sizes then apply to the row.
{
	const block = element('P', '');
	block.textContent = ' \u00a0 ';
	const cards = [1, 2, 3].map(n => {
		const card = element('IMG', `aligncenter wp-image-${n}`, { width: '200', alt: 'Карта' });
		card.parentNode = block;
		return card;
	});
	block.children = cards;
	const { state, press } = setup(cards[0]);
	press('hs_img_row');
	cards.forEach(card => assert.equal(card.className, `wp-image-${cards.indexOf(card) + 1} alignnone hs-img-w33`));
	assert.equal(block.className, 'hs-img-row', 'the paragraph becomes a row');
	press('hs_img_w25');
	cards.forEach(card => assert.match(card.className, /\bhs-img-w25\b/));
	press('hs_img_phone_keep');
	cards.forEach(card => assert.match(card.className, /\bhs-img-m-keep\b/));
	assert.ok(state.hs_img_row.active);
	// Two pictures get halves; a paragraph with text is not a row.
	block.children = cards.slice(0, 2);
	cards.slice(0, 2).forEach(card => { card.className = 'aligncenter'; });
	setup(cards[0]).press('hs_img_row');
	cards.slice(0, 2).forEach(card => assert.equal(card.className, 'alignnone hs-img-w50'));
	// One of two moved out: no row any more.
	setup(cards[1]).press('hs_img_center');
	assert.equal(block.className, '', 'a single picture left is not a row');
	block.textContent = 'Подпись';
	cards[0].className = 'aligncenter';
	cards[1].className = 'aligncenter';
	setup(cards[0]).press('hs_img_row');
	assert.equal(cards[0].className, 'alignnone');
	assert.equal(cards[1].className, 'aligncenter');
}
// «Alt»: marked while empty, edited in place, trimmed.
{
	const img = element('IMG', 'alignleft', { alt: '' });
	img.parentNode = paragraph;
	const { editor, state, press } = setup(img);
	assert.equal(state.hs_img_alt['hs-img-alt-missing'], true);
	assert.match(state.hs_img_alt['aria-label'], /^Alt — описания нет/);
	press('hs_img_alt');
	assert.equal(editor.lastWindow.body[0].value, '');
	editor.lastWindow.onsubmit({ data: { alt: '  Мурлок   с копьём ' } });
	assert.equal(img.attrs.alt, 'Мурлок с копьём');
	assert.equal(state.hs_img_alt['hs-img-alt-missing'], false);
	assert.match(state.hs_img_alt['aria-label'], /^Alt — описание картинки/);
}
// With a caption: the place goes on the caption box, the size stays on the picture.
{
	const dl = element('DL', 'wp-caption aligncenter');
	dl.parentNode = paragraph;
	const img = element('IMG', 'wp-image-7 size-medium', { width: '300' });
	img.parentNode = dl;
	img.shown = 300;
	const { press } = setup(img);
	press('hs_img_left');
	press('hs_img_w33');
	assert.equal(dl.className, 'wp-caption alignleft');
	assert.equal(img.className, 'wp-image-7 size-medium hs-img-w33');
}
// The panel replaces the core toolbar for article pictures; text-height icons keep theirs.
{
	const img = element('IMG', 'alignleft');
	const { editor } = setup(img);
	const event = { element: img, toolbar: 'core' };
	editor.fire('wptoolbar', event);
	assert.notEqual(event.toolbar, 'core');
	const icon = element('IMG', 'hs-inline-image');
	const iconEvent = { element: icon, toolbar: 'core' };
	editor.fire('wptoolbar', iconEvent);
	assert.equal(iconEvent.toolbar, 'core');
	const placeholder = element('IMG', '', { 'data-mce-placeholder': '1' });
	const placeholderEvent = { element: placeholder, toolbar: 'core' };
	editor.fire('wptoolbar', placeholderEvent);
	assert.equal(placeholderEvent.toolbar, 'core');
}
// A drag before the picture has a size reported uses its shown size; a caption box keeps its width.
{
	const dl = element('DL', 'wp-caption alignleft', {});
	dl.parentNode = paragraph;
	dl.shown = 240;
	const img = element('IMG', 'hs-img-w33', { width: '600', height: '300' });
	img.parentNode = dl;
	img.shown = 230;
	const { editor } = setup(img);
	editor.fire('ObjectResizeStart', { target: img, width: 0, height: 0 });
	assert.equal(img.className, '');
	assert.equal(img.attrs.width, '230');
	assert.equal(img.attrs.height, '115');
	assert.equal(dl.style.width, '240px');
}
// A corner drag replaces the share with the shown pixels.
{
	const img = element('IMG', 'alignright hs-img-w25', { width: '800', height: '400' });
	img.parentNode = paragraph;
	const { editor } = setup(img);
	editor.fire('ObjectResizeStart', { target: img, width: 175.4, height: 87.6 });
	assert.equal(img.className, 'alignright');
	assert.equal(img.attrs.width, '175');
	assert.equal(img.attrs.height, '88');
}
console.log('PASS');
