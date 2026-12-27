(() => {
	'use strict';
	function view(root, selected) {
		root.querySelectorAll('[data-hs-arch-view]').forEach(button => {
			button.setAttribute('aria-pressed', String(button.dataset.hsArchView === selected));
		});
		root.querySelectorAll('[data-hs-decks-embed]').forEach(box => {
			box.classList.toggle('hs-view-list', selected === 'list');
			box.classList.toggle('hs-view-deckview', selected === 'deckview');
			if (selected === 'deckview') box.dispatchEvent(new CustomEvent('hs:deckview', { bubbles: true }));
		});
	}
	function start() {
		const root = document.querySelector('#hs-streamers, #hs-fun-decks');
		if (!root) return;
		try { view(root, localStorage.getItem('hs-decks-view-v2') || 'deckview'); } catch { /* Optional. */ }
	}
	document.addEventListener('click', event => {
		const button = event.target.closest(':is(#hs-streamers, #hs-fun-decks) [data-hs-arch-view]');
		if (!button) return;
		view(button.closest('#hs-streamers, #hs-fun-decks'), button.dataset.hsArchView);
		try { localStorage.setItem('hs-decks-view-v2', button.dataset.hsArchView); } catch { /* Optional. */ }
	});
	document.addEventListener('hs:swap', start);
	start();
})();
