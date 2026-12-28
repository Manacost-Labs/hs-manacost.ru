// Browse the same validated snapshot as the overview and draft, including neutral groups.
(() => {
	'use strict';
	const root = document.querySelector('#mc-arena');
	const catalog = root?.querySelector('[data-catalog]');
	if (!catalog || !window.HTMLDialogElement) return;
	const picker = root.querySelector('.ah-controls select');
	const texts = JSON.parse(root.querySelector('[data-library]')?.content.textContent || '{}').texts || {};
	const normalize = value => value.toLowerCase().replace(/ё/g, 'е').replace(/[^а-яa-z0-9]/g, '');
	const entries = new Map(Array.from(catalog.content.children, node => {
		const name = node.querySelector('h3').textContent;
		const cards = Array.from(node.querySelectorAll('.hs-alg-tile__name'), el => el.textContent);
		return [node.dataset.entry, { node, name, cards, terms: [name, ...cards].map(normalize), stats: JSON.parse(node.dataset.stats) }];
	}));
	const percent = new Intl.NumberFormat('ru-RU', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
	const figure = value => value == null ? '—' : percent.format(value) + '%';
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
		const box = el('dialog', '', 'ah-browser');
		box.setAttribute('aria-label', title);
		const bar = el('div', '', 'ah-bar');
		bar.append(el('h2', title), button('Закрыть', () => box.close()));
		box.append(bar);
		root.append(box);
		return box;
	}

	const list = dialog('Легендарные группы');
	const search = el('input');
	search.type = 'search';
	search.placeholder = 'Поиск по названию любой карты';
	search.setAttribute('aria-label', search.placeholder);
	const filter = picker.cloneNode(true);
	filter.hidden = false;
	filter.setAttribute('aria-label', 'Класс группы');
	const order = el('select');
	order.setAttribute('aria-label', 'Сортировка групп');
	order.add(new Option('Частота выбора', '1'));
	order.add(new Option('Победы', '0'));
	const count = el('p');
	count.setAttribute('role', 'status');
	const results = el('div', '', 'ah-matches');
	const fields = el('div', '', 'ah-switch');
	fields.append(filter, order);
	list.append(search, fields, count, results);

	function figures(entry, key) {
		const [win, pick] = entry.stats[key];
		return 'Победы ' + figure(win) + ' · Выбор ' + figure(pick);
	}

	function description(id, mana) {
		const info = texts[id];
		if (!info) return el('p', 'Откройте карту, чтобы прочитать её текст.');
		const [baseCost, text, attack, health] = info;
		const note = el('p');
		const values = ['Мана ' + (mana || baseCost)];
		if (attack != null) values.push('Атака ' + attack);
		if (health != null) values.push('Здоровье ' + health);
		note.append(el('b', values.join(' · ')), el('br'), text);
		return note;
	}

	function detail(entry, key) {
		const box = dialog(entry.name);
		const group = entry.node.cloneNode(true);
		const id = group.dataset.entry;
		const cards = group.querySelector('.ah-cards');
		const legend = cards.querySelector('a');
		const head = el('div', '', 'ah-about');
		const stats = el('div');
		stats.append(el('b', picker.querySelector('option[value="' + key + '"]').textContent), el('p', figures(entry, key)), description(id));
		head.append(legend, stats);
		box.append(head);
		const panel = cards.querySelector('.hs-alg-group__panel');
		for (const tile of panel.querySelectorAll('[data-card]')) {
			tile.after(description(tile.dataset.card, tile.querySelector('.hs-alg-tile__cost').textContent));
		}
		box.append(panel, el('small', 'Тексты карт на 13 декабря 2026 года. Актуальный текст можно посмотреть на самой карте.'));
		const eligible = Array.from(picker.options).some(option => option.value !== 'all' && entry.stats[option.value]);
		if (eligible) {
			box.append(button('Сравнить в драфте', () => {
				box.close();
				list.close();
				root.dispatchEvent(new CustomEvent('arena:compare', { detail: { id, key } }));
			}));
		}
		box.addEventListener('close', () => box.remove(), { once: true });
		box.showModal();
	}

	function update() {
		const key = filter.value;
		const metric = Number(order.value);
		const query = normalize(search.value);
		const groups = Array.from(entries.values()).filter(entry =>
			entry.stats[key] && entry.terms.some(term => term.includes(query)));
		groups.sort((a, b) => (b.stats[key][metric] ?? -1) - (a.stats[key][metric] ?? -1));
		count.textContent = groups.length ? 'Найдено групп — ' + groups.length : 'Ничего не найдено';
		if (groups.length && !metric) count.textContent += '. У редких групп оценка побед менее надёжна.';
		results.replaceChildren();
		for (const entry of groups) {
			const row = button('', () => detail(entry, key));
			row.className = 'ah-row';
			const id = entry.node.dataset.entry;
			if (/^[A-Za-z0-9_]+$/.test(id)) {
				const art = el('img', '', 'ah-face');
				art.alt = '';
				art.width = 40;
				art.height = 40;
				art.loading = 'lazy';
				art.src = 'https://art.hearthstonejson.com/v1/256x/' + id + '.webp';
				row.append(art);
			}
			const main = el('span');
			main.append(el('b', entry.name), el('small', entry.cards.join(' · ')));
			row.append(main);
			for (const [i, label] of ['Победы', 'Выбор'].entries()) {
				const stat = el('span', '', 'ah-stat');
				stat.append(el('small', label), el('b', figure(entry.stats[key][i])));
				row.append(stat);
			}
			results.append(row);
		}
		results.scrollTop = 0;
	}
	search.addEventListener('input', update);
	search.addEventListener('keydown', event => {
		if (event.key === 'Escape' && !event.isComposing) {
			event.preventDefault();
			list.close();
		}
	});
	filter.addEventListener('change', update);
	order.addEventListener('change', update);
	function browse(key) {
		filter.value = key;
		order.value = '1';
		search.value = '';
		update();
		list.showModal();
		search.focus();
	}
	document.addEventListener('keydown', event => {
		if (event.key !== '/' || event.defaultPrevented || event.ctrlKey || event.altKey || event.metaKey ||
			document.querySelector('dialog[open]') || event.target.isContentEditable || event.target.closest('input,textarea,select')) return;
		event.preventDefault();
		browse('all');
	});

	function enhance() {
		for (const link of root.querySelectorAll('[data-current] .ah-groups .ah-bar a')) {
			let find = link.parentElement.querySelector('[data-search]');
			if (find && !find.hidden) continue;
			if (!find) {
				find = el('button', 'Найти карту');
				find.type = 'button';
				find.dataset.search = '';
				link.before(find);
			}
			find.title = 'Поиск по названию любой карты (клавиша /)';
			find.addEventListener('click', () => browse('all'));
			find.hidden = false;
		}
		for (const group of root.querySelectorAll('.ah-groups article')) {
			const entry = entries.get(group.dataset.group || group.dataset.entry);
			const heading = group.querySelector('h3');
			if (!entry || heading.querySelector('button')) continue;
			const title = button(entry.name, () => detail(entry, picker.value));
			title.setAttribute('aria-haspopup', 'dialog');
			title.title = 'Состав группы';
			heading.replaceChildren(title);
		}
	}
	const observer = new MutationObserver(enhance);
	observer.observe(root.querySelector('[data-current]'), { childList: true, subtree: true });
	enhance();

	// Keep the preview in the topmost dialog, out of the way of touch and pointer events.
	const preview = el('img', '', 'ah-peek');
	preview.alt = '';
	preview.hidden = true;
	let anchor;
	function hide() {
		anchor = null;
		preview.hidden = true;
	}
	function place() {
		if (!anchor) return;
		if (!anchor.isConnected || !anchor.getClientRects().length) return hide();
		const rect = anchor.getBoundingClientRect();
		const width = Math.min(210, window.innerHeight * 0.56);
		const height = width * 388 / 256;
		const left = rect.right + width + 12 < document.documentElement.clientWidth ? rect.right + 8 : rect.left - width - 8;
		if (left < 4) return hide();
		preview.style.width = width + 'px';
		preview.style.left = left + 'px';
		preview.style.top = Math.max(4, Math.min(rect.top + (rect.height - height) / 2, window.innerHeight - height - 4)) + 'px';
	}
	function peek(event) {
		const link = event.target.closest('.ah-groups a[data-hs-lightbox], .ah-browser a[data-hs-lightbox]');
		if (!link || link === anchor || !/^https:\/\/(?:art\.hearthstonejson\.com\/v1\/render\/latest\/ruRU\/512x\/\w+\.png$|api\.hs-manacost\.ru\/v1\/renders\/\w+\/normal_512\.webp\?)/.test(link.href)) return;
		anchor = link;
		(link.closest('dialog') || root).append(preview);
		preview.hidden = true;
		preview.src = link.href.replace('/512x/', '/256x/').replace('_512.webp', '_256.webp');
		place();
	}
	preview.onload = () => { if (anchor) preview.hidden = false; };
	preview.onerror = hide;
	root.addEventListener('pointerover', event => { if (event.pointerType === 'mouse') peek(event); });
	root.addEventListener('pointerout', event => { if (anchor && !anchor.contains(event.relatedTarget)) hide(); });
	root.addEventListener('focusin', event => { if (event.target.matches(':focus-visible')) peek(event); });
	root.addEventListener('focusout', hide);
	document.addEventListener('pointerdown', hide, true);
	document.addEventListener('keydown', event => { if (event.key === 'Escape' || event.key === 'Enter') hide(); }, true);
	window.addEventListener('scroll', place, true);
	window.addEventListener('resize', place);
})();
