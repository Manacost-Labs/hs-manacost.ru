(() => {
	'use strict';
	const root = document.getElementById('hs-assemble');
	const el = id => root.querySelector('#hsa-' + id);
	if (!root || !el('initial')) return;

	let tree = JSON.parse(el('initial').dataset.tree);
	let topSelection = tree;
	let pending;
	let limit = 6;
	let baseLimit = 6;
	const search = el('search');
	const slots = [el('first'), el('second')];
	const sides = ['Слева', 'Справа'];
	const selected = [null, null];
	const picker = el('picker');
	const find = el('find');
	let editing = 0;
	const catalog = el('catalog');
	const preview = el('preview');
	const current = () => tree.bases.find(card => card.dbf === tree.base);
	const normalize = name => name.trim().toLowerCase().replaceAll('ё', 'е');
	const percent = value => value == null ? 'нет данных' : value.toFixed(1).replace('.', ',') + '%';
	const matching = card => !el('class').value || card.class === 'NEUTRAL' || card.class === el('class').value;
	const node = (tag, text, cls) => {
		const item = document.createElement(tag);
		if (cls) item.className = cls;
		if (text) item.textContent = text;
		return item;
	};

	function artwork(card, lazy = false) {
		const image = node('img');
		image.alt = '';
		image.width = 404;
		image.height = 558;
		if (lazy) image.loading = 'lazy';
		image.referrerPolicy = 'no-referrer';
		image.src = root.dataset.art + encodeURIComponent(card.id) + '.png';
		return image;
	}

	function picture(card) {
		const button = node('button', '', 'hsa-zoom');
		button.type = 'button';
		button.setAttribute('aria-haspopup', 'dialog');
		button.setAttribute('aria-label', 'Увеличить карту «' + card.name + '»');
		button.append(artwork(card));
		button.onclick = () => {
			el('caption').textContent = card.name;
			el('full').replaceChildren(artwork(card));
			preview.showModal();
		};
		return button;
	}

	function galleryCard(card) {
		const button = node('button');
		button.type = 'button';
		button.dataset.id = card.dbf;
		button.append(artwork(card, true), node('span', card.name));
		return button;
	}

	function showBases() {
		const term = normalize(search.value);
		const list = el('bases');
		const bases = tree.bases.filter(card => matching(card) && normalize(card.name).includes(term));
		list.replaceChildren();
		for (const card of bases.slice(0, baseLimit)) {
			const button = galleryCard(card);
			button.className = 'hsa-base';
			button.onclick = () => {
				if (tree.base !== card.dbf) load(tree.format, tree.id, card.dbf);
				else {
					pending?.abort();
					el('status').textContent = '';
					showBoard();
				}
			};
			list.append(button);
		}
		if (!bases.length) list.append(node('p', 'Ничего не найдено. Измените запрос или класс.'));
		el('next').hidden = bases.length <= baseLimit;
	}

	function choicesOf(card) {
		return card.options.map(option => ({ ...option, card }));
	}

	function ability(option) {
		const text = node('p');
		const trigger = option.half === 'trigger';
		text.append(node(trigger ? 'mark' : 'span', option.trigger), ' ', node(trigger ? 'span' : 'mark', option.effect));
		return text;
	}

	function choice(option, summary) {
		const item = node('div', '', 'hsa-choice');
		const title = option.half === 'trigger' ? 'Заменить условие' : 'Заменить эффект';
		if (summary) item.append(picture(option.card));
		const info = node('div');
		info.append(node('b', summary ? option.card.name + ' · ' + title : title), ability(option));
		if (option.win == null) info.append(node('small', 'Нет данных об играх'));
		else {
			const label = percent(option.win) + ' побед · Выбрали в ' + percent(option.pick) + ' случаев';
			info.append(node('small', label + (option.low ? ' · Мало данных (' + option.picks + ')' : '')));
		}
		item.append(info);
		return item;
	}

	function results() {
		const output = el('results');
		const all = tree.donors.filter(matching).flatMap(choicesOf).filter(o => o.picks > 0);
		const byWin = el('order').value === 'win';
		all.sort((a, b) => Number(a.low) - Number(b.low) ||
			(byWin ? b.win - a.win || b.picks - a.picks : b.pick - a.pick || b.win - a.win));
		output.replaceChildren();
		el('more').hidden = limit >= all.length;
		if (!all.length) output.append(node('p', 'Для этого существа пока нет статистики выбора.'));
		for (const option of all.slice(0, limit)) output.append(choice(option, true));
	}

	function recommend() {
		const advice = el('advice');
		const groups = el('groups');
		const details = el('alternatives');
		groups.replaceChildren();
		advice.replaceChildren();
		advice.classList.remove('hsa-recommended');
		details.hidden = !selected.every(Boolean);
		const [effect, trigger] = tree.donors[0].options;
		const original = effect.trigger + ' ' + trigger.effect;
		if (details.hidden) {
			advice.append(node('strong', 'Способность в центре'), node('p', original));
			advice.append(node('small', 'С боковой карты можно взять одну часть — когда способность сработает или что она сделает.'));
			return;
		}
		const options = selected.map(choicesOf);
		const ranked = options.flat().filter(o => !o.low && o.win != null)
			.sort((a, b) => b.win - a.win || b.picks - a.picks);
		const best = ranked[0];
		if (best) {
			const half = best.half === 'trigger' ? 'условие' : 'эффект';
			const index = selected.indexOf(best.card);
			slots[index].parentElement.classList.add('hsa-pick');
			advice.classList.add('hsa-recommended');
			advice.append(node('strong', sides[index] + ' возьмите ' + half + ' карты «' + best.card.name + '»'));
			const result = ability(best);
			result.prepend(node('b', 'Стало — '));
			advice.append(node('small', 'Было — ' + original), result);
			const reason = ranked.length === 1 ? 'По остальным вариантам мало данных.' : 'Лучший результат среди вариантов с 10 и более выборами.';
			advice.append(node('small', percent(best.win) + ' побед · Выборов ' + best.picks.toLocaleString('ru-RU') + '. ' + reason));
		} else {
			advice.append(node('strong', 'Пока мало данных для совета'), node('p', 'Сравните, как изменится способность в каждом случае.'));
			details.open = true;
		}
		for (const [i, pair] of options.entries()) {
			const section = node('section');
			section.append(node('h3', sides[i] + ' · ' + selected[i].name));
			for (const option of pair) {
				const item = choice(option, false);
				if (option === best) {
					item.classList.add('hsa-winner');
					item.prepend(node('strong', 'Рекомендуем'));
				}
				section.append(item);
			}
			groups.append(section);
		}
		groups.append(node('small', 'Выделена новая часть способности. Процент выбора показывает, как часто игроки брали эту часть, когда видели карту.'));
	}

	function updatePair() {
		slots.forEach((slot, i) => {
			const card = selected[i];
			const panel = el(i ? 'right' : 'left');
			panel.replaceChildren();
			if (card) panel.append(picture(card), node('span', card.name));
			slot.textContent = card ? 'Сменить' : 'Выбрать карту';
			slot.setAttribute('aria-label', slot.textContent + ' ' + sides[i].toLowerCase());
			slot.parentElement.classList.remove('hsa-pick');
			slot.parentElement.classList.toggle('hsa-empty', !card);
		});
		el('step').textContent = selected.every(Boolean) ? 'Что выбрать?' : 'Какие карты предложили по бокам?';
		el('clear').hidden = !selected.some(Boolean);
		recommend();
	}

	function showBoard() {
		updateDate();
		const base = current();
		el('choose').hidden = true;
		el('board').hidden = false;
		el('current').replaceChildren(picture(base), node('span', base.name));
		el('overview').textContent = 'Все сочетания для «' + base.name + '»';
		el('stats').textContent = 'Частота появления — ' + percent(base.offer) + ' · Доля побед — ' + percent(base.win);
		el('all').open = el('alternatives').open = false;
		limit = 6;
		selected.fill(null);
		updatePair();
		el('step').focus({ preventScroll: true });
		el('step').scrollIntoView({ block: 'start' });
	}

	function matches() {
		const list = el('matches');
		const term = normalize(find.value);
		list.replaceChildren();
		const available = tree.donors.filter(card => matching(card) && normalize(card.name).includes(term));
		available.sort((a, b) => a.name.localeCompare(b.name, 'ru'));
		for (const card of available) {
			const button = galleryCard(card);
			button.disabled = selected[1 - editing] === card;
			if (button.disabled) button.append(node('small', 'Уже выбрана'));
			button.onclick = () => {
				selected[editing] = card;
				picker.close();
				updatePair();
				if (!selected[1 - editing]) slots[1 - editing].focus();
				else el('advice').scrollIntoView({ block: 'nearest' });
			};
			list.append(button);
		}
		if (!available.length) list.append(node('p', 'Ничего не найдено. Проверьте название или выбранный класс.'));
		list.scrollTop = 0;
	}

	function openPicker(index) {
		editing = index;
		el('title').textContent = 'Какая карта ' + sides[index].toLowerCase() + '?';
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

	function chooseBase() {
		tree = topSelection;
		updateDate();
		el('choose').hidden = false;
		el('board').hidden = true;
		search.value = '';
		baseLimit = 6;
		showBases();
	}

	function updateDate() {
		const age = Date.now() / 1000 - tree.time;
		const date = new Date(tree.time * 1000).toLocaleDateString('ru-RU', {timeZone: 'Europe/Moscow'});
		el('date').textContent = (tree.stale || age > 172800 ? 'Архивная выборка' : 'Данные') + ' на ' + date;
	}

	function refresh() {
		topSelection = tree;
		el('hero').hidden = !tree.dependent;
		el('class').value = '';
		if (picker.open) picker.close();
		if (preview.open) preview.close();
		chooseBase();
		for (const list of root.querySelectorAll('[data-list]')) {
			list.hidden = list.dataset.list !== tree.format;
			for (const link of list.children) {
				if (!list.hidden && link.dataset.card === tree.id) {
					link.setAttribute('aria-current', 'page');
					const name = link.querySelector('.hsa-name').textContent;
					el('source-art').replaceChildren(picture({ id: tree.id, name }));
					el('source').replaceChildren(node('small', 'Вы разыграли'), node('strong', name), node('span', tree.sourceText));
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

	async function load(format, card, base, back = false) {
		pending?.abort();
		const controller = new AbortController();
		pending = controller;
		const status = el('status');
		status.textContent = 'Загрузка…';
		el('tool').setAttribute('aria-busy', 'true');
		try {
			const url = root.dataset.url + [format, card, base].map(encodeURIComponent).join('/');
			const response = await fetch(url, { signal: controller.signal, credentials: 'omit' });
			if (!response.ok) throw new Error();
			const next = await response.json();
			if (pending !== controller || controller.signal.aborted) return;
			if (next.id !== card || next.format !== format || (base !== 'top' && next.base !== base)) throw new Error();
			tree = next;
			status.textContent = '';
			if (base !== 'top') {
				showBoard();
				return;
			}
			refresh();
			if (!back) {
				const link = new URL(location.href);
				link.searchParams.set('format', format);
				link.searchParams.set('card', card);
				history.pushState({ format, card }, '', link);
			}
			if (catalog.open) {
				catalog.open = false;
				catalog.querySelector('summary').focus();
			}
		} catch (error) {
			if (pending !== controller || controller.signal.aborted) return;
			status.textContent = 'Не удалось загрузить варианты. ';
			const retry = node('button', 'Повторить');
			retry.type = 'button';
			retry.onclick = () => load(format, card, base, back);
			status.append(retry);
			status.scrollIntoView({ block: 'nearest' });
		} finally {
			if (pending === controller) el('tool').removeAttribute('aria-busy');
		}
	}

	root.addEventListener('click', event => {
		const link = event.target.closest('a[data-card], a[data-format]');
		if (!link || event.defaultPrevented || event.button || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
		event.preventDefault();
		const params = new URL(link.href).searchParams;
		load(params.get('format'), params.get('card'), 'top');
	});
	history.replaceState({ format: tree.format, card: tree.id }, '', location.href);
	window.addEventListener('popstate', event => {
		if (event.state?.card) load(event.state.format, event.state.card, 'top', true);
	});
	function filterBases() {
		pending?.abort();
		el('status').textContent = '';
		baseLimit = 6;
		showBases();
	}
	el('class').addEventListener('change', filterBases);
	search.addEventListener('input', filterBases);
	el('change').onclick = () => { chooseBase(); search.focus(); };
	el('next').onclick = () => {
		const index = baseLimit;
		baseLimit += 12;
		showBases();
		el('bases').children[index]?.focus();
	};
	el('order').addEventListener('change', () => { limit = 6; results(); });
	el('all').addEventListener('toggle', () => { if (el('all').open) results(); });
	catalog.addEventListener('toggle', () => {
		catalog.querySelector('.hsa-change').textContent = catalog.open ? 'Свернуть' : 'Сменить карту';
	});
	el('more').onclick = () => { limit += 10; results(); };
	slots.forEach((slot, i) => { slot.onclick = () => openPicker(i); });
	el('close').onclick = () => picker.close();
	el('dismiss').onclick = () => preview.close();
	picker.addEventListener('keydown', event => {
		if (event.key === 'Escape') {
			event.preventDefault();
			picker.close();
		}
	});
	el('clear').onclick = () => {
		selected.fill(null);
		el('alternatives').open = false;
		updatePair();
		slots[0].focus();
	};
	find.addEventListener('input', matches);
	quickPick(find, el('matches'));
	quickPick(search, el('bases'));

	// Keep the card name and ability readable even with third-party images blocked.
	const missingArt = image => {
		if (image.tagName !== 'IMG') return;
		const button = image.closest('.hsa-zoom');
		if (button) button.hidden = true;
		else if (image.parentElement === el('full')) image.replaceWith(node('p', 'Изображение недоступно.'));
		else image.hidden = true;
	};
	root.addEventListener('error', event => missingArt(event.target), true);
	for (const image of root.querySelectorAll('img[src]')) {
		if (image.complete && !image.naturalWidth) missingArt(image);
	}
	refresh();
	el('initial').remove();
	el('tool').hidden = false;
})();
