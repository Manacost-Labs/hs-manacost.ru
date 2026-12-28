// Keep class selection in the fragment so cached HTML is identical for every reader.
(() => {
	'use strict';
	const root = document.querySelector('#mc-arena');
	const current = root?.querySelector('[data-current]');
	if (!current) return;

	const list = root.querySelector('ol');
	const sort = root.querySelector('.ah-ranking select');
	const controls = root.querySelector('.ah-controls');
	const picker = controls.querySelector('select');
	const all = controls.querySelector('[data-all]');
	const ranks = Array.from(list.querySelectorAll('[data-rank]'), link => ({
		link,
		key: link.dataset.rank,
		values: JSON.parse(link.dataset.values),
		labels: JSON.parse(link.dataset.labels),
	}));
	const leader = ranks[0].key;
	const panels = new Map([[leader, Array.from(current.children)]]);
	for (const template of root.querySelectorAll('template[data-panel]')) {
		panels.set(template.dataset.panel, Array.from(template.content.children));
	}
	picker.add(new Option('Все классы', 'all'));
	for (const { link, key } of ranks) {
		link.href = '#' + key;
		picker.add(new Option(link.querySelector('span').textContent, key));
	}

	let selected = leader;
	function selectClass() {
		const hash = location.hash.slice(1);
		// In-page anchors that are not classes: keep the reader's selection.
		const key = hash && !panels.has(hash) ? selected : hash || leader;
		if (selected !== key) {
			for (const modal of root.querySelectorAll('dialog[open]')) modal.close();
			current.replaceChildren(...panels.get(key));
			selected = key;
		}
		picker.value = key;
		for (const row of root.querySelectorAll('[data-stat]')) {
			if (row.dataset.stat === key) row.setAttribute('aria-current', 'true');
			else row.removeAttribute('aria-current');
		}
		for (const link of [all, ...controls.querySelectorAll('[data-pick]'), ...ranks.map(rank => rank.link)]) {
			if (link.hash === '#' + key) link.setAttribute('aria-current', 'true');
			else link.removeAttribute('aria-current');
		}
	}

	function order() {
		const metric = sort.value;
		const sorted = [...ranks].sort((a, b) => b.values[metric] - a.values[metric]);
		for (const { link, labels } of sorted) {
			link.querySelector('b').textContent = labels[metric];
			list.append(link.parentElement);
		}
	}

	function showProfile(link) {
		location.hash = link.hash;
		selectClass();
		const heading = current.querySelector('h2');
		heading.tabIndex = -1;
		heading.focus({ preventScroll: true });
		heading.scrollIntoView({ block: 'start' });
	}

	for (const { key, link } of ranks) {
		const cell = root.querySelector('[data-stat="' + key + '"] th');
		const jump = document.createElement('button');
		jump.type = 'button';
		jump.textContent = cell.textContent;
		jump.addEventListener('click', () => showProfile(link));
		cell.replaceChildren(jump);
	}

	// The ranking follows the groups on phones. Move focus with the visible profile.
	list.addEventListener('click', event => {
		const link = event.target.closest('[data-rank]');
		if (!link || event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
		if (!window.matchMedia('(max-width: 767px)').matches) return;
		event.preventDefault();
		showProfile(link);
	});

	// Keep the initial win-rate order, regardless of the metric selected in the ranking.
	const dialog = root.querySelector('dialog[data-minimum]');
	const compare = controls.querySelector('[data-compare]');
	const inputs = Array.from(dialog.querySelectorAll('input'));
	const results = dialog.querySelector('.ah-results');
	function compareClasses() {
		const selectedKeys = inputs.filter(input => input.checked).map(input => input.value);
		for (const input of inputs) input.disabled = selectedKeys.length >= 3 && !input.checked;
		const chosen = ranks.filter(rank => selectedKeys.includes(rank.key));
		dialog.querySelector('[role="status"]').textContent = 'Выбрано ' + chosen.length + ' из 3';
		results.replaceChildren();
		for (const { link, key, labels, values } of chosen) {
			const result = document.createElement('a');
			result.href = link.hash;
			result.className = 'ah-row';
			const face = controls.querySelector('[data-pick="' + key + '"] img')?.cloneNode();
			if (face) result.append(face);
			const main = document.createElement('span');
			const title = document.createElement('b');
			title.textContent = link.querySelector('span').textContent;
			const note = document.createElement('small');
			note.textContent = 'Забеги ' + labels.drafts + ' · Выбор ' + labels.pick;
			if (values.drafts < Number(dialog.dataset.minimum)) note.textContent += ' · Мало данных';
			main.append(title, note);
			result.append(main);
			for (const [label, value] of [['Победы', labels.winrate], ['7+ побед', labels.seven]]) {
				const stat = document.createElement('span');
				stat.className = 'ah-stat';
				const caption = document.createElement('small');
				caption.textContent = label;
				const figure = document.createElement('b');
				figure.textContent = value;
				stat.append(caption, figure);
				result.append(stat);
			}
			results.append(result);
		}
	}
	compare.hidden = typeof dialog.showModal !== 'function';
	compare.addEventListener('click', () => {
		compareClasses();
		dialog.showModal();
	});
	dialog.addEventListener('change', compareClasses);
	dialog.addEventListener('reset', event => {
		event.preventDefault();
		for (const input of inputs) input.checked = false;
		compareClasses();
	});
	results.addEventListener('click', event => {
		const link = event.target.closest('a');
		if (!link || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
		event.preventDefault();
		dialog.close();
		showProfile(link);
	});

	picker.addEventListener('change', () => { location.hash = picker.value; });
	window.addEventListener('hashchange', selectClass);
	window.addEventListener('pageshow', selectClass);
	sort.addEventListener('change', order);
	controls.hidden = false;
	sort.hidden = false;
	if (root.querySelector('[data-catalog]') && !compare.hidden) initDraft();
	selectClass();
	order();

	function initDraft() {
		const find = root.querySelector('[data-find]');
		const title = find.querySelector('h2');
		const search = find.querySelector('input');
		const matches = find.querySelector('.ah-matches');
		const catalog = root.querySelector('[data-catalog]').content;
		const entries = Array.from(catalog.children, node => ({
			node,
			name: node.querySelector('h3').textContent,
			stats: JSON.parse(node.dataset.stats),
			cards: Array.from(node.querySelectorAll('.hs-alg-tile__name'), el => el.textContent),
		}));
		const classes = new Map();
		const format = new Intl.NumberFormat('ru-RU', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
		const percent = value => value == null ? '—' : format.format(value) + '%';
		const normalize = value => value.toLowerCase().replace(/ё/g, 'е').replace(/[^а-яa-z0-9]/g, '');

		function element(tag, text) {
			const el = document.createElement(tag);
			if (text) el.textContent = text;
			return el;
		}

		function button(label, action, name, existing) {
			const el = existing || element('button', label);
			el.type = 'button';
			if (name) el.setAttribute('aria-label', label + ' ' + name);
			el.addEventListener('click', action);
			el.hidden = false;
			return el;
		}

		// Native search fields consume the first Escape to clear a nonempty query.
		search.addEventListener('keydown', event => {
			if (event.key === 'Escape' && !event.isComposing) {
				event.preventDefault();
				find.close();
			}
		});
		find.addEventListener('close', () => {
			if (find.open) return;
			search.oninput = null;
			matches.replaceChildren();
		});

		// Share one dialog for class selection, group search and a full draft.
		// Group rows show the legendary's art and its figures for the class; class rows its portrait.
		function line(option, key, action) {
			const row = button('', action);
			row.className = 'ah-row';
			const id = option.node?.dataset.entry;
			const art = id && /^[A-Za-z0-9_]+$/.test(id) ? 'https://art.hearthstonejson.com/v1/256x/' + id + '.webp'
				: root.querySelector('[data-pick="' + option.key + '"] img')?.src;
			if (art) {
				const image = element('img');
				image.className = 'ah-face';
				image.alt = '';
				image.width = 40;
				image.height = 40;
				image.loading = 'lazy';
				image.src = art;
				row.append(image);
			}
			const main = element('span');
			main.append(element('b', option.name));
			if (option.cards) main.append(element('small', option.cards.join(' · ')));
			row.append(main);
			if (key && option.stats?.[key]) {
				for (const [i, label] of ['Победы', 'Выбор'].entries()) {
					const stat = element('span');
					stat.className = 'ah-stat';
					stat.append(element('small', label), element('b', percent(option.stats[key][i])));
					row.append(stat);
				}
			}
			return row;
		}

		function choose(heading, options, apply, searchable = false, key = '') {
			title.textContent = heading;
			search.hidden = !searchable;
			search.value = '';
			const rows = options.map(option => {
				const row = line(option, key, () => {
					find.close();
					apply(option);
				});
				return { row, terms: [option.name, ...(option.cards || [])].map(normalize) };
			});
			search.oninput = () => {
				const query = normalize(search.value);
				const visible = rows.filter(item => item.terms.some(term => term.includes(query)));
				matches.replaceChildren(...visible.map(item => item.row));
				if (!visible.length) matches.append(element('p', 'Ничего не найдено'));
				matches.scrollTop = 0;
			};
			search.oninput();
			find.showModal();
			(searchable ? search : matches.firstElementChild).focus();
		}

		// A missing measurement or a tie cannot establish a unique leader.
		function leaders(picks, key, index) {
			if (picks.some(item => item.stats[key][index] == null)) return [];
			return [...picks].sort((a, b) => b.stats[key][index] - a.stats[key][index]);
		}

		function describe(picks, key) {
			if (picks.length < 2) return 'Выберите до трёх групп, предложенных на Арене.';
			const [first, second] = leaders(picks, key, 0);
			const [popular, next] = leaders(picks, key, 1);
			let text = 'По части групп нет данных о победах.';
			if (first) {
				const gap = Number((first.stats[key][0] - second.stats[key][0]).toFixed(6));
				if (!gap) text = 'У лидеров одинаковая доля побед.';
				else {
					text = first.name + ' — ' + percent(first.stats[key][0]) + ' побед. ';
					text += gap < 0.1 ? 'Разница меньше 0,1 п. п.' :
						'Отрыв от группы «' + second.name + '» — ' + format.format(gap) + ' п. п.';
				}
			}
			if (popular && popular.stats[key][1] > next.stats[key][1] &&
				(popular !== first || first.stats[key][0] === second.stats[key][0])) {
				text += ' Чаще выбирают группу «' + popular.name + '».';
			}
			return text;
		}

		function comparisonCard(item, key) {
			const card = item.node.cloneNode(true);
			const art = card.querySelector('.ah-cards > a');
			const stats = element('div');
			for (const [i, label] of ['Победы', 'Выбор'].entries()) {
				const value = item.stats[key][i];
				const line = element('div', label + ' ');
				line.append(element('b', percent(value)));
				if (value != null) {
					const meter = element('progress');
					meter.max = 100;
					meter.value = value;
					meter.setAttribute('aria-hidden', 'true');
					line.append(meter);
				}
				stats.append(line);
			}
			art.after(stats);
			card.append(card.querySelector('.hs-alg-group__panel'));
			return card;
		}

		function setup(key, section, pool) {
			const bar = section.querySelector('.ah-bar');
			const heading = bar.querySelector('h2');
			const grid = section.querySelector('.ah-grid');
			const toggle = button('Мой драфт', () => {
				if (key === 'all') selectFor();
				else if (draft.isConnected) {
					draft.remove();
					grid.hidden = false;
					heading.textContent = 'Легендарные группы';
					toggle.textContent = 'Мой драфт';
				} else render();
			}, '', bar.querySelector('[data-draft]'));
			// A cached panel from before server-rendered buttons can still load this script.
			if (!toggle.parentNode) {
				toggle.dataset.draft = '';
				bar.querySelector('a').before(toggle);
			}
			const picks = [];
			const draft = element('div');
			draft.className = 'ah-draft';
			const summary = element('div');
			summary.setAttribute('role', 'status');
			summary.tabIndex = -1;
			const slots = element('div');
			slots.className = 'ah-slots';
			const reset = button('Сбросить', () => {
				picks.length = 0;
				render();
			});
			draft.append(summary, slots, reset);

			function render() {
				heading.textContent = 'Сравнение групп';
				toggle.textContent = 'К обзору';
				grid.hidden = true;
				if (!draft.isConnected) section.append(draft);
				const available = pool.filter(item => !picks.includes(item));
				const pick = index => choose(index === picks.length ? 'Добавить группу' : 'Заменить группу', available, item => {
					picks[index] = item;
					render();
				}, true, key);
				summary.textContent = describe(picks, key);
				if (picks.length > 1) summary.append(element('small', 'У редких групп доля побед может заметно меняться. Число забегов по группам неизвестно.'));
				slots.replaceChildren();
				for (const [index, item] of picks.entries()) {
					const card = comparisonCard(item, key);
					const actions = element('div');
					actions.className = 'ah-summary';
					if (available.length) actions.append(button('Заменить', () => pick(index), item.name));
					actions.append(button('Убрать', () => {
						picks.splice(index, 1);
						render();
					}, item.name));
					card.append(actions);
					slots.append(card);
				}
				if (picks.length < 3 && available.length) slots.append(button('Добавить группу', () => pick(picks.length)));
				reset.hidden = !picks.length;
				summary.focus({ preventScroll: true });
				if (section.getBoundingClientRect().top < 80) section.scrollIntoView({ block: 'start' });
			}

			function enter(item) {
				if (item && !picks.includes(item)) {
					if (picks.length === 3) {
						choose('Какую группу заменить?', picks, old => {
							picks[picks.indexOf(old)] = item;
							render();
						});
						return;
					}
					picks.push(item);
				}
				render();
			}
			for (const group of grid.querySelectorAll('[data-group]')) {
				const item = pool.find(entry => entry.node.dataset.entry === group.dataset.group);
				if (!item) continue;
				const footer = group.querySelector('footer') || group;
				const action = button('Сравнить', () => key === 'all' ? selectFor(item) : enter(item), item.name, group.querySelector('footer button'));
				if (!action.parentNode) footer.append(action);
			}
			return enter;
		}

		root.addEventListener('arena:compare', event => {
			const { id, key } = event.detail;
			const item = entries.find(entry => entry.node.dataset.entry === id);
			if (!item) return;
			if (key === 'all') selectFor(item);
			else if (item.stats[key] && classes.has(key)) {
				location.hash = key;
				selectClass();
				classes.get(key).enter(item);
			}
		});

		function selectFor(item) {
			const options = Array.from(classes.values()).filter(option => !item || item.stats[option.key]);
			const open = option => {
				location.hash = option.key;
				selectClass();
				option.enter(item);
			};
			if (!options.length) return;
			if (options.length === 1) open(options[0]);
			else choose('Для какого класса сравнить группы?', options, open);
		}

		for (const { key, link } of ranks) {
			const pool = entries.filter(entry => entry.stats[key]);
			if (!pool.length) continue;
			pool.sort((a, b) => (b.stats[key][1] ?? -1) - (a.stats[key][1] ?? -1));
			const section = panels.get(key).find(node => node.matches('.ah-groups'));
			classes.set(key, { key, name: link.querySelector('span').textContent, enter: setup(key, section, pool) });
		}
		const allGroups = panels.get('all').find(node => node.matches('.ah-groups'));
		if (classes.size && allGroups.querySelector('.ah-grid')) {
			setup('all', allGroups, entries.filter(entry => ranks.some(rank => entry.stats[rank.key])));
		}
	}
})();
