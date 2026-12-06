/* Issue or revoke a link without saving or changing the editor form. */
(() => {
	'use strict';
	const box = document.getElementById('hs-draft-preview');
	if (!box) return;
	const create = box.querySelector('[data-action="create"]');
	const revoke = box.querySelector('[data-action="revoke"]');
	const copy = box.querySelector('[data-action="copy"]');
	const result = box.querySelector('[data-preview-result]');
	const field = box.querySelector('#hs-draft-preview-url');
	const status = box.querySelector('[data-preview-status]');
	let active = !revoke.disabled;

	async function change(operation) {
		create.disabled = revoke.disabled = true;
		status.textContent = 'Подождите…';
		try {
			const body = new URLSearchParams({
				action: 'hs_draft_preview', post_id: box.dataset.post, nonce: box.dataset.nonce, operation,
			});
			const response = await fetch(box.dataset.url, { method: 'POST', credentials: 'same-origin', body });
			if (!response.ok) throw new Error('Preview request failed');
			const payload = await response.json();
			if (!payload.success) throw new Error('Preview request failed');
			active = operation === 'create';
			field.value = active ? payload.data.url : '';
			result.hidden = !active;
			status.textContent = active ? 'Ссылка действует 24 часа.' : 'Ссылка отозвана.';
		} catch {
			status.textContent = 'Не удалось изменить ссылку. Обновите редактор и повторите.';
		} finally {
			create.disabled = false;
			revoke.disabled = !active;
			create.focus();
		}
	}

	create.addEventListener('click', () => change('create'));
	revoke.addEventListener('click', () => change('revoke'));
	copy.addEventListener('click', async () => {
		try {
			await navigator.clipboard.writeText(field.value);
			status.textContent = 'Ссылка скопирована.';
		} catch {
			field.focus();
			field.select();
			status.textContent = 'Скопируйте выделенную ссылку.';
		}
	});
})();
