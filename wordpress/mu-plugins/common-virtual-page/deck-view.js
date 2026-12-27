(() => {
	'use strict';

	const VIEW_KEY = 'hs-decks-brief-view';
	const VIEWS = new Set(['brief', 'deckview', 'cards', 'list']);

	function savedView() {
		try {
			const value = localStorage.getItem(VIEW_KEY);
			if (value && VIEWS.has(value)) {
				return value;
			}
			if (value) {
				localStorage.removeItem(VIEW_KEY);
			}
		} catch {
			/* Storage is optional. */
		}
		return 'brief';
	}

	function syncView(root) {
		const mode = selected;
		root.querySelectorAll('[data-hs-arch-view]').forEach(button => {
			button.setAttribute('aria-pressed', String(button.dataset.hsArchView === mode));
		});
		root.querySelectorAll('[data-hs-decks-embed]').forEach(box => {
			box.classList.toggle('hs-view-brief', mode === 'brief');
			box.classList.toggle('hs-view-deckview', mode === 'deckview');
			box.classList.toggle('hs-view-cards', mode === 'cards');
			box.classList.toggle('hs-view-list', mode === 'list');
			if (mode === 'deckview') box.dispatchEvent(new CustomEvent('hs:deckview', { bubbles: true }));
		});
	}

	// Keep the choice across in-place navigation even when storage is denied or full.
	let selected = savedView();
	function start() {
		const root = document.querySelector('#hs-streamers, #hs-fun-decks');
		if (root) syncView(root);
	}

	document.addEventListener('click', event => {
		const button = event.target.closest(':is(#hs-streamers, #hs-fun-decks) [data-hs-arch-view]');
		if (!button || !VIEWS.has(button.dataset.hsArchView)) return;
		selected = button.dataset.hsArchView;
		syncView(button.closest('#hs-streamers, #hs-fun-decks'));
		try { localStorage.setItem(VIEW_KEY, selected); } catch { /* Optional. */ }
	});
	document.addEventListener('hs:swap', start);
	start();
})();
