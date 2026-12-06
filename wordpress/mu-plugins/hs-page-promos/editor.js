/* global hsPagePromos, wp */
/*
 * «Баннер раздела»: choose a section and a layout, see the block, insert it at the caret.
 * The blocks come from server-rendered <template> elements; nothing is fetched or built from input.
 */
(() => {
	'use strict';
	const dialog = document.getElementById('hs-page-promos-dialog');
	if (!dialog) return;
	const config = window.hsPagePromos || {};
	const preview = document.getElementById('hs-pp-preview');
	const insert = document.getElementById('hs-pp-insert');
	const status = document.getElementById('hs-pp-status');
	const idleStatus = status.textContent;
	let opener = null;
	let editor = null;
	let bookmark = null;
	let selection = null;

	const chosen = name => dialog.querySelector(`input[name="${name}"]:checked`)?.value || '';
	const template = () => dialog.querySelector(`template[data-page="${chosen('hs-pp-page')}"][data-layout="${chosen('hs-pp-layout')}"]`);

	function render() {
		const source = template();
		preview.replaceChildren(source ? source.content.cloneNode(true) : '');
		insert.disabled = !source;
	}

	function open(event) {
		opener = event.currentTarget;
		editor = window.tinymce?.get('content') || null;
		bookmark = editor && !editor.isHidden() ? editor.selection.getBookmark(2, true) : null;
		const textarea = document.getElementById('content');
		selection = textarea ? [textarea.selectionStart, textarea.selectionEnd] : null;
		status.textContent = idleStatus;
		render();
		dialog.showModal();
		dialog.querySelector('input[name="hs-pp-page"]:checked')?.focus();
	}

	function insertHtml(html) {
		if (config.blockEditor && window.wp?.blocks && wp.data) {
			wp.data.dispatch('core/block-editor').insertBlocks(wp.blocks.createBlock('core/html', { content: html }));
		} else if (editor && !editor.isHidden()) {
			editor.focus();
			if (bookmark) editor.selection.moveToBookmark(bookmark);
			// Never nest a block in another (a click on a banner's art selects that image): insert right after it.
			const host = editor.dom.getParent(editor.selection.getNode(), '.hs-page-promo');
			if (host) {
				editor.selection.select(host);
				editor.selection.collapse(false);
			}
			editor.undoManager.transact(() => editor.insertContent(`${html}<p></p>`));
			editor.save();
		} else {
			const textarea = document.getElementById('content');
			if (!textarea || !selection) throw new Error(config.editorError);
			textarea.setRangeText(`\n${html}\n`, selection[0], selection[1], 'end');
			textarea.dispatchEvent(new Event('input', { bubbles: true }));
			textarea.dispatchEvent(new Event('change', { bubbles: true }));
		}
	}

	dialog.addEventListener('change', event => {
		if (event.target.matches('input[name="hs-pp-page"], input[name="hs-pp-layout"]')) render();
	});
	insert.addEventListener('click', () => {
		const source = template();
		if (!source) return;
		try {
			insertHtml(source.innerHTML.trim());
			dialog.close();
		} catch (error) {
			status.textContent = error.message;
		}
	});
	document.getElementById('hs-pp-close').addEventListener('click', () => dialog.close());
	// Native close events are queued; the user may already have reopened the dialog.
	dialog.addEventListener('close', () => {
		if (!dialog.open) opener?.focus();
	});
	document.querySelectorAll('.hs-page-promos-open').forEach(button => button.addEventListener('click', open));

	// WordPress resizes TinyMCE when the viewport changes and the resize takes focus; keep it in the dialog.
	document.addEventListener('focusin', event => {
		if (!event.target.closest('#hs-page-promos-dialog[open]')) return;
		const instance = window.tinymce?.get('content');
		if (!instance || instance.hsPagePromosFocus) return;
		instance.hsPagePromosFocus = true;
		const execCommand = instance.execCommand;
		instance.execCommand = function (command, ui, value, options) {
			if (command === 'wpAutoResize' && dialog.open) {
				return execCommand.call(this, command, ui, value, { ...options, skip_focus: true });
			}
			return execCommand.apply(this, arguments);
		};
	});
})();
