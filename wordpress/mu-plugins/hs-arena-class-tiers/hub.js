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
		const key = panels.has(hash) ? hash : leader;
		if (selected !== key) {
			current.replaceChildren(...panels.get(key));
			selected = key;
		}
		picker.value = key;
		for (const row of root.querySelectorAll('[data-stat]')) {
			if (row.dataset.stat === key) row.setAttribute('aria-current', 'true');
			else row.removeAttribute('aria-current');
		}
		for (const link of [all, ...ranks.map(rank => rank.link)]) {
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

	// The ranking follows the groups on phones. Move focus with the visible profile.
	list.addEventListener('click', event => {
		const link = event.target.closest('[data-rank]');
		if (!link || event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
		if (!window.matchMedia('(max-width: 767px)').matches) return;
		event.preventDefault();
		showProfile(link);
	});

	// Keep the initial win-rate order, regardless of the metric selected in the ranking.
	const dialog = root.querySelector('dialog');
	const compare = controls.querySelector('[data-compare]');
	const inputs = Array.from(dialog.querySelectorAll('input'));
	const results = dialog.querySelector('.ah-results');
	function compareClasses() {
		const selectedKeys = inputs.filter(input => input.checked).map(input => input.value);
		for (const input of inputs) input.disabled = selectedKeys.length >= 3 && !input.checked;
		const chosen = ranks.filter(rank => selectedKeys.includes(rank.key));
		dialog.querySelector('[role="status"]').textContent = 'Выбрано ' + chosen.length + ' из 3';
		results.replaceChildren();
		for (const { link, labels, values } of chosen) {
			const result = document.createElement('a');
			result.href = link.hash;
			const title = document.createElement('b');
			title.textContent = link.querySelector('span').textContent;
			const stats = document.createElement('span');
			stats.textContent = 'Победы ' + labels.winrate + ' · 7+ побед ' + labels.seven;
			const note = document.createElement('small');
			note.textContent = 'Забеги ' + labels.drafts + ' · Выбор ' + labels.pick;
			if (values.drafts < Number(dialog.dataset.minimum)) note.textContent += ' · Мало данных';
			result.append(title, stats, note);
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
	selectClass();
	order();
})();
