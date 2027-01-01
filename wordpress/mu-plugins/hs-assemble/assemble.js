(() => {
	'use strict';
	const root = document.getElementById('hs-assemble');
	const el = id => root.querySelector('#hsa-' + id);
	if (!root || !el('catalog')) return;

	const initial = el('initial');
	const selections = new Map();
	const baseButtons = new WeakMap();
	const motion = matchMedia('(prefers-reduced-motion: no-preference)');
	let tree = initial ? JSON.parse(initial.dataset.tree) : null;
	let format;
	let pending;
	let limit;
	const catalog = el('catalog');
	const search = el('search');
	const preview = el('preview');
	const current = () => tree.bases.find(card => card.dbf === tree.base);
	const lists = [...catalog.querySelectorAll('[data-list]')];
	const sources = key => lists.find(list => list.dataset.list === key);
	const sourceLink = (key, id) => [...sources(key).children].find(link => link.dataset.card === id);
	// Places to carry a long word over with a hyphen, as in HS_Assemble_Render::carried().
	const carried = name => name.replace(/[а-яё]{11,}/gi, word => word.replace(/([а-яё]{2}[аеёиоуыэюя][бвгджзйклмнпрстфхцчшщ]?[ьъ]?)(?=[бвгджзйклмнпрстфхцчшщ][аеёиоуыэюя][а-яё])/gi, '$1\u00ad'));
	const normalize = name => name.trim().toLowerCase().replaceAll('ё', 'е');
	const percent = value => value == null ? '—' : value.toFixed(1).replace('.', ',') + '%';
	const captions = { offer: 'Выпадает', pick: 'Выбор карты', win: 'Винрейт карты' };
	const smallSample = card => card.options[0].picks + card.options[1].picks < 10;
	const matching = card => !el('class').value || card.class === 'NEUTRAL' || card.class === el('class').value;
	const node = (tag, text, cls) => {
		const item = document.createElement(tag);
		if (cls) item.className = cls;
		if (text) item.textContent = text;
		return item;
	};

	// A small margin keeps the next row ready without downloading the whole pool on mobile.
	const observer = 'IntersectionObserver' in window ? new IntersectionObserver(entries => {
		for (const entry of entries) {
			if (entry.isIntersecting && entry.target.isConnected) loadCover(entry.target);
		}
	}, { rootMargin: '180px 0px' }) : null;

	function loadCover(cover) {
		observer?.unobserve(cover);
		const id = cover.dataset.id || cover.parentElement.dataset.card;
		cover.replaceWith(artwork({ id, img: cover.dataset.img }));
	}

	function observeCovers(list) {
		observer?.disconnect();
		// A file that came while its button was off the page told nobody, so the placeholder would stay.
		for (const image of list.querySelectorAll('img[data-hs-skeleton]')) if (image.complete) image.removeAttribute('data-hs-skeleton');
		for (const cover of list.querySelectorAll('.hsa-cover')) {
			if (observer) observer.observe(cover);
			else loadCover(cover);
		}
	}

	function artwork(card, lazy = false) {
		if (lazy) {
			const cover = node('span', '', 'hsa-cover');
			cover.dataset.id = card.id;
			cover.dataset.img = card.img || '';
			return cover;
		}
		const image = node('img');
		image.alt = '';
		image.width = 256;
		image.height = 388;
		image.dataset.hsSkeleton = 'card';
		image.decoding = 'async';
		image.referrerPolicy = 'no-referrer';
		const spare = root.dataset.art + encodeURIComponent(card.id) + '.png';
		if (card.img) image.dataset.spare = spare;
		image.src = card.img || spare;
		return image;
	}

	function picture(card) {
		const button = node('button', '', 'hsa-zoom');
		button.type = 'button';
		button.setAttribute('aria-haspopup', 'dialog');
		button.setAttribute('aria-label', 'Увеличить карту «' + card.name + '»');
		button.append(artwork(card, !!card.options));
		button.onclick = () => {
			preview.setAttribute('aria-label', card.name);
			el('full').replaceChildren(artwork(card));
			preview.showModal();
		};
		return button;
	}

	function showBases() {
		const term = normalize(search.value);
		const list = el('bases');
		const bases = tree.bases.filter(card => matching(card) && normalize(card.name).includes(term));
		list.replaceChildren(...bases.map(card => {
			if (baseButtons.has(card)) return baseButtons.get(card);
			const button = node('button');
			button.type = 'button';
			button.dataset.id = card.dbf;
			button.append(artwork(card, true), node('span', carried(card.name), 'hsa-name'), node('small', 'Выпадает ' + percent(card.offer)));
			button.onclick = () => navigate(format, tree.id, card.dbf);
			baseButtons.set(card, button);
			return button;
		}));
		observeCovers(list);
		if (!bases.length) list.append(node('p', 'Ничего не найдено. Измените запрос или класс.'));
	}

	function choice(option) {
		const item = node('div', '', 'hsa-choice');
		const text = node('div');
		const trigger = option.half === 'trigger';
		text.append(node('small', trigger ? 'Условие' : 'Эффект'));
		text.append(node(trigger ? 'mark' : 'span', option.trigger), ' ', node(trigger ? 'span' : 'mark', option.effect));
		item.append(text);
		if (option.win == null) {
			item.append(node('small', 'Нет данных', 'hsa-unknown'));
		} else {
			const picked = node('span', '', 'hsa-rate');
			picked.append(node('small', 'Выбор'), percent(option.pick));
			const win = node('span', '', 'hsa-rate');
			win.append(node('small', 'Винрейт'), percent(option.win));
			if (option.low) win.append(node('small', 'Мало данных', 'hsa-low'));
			else if (option.win >= 50) win.classList.add('hsa-positive');
			item.append(picked, win);
		}
		return item;
	}

	function donor(card) {
		const row = node('article', '', 'hsa-donor');
		const label = node('div', '', 'hsa-label');
		label.append(picture(card), node('b', card.name));
		const metric = el('order').value;
		if (card[metric] != null) label.append(node('small', captions[metric] + ' ' + percent(card[metric])));
		if (metric === 'win' && card.win != null && smallSample(card)) label.append(node('small', 'Мало данных'));
		const pair = node('div');
		pair.append(...card.options.map(choice));
		row.append(label, pair);
		return row;
	}

	function results(start = 0) {
		const output = el('results');
		const term = normalize(search.value);
		const order = el('order').value;
		const cards = tree.donors.filter(card => matching(card) &&
			(term ? normalize(card.name).includes(term) : card.offer != null || card.options.some(o => o.picks)));
		cards.sort((a, b) => {
			// One lucky game should not outrank a card with a meaningful sample.
			if (order === 'win' && smallSample(a) !== smallSample(b)) return smallSample(a) ? 1 : -1;
			return (b[order] ?? -1) - (a[order] ?? -1);
		});
		if (!start) output.replaceChildren();
		el('more').hidden = limit >= cards.length;
		if (!cards.length) {
			observer?.disconnect();
			output.append(node('p', term ? 'Ничего не найдено. Измените запрос или класс.' : 'Для этих карт пока нет статистики.'));
			return;
		}
		if (!start) {
			const heading = node('div', '', 'hsa-head');
			for (const text of ['Боковая карта', 'Способность после сборки', 'Выбор', 'Винрейт']) heading.append(node('span', text));
			output.append(heading);
		}
		output.append(...cards.slice(start, limit).map(donor));
		observeCovers(output);
	}

	function showPath(withBase) {
		const link = sourceLink(format, tree.id);
		const name = link.querySelector('.hsa-name').textContent.replaceAll('\u00ad', '');
		const path = el('path');
		const text = node('div');
		const heading = node('h2', withBase ? current().name : name);
		path.replaceChildren(picture({ id: tree.id, name, img: tree.img }));
		if (withBase) {
			path.append(node('span', '→', 'hsa-arrow'), picture(current()));
			const source = node('small', name);
			source.append(node('span', 'Выпадает ' + percent(current().offer), 'hsa-offer'));
			text.append(heading, source);
		} else {
			text.append(heading, node('small', tree.sourceText));
		}
		path.append(text);
		el('back').textContent = withBase ? '← К существам' : '← Все карты';
		el('back').onclick = () => navigate(format, withBase ? tree.id : null);
		el('hero').hidden = !tree.dependent;
		search.placeholder = withBase ? 'Найти боковую карту' : 'Найти существо в центре';
		search.setAttribute('aria-label', search.placeholder);
		search.value = '';
		el('bases').hidden = withBase;
		el('results').hidden = !withBase;
		el('order').hidden = !withBase;
		el('more').hidden = true;
		limit = 10;
		if (withBase) results();
		else showBases();
	}

	function render(key, selection, base, focus) {
		if (preview.open) preview.close();
		format = key;
		const id = selection?.id;
		if (!selection?.dependent || id !== tree?.id) el('class').value = '';
		catalog.hidden = !!id;
		el('tool').hidden = !id;
		for (const list of lists) list.hidden = list.dataset.list !== key;
		for (const link of root.querySelectorAll('[data-format]')) {
			const other = link.dataset.format;
			if (other === key) link.setAttribute('aria-current', 'page');
			else link.removeAttribute('aria-current');
			const url = new URL(link.href);
			const available = id && sourceLink(other, id);
			if (available) url.searchParams.set('card', id);
			else url.searchParams.delete('card');
			if (available && base) url.searchParams.set('base', base);
			else url.searchParams.delete('base');
			link.href = url;
		}
		el('back').hidden = !id;
		el('date').hidden = !id;
		if (id) {
			tree = selection;
			if (base && !matching(current())) el('class').value = '';
			const age = Date.now() / 1000 - tree.time;
			const archive = tree.stale || age > 172800;
			const day = archive ? {} : {day: 'numeric', month: 'long'};
			const date = new Date(tree.time * 1000).toLocaleDateString('ru-RU', {...day, timeZone: 'Europe/Moscow'});
			el('date').textContent = (archive ? 'Архив за ' : 'Данные на ') + date;
			showPath(!!base);
		} else {
			observeCovers(sources(key));
		}
		if (!focus) return;
		const panel = id ? el('tool') : sources(key);
		if (motion.matches && panel.animate) {
			panel.animate([{ opacity: 0.6, transform: 'translateY(4px)' }, { opacity: 1, transform: 'none' }],
				{ duration: 180, easing: 'ease-out' });
		}
		if (focus === 'format') {
			root.querySelector('[data-format][aria-current]').focus({ preventScroll: true });
			return;
		}
		const target = id ? el('back') : sources(key).querySelector('a');
		target.focus({ preventScroll: true });
		const offset = root.getBoundingClientRect().top - parseFloat(getComputedStyle(root).scrollMarginTop);
		if (Math.abs(offset) > 8) {
			const smooth = motion.matches && Math.abs(offset) < innerHeight;
			root.scrollIntoView({ block: 'start', behavior: smooth ? 'smooth' : 'instant' });
		}
	}

	// Keep only recent public results in this tab. A newer top snapshot invalidates its older branches.
	function remember(data, base) {
		const key = [data.format, data.id, base].join('/');
		if (selections.get(key)?.data === data) return;
		if (selections.size >= 8) selections.delete(selections.keys().next().value);
		selections.set(key, { data, expires: Date.now() + 300000 });
	}

	async function read(key, id, base, signal, since = 0) {
		const path = [key, id, base].map(encodeURIComponent).join('/');
		const hit = selections.get(path);
		if (hit && hit.expires > Date.now() && hit.data.time >= since) return hit.data;
		selections.delete(path);
		el('status').textContent = 'Загрузка…';
		const response = await fetch(root.dataset.url + path, { signal, credentials: 'omit' });
		if (!response.ok) throw new Error();
		const data = await response.json();
		if (data.id !== id || data.format !== key || (base !== 'top' && data.base !== base) ||
			!Array.isArray(data.bases) || !data.bases.some(card => card.dbf === data.base) ||
			!Array.isArray(data.donors) || !Number.isFinite(data.time)) throw new Error();
		return data;
	}

	async function navigate(key, id, base = null, push = true, focus = true) {
		pending?.abort();
		const controller = new AbortController();
		pending = controller;
		const status = el('status');
		status.textContent = '';
		root.setAttribute('aria-busy', 'true');
		try {
			const top = id ? await read(key, id, 'top', controller.signal) : null;
			if (controller.signal.aborted) return;
			if (base && !top?.bases.some(card => card.dbf === base)) base = null;
			const selection = base && top.base !== base ? await read(key, id, base, controller.signal, top.time) : top;
			if (controller.signal.aborted) return;
			status.textContent = '';
			render(key, selection, base, focus);
			if (top) remember(top, 'top');
			if (selection !== top && !selection.stale) remember(selection, base);
			if (push) syncLocation();
		} catch (error) {
			if (controller.signal.aborted) return;
			root.removeAttribute('aria-busy');
			status.textContent = 'Не удалось загрузить карты. ';
			const retry = node('button', 'Повторить');
			retry.type = 'button';
			retry.onclick = () => navigate(key, id, base, push, focus);
			status.append(retry);
			retry.focus({ preventScroll: true });
			status.scrollIntoView({ block: 'nearest' });
		} finally {
			if (pending === controller) root.removeAttribute('aria-busy');
		}
	}

	// Back/Forward changes the address before a request settles. Keep filters and cancellations
	// on the last rendered selection, preserving campaign parameters and the page fragment.
	function syncLocation() {
		const active = root.querySelector('[data-format][aria-current]');
		const selected = new URL(active.href).searchParams;
		const url = new URL(location.href);
		for (const key of ['format', 'card', 'base']) {
			if (selected.has(key)) url.searchParams.set(key, selected.get(key));
			else url.searchParams.delete(key);
		}
		if (url.href !== location.href) history.pushState(null, '', url);
	}

	function cancelNavigation() {
		const status = el('status');
		if (!root.hasAttribute('aria-busy') && !status.hasChildNodes()) return;
		pending?.abort();
		status.textContent = '';
		syncLocation();
	}

	function fromLocation(focus) {
		const params = new URLSearchParams(location.search);
		const key = sources(params.get('format'))?.dataset.list ?? lists[0].dataset.list;
		const id = sourceLink(key, params.get('card'))?.dataset.card;
		navigate(key, id, Number(params.get('base')) || null, false, focus);
	}

	root.addEventListener('click', event => {
		const link = event.target.closest('a[data-card], a[data-format]');
		if (!link || event.defaultPrevented || event.button || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
		event.preventDefault();
		if (link.hasAttribute('aria-current')) return cancelNavigation();
		const params = new URL(link.href).searchParams;
		const base = Number(params.get('base')) || null;
		navigate(params.get('format') || 'standard', params.get('card'), base, true, link.dataset.format ? 'format' : true);
	});
	window.addEventListener('popstate', () => fromLocation(true));
	function filter() {
		cancelNavigation();
		limit = 10;
		if (el('results').hidden) showBases();
		else results();
	}
	el('class').addEventListener('change', filter);
	el('order').addEventListener('change', filter);
	search.addEventListener('input', filter);
	search.addEventListener('keydown', event => {
		if (event.isComposing || !el('results').hidden) return;
		const first = el('bases').querySelector('button');
		if (event.key === 'ArrowDown') first?.focus();
		if (event.key === 'Enter' && search.value.trim()) first?.click();
	});
	el('more').onclick = () => {
		const index = limit;
		limit += 10;
		results(index);
		el('results').querySelectorAll('button')[index]?.focus();
	};
	el('dismiss').onclick = () => preview.close();
	preview.addEventListener('click', event => {
		if (event.target === preview) preview.close();
	});

	function missingArt(image) {
		if (image.tagName !== 'IMG') return;
		if (image.dataset.spare) {
			image.src = image.dataset.spare;
			delete image.dataset.spare;
			return;
		}
		const button = image.closest('.hsa-zoom');
		if (button) button.hidden = true;
		else if (image.parentElement === el('full')) image.replaceWith(node('p', 'Изображение недоступно.'));
		else image.hidden = true;
	}
	root.addEventListener('error', event => missingArt(event.target), true);
	for (const image of root.querySelectorAll('img[src]')) {
		if (image.complete && !image.naturalWidth) missingArt(image);
	}
	if (tree) remember(tree, 'top');
	initial?.remove();
	fromLocation(false);
})();
