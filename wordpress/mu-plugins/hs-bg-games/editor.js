/*
 * /battleground/games/: «Скопировать шорткод» for editors. The buttons ship hidden in every page
 * (pages are cached for everyone); a signed-in visitor asks admin-ajax whether they may edit posts,
 * and only then the buttons appear. A click copies [hs_bg_game id="…"] for pasting into an article.
 */
(() => {
	'use strict';

	const buttons = [...document.querySelectorAll('button.hs-bgg-copy[data-shortcode]')];
	if (!buttons.length || !document.body.classList.contains('logged-in')) {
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

	const body = new URLSearchParams({ action: 'hs_bg_games_editor' });
	window.fetch(new URL('/wp-admin/admin-ajax.php', window.location.origin), { method: 'POST', credentials: 'same-origin', body })
		.then((response) => (response.ok ? response.json() : null))
		.then((data) => {
			if (!data || data.editor !== true) {
				return;
			}
			buttons.forEach((button) => {
				if (SHORTCODE.test(button.dataset.shortcode || '')) {
					button.hidden = false;
					button.addEventListener('click', async () => {
						announce(button, (await copy(button.dataset.shortcode)) ? 'Скопировано' : 'Не удалось скопировать');
					});
				}
			});
		})
		.catch(() => {});
})();
