/*
 * /arena/card-tier-list/: instant filters, search and sorting over the server-rendered table, plus
 * the rendered card next to a tile on mouse hover or keyboard focus (a click or tap opens it in the
 * site lightbox). Without this script the same form submits as GET and the headers are sort links;
 * the script keeps those addresses in sync with history.replaceState, so a link shares the choice.
 * A filter change fades the table in (not while typing, not with reduced motion). The class switcher
 * swaps the page in place (hs-soft-nav); the script then starts again on the new page and drops the
 * listeners of the old one.
 */
(() => {
	'use strict';

	const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
	let session = null;

	function boot() {
		session?.abort();
		session = new AbortController();
		init(session.signal);
	}

	document.addEventListener('hs:swap', (event) => {
		if (event.detail && event.detail.key === 'arena-card-tiers') {
			boot();
		}
	});

	function init(signal) {
		const root = document.getElementById('hs-arena-card-tiers');
		const form = root ? root.querySelector('[data-filters]') : null;
		const body = root ? root.querySelector('[data-rows]') : null;
		if (!form || !body) {
			return;
		}

		// Column order of the figures, as render.php prints them (HS_Arena_Card_Tiers_Render::FIGURES).
		const FIGURES = ['wr', 'pick', 'played', 'drawn', 'offer', 'decks', 'copies', 'games'];
		const TIERS = ['S', 'A', 'B', 'C', 'D', 'E', 'F'];
		const ASCENDING = new Set(['cost', 'name']);
		const FIELDS = ['q', 'tier', 'rarity', 'cost', 'type', 'cards'];
		const ID = /\/([A-Za-z0-9_]{1,64})\.png$/;

		const fold = (text) => text.toLowerCase().replace(/ё/g, 'е');
		const number = (text) => {
			const clean = text.replace(/[\s %]/g, '').replace(',', '.');
			return clean === '' || clean === '—' || Number.isNaN(Number(clean)) ? null : Number(clean);
		};

		// Rows are read in idle time after the start, a few milliseconds at a time (a production class page has ~350;
		// reading them all at once is a long task on a slow phone); the first filter or sort reads whatever is left.
		const READ_SLICE = 4;
		const elements = [...body.rows];
		const rows = [];
		const read = (element) => {
			const tile = element.querySelector('.hs-ctl-tile');
			const label = tile ? tile.querySelector(':scope > span') : null;
			const name = label ? (label.firstChild ? label.firstChild.textContent : label.textContent) : '';
			const match = tile ? ID.exec(tile.getAttribute('href') || '') : null;
			const values = {};
			[...element.cells].slice(2).forEach((cell, index) => {
				values[FIGURES[index]] = number(cell.textContent || '');
			});
			const cost = element.dataset.c === '' ? null : Number(element.dataset.c);
			return {
				element,
				tier: element.dataset.t || '',
				rarity: element.dataset.r || '',
				type: element.dataset.y || '',
				kind: element.dataset.k || '',
				cost,
				name: name.trim(),
				search: fold(`${name} ${match ? match[1] : ''}`),
				values: { ...values, cost, name: name.trim() },
			};
		};
		let ranked = false;
		function readUpTo(limit) {
			while (rows.length < Math.min(limit, elements.length)) {
				rows.push(read(elements[rows.length]));
			}
			if (!ranked && rows.length === elements.length) {
				// The default order: tier, then deck win rate and plays, as the server sorts.
				[...rows].sort((a, b) => (TIERS.indexOf(a.tier) - TIERS.indexOf(b.tier))
					|| ((b.values.wr ?? -1) - (a.values.wr ?? -1))
					|| ((b.values.games ?? -1) - (a.values.games ?? -1)))
					.forEach((row, index) => {
						row.rank = index;
					});
				ranked = true;
				performance.mark('hs-card-tiers:ranked');
			}
		}
		const all = () => {
			readUpTo(elements.length);
			return rows;
		};
		const idle = window.requestIdleCallback
			? (callback) => window.requestIdleCallback(callback, { timeout: 1000 })
			: (callback) => window.setTimeout(() => callback(null), 16);
		const pump = (deadline) => {
			if (signal.aborted || ranked) {
				return;
			}
			const until = performance.now() + Math.min(READ_SLICE, deadline && !deadline.didTimeout ? deadline.timeRemaining() : READ_SLICE);
			do {
				readUpTo(rows.length + 4);
			} while (!ranked && performance.now() < until);
			idle(pump);
		};
		idle(pump);

		const search = form.elements.q;
		const sortSelect = form.elements.sort;
		const orderInput = form.querySelector('[data-order]');
		const count = form.querySelector('[data-count]');
		const reset = [...root.querySelectorAll('[data-reset]')];
		const empty = root.querySelector('[data-empty]');
		const headers = [...root.querySelectorAll('thead [data-sort]')];
		const total = elements.length;

		function value(name) {
			const field = form.elements[name];
			if (!field) {
				return '';
			}
			// A radio group is a RadioNodeList whose value is the checked one.
			return typeof field.value === 'string' ? field.value.trim() : '';
		}

		function state() {
			const current = {};
			FIELDS.forEach((name) => {
				current[name] = value(name);
			});
			current.sort = sortSelect ? sortSelect.value : 'wr';
			current.order = orderInput && ['asc', 'desc'].includes(orderInput.value)
				? orderInput.value
				: (ASCENDING.has(current.sort) ? 'asc' : 'desc');
			return current;
		}

		function passes(row, current) {
			if (current.tier && row.tier !== current.tier) {
				return false;
			}
			if (current.rarity && row.rarity !== current.rarity) {
				return false;
			}
			if (current.type && row.type !== current.type) {
				return false;
			}
			if (current.cost) {
				const cost = Number(current.cost);
				if (row.cost === null || (cost >= 7 ? row.cost < 7 : row.cost !== cost)) {
					return false;
				}
			}
			if (current.cards && (row.kind === 'n') !== (current.cards === 'neutral')) {
				return false;
			}
			return !current.q || row.search.includes(fold(current.q));
		}

		// Scroll only the figures, never the outer page or the pinned card name.
		function revealSort(key) {
			const scroller = body.closest('.hs-ctl-scroll');
			if (!scroller || scroller.scrollWidth <= scroller.clientWidth) {
				return;
			}
			const link = headers.find((item) => item.dataset.sort === key);
			if (!link || key === 'name') {
				scroller.scrollLeft = 0;
				return;
			}
			const cell = link.closest('th');
			const pinned = cell.parentElement.cells[1].getBoundingClientRect().right;
			const edge = scroller.getBoundingClientRect().left + scroller.clientLeft + scroller.clientWidth;
			const rect = cell.getBoundingClientRect();
			if (rect.left < pinned || rect.right > edge) {
				scroller.scrollLeft += rect.left - pinned;
			}
		}

		function order(current) {
			const key = current.sort;
			const direction = current.order === 'asc' ? 1 : -1;
			const sorted = [...all()].sort((a, b) => {
				const left = a.values[key];
				const right = b.values[key];
				if (left !== right) {
					if (left === null || left === undefined) {
						return 1;
					}
					if (right === null || right === undefined) {
						return -1;
					}
					const result = key === 'name' ? left.localeCompare(right, 'ru') : left - right;
					if (result !== 0) {
						return result * direction;
					}
				}
				return a.rank - b.rank;
			});
			const fragment = document.createDocumentFragment();
			sorted.forEach((row) => fragment.append(row.element));
			body.append(fragment);
			headers.forEach((link) => {
				const cell = link.closest('th');
				if (link.dataset.sort === key) {
					cell.setAttribute('aria-sort', current.order === 'asc' ? 'ascending' : 'descending');
				} else {
					cell.removeAttribute('aria-sort');
				}
			});
		}

		function address(current) {
			const params = new URLSearchParams(window.location.search);
			FIELDS.concat(['sort', 'order']).forEach((name) => params.delete(name));
			FIELDS.forEach((name) => {
				if (current[name]) {
					params.set(name, current[name]);
				}
			});
			if (current.sort !== 'wr' || current.order !== 'desc') {
				params.set('sort', current.sort);
				if (current.order !== (ASCENDING.has(current.sort) ? 'asc' : 'desc')) {
					params.set('order', current.order);
				}
			}
			const query = params.toString();
			return `${window.location.pathname}${query ? `?${query}` : ''}${window.location.hash}`;
		}

		let sortedAs = '';
		function apply(fade) {
			const current = state();
			let shown = 0;
			all().forEach((row) => {
				const pass = passes(row, current);
				row.element.hidden = !pass;
				shown += pass ? 1 : 0;
			});
			const sortKey = `${current.sort}:${current.order}`;
			if (sortKey !== sortedAs) {
				order(current);
				revealSort(current.sort);
				sortedAs = sortKey;
			}
			if (count) {
				const strong = document.createElement('b');
				strong.textContent = String(shown);
				count.replaceChildren('Показано: ', strong, ` из ${total}`);
			}
			if (empty) {
				empty.hidden = shown > 0;
			}
			const filtered = FIELDS.some((name) => current[name]) || current.sort !== 'wr' || current.order !== 'desc';
			reset.forEach((link) => {
				if (link.closest('[data-filters]')) {
					link.hidden = !filtered;
				}
			});
			if (window.history && window.history.replaceState) {
				window.history.replaceState(window.history.state, '', address(current));
			}
			if (fade && !motion.matches && body.animate) {
				body.animate([{ opacity: 0.4 }, { opacity: 1 }], { duration: 160, easing: 'ease-out' });
			}
		}

		// The initial order of the server is already the state's order.
		sortedAs = `${state().sort}:${state().order}`;

		window.requestAnimationFrame(() => {
			if (!signal.aborted) {
				revealSort(state().sort);
			}
		});

		// A class swap can finish after the user has already started typing.
		if (search && search.value !== search.defaultValue) {
			apply(false);
		}
		let timer = 0;
		signal.addEventListener('abort', () => window.clearTimeout(timer), { once: true });
		form.addEventListener('input', (event) => {
			window.clearTimeout(timer);
			timer = window.setTimeout(apply, event.target === search ? 120 : 0);
		});
		form.addEventListener('change', (event) => {
			if (event.target === sortSelect && orderInput) {
				orderInput.value = ASCENDING.has(sortSelect.value) ? 'asc' : 'desc';
			}
			window.clearTimeout(timer);
			apply(event.target !== search);
		});
		form.addEventListener('submit', (event) => {
			event.preventDefault();
			window.clearTimeout(timer);
			apply();
		});

		// Native focus scrolling does not account for the two sticky columns.
		headers.forEach((link) => link.addEventListener('focusin', () => {
			if (link.matches(':focus-visible')) {
				revealSort(link.dataset.sort);
			}
		}, { signal }));

		headers.forEach((link) => link.addEventListener('click', (event) => {
			event.preventDefault();
			const current = state();
			const key = link.dataset.sort;
			const next = key === current.sort
				? (current.order === 'asc' ? 'desc' : 'asc')
				: (ASCENDING.has(key) ? 'asc' : 'desc');
			if (sortSelect) {
				sortSelect.value = key;
			}
			if (orderInput) {
				orderInput.value = next;
			}
			apply(true);
		}));

		reset.forEach((link) => link.addEventListener('click', (event) => {
			event.preventDefault();
			FIELDS.forEach((name) => {
				const field = form.elements[name];
				if (!field) {
					return;
				}
				if (field instanceof RadioNodeList) {
					[...field].forEach((input) => {
						input.checked = input.value === '';
					});
				} else {
					field.value = '';
				}
			});
			if (sortSelect) {
				sortSelect.value = 'wr';
			}
			if (orderInput) {
				orderInput.value = 'desc';
			}
			apply(true);
			if (search) {
				search.focus();
			}
		}));

		document.addEventListener('keydown', (event) => {
			const target = event.target;
			const typing = target instanceof HTMLElement && (target.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(target.tagName));
			if (event.key === '/' && !typing && !event.ctrlKey && !event.metaKey && !event.altKey && search) {
				event.preventDefault();
				search.focus();
				search.select();
			}
		}, { signal });

		root.classList.add('is-enhanced');

		/* ---------- Card preview ---------- */

		const cardBase = root.dataset.cardBase || '';
		if (!/^https:\/\/art\.hearthstonejson\.com\//.test(cardBase)) {
			return;
		}
		const WIDTH = 200;
		const RATIO = 388 / 256;
		const GAP = 10;
		const preview = document.createElement('div');
		const image = document.createElement('img');
		preview.className = 'hs-ctl-preview';
		preview.hidden = true;
		preview.setAttribute('aria-hidden', 'true');
		image.alt = '';
		image.width = 256;
		image.height = 388;
		image.decoding = 'async';
		preview.append(image);
		root.append(preview);

		let anchor = null;
		const tileOf = (target) => (target instanceof Element ? target.closest('#hs-arena-card-tiers .hs-ctl-tile') : null);

		function hide() {
			anchor = null;
			preview.hidden = true;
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
			const match = ID.exec(target.getAttribute('href') || '');
			if (!match) {
				return;
			}
			const source = `${cardBase}${encodeURIComponent(match[1])}.png`;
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
			const target = tileOf(event.target);
			if (event.pointerType === 'mouse' && target && target !== anchor) {
				show(target);
			}
		});
		root.addEventListener('pointerout', (event) => {
			if (event.pointerType === 'mouse' && anchor && tileOf(event.target) === anchor && !anchor.contains(event.relatedTarget)) {
				hide();
			}
		});
		root.addEventListener('focusin', (event) => {
			const target = tileOf(event.target);
			if (target && target.matches(':focus-visible')) {
				show(target);
			}
		});
		root.addEventListener('focusout', (event) => {
			if (tileOf(event.target)) {
				hide();
			}
		});
		root.addEventListener('click', (event) => {
			if (tileOf(event.target)) {
				hide();
			}
		});
		document.addEventListener('keydown', (event) => {
			if (event.key === 'Escape') {
				hide();
			}
		}, { signal });
		['scroll', 'resize'].forEach((type) => window.addEventListener(type, () => {
			if (anchor) {
				place();
			}
		}, { passive: true, capture: true, signal }));
	}

	boot();
})();
