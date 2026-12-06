/*
 * /battleground/games/: «Скопировать шорткод» for editors and workspace authors. The buttons ship hidden in every page
 * (pages are cached for everyone); a signed-in visitor asks admin-ajax whether they may copy shortcodes,
 * and only then the buttons appear. A click copies [hs_bg_game id="…"] for pasting into an article.
 */
(() => {
	'use strict';

	// Only signed-in visitors on the feed or a game page ask (articles have no shortcode buttons); buttons may also
	// arrive later with a filtered feed (filters.js).
	if (!document.body.classList.contains('logged-in') || !document.getElementById('hs-bg-games')) {
		return;
	}

	const SHORTCODE = /^\[hs_bg_game id="[0-9a-f]{8}"\]$/;

	async function copy(text) {
		try {
			await navigator.clipboard.writeText(text);
			return true;
		} catch (error) {
			const area = document.createElement('textarea');
			area.value = text;
			area.setAttribute('readonly', '');
			area.style.position = 'fixed';
			area.style.opacity = '0';
			document.body.append(area);
			area.select();
			let copied = false;
			try {
				copied = document.execCommand('copy');
			} catch (ignored) {
				copied = false;
			}
			area.remove();
			return copied;
		}
	}

	function announce(button, text) {
		const label = button.querySelector('.hs-bgg-copy__text');
		if (!label) {
			return;
		}
		label.textContent = text;
		window.clearTimeout(Number(button.dataset.reset || 0));
		button.dataset.reset = String(window.setTimeout(() => {
			label.textContent = 'Скопировать шорткод';
		}, 2500));
	}

	let editor = false;

	function reveal(scope) {
		scope.querySelectorAll('button.hs-bgg-copy[data-shortcode]').forEach((button) => {
			if (SHORTCODE.test(button.dataset.shortcode || '')) {
				button.hidden = false;
			}
		});
	}

	// One delegated handler: buttons in feed pages loaded later (filters.js) work too.
	document.addEventListener('click', async (event) => {
		const button = editor && event.target instanceof Element ? event.target.closest('button.hs-bgg-copy[data-shortcode]') : null;
		if (button && SHORTCODE.test(button.dataset.shortcode || '')) {
			announce(button, (await copy(button.dataset.shortcode)) ? 'Скопировано' : 'Не удалось скопировать');
		}
	});
	document.addEventListener('hs-bgg:content', (event) => {
		if (editor && event.target instanceof Element) {
			reveal(event.target);
		}
	});

	const body = new URLSearchParams({ action: 'hs_bg_games_editor' });
	window.fetch(new URL('/wp-admin/admin-ajax.php', window.location.origin), { method: 'POST', credentials: 'same-origin', body })
		.then((response) => (response.ok ? response.json() : null))
		.then((data) => {
			if (data && data.editor === true) {
				editor = true;
				reveal(document);
			}
		})
		.catch(() => {});
})();
