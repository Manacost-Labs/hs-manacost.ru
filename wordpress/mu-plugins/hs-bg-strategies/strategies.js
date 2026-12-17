(() => {
	'use strict';
	const app = document.getElementById('hs-bg-strategies');
	if (!app) return;
	const one = selector => app.querySelector(selector);
	const all = selector => Array.from(app.querySelectorAll(selector));
	const press = (button, active) => button.setAttribute('aria-pressed', String(active));
	const url = new URL(location.href);
	const sources = all('.switch button[data-src]');
	const view = one('#view');
	let source = sources.find(b => b.dataset.src === url.searchParams.get('source'))?.dataset.src || sources[0].dataset.src;
	const saved = new Set();

	// The HTML is cached for all visitors. Reuse the games feed's read-only author check.
	async function editorTools() {
		if (!document.body.classList.contains('logged-in')) return;
		const response = await fetch('/wp-admin/admin-ajax.php', {
			method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ action: 'hs_bg_games_editor' }),
		});
		if (!response.ok || (await response.json()).editor !== true) return;
		const status = one('[data-copy-status]');
		let reset;
		for (const button of all('.copyCode')) {
			button.hidden = false;
			button.onclick = async () => {
				const id = (view || button.closest('.item')).dataset.key;
				const code = '[hs_bg_strategy id="' + id + '" source="' + source + '"]';
				clearTimeout(reset);
				status.textContent = '';
				try {
					await navigator.clipboard.writeText(code);
					status.textContent = 'Скопировано в буфер обмена';
					reset = setTimeout(() => { status.textContent = ''; }, 2200);
				} catch {
					window.prompt('Скопируйте шорткод для статьи', code);
				}
			};
		}
	}
	editorTools().catch(() => { /* Keep the actions hidden if the role check fails. */ });

	function loadFavorites() {
		try {
			const keys = JSON.parse(localStorage.getItem('mcBgSaved') || '[]');
			if (!Array.isArray(keys)) return;
			saved.clear();
			keys.forEach(key => saved.add(key));
		} catch { /* Storage is optional. */ }
	}

	function updateFavorites() {
		for (const button of all('.save')) {
			const active = saved.has(button.closest('[data-key]').dataset.key);
			press(button, active);
			button.querySelector('span').textContent = active ? 'В избранном' : 'В избранное';
		}
	}

	const tip = one('#tip');
	const zoom = one('#zoom');
	let pinned;
	function hide() {
		tip.hidden = true;
		pinned = null;
	}

	function picture(img, button, zoomed) {
		const { hq, full } = button.dataset;
		img.decoding = 'async';
		img.onerror = hq ? () => { img.onerror = null; img.src = full; } : null;
		img.src = hq ? (zoomed ? hq.replace('_256.webp', '_512.webp') : hq) : full;
	}

	function show(button) {
		const box = button.getBoundingClientRect();
		const name = button.getAttribute('aria-label');
		tip.classList.toggle('hasCard', Boolean(button.dataset.full));
		if (button.dataset.full) {
			const img = new Image(256, 388);
			picture(img, button, false);
			img.alt = name;
			tip.replaceChildren(img);
		} else {
			const title = document.createElement('b');
			title.textContent = name;
			tip.replaceChildren(title, button.dataset.text);
		}
		tip.hidden = false;
		const width = tip.offsetWidth;
		const height = tip.offsetHeight;
		const x = box.left + (box.width - width) / 2;
		const y = box.top > height + 8 ? box.top - height - 4 : box.bottom + 4;
		tip.style.left = Math.max(5, Math.min(innerWidth - width - 5, x)) + 'px';
		tip.style.top = Math.max(5, Math.min(innerHeight - height - 5, y)) + 'px';
	}

	for (const button of all('.unit')) {
		button.onpointerenter = event => {
			if (event.pointerType === 'mouse' && !pinned) show(button);
		};
		button.onpointerleave = () => { if (!pinned) hide(); };
		button.onfocus = () => { if (button.matches(':focus-visible')) show(button); };
		button.onblur = hide;
		button.onclick = () => {
			if (button.classList.contains('cardBtn')) {
				hide();
				const img = zoom.querySelector('img');
				picture(img, button, true);
				img.alt = button.getAttribute('aria-label');
				zoom.showModal();
			} else if (pinned === button) {
				hide();
			} else {
				show(button);
				pinned = button;
			}
		};
	}
	for (const dialog of all('dialog')) {
		dialog.onclick = event => {
			if (event.target === dialog || event.target.closest('button')) dialog.close();
		};
		dialog.onclose = hide;
	}
	window.addEventListener('resize', hide);
	window.addEventListener('scroll', hide, { passive: true });
	document.addEventListener('keydown', event => { if (event.key === 'Escape') hide(); });
	document.addEventListener('click', event => { if (!event.target.closest('#hs-bg-catalog .unit')) hide(); });

	function listing() {
		const query = one('#query');
		const groups = all('.tierGroup');
		const tiers = all('#tiers button');
		const types = all('[data-option^="type-"]');
		const choices = all('#options fieldset button');
		const stats = all('[data-stats]').map(el => [el, JSON.parse(el.dataset.stats)]);
		const defaults = { diff: '', period: 'patch', mmr: '100' };
		const filters = { ...defaults };
		const selected = new Set();
		let favorites = false;
		let tier = url.searchParams.get('tier') || 'all';
		const norm = value => value.toLowerCase().replaceAll('apm', 'апм').replaceAll('ё', 'е').replace(/[^а-яa-z0-9|]/g, '');
		const items = all('.item').map(el => ({ el, group: el.closest('.tierGroup'), text: norm(el.dataset.search) }));
		const menus = [one('#tribeBtn'), one('#more')];
		// Restore the current tab's filters after visiting a strategy. Only use
		// choices offered by this snapshot, including after a patch change.
		const stateKey = 'mcBgStrategyListing';
		let position = 0;
		try {
			const state = JSON.parse(sessionStorage.getItem(stateKey));
			if (state?.source === source && Array.isArray(state.types)) {
				for (const type of state.types) selected.add(type);
				for (const key of Object.keys(defaults)) {
					if (choices.some(b => b.dataset.option === key + '-' + state[key])) filters[key] = state[key];
				}
				query.value = typeof state.query === 'string' ? state.query : '';
				favorites = state.favorites === true;
				if (!url.searchParams.has('tier')) tier = state.tier;
				if (Number.isFinite(state.y)) position = state.y;
			}
			sessionStorage.removeItem(stateKey);
		} catch { /* Continue without restoring the previous visit. */ }
		one('#list').addEventListener('click', event => {
			if (!event.target.closest('.intro') || event.metaKey || event.ctrlKey || event.shiftKey) return;
			try {
				sessionStorage.setItem(stateKey, JSON.stringify({
					source, tier, ...filters, types: [...selected], favorites, query: query.value, y: window.scrollY,
				}));
			} catch { /* Back navigation still works without storage. */ }
		});
		if (position > 0) requestAnimationFrame(() => window.scrollTo(0, position));

		function toggleMenu(active, focus = false) {
			for (const button of menus) {
				const panel = one('#' + button.getAttribute('aria-controls'));
				if (focus && !panel.hidden) button.focus({ preventScroll: true });
				panel.hidden = button !== active;
				button.setAttribute('aria-expanded', String(!panel.hidden));
				if (!panel.hidden) panel.querySelector('button').focus({ preventScroll: true });
			}
		}
		for (const button of menus) {
			button.onclick = () => toggleMenu(button.getAttribute('aria-expanded') === 'true' ? null : button);
		}
		document.addEventListener('click', event => {
			if (!event.target.closest('#options, #types, #more, #tribeBtn')) toggleMenu();
		});
		document.addEventListener('keydown', event => {
			if (event.key === 'Escape') toggleMenu(null, true);
		});

		function draw() {
			const q = norm(query.value);
			const stamp = source === 'hs' ? 'hs' : filters.period;
			for (const el of all('[data-stamp]')) el.hidden = el.dataset.stamp !== String(stamp);
			const available = items.filter(item => item.group.dataset.provider === source);
			const tribes = new Set(available.map(item => item.el.dataset.type));
			for (const type of selected) if (!tribes.has(type)) selected.delete(type);
			const counts = { all: 0 };
			let total = 0;
			for (const group of groups) {
				if (group.dataset.provider === source) counts[group.dataset.rank] = 0;
			}
			if (typeof tier !== 'string' || !Object.hasOwn(counts, tier)) tier = 'all';
			for (const { el, text, group } of available) {
				const { type, key, diff } = el.dataset;
				const rank = group.dataset.rank;
				const matches = (!q || text.includes(q)) && (!filters.diff || filters.diff === diff)
					&& (!selected.size || selected.has(type)) && (!favorites || saved.has(key));
				if (matches) { counts[rank]++; counts.all++; }
				el.hidden = !matches || (tier !== 'all' && tier !== rank);
				if (!el.hidden) total++;
			}
			for (const group of groups) {
				group.hidden = group.dataset.provider !== source || !group.querySelector('.item:not([hidden])');
			}
			for (const b of tiers) {
				const value = b.dataset.option.slice(5);
				b.hidden = !Object.hasOwn(counts, value);
				b.querySelector('small').textContent = counts[value] || 0;
				b.setAttribute('aria-label', b.title + ', стратегий ' + (counts[value] || 0));
				press(b, tier === value);
			}
			if (source === 'fs') {
				for (const [el, data] of stats) {
					const [place, games] = data[filters.period]?.[filters.mmr] || [];
					el.querySelector('strong span').textContent = place?.toFixed(2).replace('.', ',') ?? '—';
					el.querySelector(':scope > span span').textContent = games?.toLocaleString('ru-RU') ?? '—';
				}
			}
			const chips = one('#chips');
			chips.replaceChildren();
			function chip(option, label) {
				const button = document.createElement('button');
				button.dataset.option = option;
				button.textContent = label + ' ×';
				chips.append(button);
			}
			for (const b of types) {
				const type = b.dataset.option.slice(5);
				b.hidden = !tribes.has(type);
				press(b, selected.has(type));
				if (selected.has(type)) chip(b.dataset.option, b.textContent);
			}
			for (const b of choices) {
				const [key, value] = b.dataset.option.split('-');
				press(b, filters[key] === value);
				if (!b.closest('fieldset').hidden && filters[key] === value && defaults[key] !== value) {
					chip(key + '-' + defaults[key], b.textContent + (key === 'diff' ? ' сложность' : ''));
				}
			}
			press(one('#stars'), favorites);
			if (favorites) chip('stars', 'Избранное');
			one('#tribeBtn').classList.toggle('used', selected.size > 0);
			one('#more').classList.toggle('used', !!filters.diff || (source === 'fs' && (filters.period !== 'patch' || filters.mmr !== '100')));
			const count = 'Найдено · ' + total;
			one('[data-count]').textContent = count;
			if (chips.childElementCount || q) {
				const reset = document.createElement('button');
				reset.dataset.option = 'reset';
				reset.textContent = 'Сбросить';
				chips.append(count, reset);
			}
			one('.empty').hidden = total > 0;
			one('.empty span').textContent = favorites ? 'В избранном нет подходящих стратегий' : 'Стратегии не найдены';
			tier === 'all' ? url.searchParams.delete('tier') : url.searchParams.set('tier', tier);
			syncUrl();
		}

		one('#browse').addEventListener('click', event => {
			const b = event.target.closest('button');
			if (!b) return;
			if (b.hasAttribute('data-done')) return toggleMenu(null, true);
			if (!b.dataset.option) return;
			const [key, value] = b.dataset.option.split('-');
			if (key === 'tier') tier = tier === value ? 'all' : value;
			if (key === 'type') selected.has(value) ? selected.delete(value) : selected.add(value);
			if (key === 'types' || key === 'reset') selected.clear();
			if (key === 'clear' || key === 'reset') Object.assign(filters, defaults);
			if (key === 'stars' || key === 'reset') favorites = false;
			if (key === 'reset') { tier = 'all'; query.value = ''; }
			if (Object.hasOwn(filters, key)) filters[key] = key === 'diff' && filters[key] === value ? '' : value;
			draw();
			if (!b.isConnected || key === 'reset') query.focus({ preventScroll: true });
		});
		one('#tiers').onkeydown = event => {
			const keys = tiers.filter(b => !b.hidden);
			const idx = keys.indexOf(event.target);
			const to = { Home: 0, End: keys.length - 1, ArrowLeft: (idx + keys.length - 1) % keys.length, ArrowRight: (idx + 1) % keys.length };
			if (!Object.hasOwn(to, event.key)) return;
			event.preventDefault();
			const button = keys[to[event.key]];
			button.focus();
			if (button.getAttribute('aria-pressed') !== 'true') button.click();
		};
		query.oninput = draw;
		one('#stars').onclick = () => { favorites = !favorites; draw(); };
		return draw;
	}

	function syncUrl() {
		source === 'fs' ? url.searchParams.set('source', 'fs') : url.searchParams.delete('source');
		url.hash = location.hash;
		if (url.href !== location.href) history.replaceState(history.state, '', url.href);
	}

	const draw = view ? null : listing();
	function selectSource(key) {
		source = key;
		for (const b of sources) press(b, b.dataset.src === source);
		for (const el of all('[data-provider]')) el.hidden = el.dataset.provider !== source;
		if (view) {
			const extras = !!one('#extra [data-provider]:not([hidden]) .cardBtn');
			one('#extra').hidden = !extras;
			one('.extraLink').hidden = !extras;
			const home = one('[data-home]');
			home.search = source === 'fs' ? '?source=fs' : '';
			syncUrl();
		} else draw();
	}
	for (const button of sources) button.onclick = () => selectSource(button.dataset.src);
	for (const button of all('.save')) {
		button.onclick = () => {
			const key = button.closest('[data-key]').dataset.key;
			saved.has(key) ? saved.delete(key) : saved.add(key);
			try { localStorage.setItem('mcBgSaved', JSON.stringify([...saved])); } catch { /* Session only. */ }
			updateFavorites();
			draw?.();
			if (button.closest('[hidden]')) one('#stars').focus();
		};
	}
	loadFavorites();
	updateFavorites();
	selectSource(source);
	window.addEventListener('pageshow', event => {
		if (event.persisted) {
			loadFavorites();
			updateFavorites();
			draw?.();
		}
	});
	if (!view) return;

	const boards = all('.board');
	const picks = all('[data-pick]');
	let index = 0;
	let showAll = false;
	function selectBoard(position, multiple = false) {
		hide();
		index = (position + boards.length) % boards.length;
		showAll = multiple;
		boards.forEach((board, i) => { board.hidden = !multiple && i !== index; });
		picks.forEach((b, i) => press(b, i === index && !multiple));
		one('#pos').textContent = multiple ? 'Все · ' + boards.length : (index + 1) + ' / ' + boards.length;
		press(one('#showall'), multiple);
		one('#showall span').textContent = multiple ? 'Один стол' : 'Все столы';
		const list = one('.boardChoices');
		const active = picks[index];
		list.scrollLeft += active.getBoundingClientRect().left - list.getBoundingClientRect().left - (list.clientWidth - active.offsetWidth) / 2;
	}
	if (boards.length > 1) {
		one('#prior').onclick = () => selectBoard(index - 1);
		one('#after').onclick = () => selectBoard(index + 1);
		one('#showall').onclick = () => selectBoard(index, !showAll);
		picks.forEach((b, i) => { b.onclick = () => selectBoard(i); });
		const gallery = one('#gallery');
		let start;
		gallery.ontouchstart = event => { start = event.touches.length === 1 ? event.touches[0] : null; };
		gallery.ontouchend = event => {
			if (showAll || !start) return;
			const dx = event.changedTouches[0].clientX - start.clientX;
			const dy = event.changedTouches[0].clientY - start.clientY;
			if (Math.abs(dx) > 55 && Math.abs(dx) > Math.abs(dy) * 1.5) selectBoard(index + (dx < 0 ? 1 : -1));
		};
		selectBoard(0);
	}
	function highlight() {
		for (const a of all('.pageTabs a')) a.classList.toggle('current', a.hash === (location.hash || '#overview'));
	}
	window.addEventListener('hashchange', highlight);
	highlight();

	// Paint the same local art and frame layers as the board, retaining transparency.
	async function download(button) {
		const board = button.closest('.board');
		const canvas = document.createElement('canvas');
		canvas.width = 1920;
		canvas.height = 370;
		const ctx = canvas.getContext('2d');
		async function paint(src, x, y, w, h) {
			if (!src) return;
			const image = new Image();
			image.src = src;
			await image.decode();
			ctx.drawImage(image, x, y, w, h);
		}
		const background = (el, layer) => getComputedStyle(el, layer).backgroundImage.match(/^url\("(.+)"\)$/)?.[1];
		try {
			button.disabled = true;
			await document.fonts.load('51px hs-bgs-digits', '123');
			for (const [i, piece] of board.querySelectorAll('.piece').entries()) {
				const x = 6 + 260 * i;
				const rim = piece.querySelector('.rim');
				await paint(background(piece, '::before'), x, 10, 300, 350);
				ctx.save();
				ctx.beginPath();
				ctx.ellipse(x + 151.5, 173, 85.5, 114, 0, 0, Math.PI * 2);
				ctx.clip();
				const face = piece.querySelector('.face');
				await paint(face.dataset.lazySrc || face.dataset.src || face.src, x + 22, 44, 259, 259);
				ctx.restore();
				for (const layer of [null, '::before', '::after']) await paint(background(rim, layer), x, 10, 300, 350);
				ctx.lineJoin = 'round';
				ctx.textAlign = 'center';
				ctx.textBaseline = 'middle';
				ctx.fillStyle = '#56f44b';
				ctx.strokeStyle = '#12100d';
				ctx.lineWidth = 11;
				piece.querySelectorAll('.stat').forEach((stat, j) => {
					ctx.font = (stat.textContent.length > 3 ? '43' : '51') + 'px hs-bgs-digits, Georgia, serif';
					const left = x + (j ? 221 : 79);
					ctx.strokeText(stat.textContent, left, 259);
					ctx.fillText(stat.textContent, left, 259);
				});
			}
			const link = document.createElement('a');
			link.download = view.dataset.key + '-' + board.dataset.code + '.png';
			link.href = canvas.toDataURL();
			link.click();
		} catch {
			button.textContent = 'Ошибка PNG';
		} finally {
			button.disabled = false;
		}
	}
	for (const button of all('.download')) button.onclick = () => download(button);
})();
