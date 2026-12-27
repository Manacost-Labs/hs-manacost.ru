(() => {
	'use strict';

	function deckTitleOf(button) {
		const card = button.closest('.deck-card, .hs-fun-fallback-card');
		const heading = card?.querySelector('.deck-title, .deck-list-title, h3');
		return heading ? heading.textContent.replace(/\s+/g, ' ').trim() : '';
	}

	function labelCopyButtons(root) {
		root.querySelectorAll('.copy-code-btn').forEach(button => {
			const title = deckTitleOf(button);
			if (title) {
				button.setAttribute('aria-label', 'Скопировать код колоды «' + title + '»');
			}
		});
	}

	function announce(root, message) {
		const live = root.querySelector('[data-hs-fun-live]');
		if (!live) return;
		live.textContent = '';
		requestAnimationFrame(() => {
			live.textContent = message;
		});
	}

	function copyText(text) {
		if (navigator.clipboard && window.isSecureContext) {
			return navigator.clipboard.writeText(text).catch(() => legacyCopy(text));
		}
		return legacyCopy(text);
	}

	function legacyCopy(text) {
		const field = document.createElement('textarea');
		field.value = text;
		field.setAttribute('readonly', '');
		field.style.position = 'fixed';
		field.style.top = '-1000px';
		field.style.opacity = '0';
		document.body.appendChild(field);
		field.select();
		let ok = false;
		try {
			ok = document.execCommand('copy');
		} catch {
			ok = false;
		}
		document.body.removeChild(field);
		return ok ? Promise.resolve() : Promise.reject(new Error('copy failed'));
	}

	let scope;
	let query = '';
	const normalize = value => value.toLowerCase().replace(/ё/g, 'е').trim().replace(/\s+/g, ' ');

	function enableSearch(root) {
		const panel = root.querySelector('[data-hs-fun-search]');
		if (!panel) {
			query = '';
			return;
		}
		if (scope !== panel.dataset.hsFunSearch) query = '';
		scope = panel.dataset.hsFunSearch;
		const input = panel.querySelector('input');
		const summary = root.querySelector('.hs-fun-summary');
		const status = summary.querySelector('[role="status"]');
		const filtered = !summary.hidden;
		const cards = Array.from(root.querySelectorAll('.deck-card, .hs-fun-fallback-card'));
		if (!cards.length) return;
		// Read names once, including cards in hidden views and sideboards. Never search buttons or stats.
		const names = cards.map(card => [
			normalize(deckTitleOf(card)),
			...Array.from(card.querySelectorAll('.hs-alg-tile__name'), name => normalize(name.textContent)),
		]);
		function filter() {
			query = input.value;
			const term = normalize(query);
			let count = 0;
			cards.forEach((card, index) => {
				card.hidden = !!term && !names[index].some(name => name.includes(term));
				if (!card.hidden) count++;
			});
			summary.hidden = !term && !filtered;
			summary.firstElementChild.hidden = !!term;
			status.hidden = !term;
			status.textContent = !term ? '' : count ? 'Найдено: ' + count + ' из ' + cards.length : 'Ничего не найдено';
		}
		panel.hidden = false;
		input.value = query;
		input.addEventListener('input', filter);
		input.addEventListener('keydown', event => {
			if (event.isComposing) return;
			// The decks are already filtered: Enter must not reload the page.
			if (event.key === 'Enter') event.preventDefault();
			if (event.key === 'Escape') {
				input.value = '';
				filter();
			}
		});
		filter();
	}

	function boot() {
		const root = document.getElementById('hs-fun-decks');
		if (!root) return;
		labelCopyButtons(root);
		enableSearch(root);
	}

	document.addEventListener('click', event => {
		const fallbackBtn = event.target.closest('#hs-fun-decks .hs-fun-fallback-copy');
		if (fallbackBtn) {
			const root = fallbackBtn.closest('#hs-fun-decks');
			const code = (fallbackBtn.dataset.code || '').trim();
			const title = deckTitleOf(fallbackBtn);
			if (!code) return;
			copyText(code).then(
				() => {
					fallbackBtn.classList.add('copy-success');
					fallbackBtn.textContent = 'Скопировано';
					if (root) {
						announce(root, title ? 'Код колоды «' + title + '» скопирован' : 'Код колоды скопирован');
					}
					clearTimeout(fallbackBtn._hsFunTimer);
					fallbackBtn._hsFunTimer = setTimeout(() => {
						fallbackBtn.classList.remove('copy-success');
						fallbackBtn.textContent = 'Скопировать код';
					}, 2000);
				},
				() => {
					const input = fallbackBtn.closest('.hs-fun-fallback-copyrow')?.querySelector('.hs-fun-code-input');
					if (input) {
						input.focus();
						input.select();
					}
					if (root) {
						announce(root, 'Не удалось скопировать автоматически — код выделен для ручного копирования');
					}
				}
			);
		}
	});

	document.addEventListener('hs-deck:copy', event => {
		const button = event.target.closest?.('#hs-fun-decks .copy-code-btn');
		const root = button?.closest('#hs-fun-decks');
		if (!root) return;
		const title = deckTitleOf(button);
		const ok = Boolean(event.detail?.success);
		if (ok) {
			announce(root, title ? 'Код колоды «' + title + '» скопирован' : 'Код колоды скопирован');
		} else {
			announce(root, title ? 'Не удалось скопировать код колоды «' + title + '»' : 'Не удалось скопировать код колоды');
		}
	});

	document.addEventListener('hs:swap', event => {
		if (!event.detail?.key || event.detail.key === 'fun-decks') {
			boot();
		}
	});

	boot();
})();
