/* Only search, archive and player details need a request beyond the cached page. */
(() => {
	let pending;
	const key = 'hs-leaderboards-name';
	function savedPlayer(form, button) {
		try {
			const name = localStorage.getItem(key);
			if (name && !form.elements.q.value && !form.elements.rank.value) form.elements.q.placeholder = name;
			if (!button) return;
			const player = button.dataset.remember;
			button.textContent = name === player ? 'Забыть ник' : 'Запомнить ник';
			button.onclick = () => {
				try {
					if (name === player) localStorage.removeItem(key);
					else localStorage.setItem(key, player);
					form.elements.q.placeholder = '';
					savedPlayer(form, button);
				} catch { button.hidden = true; }
			};
		} catch { if (button) button.hidden = true; }
	}
	async function attach(root) {
		pending?.abort();
		const form = root.querySelector('#hs-leaderboards form');
		if (!form) return;
		savedPlayer(form);
		form.elements.q.addEventListener('focus', event => {
			if (!event.target.value && event.target.placeholder) {
				event.target.value = event.target.placeholder;
				event.target.select();
			}
		});
		form.addEventListener('input', ({target}) => {
			if (target.name === 'rank') form.elements.q.value = '';
			if (target.name === 'q' || target.name === 'rank') form.elements.q.placeholder = '';
			if (target.name === 'q') form.elements.rank.value = '';
		});
		form.addEventListener('submit', event => {
			event.preventDefault();
			const link = document.createElement('a');
			link.href = form.action + '?' + new URLSearchParams(new FormData(form));
			link.dataset.hsSoft = '';
			form.append(link);
			link.click();
			link.remove();
		});
		const panel = root.querySelector('[data-ladder]');
		if (!panel) {
			reveal(root);
			return;
		}
		pending = new AbortController();
		const status = panel.firstElementChild;
		status.textContent = 'Загружаем данные…';
		try {
			const response = await fetch(panel.dataset.ladder, { signal: pending.signal });
			const result = await response.json();
			if (!response.ok || !result.success || typeof result.data !== 'string') throw new Error();
			if (!panel.isConnected) return;
			const fragment = new DOMParser().parseFromString(result.data, 'text/html');
			panel.lastElementChild.replaceChildren(...fragment.body.childNodes);
			status.textContent = '';
			savedPlayer(form, panel.querySelector('[data-remember]'));
			reveal(panel);
		} catch (error) {
			if (error.name === 'AbortError') return;
			status.textContent = 'Не удалось загрузить данные. ';
			const retry = document.createElement('a');
			retry.href = location.href;
			retry.textContent = 'Повторить';
			status.append(retry);
		}
	}
	function reveal(root) {
		const target = root.querySelector('#hs-leaderboards section, #hs-leaderboards tr[aria-current]');
		if (target) target.scrollIntoView({ block: 'center' });
	}
	attach(document);
	document.addEventListener('hs:swap', event => {
		if (event.detail.key === 'leaderboards') attach(event.detail.element);
	});
})();
