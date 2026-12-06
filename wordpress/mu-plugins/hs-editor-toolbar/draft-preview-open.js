/* Keep the bearer out of the request URL, referrers and access logs. */
(() => {
	'use strict';
	const status = document.getElementById('hs-draft-preview-open');
	if (!status) return;
	const secret = location.hash.slice(1);
	if (!/^[a-f0-9]{48}$/.test(secret)) {
		status.textContent = 'Ссылка на черновик недействительна. Попросите автора прислать новую.';
		return;
	}
	const form = document.createElement('form');
	form.method = 'post';
	form.action = location.pathname + location.search;
	const input = document.createElement('input');
	input.type = 'hidden';
	input.name = 'hs_draft_preview';
	input.value = secret;
	form.append(input);
	document.body.append(form);
	form.submit();
})();
