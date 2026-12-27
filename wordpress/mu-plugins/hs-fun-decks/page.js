(() => {
	'use strict';

	const VIEW_KEY = 'hs-decks-view-v2';
	const VIEWS = new Set(['deckview', 'cards', 'list']);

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
		return 'deckview';
	}

	function syncView(root, selected) {
		const mode = VIEWS.has(selected) ? selected : 'deckview';
		root.querySelectorAll('[data-hs-arch-view]').forEach(button => {
			button.setAttribute('aria-pressed', String(button.dataset.hsArchView === mode));
		});
		root.querySelectorAll('[data-hs-decks-embed]').forEach(box => {
			box.classList.toggle('hs-view-deckview', mode === 'deckview');
			box.classList.toggle('hs-view-cards', mode === 'cards');
			box.classList.toggle('hs-view-list', mode === 'list');
		});
	}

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

	function boot() {
		const root = document.getElementById('hs-fun-decks');
		if (!root) return;
		syncView(root, savedView());
		labelCopyButtons(root);
	}

	document.addEventListener('click', event => {
		const viewBtn = event.target.closest('#hs-fun-decks [data-hs-arch-view]');
		if (viewBtn) {
			const root = viewBtn.closest('#hs-fun-decks');
			if (root) {
				syncView(root, viewBtn.dataset.hsArchView || 'deckview');
			}
			return;
		}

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
