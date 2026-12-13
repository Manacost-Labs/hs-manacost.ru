(() => {
	'use strict';
	const root = document.getElementById('hs-assemble');
	const el = id => root.querySelector('#hsa-' + id);
	if (!root || !el('catalog')) return;

	const initial = el('initial');
	let topSelection = initial ? JSON.parse(initial.dataset.tree) : null;
	let tree = topSelection;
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
		cover.replaceWith(artwork({ id }));
	}

	function observeCovers(list) {
		observer?.disconnect();
		for (const cover of list.querySelectorAll('.hsa-cover')) {
			if (observer) observer.observe(cover);
			else loadCover(cover);
		}
	}

	function artwork(card, lazy = false) {
		if (lazy) {
			const cover = node('span', '', 'hsa-cover');
			cover.dataset.id = card.id;
			return cover;
		}
		const image = node('img');
		image.alt = '';
		image.width = 404;
		image.height = 558;
		image.decoding = 'async';
		image.referrerPolicy = 'no-referrer';
		image.src = root.dataset.art + encodeURIComponent(card.id) + '.png';
		return image;
	}

	function picture(card) {
		const button = node('button', '', 'hsa-zoom');
		button.type = 'button';
		button.setAttribute('aria-haspopup', 'dialog');
		button.setAttribute('aria-label', 'Увеличить карту «' + card.name + '»');
		button.append(artwork(card, !!card.options));
		button.onclick = () => {
			el('caption').textContent = card.name;
			el('full').replaceChildren(artwork(card));
			preview.showModal();
		};
		return button;
	}

	function showBases() {
		const term = normalize(search.value);
		const list = el('bases');
		const bases = tree.bases.filter(card => matching(card) && normalize(card.name).includes(term));
		list.replaceChildren();
		for (const card of bases) {
			const button = node('button');
			button.type = 'button';
			button.dataset.id = card.dbf;
			button.append(artwork(card, true), node('span', card.name, 'hsa-name'), node('small', 'Выпадает ' + percent(card.offer)));
			button.onclick = () => navigate(format, tree.id, card.dbf);
			list.append(button);
		}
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

	function results() {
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
		output.replaceChildren();
		el('more').hidden = limit >= cards.length;
		if (!cards.length) {
			observer?.disconnect();
			output.append(node('p', term ? 'Ничего не найдено. Измените запрос или класс.' : 'Для этих карт пока нет статистики.'));
			return;
		}
		const heading = node('div', '', 'hsa-head');
		for (const text of ['Боковая карта', 'Способность после сборки', 'Выбор', 'Винрейт']) heading.append(node('span', text));
		output.append(heading, ...cards.slice(0, limit).map(donor));
		observeCovers(output);
	}

	function showPath(withBase) {
		const link = sourceLink(format, tree.id);
		const name = link.querySelector('.hsa-name').textContent;
		const path = el('path');
		const text = node('div');
		const heading = node('h2', withBase ? current().name : name);
		path.replaceChildren(picture({ id: tree.id, name }));
		if (withBase) {
			path.append(node('span', '→', 'hsa-arrow'), picture(current()));
			text.append(heading, node('small', name + ' · Выпадает ' + percent(current().offer)));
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
		if (!id || id !== tree?.id || key !== tree.format) el('class').value = '';
		catalog.hidden = !!id;
		el('tool').hidden = !id;
		for (const list of lists) list.hidden = list.dataset.list !== key;
		for (const link of root.querySelectorAll('[data-format]')) {
			const other = link.dataset.format;
			if (other === key) link.setAttribute('aria-current', 'page');
			else link.removeAttribute('aria-current');
			const url = new URL(link.href);
			if (id && sourceLink(other, id)) url.searchParams.set('card', id);
			else url.searchParams.delete('card');
			link.href = url;
		}
		el('date').hidden = !id;
		if (id) {
			tree = selection;
			if (base && !matching(current())) el('class').value = '';
			const age = Date.now() / 1000 - tree.time;
			const date = new Date(tree.time * 1000).toLocaleDateString('ru-RU', {timeZone: 'Europe/Moscow'});
			el('date').textContent = (tree.stale || age > 172800 ? 'Архив за ' : 'Данные на ') + date;
			showPath(!!base);
		} else {
			observeCovers(sources(key));
		}
		if (focus) {
			const target = id ? el('back') : sources(key).querySelector('a');
			target.focus({ preventScroll: true });
			root.scrollIntoView({ block: 'start' });
		}
	}

	async function read(key, id, base, signal) {
		const url = root.dataset.url + [key, id, base].map(encodeURIComponent).join('/');
		const response = await fetch(url, { signal, credentials: 'omit' });
		if (!response.ok) throw new Error();
		const data = await response.json();
		if (data.id !== id || data.format !== key || (base !== 'top' && data.base !== base)) throw new Error();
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
			let selection = null;
			if (id) {
				if (topSelection?.id !== id || topSelection.format !== key) {
					status.textContent = 'Загрузка…';
					const top = await read(key, id, 'top', controller.signal);
					if (controller.signal.aborted) return;
					topSelection = top;
				}
				selection = topSelection;
				if (base && !selection.bases.some(card => card.dbf === base)) base = null;
				if (base && selection.base !== base) {
					status.textContent = 'Загрузка…';
					selection = await read(key, id, base, controller.signal);
					if (controller.signal.aborted) return;
				}
			}
			status.textContent = '';
			render(key, selection, base, focus);
			if (push) {
				const url = new URL(location.href);
				if (key === 'standard') url.searchParams.delete('format');
				else url.searchParams.set('format', key);
				if (id) url.searchParams.set('card', id);
				else url.searchParams.delete('card');
				if (base) url.searchParams.set('base', base);
				else url.searchParams.delete('base');
				if (url.href !== location.href) history.pushState(null, '', url);
			}
		} catch (error) {
			if (controller.signal.aborted) return;
			status.textContent = 'Не удалось загрузить карты. ';
			const retry = node('button', 'Повторить');
			retry.type = 'button';
			retry.onclick = () => navigate(key, id, base, push);
			status.append(retry);
			status.scrollIntoView({ block: 'nearest' });
		} finally {
			if (pending === controller) root.removeAttribute('aria-busy');
		}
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
		const params = new URL(link.href).searchParams;
		navigate(params.get('format') || 'standard', params.get('card'));
	});
	window.addEventListener('popstate', () => fromLocation(true));
	function filter() {
		pending?.abort();
		el('status').textContent = '';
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
		results();
		el('results').querySelectorAll('button')[index]?.focus();
	};
	el('dismiss').onclick = () => preview.close();
	preview.addEventListener('click', event => {
		if (event.target === preview) preview.close();
	});

	function missingArt(image) {
		if (image.tagName !== 'IMG') return;
		const button = image.closest('.hsa-zoom');
		if (button) button.hidden = true;
		else if (image.parentElement === el('full')) image.replaceWith(node('p', 'Изображение недоступно.'));
		else image.hidden = true;
	}
	root.addEventListener('error', event => missingArt(event.target), true);
	for (const image of root.querySelectorAll('img[src]')) {
		if (image.complete && !image.naturalWidth) missingArt(image);
	}
	initial?.remove();
	fromLocation(false);
})();
