/*
 * /arena/legendary-groups/: class filter, card search and sorting over the server-rendered list,
 * plus the rendered card next to an included card on mouse hover or keyboard focus (a click or tap
 * opens it in the site lightbox). The choice is kept in the address hash, so a link shares it.
 */
(() => {
	'use strict';

	const root = document.getElementById('hs-arena-legendaries');
	const grid = root ? root.querySelector('[data-grid]') : null;
	if (!grid) {
		return;
	}

	const METRICS = { winrate: 0, pick: 1, offer: 2, score: 3 };
	const SORTS = Object.keys(METRICS);
	let marks = {};
	try {
		marks = JSON.parse(root.dataset.marks || '{}');
	} catch {
		marks = {};
	}

	const search = root.querySelector('input[data-query]');
	const sort = root.querySelector('[data-sort]');
	const count = root.querySelector('[data-count]');
	const empty = root.querySelector('[data-empty]');
	const classButtons = [...root.querySelectorAll('.hs-alg-class')];
	const orderButtons = [...root.querySelectorAll('[data-order]')];
	const classes = new Set(classButtons.map((button) => button.dataset.class).filter(Boolean));

	const groups = [...grid.children].map((element, index) => {
		let stats = {};
		try {
			stats = JSON.parse(element.dataset.stats || '{}');
		} catch {
			stats = {};
		}
		const cells = {};
		element.querySelectorAll('[data-metric]').forEach((cell) => {
			cells[cell.dataset.metric] = cell;
		});
		return { element, index, stats, cells, text: element.dataset.search || '' };
	});
	const total = groups.length;

	const state = { cls: '', query: '', sort: 'pick', order: 'desc' };

	const normalize = (text) => text.toLocaleLowerCase('ru').replace(/ё/g, 'е').replace(/\s+/g, ' ').trim();

	// Half up to one decimal like PHP round()/number_format() on the server: 50.15 is 50.149999… as a
	// float, so plain toFixed(1) would print 50,1 where the server printed 50,2. Stored figures have at
	// most two decimals, so the nudge never moves any other value.
	const tenths = (value) => Math.round(value * 10 + 1e-7) / 10;

	function figure(metric, value) {
		if (typeof value !== 'number' || !Number.isFinite(value)) {
			return '—';
		}
		if (metric === 'score') {
			return String(tenths(value)).replace('.', ',');
		}
		return `${tenths(value).toFixed(1).replace('.', ',')}%`;
	}

	function mark(cell, metric, value) {
		const bounds = marks[metric];
		const known = Array.isArray(bounds) && typeof value === 'number';
		cell.classList.toggle('is-good', known && value >= bounds[0]);
		cell.classList.toggle('is-weak', known && value < bounds[1]);
	}

	function plural(number, one, few, many) {
		const mod10 = number % 10;
		const mod100 = number % 100;
		if (mod100 >= 11 && mod100 <= 14) {
			return many;
		}
		if (mod10 === 1) {
			return one;
		}
		return mod10 >= 2 && mod10 <= 4 ? few : many;
	}

	function readHash() {
		const params = new URLSearchParams(location.hash.slice(1));
		const cls = params.get('class') || '';
		const sortKey = params.get('sort') || 'pick';
		state.cls = classes.has(cls) ? cls : '';
		state.sort = SORTS.includes(sortKey) ? sortKey : 'pick';
		state.order = params.get('order') === 'asc' ? 'asc' : 'desc';
		state.query = (params.get('q') || '').slice(0, 60);
	}

	function writeHash() {
		const params = new URLSearchParams();
		if (state.cls) {
			params.set('class', state.cls);
		}
		if (state.sort !== 'pick') {
			params.set('sort', state.sort);
		}
		if (state.order !== 'desc') {
			params.set('order', state.order);
		}
		if (state.query.trim()) {
			params.set('q', state.query.trim());
		}
		const hash = params.toString();
		const url = `${location.pathname}${location.search}${hash ? `#${hash}` : ''}`;
		if (url !== `${location.pathname}${location.search}${location.hash}`) {
			history.replaceState(history.state, '', url);
		}
	}

	function apply() {
		const query = normalize(state.query);
		const index = METRICS[state.sort];
		const direction = state.order === 'asc' ? 1 : -1;
		const shown = [];
		groups.forEach((group) => {
			const bucket = group.stats[state.cls || 'all'];
			const visible = Array.isArray(bucket) && (!query || group.text.includes(query));
			group.element.hidden = !visible;
			if (!visible) {
				return;
			}
			group.value = typeof bucket[index] === 'number' ? bucket[index] : null;
			Object.entries(METRICS).forEach(([metric, position]) => {
				const cell = group.cells[metric];
				if (cell) {
					cell.textContent = figure(metric, bucket[position]);
					mark(cell, metric, bucket[position]);
				}
			});
			shown.push(group);
		});
		shown.sort((a, b) => {
			if (a.value === b.value) {
				return a.index - b.index;
			}
			if (a.value === null || b.value === null) {
				return a.value === null ? 1 : -1;
			}
			return (a.value - b.value) * direction;
		});
		const order = document.createDocumentFragment();
		shown.forEach((group) => order.append(group.element));
		groups.forEach((group) => {
			if (group.element.hidden) {
				order.append(group.element);
			}
		});
		grid.append(order);

		classButtons.forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.class === state.cls)));
		orderButtons.forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.order === state.order)));
		if (sort) {
			sort.value = state.sort;
		}
		if (search && search.value !== state.query) {
			search.value = state.query;
		}
		if (count) {
			const filtered = shown.length !== total;
			const word = plural(shown.length, 'группа', 'группы', 'групп');
			count.textContent = filtered ? `Найдено: ${shown.length} ${word} из ${total}` : `Всего групп: ${total}`;
		}
		if (empty) {
			empty.hidden = shown.length > 0;
		}
		writeHash();
	}

	classButtons.forEach((button) => {
		button.addEventListener('click', () => {
			// The pressed class button lets go of the filter.
			state.cls = button.dataset.class && button.dataset.class !== state.cls ? button.dataset.class : '';
			apply();
		});
	});
	orderButtons.forEach((button) => {
		button.addEventListener('click', () => {
			state.order = button.dataset.order === 'asc' ? 'asc' : 'desc';
			apply();
		});
	});
	if (sort) {
		sort.addEventListener('change', () => {
			state.sort = SORTS.includes(sort.value) ? sort.value : 'pick';
			apply();
		});
	}
	if (search) {
		let timer = 0;
		search.addEventListener('input', () => {
			clearTimeout(timer);
			timer = setTimeout(() => {
				state.query = search.value.slice(0, 60);
				apply();
			}, 120);
		});
		search.addEventListener('keydown', (event) => {
			if (event.key === 'Enter') {
				event.preventDefault();
				clearTimeout(timer);
				state.query = search.value.slice(0, 60);
				apply();
			}
		});
	}
	window.addEventListener('hashchange', () => {
		// An anchor of the theme or of a group heading is not a filter: keep the current view.
		const hash = location.hash.slice(1);
		const params = new URLSearchParams(hash);
		if (hash && !['class', 'sort', 'order', 'q'].some((key) => params.has(key))) {
			return;
		}
		readHash();
		apply();
	});

	root.querySelectorAll('[data-controls]').forEach((controls) => {
		controls.hidden = false;
	});
	readHash();
	if (state.cls || state.query || state.sort !== 'pick' || state.order !== 'desc') {
		apply();
	}

	/* ---------- Card preview ---------- */

	const base = root.dataset.cardBase || '';
	if (!/^https:\/\/art\.hearthstonejson\.com\//.test(base)) {
		return;
	}
	const WIDTH = 200;
	const RATIO = 388 / 256;
	const GAP = 8;
	const preview = document.createElement('div');
	const image = document.createElement('img');
	preview.className = 'hs-alg-preview';
	preview.hidden = true;
	preview.setAttribute('aria-hidden', 'true');
	image.alt = '';
	image.width = 256;
	image.height = 388;
	image.decoding = 'async';
	preview.append(image);
	root.append(preview);

	let anchor = null;
	const cardOf = (target) => (target instanceof Element ? target.closest('#hs-arena-legendaries [data-card]') : null);

	function hide() {
		anchor = null;
		preview.hidden = true;
	}

	function place() {
		if (!anchor || !anchor.isConnected || anchor.closest('[hidden]')) {
			hide();
			return;
		}
		const rect = anchor.getBoundingClientRect();
		const viewportWidth = document.documentElement.clientWidth;
		const viewportHeight = window.innerHeight;
		const width = Math.min(WIDTH, viewportWidth - GAP * 2);
		const height = width * RATIO;
		let left = rect.right + GAP;
		if (left + width > viewportWidth - GAP) {
			left = rect.left - width - GAP;
		}
		if (left < GAP) {
			left = Math.max(GAP, Math.min(rect.left + rect.width / 2 - width / 2, viewportWidth - width - GAP));
		}
		const top = Math.max(GAP, Math.min(rect.top + rect.height / 2 - height / 2, viewportHeight - height - GAP));
		preview.style.width = `${width}px`;
		preview.style.left = `${Math.round(left)}px`;
		preview.style.top = `${Math.round(top)}px`;
	}

	function show(target) {
		const id = target.dataset.card || '';
		if (!/^[A-Za-z0-9_]{1,64}$/.test(id)) {
			return;
		}
		const source = `${base}${encodeURIComponent(id)}.png`;
		anchor = target;
		if (image.getAttribute('src') !== source) {
			preview.classList.remove('is-ready');
			image.src = source;
		}
		preview.hidden = false;
		place();
		if (image.complete && image.naturalWidth > 0) {
			preview.classList.add('is-ready');
		}
	}

	image.addEventListener('load', () => {
		preview.classList.add('is-ready');
		place();
	});
	image.addEventListener('error', hide);

	root.addEventListener('pointerover', (event) => {
		const target = cardOf(event.target);
		if (event.pointerType === 'mouse' && target && target !== anchor) {
			show(target);
		}
	});
	root.addEventListener('pointerout', (event) => {
		if (event.pointerType === 'mouse' && anchor && cardOf(event.target) === anchor && !anchor.contains(event.relatedTarget)) {
			hide();
		}
	});
	root.addEventListener('focusin', (event) => {
		const target = cardOf(event.target);
		if (target && target.matches(':focus-visible')) {
			show(target);
		}
	});
	root.addEventListener('focusout', (event) => {
		if (cardOf(event.target)) {
			hide();
		}
	});
	// The lightbox takes over on a click or tap.
	root.addEventListener('click', (event) => {
		if (cardOf(event.target)) {
			hide();
		}
	});
	document.addEventListener('keydown', (event) => {
		if (event.key === 'Escape') {
			hide();
		}
	});
	['scroll', 'resize'].forEach((type) => window.addEventListener(type, () => {
		if (anchor) {
			place();
		}
	}, { passive: true }));
})();
