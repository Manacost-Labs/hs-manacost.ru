(function () {
	'use strict';

	if (window.hsOldGuideCopyReady) {
		return;
	}
	window.hsOldGuideCopyReady = true;

	function legacyCopy(value) {
		var area = document.createElement('textarea');
		area.value = value;
		area.setAttribute('readonly', '');
		area.style.position = 'fixed';
		area.style.left = '-9999px';
		area.style.opacity = '0';
		document.body.appendChild(area);
		area.select();
		var ok = false;
		try {
			ok = document.execCommand('copy');
		} catch (e) {
			ok = false;
		}
		area.remove();
		return ok ? Promise.resolve() : Promise.reject(new Error('copy failed'));
	}

	function writeClipboard(value) {
		if (navigator.clipboard && window.isSecureContext && navigator.clipboard.writeText) {
			return navigator.clipboard.writeText(value).catch(function () {
				return legacyCopy(value);
			});
		}
		return legacyCopy(value);
	}

	function showFeedback(button, ok) {
		var toast = button.querySelector('.hsog-copy-toast');
		if (button._hsogTimer) {
			window.clearTimeout(button._hsogTimer);
		}
		button.classList.remove('is-copied', 'is-error');
		if (toast) {
			toast.textContent = ok ? 'Код скопирован!' : 'Не удалось скопировать';
		}
		button.classList.add(ok ? 'is-copied' : 'is-error');
		button._hsogTimer = window.setTimeout(function () {
			button.classList.remove('is-copied', 'is-error');
			if (toast) {
				toast.textContent = '';
			}
		}, 2000);
	}

	document.addEventListener('click', function (event) {
		var target = event.target;
		if (!target || !target.closest) {
			return;
		}
		var button = target.closest('.hsog-copy-btn[data-hsog-code]');
		if (!button) {
			return;
		}
		var code = button.getAttribute('data-hsog-code') || '';
		if (!code) {
			return;
		}
		event.preventDefault();
		writeClipboard(code).then(
			function () {
				showFeedback(button, true);
			},
			function () {
				showFeedback(button, false);
			}
		);
	});
})();
