// Deck cards open the original sheet in the site's lightbox. Runs from the dated
// collection also show their mana curve; never infer mana from a name or a class.
(() => {
	'use strict';
	const root = document.querySelector('#mc-arena');
	const library = root?.querySelector('[data-library]');
	if (!library) return;
	const { decks = {} } = JSON.parse(library.content.textContent);
	const host = 'https://api.kolodahs.ru/output/';
	const curves = new Map();
	for (const [id, deck] of Object.entries(decks)) {
		if (Array.isArray(deck.cards) && deck.cards.length) curves.set(host + id + '.jpg', deck);
	}

	function bars(cards) {
		const counts = Array(8).fill(0);
		for (const [mana, copies] of cards) counts[Math.min(7, mana)] += copies;
		const max = Math.max(1, ...counts);
		const graph = document.createElement('span');
		graph.className = 'ah-mini';
		graph.setAttribute('aria-hidden', 'true');
		graph.title = 'Кривая маны от 0 до 7+';
		counts.forEach((value, mana) => {
			const bar = document.createElement('span');
			const column = document.createElement('i');
			column.style.height = (value * 22 / max) + 'px';
			bar.append(column, mana === 7 ? '7+' : String(mana));
			graph.append(bar);
		});
		return graph;
	}

	function enhance() {
		for (const link of root.querySelectorAll('[data-current] [data-deck]')) {
			const deck = curves.get(link.href);
			if (deck && deck.key === link.dataset.deck && !link.querySelector('.ah-mini')) link.append(bars(deck.cards));
		}
	}
	window.addEventListener('hashchange', enhance);
	window.addEventListener('pageshow', enhance);
	enhance();
})();
