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
		getBoundingClientRect: () => ({ width: node.shown }),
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
					if (selector.startsWith('p,') && parent.nodeName === 'P') return parent;
				}
				return null;
			},
		},
		selection: { getNode: () => img },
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
		const button = { active: value => { state[name] = { ...state[name], active: value }; }, disabled: value => { state[name] = { ...state[name], disabled: value }; } };
		config.onPostRender?.call(button);
	}
	const press = name => editor.buttons[name].onclick();
	editor.fire('preinit');
	editor.nodeChanged();
	return { editor, state, press };
}

const paragraph = element('P', '');
paragraph.clientWidth = 700;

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
