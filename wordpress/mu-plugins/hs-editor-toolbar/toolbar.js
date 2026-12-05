/*
 * Menus «Вставить» and «ИИ-помощник» over the Classic Editor: a disclosure button opens a panel
 * with the plugins' own buttons. Their click handlers stay untouched; this only shows and hides
 * the panel and keeps keyboard focus where the editor expects it.
 */
(() => {
	'use strict';
	const row = document.getElementById('wp-content-media-buttons');
	if (!row) return;
	const menus = [...row.querySelectorAll('.hs-editor-toolbar__menu')].map(root => ({
		root,
		toggle: root.querySelector('.hs-editor-toolbar__toggle'),
		panel: root.querySelector('.hs-editor-toolbar__panel'),
	})).filter(menu => menu.toggle && menu.panel);
	// After an item opens a native <dialog>, focus comes back to the menu button instead of the closed panel.
	// Only a click outside dialogs and menus (or another menu) forgets it: focus moved by code, such as
	// TinyMCE refocusing itself while a dialog is open, must not.
	let returnTo = null;

	const items = menu => [...menu.panel.querySelectorAll('button, a[href], input, select, [tabindex]:not([tabindex="-1"])')]
		.filter(node => !node.disabled && node.getClientRects().length > 0);
	const isOpen = menu => !menu.panel.hidden;

	function close(menu, focusToggle = false) {
		if (!isOpen(menu)) return;
		menu.panel.hidden = true;
		menu.toggle.setAttribute('aria-expanded', 'false');
		menu.root.classList.remove('is-open');
		if (focusToggle) menu.toggle.focus();
	}

	function open(menu) {
		returnTo = null;
		menus.forEach(other => other !== menu && close(other));
		menu.panel.classList.remove('is-end');
		menu.panel.hidden = false;
		menu.toggle.setAttribute('aria-expanded', 'true');
		menu.root.classList.add('is-open');
		// Near the right edge (phones, the last menu) the panel opens leftwards.
		if (menu.panel.getBoundingClientRect().right > document.documentElement.clientWidth - 8) menu.panel.classList.add('is-end');
		// On a phone the row can sit low on the screen: bring the whole panel into view.
		if (menu.panel.getBoundingClientRect().bottom > window.innerHeight) menu.panel.scrollIntoView({ block: 'nearest' });
	}

	function move(menu, step, from) {
		const list = items(menu);
		if (!list.length) return;
		const index = list.indexOf(from);
		const next = step === 'first' ? 0 : step === 'last' ? list.length - 1 : (index + step + list.length) % list.length;
		list[next].focus();
	}

	for (const menu of menus) {
		// A menu without buttons (no permission, plugin off) does not show an empty panel.
		if (!menu.panel.children.length) {
			menu.root.hidden = true;
			continue;
		}
		menu.toggle.addEventListener('click', () => (isOpen(menu) ? close(menu) : open(menu)));
		menu.toggle.addEventListener('keydown', event => {
			if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
			event.preventDefault();
			open(menu);
			move(menu, event.key === 'ArrowDown' ? 'first' : 'last');
		});
		menu.root.addEventListener('keydown', event => {
			if (event.key === 'Escape' && isOpen(menu)) {
				event.preventDefault();
				event.stopPropagation();
				close(menu, true);
				return;
			}
			// Tab past the last item (or Shift+Tab before the button) closes the panel. Focus moved
			// by code, e.g. TinyMCE refocusing itself after an insert, leaves the menu alone.
			if (event.key === 'Tab') {
				setTimeout(() => !menu.root.contains(document.activeElement) && close(menu));
				return;
			}
			if (!menu.panel.contains(event.target)) return;
			const step = { ArrowDown: 1, ArrowUp: -1, Home: 'first', End: 'last' }[event.key];
			if (step === undefined) return;
			event.preventDefault();
			move(menu, step, event.target);
		});
		menu.panel.addEventListener('click', event => {
			if (!event.target.closest('button, a')) return;
			returnTo = menu.toggle;
			// Close after the plugin's own (possibly delegated) handler has run.
			setTimeout(() => close(menu));
		});
	}

	document.addEventListener('pointerdown', event => {
		menus.forEach(menu => !menu.root.contains(event.target) && close(menu));
		if (!event.target.closest?.('dialog, .hs-editor-toolbar__menu')) returnTo = null;
	});
	// A click in the article text happens inside the TinyMCE iframe, which the page never sees.
	const closeAll = () => menus.forEach(menu => close(menu));
	const watchEditor = editor => editor?.id === 'content' && editor.on('mousedown touchstart', closeAll);
	window.jQuery?.(document).on('tinymce-editor-init', (event, editor) => watchEditor(editor));
	if (window.tinymce?.get('content')?.initialized) watchEditor(window.tinymce.get('content'));
	// `close` does not bubble; the capture phase still sees every <dialog> closing.
	document.addEventListener('close', event => {
		if (!returnTo || !(event.target instanceof HTMLDialogElement)) return;
		const target = returnTo;
		returnTo = null;
		requestAnimationFrame(() => {
			const active = document.activeElement;
			// A dialog dismissed within a few milliseconds hands focus back to its item before the deferred close above
			// has hidden the panel; that item is about to disappear, so the menu button takes over now.
			const item = active?.closest?.('.hs-editor-toolbar__panel');
			if (item) menus.forEach(menu => menu.panel === item && close(menu));
			if (item || !active || active === document.body || !active.getClientRects().length) target.focus();
		});
	}, true);
})();
