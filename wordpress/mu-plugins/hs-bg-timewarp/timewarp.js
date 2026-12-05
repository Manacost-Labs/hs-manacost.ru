/*
 * /battleground/timewarp/ — filters, card details on hover or focus, and the statistics table.
 * The page is complete without this script: every card and its key numbers are in the tier lists.
 * The details and the table are built from the tiles' data attributes with DOM methods only.
 */
(function () {
	'use strict';

	var root = document.getElementById('hs-bg-timewarp');
	var tools = root && root.querySelector('[data-hs-bgt-tools]');
	if (!tools) {
		return;
	}

	var FILTERS = ['warp', 'type', 'cost', 'tribe'];
	var DEFAULTS = { warp: 'minor', type: '', cost: '', tribe: '', q: '', view: 'tiers' };
	var ALLOWED = /^[a-z0-9_]{0,20}$/i;
	var CARD_ID = /^[A-Za-z0-9_]{1,64}$/;
	var ART_BASE = /^https:\/\/art\.hearthstonejson\.com\//;
	var SVG = 'http://www.w3.org/2000/svg';
	var COLUMNS = [
		['tier', 'Тир', ''],
		['avg', 'Ср. место', 'Среднее итоговое место'],
		['top1', 'Топ-1', 'Доля первых мест'],
		['pick', 'Выбирают', 'Частота выбора'],
		['pop', 'Популярность', 'Доля партий с картой'],
		['games', 'Игр', 'Число игр с картой']
	];
	var TIERS = 'SABCDF';
	var state = readHash();
	var search = tools.querySelector('[data-hs-bgt-search]');
	var found = tools.querySelector('[data-hs-bgt-found]');
	var none = root.querySelector('[data-hs-bgt-none]');
	var artBase = root.getAttribute('data-art-base') || '';
	var cardBase = root.getAttribute('data-card-base') || '';

	// ---------- Formatting ----------

	function number(value) {
		var parsed = parseFloat(value);
		return isFinite(parsed) ? parsed : null;
	}

	function place(value) {
		return value === null ? '—' : value.toFixed(2).replace('.', ',');
	}

	function percent(value) {
		return value === null ? '—' : value.toFixed(1).replace('.', ',') + '%';
	}

	function count(value) {
		return value === null ? '—' : Math.round(value).toLocaleString('ru-RU');
	}

	function element(tag, className, text) {
		var node = document.createElement(tag);
		if (className) {
			node.className = className;
		}
		if (text !== undefined) {
			node.textContent = text;
		}
		return node;
	}

	function stats(card) {
		return {
			name: ((card.querySelector('.hs-bgt-card__name') || {}).textContent || '').trim(),
			id: card.getAttribute('data-card') || '',
			meta: card.getAttribute('data-meta') || '',
			tier: card.getAttribute('data-tier') || '',
			avg: number(card.getAttribute('data-avg')),
			top1: number(card.getAttribute('data-top1')),
			pick: number(card.getAttribute('data-pick')),
			pop: number(card.getAttribute('data-pop')),
			games: number(card.getAttribute('data-games')),
			dist: (card.getAttribute('data-dist') || '').split(',').map(number).filter(function (share) {
				return share !== null;
			})
		};
	}

	// Eight bars, first place on the left; the first four are the top half.
	function distribution(dist) {
		var svg = document.createElementNS(SVG, 'svg');
		var max = Math.max.apply(null, dist.concat(1));
		var label = dist.map(function (share, index) {
			return (index + 1) + ' место ' + percent(share);
		});
		svg.setAttribute('class', 'hs-bgt-dist');
		svg.setAttribute('viewBox', '0 0 62 24');
		svg.setAttribute('width', '62');
		svg.setAttribute('height', '24');
		svg.setAttribute('role', 'img');
		svg.setAttribute('aria-label', 'Итоговые места: ' + label.join(', '));
		dist.forEach(function (share, index) {
			var height = Math.max(1, Math.round(220 * share / max) / 10);
			var bar = document.createElementNS(SVG, 'rect');
			bar.setAttribute('x', String(index * 8));
			bar.setAttribute('y', String(24 - height));
			bar.setAttribute('width', '6');
			bar.setAttribute('height', String(height));
			bar.setAttribute('rx', '1');
			if (index < 4) {
				bar.setAttribute('class', 'is-top');
			}
			svg.appendChild(bar);
		});
		return svg;
	}

	// ---------- State in the address ----------

	function readHash() {
		var result = Object.assign({}, DEFAULTS);
		var params = new URLSearchParams(window.location.hash.slice(1));
		Object.keys(DEFAULTS).forEach(function (key) {
			var value = params.get(key);
			if (value === null) {
				return;
			}
			if (key === 'q') {
				result.q = value.slice(0, 60);
			} else if (ALLOWED.test(value)) {
				result[key] = value;
			}
		});
		if (result.warp !== 'minor' && result.warp !== 'major') {
			result.warp = DEFAULTS.warp;
		}
		if (result.view !== 'tiers' && result.view !== 'table') {
			result.view = DEFAULTS.view;
		}
		return result;
	}

	function writeHash() {
		var params = new URLSearchParams();
		Object.keys(DEFAULTS).forEach(function (key) {
			if (state[key] !== DEFAULTS[key]) {
				params.set(key, state[key]);
			}
		});
		var hash = params.toString();
		window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search + (hash ? '#' + hash : ''));
	}

	// ---------- Table ----------

	function sortButton(key, label, hint) {
		var button = element('button', 'hs-bgt-sort', label);
		button.type = 'button';
		button.setAttribute('data-hs-bgt-sort', key);
		if (hint) {
			button.title = hint;
		}
		return button;
	}

	function tableRow(card) {
		var data = stats(card);
		var row = element('tr', 'hs-bgt-row');
		['type', 'cost', 'tribes'].forEach(function (name) {
			row.setAttribute('data-' + name, card.getAttribute('data-' + name) || '');
		});
		row.hsSearch = card.hsSearch;
		row.setAttribute('data-sort-name', data.name.toLowerCase());
		var head = element('th', 'hs-bgt-table__card');
		head.scope = 'row';
		var link = element('a');
		if (CARD_ID.test(data.id) && ART_BASE.test(cardBase)) {
			link.href = cardBase + '512x/' + data.id + '.png';
			link.setAttribute('data-hs-lightbox', '');
			link.setAttribute('data-caption', data.name);
		}
		if (CARD_ID.test(data.id) && ART_BASE.test(artBase)) {
			var art = element('img');
			art.src = artBase + data.id + '.webp';
			art.alt = '';
			art.width = 40;
			art.height = 40;
			art.loading = 'lazy';
			art.decoding = 'async';
			link.appendChild(art);
		}
		var text = element('span');
		text.appendChild(element('span', 'hs-bgt-table__name', data.name));
		text.appendChild(element('span', 'hs-bgt-table__meta', data.meta));
		link.appendChild(text);
		head.appendChild(link);
		row.appendChild(head);
		var values = {
			tier: [String(TIERS.indexOf(data.tier)), data.tier],
			avg: [data.avg, place(data.avg)],
			top1: [data.top1, percent(data.top1)],
			pick: [data.pick, percent(data.pick)],
			pop: [data.pop, percent(data.pop)],
			games: [data.games, count(data.games)]
		};
		COLUMNS.forEach(function (column) {
			var value = values[column[0]];
			var tier = column[0] === 'tier';
			var cell = element('td', tier ? 'hs-bgt-table__tier hs-bgt-tier--' + data.tier.toLowerCase() : '', tier ? undefined : value[1]);
			if (tier) {
				cell.appendChild(element('span', 'hs-bgt-badge', value[1]));
			}
			cell.setAttribute('data-sort-' + column[0], value[0] === null ? '' : String(value[0]));
			row.appendChild(cell);
		});
		var dist = element('td', 'hs-bgt-table__dist');
		if (data.dist.length === 8) {
			dist.appendChild(distribution(data.dist));
		} else {
			dist.textContent = '—';
		}
		row.appendChild(dist);
		return row;
	}

	function buildTable(group) {
		var holder = group.querySelector('[data-hs-bgt-table]');
		if (!holder || holder.firstChild) {
			return;
		}
		var table = element('table');
		var caption = element('caption', 'screen-reader-text', holder.getAttribute('data-caption') || '');
		var headRow = element('tr');
		var first = element('th', 'hs-bgt-table__card');
		first.scope = 'col';
		first.appendChild(sortButton('name', 'Карта', ''));
		headRow.appendChild(first);
		COLUMNS.forEach(function (column) {
			var cell = element('th');
			cell.scope = 'col';
			if (column[0] === 'avg') {
				cell.setAttribute('aria-sort', 'ascending');
			}
			cell.appendChild(sortButton(column[0], column[1], column[2]));
			headRow.appendChild(cell);
		});
		var distHead = element('th', 'hs-bgt-table__dist', 'Места 1–8');
		distHead.scope = 'col';
		headRow.appendChild(distHead);
		var thead = element('thead');
		var tbody = element('tbody');
		thead.appendChild(headRow);
		group.querySelectorAll('.hs-bgt-card').forEach(function (card) {
			tbody.appendChild(tableRow(card));
		});
		table.appendChild(caption);
		table.appendChild(thead);
		table.appendChild(tbody);
		holder.appendChild(table);
	}

	function sortTable(button) {
		var key = button.getAttribute('data-hs-bgt-sort');
		var cell = button.closest('th');
		var table = cell.closest('table');
		var current = cell.getAttribute('aria-sort');
		var ascending = current ? current !== 'ascending' : (key === 'avg' || key === 'tier' || key === 'name');
		table.querySelectorAll('thead th').forEach(function (th) {
			th.removeAttribute('aria-sort');
		});
		cell.setAttribute('aria-sort', ascending ? 'ascending' : 'descending');
		var body = table.tBodies[0];
		var rows = Array.prototype.slice.call(body.rows);
		var value = function (row) {
			return key === 'name' ? row.getAttribute('data-sort-name') : row.querySelector('[data-sort-' + key + ']').getAttribute('data-sort-' + key);
		};
		rows.sort(function (a, b) {
			var left = value(a);
			var right = value(b);
			if (key === 'name') {
				return (ascending ? 1 : -1) * left.localeCompare(right, 'ru');
			}
			if (left === '' || right === '') {
				return left === right ? 0 : (left === '' ? 1 : -1);
			}
			return (ascending ? 1 : -1) * (parseFloat(left) - parseFloat(right));
		});
		rows.forEach(function (row) {
			body.appendChild(row);
		});
	}

	// ---------- Filters ----------

	function normalize(text) {
		return String(text || '').toLowerCase().replace(/ё/g, 'е').trim();
	}

	function matches(item) {
		if (state.type && item.getAttribute('data-type') !== state.type) {
			return false;
		}
		if (state.cost && item.getAttribute('data-cost') !== state.cost) {
			return false;
		}
		if (state.tribe && (' ' + item.getAttribute('data-tribes') + ' ').indexOf(' ' + state.tribe + ' ') === -1) {
			return false;
		}
		var query = normalize(state.q);
		return !query || (item.hsSearch || '').indexOf(query) !== -1;
	}

	function syncButtons() {
		FILTERS.concat('view').forEach(function (name) {
			tools.querySelectorAll('[data-hs-bgt-' + name + ']').forEach(function (button) {
				button.setAttribute('aria-pressed', String(button.getAttribute('data-hs-bgt-' + name) === state[name]));
			});
		});
		if (search && search.value !== state.q) {
			search.value = state.q;
		}
	}

	function apply() {
		var shown = 0;
		root.querySelectorAll('[data-hs-bgt-group]').forEach(function (group) {
			var active = group.getAttribute('data-hs-bgt-group') === state.warp;
			group.hidden = !active;
			if (!active) {
				return;
			}
			if (state.view === 'table') {
				buildTable(group);
			}
			group.querySelector('[data-hs-bgt-tiers]').hidden = state.view !== 'tiers';
			group.querySelector('[data-hs-bgt-table]').hidden = state.view !== 'table';
			group.querySelectorAll('[data-hs-bgt-tier]').forEach(function (tier) {
				var visible = 0;
				tier.querySelectorAll('.hs-bgt-card').forEach(function (card) {
					card.hidden = !matches(card);
					visible += card.hidden ? 0 : 1;
				});
				tier.hidden = visible === 0;
				shown += visible;
			});
			group.querySelectorAll('.hs-bgt-row').forEach(function (row) {
				row.hidden = !matches(row);
			});
		});
		if (found) {
			found.textContent = 'Показано карт: ' + shown;
		}
		if (none) {
			none.hidden = shown > 0;
		}
		syncButtons();
		writeHash();
	}

	tools.addEventListener('click', function (event) {
		var button = event.target.closest('button');
		if (!button) {
			return;
		}
		FILTERS.concat('view').forEach(function (name) {
			var value = button.getAttribute('data-hs-bgt-' + name);
			if (value !== null) {
				state[name] = value;
			}
		});
		apply();
	});

	if (search) {
		search.addEventListener('input', function () {
			state.q = search.value.slice(0, 60);
			apply();
		});
	}

	root.addEventListener('click', function (event) {
		var sort = event.target.closest('[data-hs-bgt-sort]');
		if (sort) {
			sortTable(sort);
			return;
		}
		if (event.target.closest('[data-hs-bgt-reset]')) {
			state = Object.assign({}, DEFAULTS, { warp: state.warp, view: state.view });
			apply();
			if (search) {
				search.focus();
			}
		}
	});

	// ---------- Card details on hover or keyboard focus ----------

	var tip = element('div', 'hs-bgt-tip');
	tip.id = 'hs-bgt-tip';
	tip.setAttribute('role', 'tooltip');

	function fillTip(card) {
		var data = stats(card);
		var list = element('dl');
		[
			['Тир', data.tier],
			['Среднее место', data.avg === null ? '' : place(data.avg)],
			['Топ-1', data.top1 === null ? '' : percent(data.top1)],
			['Выбирают', percent(data.pick)],
			['Популярность', data.pop === null ? '' : percent(data.pop)],
			['Игр', count(data.games)]
		].forEach(function (pair) {
			if (!pair[1] || pair[1] === '—') {
				return;
			}
			var item = element('div');
			item.appendChild(element('dt', '', pair[0]));
			item.appendChild(element('dd', '', pair[1]));
			list.appendChild(item);
		});
		var body = element('div', 'hs-bgt-tip__body');
		body.appendChild(element('p', 'hs-bgt-tip__name', data.name));
		body.appendChild(element('p', 'hs-bgt-tip__meta', data.meta));
		body.appendChild(list);
		if (data.dist.length === 8) {
			var chart = distribution(data.dist);
			chart.setAttribute('preserveAspectRatio', 'none');
			body.appendChild(element('p', 'hs-bgt-tip__label', 'Итоговые места: 1 → 8'));
			body.appendChild(chart);
		}
		tip.replaceChildren(body);
		if (CARD_ID.test(data.id) && ART_BASE.test(cardBase)) {
			// The full card with its text loads only when its details are asked for.
			var image = element('img', 'hs-bgt-tip__card');
			image.src = cardBase + '256x/' + data.id + '.png';
			image.alt = '';
			image.width = 256;
			image.height = 388;
			image.decoding = 'async';
			tip.insertBefore(image, body);
		}
	}

	function showTip(card) {
		if (tip.parentNode !== card) {
			fillTip(card);
			card.appendChild(tip);
		}
		var link = card.querySelector('.hs-bgt-card__link');
		if (link) {
			link.setAttribute('aria-describedby', tip.id);
		}
		card.classList.remove('is-tip-closed', 'is-tip-below');
		tip.style.setProperty('--hs-bgt-shift', '0px');
		if (tip.getBoundingClientRect().top < 72) {
			// No room above under the site header: show the details below the card.
			card.classList.add('is-tip-below');
		}
		var box = tip.getBoundingClientRect();
		var width = document.documentElement.clientWidth;
		var shift = 0;
		if (box.right > width - 8) {
			shift = width - 8 - box.right;
		} else if (box.left < 8) {
			shift = 8 - box.left;
		}
		tip.style.setProperty('--hs-bgt-shift', Math.round(shift) + 'px');
	}

	function cardOf(event) {
		return event.target.closest ? event.target.closest('.hs-bgt-card') : null;
	}

	if (window.matchMedia('(hover: hover)').matches) {
		root.addEventListener('mouseover', function (event) {
			var card = cardOf(event);
			if (card) {
				showTip(card);
			}
		});
	}
	root.addEventListener('focusin', function (event) {
		var card = cardOf(event);
		if (card) {
			showTip(card);
		}
	});
	root.addEventListener('keydown', function (event) {
		var card = event.key === 'Escape' ? cardOf(event) : null;
		if (card) {
			card.classList.add('is-tip-closed');
		}
	});

	// Russian and English names, searched without case and ё.
	root.querySelectorAll('.hs-bgt-card').forEach(function (card) {
		card.hsSearch = normalize(stats(card).name + ' ' + (card.getAttribute('data-en') || ''));
	});
	tools.hidden = false;
	root.classList.add('is-enhanced');
	apply();
})();
