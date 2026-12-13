// The supplied collection describes slots on the original 3200 × 2000 Arena sheets.
// Never infer mana, counts or slot locations from a player's name or a class alone.
(() => {
	'use strict';
	const root = document.querySelector('#mc-arena');
	const library = root?.querySelector('[data-library]');
	const feed = root?.querySelector('[data-feed]');
	if (!library || !feed || !window.HTMLDialogElement) return;
	const { decks } = JSON.parse(library.content.textContent);
	const picker = root.querySelector('.ah-controls select');
	const names = new Map(Array.from(picker.options, option => [option.value, option.text]));
	const runs = new Map();
	const host = 'https://api.kolodahs.ru/output/';
	for (const link of feed.content.children) {
		runs.set(link.href, { key: link.dataset.deck, label: link.dataset.caption, url: link.href });
	}
	const index = new Map();
	for (const [id, deck] of Object.entries(decks)) {
		const url = host + id + '.jpg';
		const live = runs.get(url);
		if (!names.has(deck.key) || (live && live.key !== deck.key)) continue;
		const number = (index.get(deck.key) || 0) + 1;
		index.set(deck.key, number);
		const label = live?.label || [names.get(deck.key) + ' №' + number, deck.result, deck.date].join(' · ');
		runs.set(url, { ...deck, url, label });
	}

	function el(tag, text, style) {
		const node = document.createElement(tag);
		if (text) node.textContent = text;
		if (style) node.className = style;
		return node;
	}
	function button(label, action) {
		const node = el('button', label);
		node.type = 'button';
		node.addEventListener('click', action);
		return node;
	}
	function dialog(title) {
		const box = el('dialog', '', 'ah-book');
		box.setAttribute('aria-label', title);
		const bar = el('div', '', 'ah-bar');
		bar.append(el('h2', title), button('Закрыть', () => box.close()));
		box.append(bar);
		root.append(box);
		return box;
	}

	function curve(cards) {
		const count = Array(8).fill(0);
		for (const [mana, copies] of cards) count[Math.min(7, mana)] += copies;
		return count;
	}

	function bars(cards, select) {
		const counts = curve(cards);
		const graph = el('div', '', select ? 'ah-curve' : 'ah-mini');
		const max = Math.max(...counts);
		counts.forEach((value, i) => {
			const label = i === 7 ? '7+' : String(i);
			const bar = select ? button('', () => select(i)) : el('span');
			const column = el('i');
			column.style.height = (value * (select ? 45 : 22) / max) + 'px';
			bar.append(column);
			if (!select) bar.append(label);
			if (select) {
				bar.prepend(el('b', String(value)));
				bar.append(label);
				bar.disabled = !value;
				bar.setAttribute('aria-label', label + ' маны, карт — ' + value);
			}
			graph.append(bar);
		});
		if (!select) {
			graph.setAttribute('aria-hidden', 'true');
			graph.title = 'Кривая маны от 0 до 7+';
		}
		return graph;
	}

	const list = dialog('Колоды на 12 побед');
	const filter = picker.cloneNode(true);
	filter.setAttribute('aria-label', 'Класс колоды');
	const results = el('div', '', 'ah-run-list');
	const latest = el('a', 'Лента всех забегов');
	const builder = el('a', 'Конструктор колод · нужен вход');
	builder.href = 'https://kolodahs.manacost.app/construct/index';
	builder.target = '_blank';
	builder.rel = 'noopener noreferrer';
	list.append(filter, latest, builder, results);
	function populate() {
		const key = filter.value;
		latest.href = '/arena-decks/' + (key === 'all' ? '' : '?arena_class=' + key);
		results.replaceChildren();
		for (const annotated of [true, false]) {
			const rows = Array.from(runs.values()).filter(run =>
				(key === 'all' || run.key === key) && Boolean(run.cards) === annotated);
			if (!rows.length) continue;
			results.append(el('h3', (annotated ? 'С разбором' : 'Из ленты') + ' · ' + rows.length));
			for (const run of rows) {
				const row = button('', () => open(run));
				row.append(el('span', run.label));
				if (run.cards) row.append(bars(run.cards));
				results.append(row);
			}
		}
		if (!results.children.length) results.append(el('p', 'Для этого класса пока нет колод.'));
	}
	filter.addEventListener('change', populate);
	function browse() {
		filter.value = picker.value;
		populate();
		list.showModal();
		list.scrollTop = 0;
		filter.focus();
	}

	// Crop by source slot, not by the index in the filtered/sorted view.
	function fragment(x, y, w, h) {
		const picture = el('span', '', 'ah-excerpt');
		picture.style.aspectRatio = w + '/' + h;
		picture.style.backgroundPosition = x * 100 / (3200 - w) + '% ' + y * 100 / (2000 - h) + '%';
		picture.style.backgroundSize = 320000 / w + '% auto';
		return picture;
	}
	function face(card, cols) {
		const width = cols === 7 ? 282 : 249;
		const height = cols === 7 ? 423 : 373;
		const art = fragment(52 + card.slot % cols * width, 272 + Math.floor(card.slot / cols) * height,
			width - 8, height - (cols === 7 ? 59 : 45));
		if (card.count > 1) art.append(el('b', '×' + card.count));
		return art;
	}

	function enlarge(cards, cols, index, url) {
		const zoom = dialog('Просмотр карты');
		zoom.classList.add('ah-zoom');
		zoom.style.setProperty('--sheet', 'url("' + url + '")');
		const item = el('div');
		item.setAttribute('aria-live', 'polite');
		function move(step) {
			index = (index + step + cards.length) % cards.length;
			const card = cards[index];
			item.replaceChildren(face(card, cols), (index + 1) + ' из ' + cards.length + ' · Мана ' + card.mana + ' · Копий ' + card.count);
		}
		const actions = el('div', '', 'ah-summary');
		actions.append(button('Предыдущая', () => move(-1)), button('Следующая', () => move(1)));
		zoom.append(item);
		if (cards.length > 1) zoom.append(actions);
		zoom.addEventListener('keydown', event => {
			if (event.key === 'ArrowLeft') move(-1);
			if (event.key === 'ArrowRight') move(1);
		});
		zoom.addEventListener('close', () => zoom.remove(), { once: true });
		move(0);
		zoom.showModal();
	}

	function cardsView(run) {
		const view = el('div');
		const label = el('b');
		label.setAttribute('role', 'status');
		const reset = button('Все карты', () => render(-1));
		const graph = bars(run.cards, render);
		const grid = el('div', '', 'ah-deck-grid');
		function render(cost) {
			const cards = run.cards.map(([mana, count], slot) => ({ slot, mana, count }))
				.filter(card => card.count && (cost < 0 || Math.min(7, card.mana) === cost))
				.sort((a, b) => a.mana - b.mana);
			const total = cards.reduce((sum, card) => sum + card.count, 0);
			label.textContent = (cost < 0 ? 'Кривая маны' : (cost === 7 ? '7+' : cost) + ' маны') + ' · Карт ' + total;
			reset.disabled = cost < 0;
			Array.from(graph.children).forEach((bar, i) => bar.setAttribute('aria-pressed', String(i === cost)));
			grid.replaceChildren();
			cards.forEach((card, index) => {
				const tile = button('', () => enlarge(cards, run.cols, index, run.url));
				tile.setAttribute('aria-label', 'Карта ' + (index + 1) + ', мана ' + card.mana + ', копий ' + card.count);
				tile.append(face(card, run.cols));
				grid.append(tile);
			});
		}
		const head = el('div', '', 'ah-summary');
		head.append(label, reset);
		view.append(head, graph, grid);
		render(-1);
		return view;
	}

	function open(run) {
		const box = dialog(run.label);
		const nav = el('div', '', 'ah-switch');
		const panel = el('div');
		const status = el('p', 'Загрузка колоды…');
		status.setAttribute('role', 'status');
		const source = el('a', 'Открыть файл');
		source.href = run.url;
		source.target = '_blank';
		source.rel = 'noopener noreferrer';
		box.append(nav, source, status, panel);
		box.addEventListener('close', () => box.remove(), { once: true });
		box.showModal();
		const original = el('a');
		original.href = run.url;
		original.dataset.hsLightbox = '';
		const image = el('img');
		image.alt = run.label;
		original.append(image);
		image.onerror = () => { status.textContent = 'Не удалось загрузить колоду. Попробуйте открыть файл отдельно.'; };
		image.onload = () => {
			if (!box.open) return;
			status.remove();
			const pages = new Map();
			if (image.naturalWidth === 3200 && image.naturalHeight === 2000) {
				box.style.setProperty('--sheet', 'url("' + run.url + '")');
				if (run.cards) pages.set('Карты', cardsView(run));
				const redraft = el('div', '', 'ah-redraft');
				for (const [label, y, height] of [['Сброшенные карты', 175, 880], ['Взятые карты', 1064, 882]]) {
					const group = el('div');
					group.append(el('h3', label), fragment(2054, y, 1105, height));
					redraft.append(group);
				}
				pages.set('Редрафт', redraft);
			}
			pages.set('Оригинал', original);
			function show(label) {
				panel.replaceChildren(pages.get(label));
				for (const tab of nav.children) tab.setAttribute('aria-pressed', String(tab.textContent === label));
			}
			for (const label of pages.keys()) nav.append(button(label, () => show(label)));
			show(pages.has('Карты') ? 'Карты' : 'Оригинал');
		};
		image.src = run.url;
	}

	function enhance() {
		for (const link of root.querySelectorAll('[data-current] [data-deck]')) {
			const run = runs.get(link.href);
			if (!run || run.key !== link.dataset.deck) continue;
			link.removeAttribute('data-hs-lightbox');
			link.setAttribute('aria-haspopup', 'dialog');
			if (run.cards && !link.querySelector('.ah-mini')) link.append(bars(run.cards));
		}
	}
	root.addEventListener('click', event => {
		if (event.ctrlKey || event.shiftKey || event.metaKey || event.altKey || event.defaultPrevented) return;
		const deck = event.target.closest('[data-deck]');
		if (deck && runs.has(deck.href) && deck.dataset.deck === runs.get(deck.href).key) {
			event.preventDefault();
			open(runs.get(deck.href));
		} else if (event.target.closest('.ah-runs .ah-bar a')) {
			event.preventDefault();
			browse();
		}
	});
	window.addEventListener('hashchange', enhance);
	window.addEventListener('pageshow', enhance);
	enhance();
})();
