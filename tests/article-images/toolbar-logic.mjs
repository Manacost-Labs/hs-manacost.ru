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
		brs: [],
		getElementsByTagName: name => (name === 'br' ? node.brs : node.children),
		querySelectorAll: () => node.found || [],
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
				// Like TinyMCE's DOMUtils.getParent, the node itself counts.
				for (let parent = node; parent; parent = parent.parentNode) {
					if (selector === '.wp-caption' && / wp-caption /.test(` ${parent.className} `)) return parent;
					if ((selector === 'p' || selector.startsWith('p,')) && parent.nodeName === 'P') return parent;
				}
				return null;
			},
		},
		selection: { getNode: () => editor.caret || img, select: () => {} },
		transacts: 0,
		undoManager: { transact: fn => { editor.transacts++; fn(); } },
		getBody: () => ({ clientWidth: 700, querySelectorAll: () => [] }),
		addButton: (name, config) => { buttons[name] = config; },
		// TinyMCE takes several space-separated event names.
		on: (events, fn) => { events.split(' ').forEach(event => (handlers[event] ||= []).push(fn)); },
		once: (event, fn) => { (handlers[event] ||= []).push(fn); },
		fire: (event, data) => (handlers[event] || []).forEach(fn => fn(data)),
		nodeChanged: () => editor.fire('NodeChange', { element: img }),
		wp: { _createToolbar: items => ({ items, $el: { addClass() { return this; }, attr() { return this; } }, reposition() {} }) },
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
		};
		config.onPostRender?.call(button);
		state[name] = { ...state[name], button };
	}
	const press = name => editor.buttons[name].onclick();
	editor.fire('preinit');
	editor.nodeChanged();
	return { editor, state, press };
}

const paragraph = element('P', '');
paragraph.clientWidth = 700;
paragraph.textContent = 'Текст абзаца рядом с картинкой.';

// Selecting a picture keeps stored proportions and descriptions without offering the old controls.
for (const width of [25, 33, 50, 75, 100]) {
	const img = element('IMG', 'aligncenter hs-img-w' + width, { alt: 'Карта' });
	const { editor } = setup(img);
	const event = { element: img };
	editor.fire('wptoolbar', event);
	for (const name of ['hs_img_w' + width, 'hs_img_alt']) {
		assert.ok(!event.toolbar.items.includes(name), name + ' is absent from the panel');
		assert.ok(!editor.buttons[name], name + ' is not registered');
	}
	assert.equal(img.className, 'aligncenter hs-img-w' + width);
	assert.equal(img.attrs.alt, 'Карта');
	assert.equal(editor.transacts, 0);
}

// A wide picture moved beside the text gets a third; a small one keeps its pixels.
{
	const img = element('IMG', 'aligncenter size-large wp-image-5', { width: '800' });
	img.parentNode = paragraph;
	img.shown = 700;
	const { state, press } = setup(img);
	press('hs_img_right');
	assert.equal(img.className, 'size-large wp-image-5 alignright hs-img-w33');
	assert.ok(state.hs_img_right.active && !state.hs_img_wpx.active && !state.hs_img_center.active);
	// ⅓ beside the text keeps wrapping on a phone by default.
	assert.ok(state.hs_img_phone_keep.active && !state.hs_img_phone_stack.active && !state.hs_img_phone_keep.disabled);
	press('hs_img_phone_stack');
	assert.match(img.className, /\bhs-img-m-stack\b/);
	press('hs_img_phone_keep');
	assert.doesNotMatch(img.className, /hs-img-m-/, 'the default leaves no phone class');
}
{
	const { state } = setup(element('IMG', 'aligncenter hs-img-w75'));
	assert.ok(!state.hs_img_phone_keep.active && state.hs_img_phone_stack.active);
	const img = element('IMG', 'aligncenter hs-img-w100');
	const { state: full, press } = setup(img);
	assert.ok(full.hs_img_phone_keep.disabled && full.hs_img_phone_stack.disabled);
	// A full-width picture moved beside the text shrinks to a third.
	press('hs_img_left');
	assert.match(img.className, /\balignleft\b.*\bhs-img-w33\b|\bhs-img-w33\b.*\balignleft\b/);
	press('hs_img_wpx');
	assert.doesNotMatch(img.className, /hs-img-w/);
	assert.ok(full.hs_img_wpx.active);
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
// «В ряд» on a paragraph of pictures lines them all up at the share that fits; pixel resets then apply to the row.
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
	press('hs_img_wpx');
	cards.forEach(card => assert.doesNotMatch(card.className, /hs-img-w/));
	press('hs_img_row');
	press('hs_img_phone_keep');
	cards.forEach(card => assert.match(card.className, /\bhs-img-m-keep\b/));
	assert.ok(state.hs_img_row.active);
	// The row is marked, so the choices above spread; once it holds text the mark goes (editing, saving).
	const { editor: rowEditor } = setup(cards[0]);
	rowEditor.caret = block;
	block.textContent = 'Подпись под рядом';
	rowEditor.fire('input', {});
	assert.equal(block.className, '', 'text typed into a row paragraph unmarks it (input, without a keyup)');
	block.className = 'hs-img-row';
	const saved = element('BODY', '');
	saved.found = [block];
	rowEditor.fire('PreProcess', { node: saved });
	assert.equal(block.className, '', 'saving drops a stale row mark');
	block.textContent = ' ';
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
// Rows: four pictures get quarters, mixed shares that do not fit are evened out, shares that fit stay;
// a text-height icon is not part of a row; <br> or a caption means no row; an unmarked paragraph does not
// spread a size.
{
	const rowOf = (count, classes = []) => {
		const block = element('P', '');
		block.textContent = '';
		block.children = Array.from({ length: count }, (_, n) => {
			const picture = element('IMG', classes[n] ?? 'aligncenter', { width: '200' });
			picture.parentNode = block;
			return picture;
		});
		return block;
	};
	let block = rowOf(4);
	setup(block.children[2]).press('hs_img_row');
	block.children.forEach(picture => assert.match(picture.className, /\balignnone hs-img-w25\b/));
	block = rowOf(3, ['aligncenter hs-img-w50', 'aligncenter', 'aligncenter']);
	setup(block.children[1]).press('hs_img_row');
	block.children.forEach(picture => assert.match(picture.className, /\bhs-img-w33\b/), 'a half and two pixels: thirds');
	block = rowOf(3, ['alignnone hs-img-w25', 'aligncenter', 'aligncenter']);
	setup(block.children[1]).press('hs_img_row');
	assert.deepEqual(block.children.map(picture => picture.className.match(/hs-img-w(\d+)/)[1]), ['25', '33', '33'], 'shares that fit stay');
	block = rowOf(3, ['aligncenter', 'aligncenter', 'hs-inline-image']);
	setup(block.children[0]).press('hs_img_row');
	assert.match(block.children[0].className, /hs-img-w50/, 'the icon is not counted');
	assert.equal(block.children[2].className, 'hs-inline-image');
	block = rowOf(2);
	block.brs = [element('BR', '')];
	setup(block.children[0]).press('hs_img_row');
	assert.equal(block.children[0].className, 'alignnone');
	assert.equal(block.children[1].className, 'aligncenter', 'pictures stacked with <br> are not a row');
	assert.equal(block.className, '');
	block = rowOf(2);
	const dl = element('DL', 'wp-caption aligncenter');
	dl.parentNode = block;
	block.children[0].parentNode = dl;
	setup(block.children[0]).press('hs_img_row');
	assert.equal(block.children[1].className, 'aligncenter', 'a captioned picture does not make a row');
	block = rowOf(2, ['alignnone hs-img-w50', 'alignnone hs-img-w50']);
	setup(block.children[0]).press('hs_img_wpx');
	assert.equal(block.children[1].className, 'alignnone hs-img-w50', 'an unmarked paragraph does not spread a size');
	// Only «В ряд» marks a row: centring one of three older pixel pictures leaves the paragraph alone.
	block = rowOf(3, ['alignnone', 'alignnone', 'alignnone']);
	setup(block.children[0]).press('hs_img_center');
	assert.equal(block.className, '', 'another place never marks a row');
}
// With a caption: the place goes on the caption box, the size stays on the picture.
{
	const dl = element('DL', 'wp-caption aligncenter');
	dl.parentNode = paragraph;
	const img = element('IMG', 'wp-image-7 size-medium hs-img-w33', { width: '300' });
	img.parentNode = dl;
	img.shown = 300;
	const { press } = setup(img);
	press('hs_img_left');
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
// A save during a drag must see the original picture. Only the outline tracks the pointer.
{
	const dl = element('DL', 'wp-caption alignleft');
	const img = element('IMG', 'wp-image-5 hs-img-w33', { width: '600', height: '300' });
	img.parentNode = dl;
	const ghost = element('IMG', img.className);
	const { editor } = setup(img);
	editor.getBody = () => ({ querySelectorAll: () => [ghost] });
	editor.fire('ObjectResizeStart', { target: img, width: 230, height: 115 });
	assert.equal(ghost.className, 'wp-image-5');
	assert.equal(img.className, 'wp-image-5 hs-img-w33');
	assert.deepEqual(img.attrs, { width: '600', height: '300' });
	assert.equal(dl.style.width, undefined);
	// TinyMCE applies the new dimensions before it emits ObjectResized.
	img.setAttribute('width', 180);
	img.setAttribute('height', 90);
	editor.fire('ObjectResized', { target: img, width: 180, height: 90 });
	assert.equal(img.className, 'wp-image-5');
	assert.deepEqual(img.attrs, { width: '180', height: '90' });
}
console.log('PASS');
