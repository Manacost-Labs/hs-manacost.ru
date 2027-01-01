/* Only search, archive and player details need a request beyond the cached page. */
(() => {
	let pending;
	const key = 'hs-leaderboards-name';
	function savedPlayer(form, button) {
		const input = form.elements.q;
		if (!('defaultPlaceholder' in input.dataset)) input.dataset.defaultPlaceholder = input.placeholder || '';
		try {
			const name = localStorage.getItem(key);
			if (name && !input.value && !form.elements.rank?.value) {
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
	/* The nearest point answers the pointer; a tap works the same way. */
	function charts(panel) {
		panel.querySelectorAll('.lb-plot__box').forEach(box => {
			const points = [...box.querySelectorAll('i')];
			const tip = box.querySelector('.lb-plot__tip');
			let shown;
			const show = event => {
				const at = box.getBoundingClientRect();
				const x = (event.clientX - at.left) / at.width * 100;
				const near = points.reduce((best, point) => Math.abs(parseFloat(point.style.left) - x) < Math.abs(parseFloat(best.style.left) - x) ? point : best);
				if (near === shown) return;
				shown?.classList.remove('is-on');
				shown = near;
				near.classList.add('is-on');
				const left = parseFloat(near.style.left);
				tip.textContent = near.dataset.tip;
				tip.style.left = near.style.left;
				tip.style.top = near.style.top;
				tip.dataset.side = left < 20 ? 'start' : left > 80 ? 'end' : '';
				tip.classList.toggle('is-below', parseFloat(near.style.top) < 25);
				tip.hidden = false;
			};
			box.addEventListener('pointermove', show);
			box.addEventListener('pointerdown', show);
			box.addEventListener('pointerleave', event => {
				if (event.pointerType !== 'mouse') return;
				shown?.classList.remove('is-on');
				shown = null;
				tip.hidden = true;
			});
		});
		const seasons = panel.querySelectorAll('[data-lb-season]');
		seasons.forEach(button => button.addEventListener('click', () => {
			seasons.forEach(item => item.setAttribute('aria-pressed', String(item === button)));
			panel.querySelectorAll('[data-lb-panel]').forEach(item => {
				item.hidden = item.dataset.lbPanel !== button.dataset.lbSeason;
			});
		}));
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
			// The main numbers of a player stand in the masthead.
			const facts = fragment.querySelector('dl[data-lb-facts]');
			if (facts) document.querySelector('div[data-lb-facts]')?.replaceChildren(facts);
			panel.lastElementChild.replaceChildren(...fragment.body.childNodes);
			status.textContent = '';
			charts(panel);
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
		savedPlayer(form, root.querySelector('[data-remember]'));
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
			if (target.name === 'q' && form.elements.rank) form.elements.rank.value = '';
		});
		const panel = root.querySelector('[data-ladder]');
		if (!panel) {
			reveal(root);
			return;
		}
		loadPanel(form, panel);
	}
	function reveal(root) {
		const target = root.querySelector('#hs-leaderboards li[aria-current]');
		if (!target || target.closest('.lb-near')) return;
		const rect = target.getBoundingClientRect();
		if (rect.top < 0 || rect.bottom > window.innerHeight) {
			target.scrollIntoView({ block: 'nearest' });
		}
	}
	attach(document);
	/* «Вся таблица» stands below the first rows: the full table is read from its start. Soft navigation takes the click first. */
	document.addEventListener('click', event => {
		if (!event.defaultPrevented || !event.target.closest('#hs-leaderboards .lb-more')) return;
		const calm = matchMedia('(prefers-reduced-motion: reduce)').matches;
		document.getElementById('hs-leaderboards').scrollIntoView({ behavior: calm ? 'auto' : 'smooth' });
	});
	document.addEventListener('hs:swap', event => {
		if (event.detail.key === 'leaderboards') attach(event.detail.element);
	});
})();
