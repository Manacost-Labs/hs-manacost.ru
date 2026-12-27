(() => {
	'use strict';

	let timer;
	let cleanup;

	const compact = (value) => String(value || '').toLowerCase().trim().replace(/[\s_.-]+/g, '');

	function scoreItem(item, needle, shortNeedle) {
		const fields = [item.n || '', item.s || '', item.l || ''];
		let best = 99;
		for (const raw of fields) {
			if (!raw) continue;
			const lower = raw.toLowerCase();
			const short = compact(raw);
			if (lower === needle || (shortNeedle && short === shortNeedle)) return 0;
			if (lower.startsWith(needle) || (shortNeedle && short.startsWith(shortNeedle))) best = Math.min(best, 1);
			else if (lower.includes(needle) || (shortNeedle && short.includes(shortNeedle))) best = Math.min(best, 2);
		}
		return best === 99 ? -1 : best;
	}

	function readIndex(root) {
		const node = root.querySelector('#hs-streamers-dir-index');
		if (!node) return [];
		try {
			const parsed = JSON.parse(node.textContent || '[]');
			return Array.isArray(parsed) ? parsed : [];
		} catch {
			return [];
		}
	}

	function buildOption(item, base, id) {
		const li = document.createElement('li');
		li.setAttribute('role', 'option');
		li.id = id;
		const link = document.createElement('a');
		link.className = 'hs-stream-search__hit';
		link.href = base + encodeURIComponent(item.s) + '/';
		const title = document.createElement('span');
		title.className = 'hs-stream-search__name';
		title.textContent = item.n;
		link.append(title);
		const meta = [];
		if (item.v) meta.push('В эфире');
		if (item.l && item.l !== item.s) meta.push('@' + item.l);
		if (item.r) meta.push('Легенда #' + item.r);
		if (item.t) meta.push(item.t + ' кол.');
		if (item.d) meta.push(item.d);
		if (meta.length) {
			const sub = document.createElement('span');
			sub.className = 'hs-stream-search__meta';
			sub.textContent = meta.join(' · ');
			link.append(sub);
		}
		li.append(link);
		return li;
	}

	function initSearch(root, signal) {
		const form = root.querySelector('.hs-stream-search');
		const input = form?.querySelector('input[name="q"]');
		const panel = form?.querySelector('.hs-stream-search__panel');
		const status = panel?.querySelector('.hs-stream-search__status');
		const list = panel?.querySelector('.hs-stream-search__list');
		const items = readIndex(root);
		if (!form || !input || !panel || !status || !list || !items.length) return;

		const base = (root.dataset.base || '/streamers/').replace(/\/?$/, '/');
		let activeIndex = -1;

		const setActive = (index) => {
			const options = [...list.querySelectorAll('li[role="option"]')];
			activeIndex = options.length ? Math.max(-1, Math.min(index, options.length - 1)) : -1;
			options.forEach((opt, i) => {
				const selected = i === activeIndex;
				opt.setAttribute('aria-selected', selected ? 'true' : 'false');
				opt.classList.toggle('is-active', selected);
			});
			if (activeIndex >= 0 && options[activeIndex]) {
				input.setAttribute('aria-activedescendant', options[activeIndex].id);
			} else {
				input.removeAttribute('aria-activedescendant');
			}
		};

		const close = () => {
			panel.hidden = true;
			input.setAttribute('aria-expanded', 'false');
			setActive(-1);
		};

		const render = () => {
			const raw = input.value.trim();
			if (!raw) {
				list.replaceChildren();
				status.textContent = '';
				close();
				return;
			}
			const needle = raw.toLowerCase();
			const shortNeedle = compact(raw);
			const matches = [];
			for (const item of items) {
				const rank = scoreItem(item, needle, shortNeedle);
				if (rank >= 0) matches.push({ item, rank });
			}
			matches.sort((a, b) =>
				a.rank - b.rank ||
				(b.item.v || 0) - (a.item.v || 0) ||
				(b.item.t || 0) - (a.item.t || 0) ||
				String(a.item.n || '').localeCompare(String(b.item.n || ''))
			);
			const shown = matches.slice(0, 8);
			list.replaceChildren(...shown.map((entry, idx) => buildOption(entry.item, base, 'hs-stream-hit-' + idx)));
			status.textContent = matches.length
				? 'В каталоге найдено: ' + matches.length + (matches.length > shown.length ? ' (показаны первые ' + shown.length + ')' : '')
				: 'Стример «' + raw + '» не найден в каталоге за 30 дней.';
			panel.hidden = false;
			input.setAttribute('aria-expanded', 'true');
			setActive(-1);
		};

		input.addEventListener('input', render, { signal });
		input.addEventListener('focus', () => {
			if (input.value.trim()) render();
		}, { signal });
		input.addEventListener('keydown', (event) => {
			if (panel.hidden) return;
			const options = list.querySelectorAll('li[role="option"]');
			if (event.key === 'ArrowDown' && options.length) {
				event.preventDefault();
				setActive(activeIndex + 1 >= options.length ? 0 : activeIndex + 1);
			} else if (event.key === 'ArrowUp' && options.length) {
				event.preventDefault();
				setActive(activeIndex <= 0 ? options.length - 1 : activeIndex - 1);
			} else if (event.key === 'Escape') {
				close();
			} else if (event.key === 'Enter' && activeIndex >= 0 && options[activeIndex]) {
				const link = options[activeIndex].querySelector('a[href]');
				if (link) {
					event.preventDefault();
					location.assign(link.href);
				}
			}
		}, { signal });
		document.addEventListener('click', (event) => {
			if (!form.contains(event.target)) close();
		}, { signal });
	}

	function start() {
		const root = document.getElementById('hs-streamers');
		if (!root) return;
		// The page may be cached for hours: count the days again (Moscow time, as on the server).
		const day = ms => Math.floor((ms + 108e5) / 864e5);
		for (const el of root.querySelectorAll('time[datetime]')) {
			const days = day(Date.now()) - day(Date.parse(el.dateTime));
			el.textContent = ['сегодня', 'вчера'][Math.max(0, days)] || (days < 31 ? days + ' дн. назад' : el.title);
		}
		clearTimeout(timer);
		cleanup?.abort();
		cleanup = new AbortController();
		const expire = () => root.querySelectorAll('[data-stream-live]').forEach((el) => { el.hidden = true; });
		const remaining = Number(root.dataset.expires) * 1000 - Date.now();
		if (remaining > 0) timer = setTimeout(expire, remaining);
		else expire();
		initSearch(root, cleanup.signal);
	}

	document.addEventListener('hs:swap', start);
	start();
})();
