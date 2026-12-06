(() => {
	'use strict';

	const button = document.getElementById('hs-author-source-copy');
	const source = document.getElementById('hs-author-source-text');
	const status = document.getElementById('hs-author-source-status');
	if (!button || !source || !status) {
		return;
	}

	button.hidden = false;
	button.addEventListener('click', async () => {
		status.textContent = '';
		try {
			await navigator.clipboard.writeText(source.value);
			status.textContent = status.dataset.copied;
		} catch {
			source.focus();
			source.select();
			status.textContent = status.dataset.fallback;
		}
	});
})();
