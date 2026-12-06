/*
 * Interactions for «Медиафайлы → Избранное»: copy URL with live feedback and remove from favourites.
 */
(function (wp, settings) {
	'use strict';
	if (!settings) return;

	var root = document.querySelector('.hs-media-fav-page');
	if (!root) return;

	var labels = settings.labels || {};
	var notice = root.querySelector('.hs-media-fav-page__notice');
	var summary = root.querySelector('[data-hs-fav-summary]');
	var grid = root.querySelector('[data-hs-fav-grid]');
	var empty = root.querySelector('[data-hs-fav-empty]');

	function speak(text) {
		if (wp && wp.a11y && wp.a11y.speak && text) {
			wp.a11y.speak(text);
		}
	}

	function showNotice(text, isError) {
		if (!notice) return;
		notice.textContent = text;
		notice.classList.remove('notice-error', 'notice-success');
		notice.classList.add(isError ? 'notice-error' : 'notice-success');
		notice.hidden = false;
	}

	function copyText(text) {
		if (navigator.clipboard && navigator.clipboard.writeText) {
			return navigator.clipboard.writeText(text);
		}
		return new Promise(function (resolve, reject) {
			var area = document.createElement('textarea');
			area.value = text;
			area.setAttribute('readonly', '');
			area.style.position = 'fixed';
			area.style.left = '-9999px';
			document.body.appendChild(area);
			area.select();
			try {
				if (document.execCommand('copy')) {
					resolve();
				} else {
					reject(new Error('copy_failed'));
				}
			} catch (err) {
				reject(err);
			} finally {
				document.body.removeChild(area);
			}
		});
	}

	function updateCount(delta) {
		if (!summary) return;
		var current = parseInt(summary.getAttribute('data-count') || '0', 10);
		var next = Math.max(0, (isNaN(current) ? 0 : current) + delta);
		summary.setAttribute('data-count', String(next));
		var template = labels.countTemplate || 'В избранном: %d';
		summary.textContent = template.replace('%d', String(next));
	}

	function handleCopy(button) {
		var url = button.getAttribute('data-url') || '';
		if (!url) return;
		var original = button.getAttribute('data-label') || button.textContent;
		button.setAttribute('data-label', original);

		copyText(url).then(
			function () {
				button.textContent = labels.copied || 'Скопировано';
				speak(labels.copiedNotice || 'Ссылка скопирована в буфер обмена');
				window.setTimeout(function () {
					button.textContent = original;
				}, 1800);
			},
			function () {
				var message = labels.copyFailed || 'Не удалось скопировать ссылку.';
				showNotice(message, true);
				speak(message);
			}
		);
	}

	function handleRemove(button) {
		var id = parseInt(button.getAttribute('data-id') || '0', 10);
		if (!id || !wp || !wp.ajax) return;

		var card = button.closest('.hs-media-fav-card');
		button.disabled = true;

		wp.ajax.post(settings.action, {
			id: id,
			favorite: 0,
			nonce: settings.nonce
		}).done(function () {
			if (card && card.parentNode) {
				var nextFocus = card.nextElementSibling || card.previousElementSibling;
				card.parentNode.removeChild(card);
				if (nextFocus) {
					var target = nextFocus.querySelector('button, a');
					if (target) target.focus();
				}
			}
			updateCount(-1);
			if (grid && grid.querySelectorAll('.hs-media-fav-card').length === 0) {
				grid.hidden = true;
				if (empty) empty.hidden = false;
			}
			var message = labels.removed || 'Убрано из избранного';
			showNotice(message, false);
			speak(message);
		}).fail(function (data) {
			button.disabled = false;
			var message = (data && data.message) || labels.error || 'Не удалось изменить избранное. Повторите попытку.';
			showNotice(message, true);
			speak(message);
		});
	}

	root.addEventListener('click', function (event) {
		var copyBtn = event.target.closest('[data-hs-fav-copy]');
		if (copyBtn) {
			event.preventDefault();
			handleCopy(copyBtn);
			return;
		}
		var removeBtn = event.target.closest('[data-hs-fav-remove]');
		if (removeBtn) {
			event.preventDefault();
			handleRemove(removeBtn);
		}
	});
})(window.wp, window.hsMediaFavoritesPage);
