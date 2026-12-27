/* Only search, archive and player details need a request beyond the cached page. */
(() => {
	let pending;
	const key = 'hs-leaderboards-name';
	function savedPlayer(form, button) {
		const input = form.elements.q;
		if (!('defaultPlaceholder' in input.dataset)) input.dataset.defaultPlaceholder = input.placeholder || '';
		try {
			const name = localStorage.getItem(key);
			if (name && !input.value && !form.elements.rank.value) {
				input.placeholder = name;
				input.dataset.remembered = name;
			} else {
				delete input.dataset.remembered;
				input.placeholder = input.dataset.defaultPlaceholder;
			}
			if (!button) return;
			const player = button.dataset.remember;
			button.textContent = name === player ? 'Забыть ник' : 'Запомнить ник';
			button.onclick = () => {
				try {
					if (name === player) localStorage.removeItem(key);
					else localStorage.setItem(key, player);
					delete input.dataset.remembered;
					input.placeholder = input.dataset.defaultPlaceholder;
					savedPlayer(form, button);
				} catch { button.hidden = true; }
			};
		} catch { if (button) button.hidden = true; }
	}
	function buildUrl(form) {
		const data = new FormData(form);
		const params = new URLSearchParams();
		const mode = String(data.get('mode') || '').trim();
		const region = String(data.get('region') || '').trim();
		const season = String(data.get('season') || '').trim();
		const q = String(data.get('q') || '').trim();
		const rank = q ? '' : String(data.get('rank') || '').trim();
		if (mode && mode !== 'standard') params.set('mode', mode);
		if (region && region !== 'EU') params.set('region', region);
		if (season && season !== (form.dataset.latestSeason || '')) params.set('season', season);
		if (q) params.set('q', q);
		if (rank) params.set('rank', rank);
		const query = params.toString();
		return form.action + (query ? '?' + query : '');
	}
	async function loadPanel(form, panel) {
		pending?.abort();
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
			retry.addEventListener('click', event => {
				event.preventDefault();
				loadPanel(form, panel);
			});
			status.append(retry);
		}
	}
	function attach(root) {
		pending?.abort();
		const form = root.querySelector('#hs-leaderboards form');
		if (!form) return;
		savedPlayer(form);
		form.elements.q.addEventListener('focus', event => {
			if (!event.target.value && event.target.dataset.remembered) {
				event.target.value = event.target.dataset.remembered;
				event.target.select();
			}
		});
		form.addEventListener('input', ({target}) => {
			if (target.name === 'rank') form.elements.q.value = '';
			if (target.name === 'q' || target.name === 'rank') {
				delete form.elements.q.dataset.remembered;
				form.elements.q.placeholder = form.elements.q.dataset.defaultPlaceholder || '';
			}
			if (target.name === 'q') form.elements.rank.value = '';
		});
		form.addEventListener('submit', event => {
			event.preventDefault();
			const link = document.createElement('a');
			link.href = buildUrl(form);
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
		loadPanel(form, panel);
	}
	function reveal(root) {
		const target = root.querySelector('#hs-leaderboards section, #hs-leaderboards tr[aria-current]');
		if (!target) return;
		const rect = target.getBoundingClientRect();
		if (rect.top < 0 || rect.bottom > window.innerHeight) {
			target.scrollIntoView({ block: 'nearest' });
		}
	}
	attach(document);
	document.addEventListener('hs:swap', event => {
		if (event.detail.key === 'leaderboards') attach(event.detail.element);
	});
})();
