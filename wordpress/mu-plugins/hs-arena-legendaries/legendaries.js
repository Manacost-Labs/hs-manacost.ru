/*
 * /arena/legendary-groups/: class filter, card search and sorting over the server-rendered list,
 * shown in portions: the page prints one, the groups of the others wait in its templates, and
 * «Показать ещё» (a link to the next portion without the script) adds them in place. Plus the rendered card next to an included card on mouse hover or keyboard focus (a click or tap
 * opens it in the site lightbox). The choice is kept in the address hash, so a link shares it.
 * Groups on screen glide to their new places and newcomers fade in; images fade in as they arrive.
 * With reduced motion asked for, everything changes at once.
 */
(() => {
	'use strict';

	const root = document.getElementById('hs-arena-legendaries');
	const grid = root ? root.querySelector('[data-grid]') : null;
	if (!grid) {
		return;
	}

	// Positions in data-stats, as render.php prints them (HS_Arena_Legendaries_Render::FIGURES).
	const METRICS = { winrate: 0, pick: 1 };
	const SORTS = Object.keys(METRICS);
	let marks = {};
	try {
		marks = JSON.parse(root.dataset.marks || '{}');
	} catch {
		marks = {};
	}

	const search = root.querySelector('input[data-query]');
	const clear = root.querySelector('[data-clear]');
	const reset = root.querySelector('[data-reset]');
	const sort = root.querySelector('[data-sort]');
	const count = root.querySelector('[data-count]');
	const empty = root.querySelector('[data-empty]');
	const classButtons = [...root.querySelectorAll('.hs-alg-class')];
	const orderButtons = [...root.querySelectorAll('[data-order]')];
	const classes = new Set(classButtons.map((button) => button.dataset.class).filter(Boolean));

	const motion = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : { matches: true };
	// A cached page of the previous release holds the whole list and names no portion.
	const portion = Number(root.dataset.portion) || Infinity;
	const waiting = (name) => [...(root.querySelector(`template[data-groups="${name}"]`)?.content.children ?? [])];
	const earlier = waiting('before');
	const groups = [...earlier, ...grid.children, ...waiting('after')].map((element, index) => {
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
	// Part of the chosen list on the page. A page address starts further down; a filter starts from the top.
	const view = { from: earlier.length, size: portion };
	let chosen = groups;
	const more = root.querySelector('[data-more]');
	const shownText = root.querySelector('[data-shown]');
	const pages = root.querySelector('[data-pages]');
	let next = root.querySelector('[data-next]');
	if (more && !next) {
		// The last portion has no link of its own, but a filter chosen there may need one.
		next = document.createElement('a');
		next.className = 'hs-alg-more__btn';
		next.textContent = 'Показать ещё';
		next.hidden = true;
		more.prepend(next);
	}

	const normalize = (text) => text.toLocaleLowerCase('ru').replace(/ё/g, 'е').replace(/\s+/g, ' ').trim();

	// data-stats holds whole hundredths of a percent (6075 = 60.75%). Half up to one decimal like PHP
	// round()/number_format() on the server: 5015 → 50,2. Hundredths divided by ten are exact halves,
	// so Math.round never meets the float noise of 50.15.
	const known = (value) => typeof value === 'number' && Number.isFinite(value);

	function figure(value) {
		if (!known(value)) {
			return '—';
		}
		return `${(Math.round(value / 10) / 10).toFixed(1).replace('.', ',')}%`;
	}

	function mark(cell, metric, value) {
		const bounds = marks[metric];
		const ok = Array.isArray(bounds) && known(value);
		cell.classList.toggle('is-good', ok && value / 100 >= bounds[0]);
		cell.classList.toggle('is-weak', ok && value / 100 < bounds[1]);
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
		// A filter starts from the top of the list, so the number of a portion leaves the address.
		const query = new URLSearchParams(location.search);
		if (!view.from) {
			query.delete('page');
		}
		const part = query.toString();
		const url = `${location.pathname}${part ? `?${part}` : ''}${hash ? `#${hash}` : ''}`;
		if (url !== `${location.pathname}${location.search}${location.hash}`) {
			history.replaceState(history.state, '', url);
		}
	}

	/* ---------- Motion ---------- */

	let running = [];

	// Groups that are on screen now, with their boxes. Reading boxes of the visible part only keeps a
	// change cheap: groups further down are not laid out at all (content-visibility).
	function onScreen() {
		const boxes = new Map();
		const bottom = window.innerHeight;
		for (const group of groups) {
			if (!group.element.isConnected) {
				continue;
			}
			const box = group.element.getBoundingClientRect();
			if (box.bottom > 0 && box.top < bottom) {
				boxes.set(group, box);
			}
		}
		return boxes;
	}

	// FLIP: groups that stay on screen glide from their old place, newcomers rise and fade in.
	function animate(before) {
		running.forEach((animation) => animation.cancel());
		running = [];
		if (motion.matches || !before || typeof Element.prototype.animate !== 'function') {
			return;
		}
		let entering = 0;
		onScreen().forEach((box, group) => {
			const old = before.get(group);
			let frames = null;
			let delay = 0;
			if (old) {
				const dx = old.left - box.left;
				const dy = old.top - box.top;
				if (Math.abs(dx) < 1 && Math.abs(dy) < 1) {
					return;
				}
				frames = [{ transform: `translate(${dx}px, ${dy}px)` }, { transform: 'none' }];
			} else {
				frames = [{ opacity: 0, transform: 'translateY(12px)' }, { opacity: 1, transform: 'none' }];
				delay = Math.min(entering, 6) * 35;
				entering += 1;
			}
			running.push(group.element.animate(frames, { duration: 280, delay, easing: 'cubic-bezier(.2, .8, .2, 1)', fill: 'backwards' }));
		});
	}

	// Puts the chosen part of the list on the page. Groups already in place are not touched.
	function draw() {
		const elements = chosen.slice(view.from, view.from + view.size).map((group) => group.element);
		const printed = [...grid.children];
		const added = elements.filter((element) => !element.isConnected);
		if (printed.length <= elements.length && printed.every((element, position) => element === elements[position])) {
			grid.append(...elements.slice(printed.length));
		} else {
			grid.replaceChildren(...elements);
		}
		added.forEach(fadeImages);
		grid.start = view.from + 1;
		if (!more) {
			return;
		}
		const end = Math.min(chosen.length, view.from + view.size);
		const plain = chosen.length === total && state.sort === 'pick' && state.order === 'desc';
		next.hidden = end >= chosen.length;
		// Where the link leads in a new tab: the next portion, or this very choice.
		next.href = plain && end % portion === 0 ? `${location.pathname}?page=${end / portion + 1}` : location.href;
		shownText.textContent = view.from ? `Показаны ${view.from + 1}–${end} из ${chosen.length}` : `Показано ${end} из ${chosen.length}`;
		shownText.hidden = !view.from && end >= chosen.length;
		pages.hidden = !plain || view.from !== earlier.length || view.size !== portion;
	}

	function apply(animated = false) {
		const before = animated && !motion.matches ? onScreen() : null;
		view.from = 0;
		view.size = portion;
		const query = normalize(state.query);
		const index = METRICS[state.sort];
		const direction = state.order === 'asc' ? 1 : -1;
		const shown = [];
		groups.forEach((group) => {
			const bucket = group.stats[state.cls || 'all'];
			const visible = Array.isArray(bucket) && (!query || group.text.includes(query));
			if (!visible) {
				return;
			}
			group.value = known(bucket[index]) ? bucket[index] : null;
			if (group.bucket !== bucket) {
				group.bucket = bucket;
				Object.entries(METRICS).forEach(([metric, position]) => {
					const cell = group.cells[metric];
					const text = figure(bucket[position]);
					if (cell && cell.textContent !== text) {
						cell.textContent = text;
					}
					if (cell) {
						mark(cell, metric, bucket[position]);
					}
				});
			}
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
		chosen = shown;

		classButtons.forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.class === state.cls)));
		orderButtons.forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.order === state.order)));
		if (sort) {
			sort.value = state.sort;
		}
		if (search && search.value !== state.query) {
			search.value = state.query;
		}
		if (clear) {
			clear.hidden = !search || !search.value;
		}
		if (count) {
			const filtered = shown.length !== total;
			const word = plural(shown.length, 'группа', 'группы', 'групп');
			const text = filtered ? `Найдено: ${shown.length} ${word} из ${total}` : `Всего групп: ${total}`;
			if (count.textContent !== text) {
				count.textContent = text;
			}
		}
		if (empty) {
			empty.hidden = shown.length > 0;
		}
		writeHash();
		draw();
		animate(before);
	}

	if (more) {
		next.addEventListener('click', (event) => {
			if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
				return;
			}
			event.preventDefault();
			const before = motion.matches ? null : onScreen();
			const first = chosen[view.from + view.size];
			view.size += portion;
			draw();
			animate(before);
			// The keyboard and the screen reader go on from the first new group.
			first?.element.querySelector('.hs-alg-group__card')?.focus({ preventScroll: true });
		});
	}

	classButtons.forEach((button) => {
		button.addEventListener('click', () => {
			// The pressed class button lets go of the filter.
			state.cls = button.dataset.class && button.dataset.class !== state.cls ? button.dataset.class : '';
			apply(true);
		});
	});
	orderButtons.forEach((button) => {
		button.addEventListener('click', () => {
			state.order = button.dataset.order === 'asc' ? 'asc' : 'desc';
			apply(true);
		});
	});
	if (sort) {
		sort.addEventListener('change', () => {
			state.sort = SORTS.includes(sort.value) ? sort.value : 'pick';
			apply(true);
		});
	}
	if (search) {
		let timer = 0;
		const find = () => {
			clearTimeout(timer);
			state.query = search.value.slice(0, 60);
			apply(true);
		};
		search.addEventListener('input', () => {
			clearTimeout(timer);
			if (clear) {
				clear.hidden = !search.value;
			}
			timer = setTimeout(find, 150);
		});
		search.addEventListener('keydown', (event) => {
			if (event.key === 'Enter') {
				event.preventDefault();
				find();
			} else if (event.key === 'Escape' && search.value) {
				// Escape empties the search first; the next one leaves the field to the page.
				event.preventDefault();
				search.value = '';
				find();
			}
		});
		if (clear) {
			clear.addEventListener('click', () => {
				search.value = '';
				find();
				search.focus();
			});
		}
		// «/» jumps to the search from anywhere on the page, as on most sites with a list to search.
		document.addEventListener('keydown', (event) => {
			// The innermost target, also inside a shadow root, decides whether the reader is typing.
			const target = typeof event.composedPath === 'function' ? event.composedPath()[0] : event.target;
			const typing = event.isComposing || (target instanceof HTMLElement && (target.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(target.tagName)));
			if (event.key === '/' && !typing && !event.ctrlKey && !event.metaKey && !event.altKey && !event.defaultPrevented && !document.querySelector('dialog[open]')) {
				event.preventDefault();
				search.focus({ preventScroll: true });
				search.scrollIntoView({ block: 'center', behavior: motion.matches ? 'auto' : 'smooth' });
			}
		});
	}
	if (reset) {
		reset.addEventListener('click', () => {
			state.cls = '';
			state.query = '';
			state.sort = 'pick';
			state.order = 'desc';
			apply(true);
			if (search) {
				search.focus();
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

	/* ---------- Images fade in as they arrive ---------- */

	// A missing decorative crop can reuse the same card's render, already requested for the group.
	const showImage = (image) => {
		image.classList.remove('is-loading');
		// A file that came while its group was off the page told nobody, so the placeholder would stay.
		image.removeAttribute('data-hs-skeleton');
		if (!image.naturalWidth && image.classList.contains('hs-alg-group__art')) {
			const card = image.parentElement.querySelector('.hs-alg-group__card img');
			if (card && image.src !== card.src) {
				image.classList.add('is-card-art');
				image.src = card.src;
			}
		}
	};
	const arrived = (event) => {
		if (event.target instanceof HTMLImageElement) {
			showImage(event.target);
		}
	};
	grid.addEventListener('load', arrived, true);
	grid.addEventListener('error', arrived, true);
	function fadeImages(element) {
		element.querySelectorAll('img').forEach((image) => {
			if (image.complete) {
				showImage(image);
			} else if (!motion.matches) {
				image.classList.add('is-loading');
			}
		});
	}
	[...grid.children].forEach(fadeImages);

	readHash();
	if (state.cls || state.query || state.sort !== 'pick' || state.order !== 'desc') {
		apply();
	}
	root.classList.add('is-enhanced');

	/* ---------- Card preview ---------- */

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
		// The next card fades in again, even the same one.
		preview.classList.remove('is-ready');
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
		const full = target.getAttribute('href') || '';
		if (!/\/512x\/\w+\.png$|\/normal_512\.webp\?/.test(full)) {
			return;
		}
		const source = full.replace('/512x/', '/256x/').replace('_512.webp', '_256.webp');
		anchor = target;
		if (image.getAttribute('src') !== source) {
			preview.classList.remove('is-ready');
			image.src = source;
		}
		preview.hidden = false;
		// place() reads the layout with the preview shown and still transparent, so adding is-ready
		// afterwards starts the fade even for a card the browser already has.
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
