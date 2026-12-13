(() => {
	'use strict';
	const root = document.getElementById('hs-assemble');
	const el = id => root.querySelector('#hsa-' + id);
	if (!root || !el('initial')) return;

	let tree = JSON.parse(el('initial').dataset.tree);
	let pending;
	let compare = false;
	let limit = 6;
	let player = '';
	const search = el('search');
	const slots = [el('first'), el('second')];
	const selected = [null, null];
	const picker = el('picker');
	const find = el('find');
	let editing = 0;
	const normalize = name => name.trim().toLowerCase().replaceAll('ё', 'е');
	const narrow = window.matchMedia('(max-width: 700px)');
	const catalog = root.querySelector('details');
	const preview = el('preview');
	const current = () => tree.bases.find(card => card.dbf === tree.base);
	const percent = value => value == null ? 'Нет данных' : value.toFixed(1).replace('.', ',') + '%';
	const matching = card => !player || card.class === 'NEUTRAL' || card.class === player;
	const node = (tag, text, cls) => {
		const item = document.createElement(tag);
		if (cls) item.className = cls;
		if (text) item.textContent = text;
		return item;
	};

	function portrait(card) {
		const img = node('img');
		img.alt = '';
		img.dataset.crest = card.class.toLowerCase();
		img.width = img.height = 44;
		img.loading = 'lazy';
		img.referrerPolicy = 'no-referrer';
		img.src = 'https://art.hearthstonejson.com/v1/256x/' + card.id + '.webp';
		const badge = node('span', '', 'hsa-art');
		badge.append(img);
		if (card.cost != null) {
			const mana = node('span', String(card.cost));
			mana.setAttribute('aria-label', card.cost + ' маны');
			badge.append(mana);
		}
		return badge;
	}

	function showBases() {
		const term = normalize(search.value.trim());
		const list = el('bases');
		const bases = tree.bases.filter(card => matching(card) && normalize(card.name).includes(term));
		list.replaceChildren();
		for (const card of bases) {
			const button = node('button', '', 'hsa-base');
			button.type = 'button';
			button.dataset.id = card.dbf;
			button.dataset.art = card.id;
			button.setAttribute('aria-pressed', String(card.dbf === tree.base));
			const name = node('span', card.name);
			name.append(node('small', 'Выпадает ' + percent(card.offer)));
			button.append(portrait(card), name);
			button.addEventListener('click', () => load(tree.format, tree.id, card.dbf, player, 'base'));
			list.append(button);
		}
		if (!bases.length) list.append(node('p', 'Ничего не найдено. Измените запрос или класс.'));
	}

	function choicesOf(card) {
		return card.options.map(option => ({ ...option, card }));
	}

	function choiceRow(option, winner) {
		const row = node('article', '', 'hsa-choice' + (winner ? ' hsa-winner' : ''));
		const ability = node('p');
		const trigger = option.half === 'trigger';
		ability.append(node(trigger ? 'mark' : 'span', option.trigger), ' ', node(trigger ? 'span' : 'mark', option.effect));
		const info = node('div');
		const image = node('button', '', 'hsa-zoom');
		image.type = 'button';
		image.dataset.art = option.card.id;
		image.setAttribute('aria-label', 'Показать карту «' + option.card.name + '»');
		image.append(portrait(option.card));
		if (winner) info.append(node('strong', 'Рекомендуем', 'hsa-badge'));
		info.append(node('b', option.card.name + (trigger ? ' · Условие' : ' · Эффект')), ability);
		const numbers = node('div', '', 'hsa-numbers');
		if (option.win == null) {
			numbers.append(node('b', 'Нет данных'));
		} else {
			numbers.append(node('b', percent(option.win)), node('small', 'Винрейт'));
			numbers.append(node('b', percent(option.pick)), node('small', 'Выбор'));
			if (option.low) numbers.append(node('small', 'Мало данных (' + option.picks + ')', 'hsa-low'));
		}
		row.append(image, info, numbers);
		return row;
	}

	function results() {
		const output = el('results');
		const pool = tree.donors.filter(matching);
		const picked = selected.filter(Boolean);
		const all = pool.flatMap(choicesOf).filter(o => o.picks > 0);
		const byWin = el('order').value === 'win';
		all.sort((a, b) => Number(a.low) - Number(b.low) ||
			(byWin ? b.win - a.win || b.picks - a.picks : b.pick - a.pick || b.win - a.win));
		const shown = compare ? picked.flatMap(choicesOf) : all.slice(0, limit);
		const ranked = shown.filter(o => !o.low && o.win != null).sort((a, b) => b.win - a.win || b.picks - a.picks);
		output.replaceChildren();
		el('more').hidden = compare || limit >= all.length;
		const advice = el('advice');
		advice.hidden = true;
		advice.replaceChildren();
		if (compare && picked.length !== 2) return;
		if (compare && ranked.length) {
			const best = ranked[0];
			const half = best.half === 'trigger' ? 'условие' : 'эффект';
			const title = 'Возьмите ' + half + ' карты «' + best.card.name + '»';
			const reason = ranked.length === 1 ? 'Для остальных вариантов мало данных' : 'Лучший винрейт среди вариантов с 10 и более выборами';
			const evidence = percent(best.win) + ' побед · Выборов ' + best.picks.toLocaleString('ru-RU') + '. ' + reason + '.';
			advice.append(node('strong', title), node('span', best.trigger + ' ' + best.effect), node('small', evidence));
			advice.hidden = false;
		}
		if (!shown.length) output.append(node('p', 'Для этой основы пока нет статистики выбора.'));
		if (compare && !ranked.length) output.append(node('p', 'Недостаточно данных, чтобы рекомендовать вариант.'));
		for (const option of shown) output.append(choiceRow(option, compare && ranked[0] === option));
	}

	function updatePair() {
		slots.forEach((slot, i) => {
			const card = selected[i];
			const label = i ? 'Второе существо' : 'Первое существо';
			slot.replaceChildren();
			if (card) {
				const name = node('span', card.name);
				name.append(node('small', 'Заменить'));
				slot.append(portrait(card), name);
			} else slot.append(node('span', label), node('small', 'Выбрать'));
		});
		el('clear').hidden = !selected.some(Boolean);
		results();
	}

	function matches() {
		const list = el('matches');
		const term = normalize(find.value);
		list.replaceChildren();
		const available = tree.donors.filter(card => matching(card) && normalize(card.name).includes(term));
		available.sort((a, b) => a.name.localeCompare(b.name, 'ru'));
		for (const card of available) {
			const button = node('button');
			button.type = 'button';
			button.dataset.id = card.dbf;
			button.disabled = selected[1 - editing] === card;
			button.append(portrait(card), node('span', card.name));
			if (button.disabled) button.append(node('small', 'Уже выбрано'));
			button.onclick = () => {
				selected[editing] = card;
				picker.close();
				updatePair();
				if (!selected[1 - editing]) slots[1 - editing].focus();
				else (el('advice').hidden ? el('results') : el('advice')).scrollIntoView({ block: 'nearest' });
			};
			list.append(button);
		}
		if (!available.length) list.append(node('p', 'Ничего не найдено. Проверьте имя существа или выбранный класс.'));
		list.scrollTop = 0;
	}

	function openPicker(index) {
		editing = index;
		el('title').textContent = index ? 'Второе существо' : 'Первое существо';
		find.value = '';
		matches();
		picker.showModal();
		find.focus();
	}

	function quickPick(input, list) {
		input.addEventListener('keydown', event => {
			if (event.isComposing || !['Enter', 'ArrowDown'].includes(event.key)) return;
			const button = list.querySelector('button:enabled');
			if (!button) return;
			event.preventDefault();
			if (event.key === 'ArrowDown') button.focus();
			else if (input.value.trim()) button.click();
		});
	}

	function mode(pair) {
		compare = pair;
		el('best').setAttribute('aria-pressed', String(!pair));
		el('pair').setAttribute('aria-pressed', String(pair));
		el('offer').hidden = !pair;
		el('hint').hidden = pair;
		results();
	}

	function refresh() {
		const source = current();
		const age = Date.now() / 1000 - tree.time;
		const date = new Date(tree.time * 1000).toLocaleDateString('ru-RU', {timeZone: 'Europe/Moscow'});
		el('date').textContent = (tree.stale || age > 172800 ? 'Архивная выборка' : 'Данные') + ' на ' + date;
		el('hero').hidden = !tree.dependent;
		el('class').value = player;
		el('current').replaceChildren(portrait(source), source.name);
		el('stats').textContent = 'Винрейт основы ' + percent(source.win) + ' · Выпадает ' + percent(source.offer);
		search.value = '';
		limit = 6;
		showBases();
		if (picker.open) picker.close();
		selected.fill(null);
		updatePair();
		for (const list of root.querySelectorAll('[data-list]')) {
			list.hidden = list.dataset.list !== tree.format;
			for (const link of list.children) {
				if (!list.hidden && link.dataset.card === tree.id) {
					link.setAttribute('aria-current', 'page');
					const art = link.querySelector('img').cloneNode();
					art.loading = 'eager';
					const name = node('span', link.querySelector('.hsa-name').textContent);
					name.append(node('small', 'Карта с механикой «Собирает»'));
					el('source').replaceChildren(art, name);
				} else link.removeAttribute('aria-current');
			}
		}
		for (const link of root.querySelectorAll('[data-format]')) {
			const group = root.querySelector('[data-list="' + link.dataset.format + '"]');
			const match = [...group.children].find(a => a.dataset.card === tree.id);
			link.href = (match || group.firstElementChild).href;
			if (link.dataset.format === tree.format) link.setAttribute('aria-current', 'page');
			else link.removeAttribute('aria-current');
		}
	}

	function selectionUrl(format, card) {
		const link = new URL(location.href);
		link.searchParams.set('format', format);
		link.searchParams.set('card', card);
		return link;
	}

	async function load(format, card, base, hero, reason) {
		pending?.abort();
		const controller = new AbortController();
		pending = controller;
		const status = el('status');
		status.textContent = 'Загрузка…';
		el('tool').setAttribute('aria-busy', 'true');
		preview.hidden = true;
		try {
			const url = root.dataset.url + [format, card, base].map(encodeURIComponent).join('/');
			const response = await fetch(url, { signal: controller.signal, credentials: 'omit' });
			if (!response.ok) throw new Error();
			const next = await response.json();
			if (pending !== controller || controller.signal.aborted) return;
			if (next.id !== card || next.format !== format || (base !== 'top' && next.base !== base)) throw new Error();
			tree = next;
			player = next.dependent ? hero : '';
			refresh();
			if (reason === 'link') {
				history.pushState({ format, card }, '', selectionUrl(format, card));
				if (catalog.open) {
					catalog.open = false;
					catalog.querySelector('summary').focus();
				}
			}
			if (reason === 'base') {
				const active = narrow.matches ? el('current') : root.querySelector('.hsa-base[aria-pressed=true]');
				active?.focus({ preventScroll: true });
				active?.scrollIntoView({ block: narrow.matches ? 'start' : 'nearest' });
				preview.hidden = true;
			}
			status.textContent = '';
		} catch (error) {
			if (pending !== controller || controller.signal.aborted) return;
			el('class').value = player;
			status.textContent = 'Не удалось загрузить варианты. ';
			const retry = node('button', 'Повторить');
			retry.type = 'button';
			retry.onclick = () => load(format, card, base, hero, reason);
			status.append(retry);
		} finally {
			if (pending === controller) el('tool').removeAttribute('aria-busy');
		}
	}

	root.addEventListener('click', event => {
		const link = event.target.closest('a[data-card], a[data-format]');
		if (!link || event.defaultPrevented || event.button || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
		event.preventDefault();
		const params = new URL(link.href).searchParams;
		load(params.get('format'), params.get('card'), 'top', '', 'link');
	});
	history.replaceState({ format: tree.format, card: tree.id }, '', location.href);
	window.addEventListener('popstate', event => {
		if (event.state?.card) load(event.state.format, event.state.card, 'top', '', 'back');
	});
	el('class').addEventListener('change', event => {
		const hero = event.target.value;
		const base = tree.bases.find(card => !hero || card.class === hero || card.class === 'NEUTRAL');
		if (!base) {
			el('class').value = player;
			el('status').textContent = 'Для этого класса нет основ.';
		} else if (hero && current().class !== 'NEUTRAL' && current().class !== hero) {
			load(tree.format, tree.id, base.dbf, hero, 'class');
		} else {
			pending?.abort();
			el('status').textContent = '';
			player = hero;
			refresh();
		}
	});
	search.addEventListener('input', showBases);
	el('best').onclick = () => mode(false);
	el('pair').onclick = () => mode(true);
	el('order').addEventListener('change', () => { limit = 6; results(); });
	catalog.addEventListener('toggle', () => {
		catalog.querySelector('.hsa-change').textContent = catalog.open ? 'Свернуть' : 'Сменить карту';
	});
	el('more').onclick = () => { limit += 10; results(); };
	slots.forEach((slot, i) => { slot.onclick = () => openPicker(i); });
	el('close').onclick = () => picker.close();
	picker.addEventListener('keydown', event => {
		if (event.key === 'Escape') {
			event.preventDefault();
			picker.close();
		}
	});
	el('clear').onclick = () => {
		selected.fill(null);
		updatePair();
		slots[0].focus();
	};
	find.addEventListener('input', matches);
	quickPick(find, el('matches'));
	quickPick(search, el('bases'));

	function showPreview(target) {
		const box = target.getBoundingClientRect();
		const width = Math.min(220, innerWidth - 24);
		preview.src = 'https://art.hearthstonejson.com/v1/render/latest/ruRU/256x/' + (target.dataset.art || target.dataset.card) + '.png';
		preview.style.left = Math.max(12, Math.min(innerWidth - width - 12, box.right + 8)) + 'px';
		preview.style.top = Math.max(8, Math.min(innerHeight - 332, box.top - 120)) + 'px';
		preview.hidden = false;
	}
	for (const type of ['mouseover', 'focusin', 'click']) {
		root.addEventListener(type, event => {
			const target = event.target.closest('[data-card], [data-art]');
			if (type === 'click') {
				if (target?.classList.contains('hsa-zoom')) showPreview(target);
				else preview.hidden = true;
			} else if (target && !narrow.matches) showPreview(target);
		});
	}
	const hidePreview = () => { preview.hidden = true; };
	root.addEventListener('mouseout', hidePreview);
	root.addEventListener('focusout', hidePreview);
	window.addEventListener('scroll', hidePreview, true);
	document.addEventListener('keydown', event => { if (event.key === 'Escape') hidePreview(); });
	preview.addEventListener('error', hidePreview);
	const missingArt = img => {
		if (img.tagName !== 'IMG' || img === preview) return;
		if (!img.dataset.crest) {
			img.classList.add('hsa-missing');
			return;
		}
		img.src = root.dataset.crests + img.dataset.crest + '.webp';
		delete img.dataset.crest;
	};
	root.addEventListener('error', event => missingArt(event.target), true);
	for (const img of root.querySelectorAll('img[src]')) {
		if (img.complete && !img.naturalWidth) missingArt(img);
	}
	refresh();
	el('initial').remove();
	el('tool').hidden = false;
})();
