(() => {
	'use strict';
	let timer;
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
		const root = document.getElementById('hs-streamers');
		if (!root) return;
		clearTimeout(timer);
		const expire = () => root.querySelectorAll('[data-stream-live]').forEach(el => { el.hidden = true; });
		const remaining = Number(root.dataset.expires) * 1000 - Date.now();
		if (remaining > 0) timer = setTimeout(expire, remaining);
		else expire();
		try { view(root, localStorage.getItem('hs-decks-view-v2') || 'deckview'); } catch { /* Optional. */ }
	}
	document.addEventListener('click', event => {
		const button = event.target.closest('#hs-streamers [data-hs-arch-view]');
		if (!button) return;
		view(document.getElementById('hs-streamers'), button.dataset.hsArchView);
		try { localStorage.setItem('hs-decks-view-v2', button.dataset.hsArchView); } catch { /* Optional. */ }
	});
	document.addEventListener('hs:swap', start);
	start();
})();
