/*
 * /battleground/heroes/ — filters, hero details, the hero window, keyboard moves, animations and
 * the table. The page is complete without this script: every hero and its key numbers are in the
 * tier list. Everything here is built from the tiles' data attributes with DOM methods only.
 * The slice switcher swaps the page in place (hs-soft-nav); everything here then starts again on the
 * new markup (all its listeners sit on elements of the page, so the old ones go with it).
 */
(function () {
	'use strict';

	// What was used last, a pointer or a key. Safari shows a focus given back after a click or a tap as
	// a keyboard one, so :focus-visible alone does not tell.
	var byPointer = false;
	document.addEventListener('pointerdown', function () {
		byPointer = true;
	}, true);
	document.addEventListener('keydown', function () {
		byPointer = false;
	}, true);

	function init() {

		var root = document.getElementById('hs-bg-heroes');
		var tools = root && root.querySelector('[data-hs-bgh-tools]');
		var group = root && root.querySelector('[data-hs-bgh-group]');
		if (!tools || !group) {
			return;
		}

		var DEFAULTS = { view: 'tiers', armor: '', tribe: [], q: '' };
		var TOKEN = /^[A-Za-z0-9_]{1,24}$/;
		var CARD_ID = /^[A-Za-z0-9_]{1,64}$/;
		var ART_BASE = /^https:\/\/art\.hearthstonejson\.com\/v1\/$/;
		var CARD_BASE = /^https:\/\/art\.hearthstonejson\.com\/v1\/bgs\/latest\/ruRU\/$/;
		var SVG = 'http://www.w3.org/2000/svg';
		var ARMOR = { low: [0, 10], mid: [11, 14], high: [15, 60] };
		var TRIBES = {
			BEAST: 'Звери',
			DEMON: 'Демоны',
			DRAGON: 'Драконы',
			ELEMENTAL: 'Элементали',
			MECHANICAL: 'Механизмы',
			MURLOC: 'Мурлоки',
			NAGA: 'Наги',
			PIRATE: 'Пираты',
			QUILBOAR: 'Свинобразы',
			UNDEAD: 'Нежить',
			ABERRATION: 'Аберрации'
		};
		var ICONS = {
			BEAST: 'tribe-beast.webp',
			DEMON: 'tribe-demon.webp',
			DRAGON: 'tribe-dragon.webp',
			ELEMENTAL: 'tribe-elemental.webp',
			MECHANICAL: 'tribe-mech.webp',
			MURLOC: 'tribe-murloc.webp',
			NAGA: 'tribe-naga.webp',
			PIRATE: 'tribe-pirate.webp',
			QUILBOAR: 'tribe-quilboar.webp',
			UNDEAD: 'tribe-undead.webp',
			ABERRATION: 'tribe-aberration.webp'
		};
		var COLUMNS = [
			['tier', 'Тир', ''],
			['avg', 'Ср. место', 'Среднее итоговое место'],
			['top1', 'Топ-1', 'Доля первых мест'],
			['top4', 'Топ-4', 'Доля мест с 1-го по 4-е'],
			['pick', 'Выбирают', 'Частота выбора'],
			['armor', 'Броня', 'Броня героя']
		];
		var TIERS = ['S', 'A', 'B', 'C', 'D', 'F'];
		var calm = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
		var search = tools.querySelector('[data-hs-bgh-search]');
		var armorSelect = tools.querySelector('[data-hs-bgh-armor]');
		var found = tools.querySelector('[data-hs-bgh-found]');
		var reset = tools.querySelector('.hs-bgh-reset');
		var none = root.querySelector('[data-hs-bgh-none]');
		var tiersBox = group.querySelector('[data-hs-bgh-tiers]');
		var tableBox = group.querySelector('[data-hs-bgh-table]');
		var artBase = root.getAttribute('data-art-base') || '';
		var cardBase = root.getAttribute('data-card-base') || '';
		var assetBase = root.getAttribute('data-asset-base') || '';
		var total = tiersBox ? tiersBox.getAttribute('data-total') : '';
		var ready = false;
		var state;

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

		function plural(value, one, few, many) {
			var last = value % 10;
			var teen = value % 100 >= 11 && value % 100 <= 14;
			return last === 1 && !teen ? one : (last >= 2 && last <= 4 && !teen ? few : many);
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

		function image(src, className, width, height) {
			var node = element('img', className);
			node.src = src;
			node.alt = '';
			node.width = width;
			node.height = height;
			node.decoding = 'async';
			return node;
		}

		function normalize(text) {
			return String(text || '').toLowerCase().replace(/ё/g, 'е').trim();
		}

		function art(id, size) {
			return CARD_ID.test(id) && ART_BASE.test(artBase) ? artBase + size + 'x/' + id + '.webp' : '';
		}

		function render(id) {
			return CARD_ID.test(id) && CARD_BASE.test(cardBase) ? cardBase + '256x/' + id + '.png' : '';
		}

		function keysOf(card) {
			var raw = card.getAttribute('data-keys');
			if (!raw) {
				return [];
			}
			try {
				var parsed = JSON.parse(raw);
				return Array.isArray(parsed) ? parsed.filter(function (minion) {
					return minion && typeof minion.id === 'string' && CARD_ID.test(minion.id) && typeof minion.n === 'string';
				}).slice(0, 3) : [];
			} catch (error) {
				return [];
			}
		}

		function stats(card) {
			return {
				name: card.getAttribute('data-name') || '',
				en: card.getAttribute('data-en') || '',
				id: card.getAttribute('data-hero') || '',
				tier: card.getAttribute('data-tier') || '',
				rank: number(card.getAttribute('data-rank')),
				avg: number(card.getAttribute('data-avg')),
				top1: number(card.getAttribute('data-top1')),
				top4: number(card.getAttribute('data-top4')),
				pick: number(card.getAttribute('data-pick')),
				armor: number(card.getAttribute('data-armor')),
				power: {
					hq: card.dataset.powerHq,
					id: card.getAttribute('data-power') || '',
					name: card.getAttribute('data-power-name') || '',
					text: card.getAttribute('data-power-text') || '',
					cost: number(card.getAttribute('data-power-cost'))
				},
				keys: keysOf(card),
				build: (card.getAttribute('data-build') || '').split(' ').filter(function (tribe) {
					return TRIBES[tribe];
				}),
				dist: (card.getAttribute('data-dist') || '').split(',').map(number).filter(function (share) {
					return share !== null;
				})
			};
		}

		function buildLabel(build) {
			return build.map(function (tribe) {
				return TRIBES[tribe];
			}).join(' и ');
		}

		// Eight bars, first place on the left; the first four are the top half.
		function distribution(dist, width, height) {
			var svg = document.createElementNS(SVG, 'svg');
			var max = Math.max.apply(null, dist.concat(1));
			svg.setAttribute('class', 'hs-bgh-dist');
			svg.setAttribute('viewBox', '0 0 62 24');
			svg.setAttribute('width', String(width || 62));
			svg.setAttribute('height', String(height || 24));
			svg.setAttribute('role', 'img');
			svg.setAttribute('aria-label', 'Итоговые места: ' + dist.map(function (share, index) {
				return (index + 1) + ' место ' + percent(share);
			}).join(', '));
			dist.forEach(function (share, index) {
				var bar = document.createElementNS(SVG, 'rect');
				var barHeight = Math.max(1, Math.round(220 * share / max) / 10);
				bar.setAttribute('x', String(index * 8));
				bar.setAttribute('y', String(24 - barHeight));
				bar.setAttribute('width', '6');
				bar.setAttribute('height', String(barHeight));
				bar.setAttribute('rx', '1');
				if (index < 4) {
					bar.setAttribute('class', 'is-top');
				}
				svg.appendChild(bar);
			});
			return svg;
		}

		// ---------- State in the address ----------

		function emptyState(view) {
			return { view: view, armor: '', tribe: [], q: '' };
		}

		function readHash() {
			var result = emptyState(DEFAULTS.view);
			var params = new URLSearchParams(window.location.hash.slice(1));
			var view = params.get('view');
			var armor = params.get('armor');
			result.view = view === 'table' ? 'table' : DEFAULTS.view;
			result.armor = armor && ARMOR[armor] ? armor : '';
			result.tribe = (params.get('tribe') || '').split(',').filter(function (value) {
				return TOKEN.test(value) && TRIBES[value];
			}).slice(0, 12);
			result.q = (params.get('q') || '').slice(0, 60);
			return result;
		}

		function writeHash() {
			var params = new URLSearchParams();
			if (state.view !== DEFAULTS.view) {
				params.set('view', state.view);
			}
			if (state.armor) {
				params.set('armor', state.armor);
			}
			if (state.tribe.length) {
				params.set('tribe', state.tribe.join(','));
			}
			if (state.q) {
				params.set('q', state.q);
			}
			var hash = params.toString();
			var next = window.location.pathname + window.location.search + (hash ? '#' + hash : '');
			if (next !== window.location.pathname + window.location.search + window.location.hash) {
				window.history.replaceState(window.history.state, '', next);
			}
		}

		function filtering() {
			return Boolean(state.armor || state.tribe.length || state.q);
		}

		// ---------- Filters ----------

		function searchText(item) {
			if (item.hsSearch === undefined) {
				// Built on first use: hero, hero power and key minions, without case and ё.
				var data = stats(item);
				item.hsSearch = normalize([data.name, data.en, data.power.name, data.power.text, buildLabel(data.build)].concat(data.keys.map(function (minion) {
					return minion.n;
				})).join(' '));
			}
			return item.hsSearch;
		}

		function matches(item) {
			if (state.armor) {
				var armor = number(item.getAttribute('data-armor'));
				var range = ARMOR[state.armor];
				if (armor === null || armor < range[0] || armor > range[1]) {
					return false;
				}
			}
			if (state.tribe.length) {
				var build = (item.getAttribute('data-build') || '').split(' ');
				var hit = build.some(function (tribe) {
					return state.tribe.indexOf(tribe) !== -1;
				});
				if (!hit) {
					return false;
				}
			}
			var query = normalize(state.q);
			return !query || searchText(item).indexOf(query) !== -1;
		}

		function syncControls() {
			tools.querySelectorAll('[data-hs-bgh-view]').forEach(function (button) {
				button.setAttribute('aria-pressed', String(button.getAttribute('data-hs-bgh-view') === state.view));
			});
			tools.querySelectorAll('[data-hs-bgh-tribe]').forEach(function (button) {
				button.setAttribute('aria-pressed', String(state.tribe.indexOf(button.getAttribute('data-hs-bgh-tribe')) !== -1));
				// With a choice made, the other icons of the group fade back.
				button.parentNode.classList.toggle('is-filtered', state.tribe.length > 0);
			});
			if (armorSelect && armorSelect.value !== state.armor) {
				armorSelect.value = state.armor;
				if (armorSelect.value !== state.armor) {
					state.armor = '';
				}
			}
			if (search && search.value !== state.q) {
				search.value = state.q;
			}
			if (reset) {
				reset.hidden = !filtering();
			}
		}

		// FLIP: heroes keep their place on screen and glide to the new one; new heroes fade in.
		function positions() {
			var map = new Map();
			if (!ready || calm || state.view !== 'tiers') {
				return map;
			}
			group.querySelectorAll('.hs-bgh-card:not([hidden])').forEach(function (card) {
				var box = card.getBoundingClientRect();
				if (box.bottom > -200 && box.top < window.innerHeight + 200) {
					map.set(card, box);
				}
			});
			return map;
		}

		function glide(before) {
			if (!ready || calm || state.view !== 'tiers' || typeof Element.prototype.animate !== 'function') {
				return;
			}
			var shown = 0;
			group.querySelectorAll('.hs-bgh-card:not([hidden])').forEach(function (card) {
				var box = card.getBoundingClientRect();
				if (box.bottom < -200 || box.top > window.innerHeight + 200) {
					return;
				}
				var old = before.get(card);
				if (old) {
					var dx = old.left - box.left;
					var dy = old.top - box.top;
					if (dx || dy) {
						card.animate([{ transform: 'translate(' + dx + 'px,' + dy + 'px)' }, { transform: 'none' }], { duration: 180, easing: 'cubic-bezier(.2,.7,.2,1)' });
					}
				} else {
					card.animate([{ opacity: 0, transform: 'scale(.9)' }, { opacity: 1, transform: 'none' }], { duration: 160, delay: Math.min(shown++, 8) * 10, easing: 'ease-out', fill: 'backwards' });
				}
			});
		}

		function filterTiers() {
			var shown = 0;
			group.querySelectorAll('[data-hs-bgh-tier]').forEach(function (tier) {
				var visible = 0;
				tier.querySelectorAll('.hs-bgh-card').forEach(function (card) {
					var hide = !matches(card);
					if (card.hidden !== hide) {
						card.hidden = hide;
					}
					visible += hide ? 0 : 1;
				});
				if (tier.hidden !== (visible === 0)) {
					tier.hidden = visible === 0;
				}
				shown += visible;
			});
			group.querySelectorAll('.hs-bgh-row').forEach(function (row) {
				row.hidden = !matches(row);
			});
			return shown;
		}

		function showView() {
			if (state.view === 'table') {
				buildTable();
			}
			if (tiersBox.hidden !== (state.view !== 'tiers')) {
				tiersBox.hidden = state.view !== 'tiers';
				tableBox.hidden = state.view !== 'table';
				(state.view === 'tiers' ? tiersBox : tableBox).classList.add('is-switching');
			}
		}

		function apply(typing) {
			// While typing, cards only appear and disappear: no layout read for the glide.
			var before = typing ? new Map() : positions();
			showView();
			var shown = filterTiers();
			if (found) {
				found.textContent = 'Показано ' + shown + ' ' + plural(shown, 'герой', 'героя', 'героев');
			}
			if (none) {
				none.hidden = shown > 0;
			}
			syncControls();
			writeHash();
			if (!typing) {
				glide(before);
			}
		}

		tools.addEventListener('click', function (event) {
			var button = event.target.closest('button');
			if (!button) {
				return;
			}
			var view = button.getAttribute('data-hs-bgh-view');
			if (view === 'tiers' || view === 'table') {
				state.view = view;
			}
			var tribe = button.getAttribute('data-hs-bgh-tribe');
			if (tribe && TRIBES[tribe]) {
				var at = state.tribe.indexOf(tribe);
				if (at === -1) {
					state.tribe.push(tribe);
				} else {
					state.tribe.splice(at, 1);
				}
			}
			apply(false);
		});

		if (armorSelect) {
			armorSelect.addEventListener('change', function () {
				state.armor = ARMOR[armorSelect.value] ? armorSelect.value : '';
				apply(false);
			});
		}

		if (search) {
			search.addEventListener('input', function () {
				state.q = search.value.slice(0, 60);
				apply(true);
			});
		}

		root.addEventListener('click', function (event) {
			var sort = event.target.closest('[data-hs-bgh-sort]');
			if (sort) {
				sortTable(sort);
				return;
			}
			var open = event.target.closest('[data-hs-bgh-open]');
			if (open) {
				var card = open.closest('.hs-bgh-card, .hs-bgh-row');
				if (card) {
					openWindow(card.hsCard || card);
				}
				return;
			}
			if (event.target.closest('[data-hs-bgh-reset]')) {
				state = emptyState(state.view);
				apply(false);
				if (search) {
					search.focus();
				}
			}
		});

		// ---------- Table ----------

		function sortButton(key, label, hint) {
			var button = element('button', 'hs-bgh-sort', label);
			button.type = 'button';
			button.setAttribute('data-hs-bgh-sort', key);
			if (hint) {
				button.title = hint;
			}
			return button;
		}

		function rowHead(data) {
			var head = element('th', 'hs-bgh-table__card');
			head.scope = 'row';
			var open = element('button', 'hs-bgh-table__open');
			open.type = 'button';
			open.setAttribute('data-hs-bgh-open', '');
			open.setAttribute('aria-haspopup', 'dialog');
			var src = art(data.id, 256);
			if (src) {
				var frame = element('span', 'hs-bgh-table__art');
				var portrait = image(src, '', 256, 256);
				portrait.loading = 'lazy';
				frame.appendChild(portrait);
				open.appendChild(frame);
			}
			var text = element('span');
			text.appendChild(element('span', 'hs-bgh-table__name', data.name));
			if (data.build.length) {
				text.appendChild(element('span', 'hs-bgh-table__meta', 'Сборка: ' + buildLabel(data.build)));
			}
			open.appendChild(text);
			head.appendChild(open);
			return head;
		}

		function tableRow(card) {
			var data = stats(card);
			var row = element('tr', 'hs-bgh-row');
			['armor', 'build', 'name', 'en', 'power-name', 'power-text', 'keys'].forEach(function (name) {
				var value = card.getAttribute('data-' + name);
				if (value !== null) {
					row.setAttribute('data-' + name, value);
				}
			});
			row.hsCard = card;
			row.setAttribute('data-sort-name', data.name.toLowerCase());
			row.appendChild(rowHead(data));
			var values = {
				tier: [String(TIERS.indexOf(data.tier)), data.tier],
				avg: [data.avg, place(data.avg)],
				top1: [data.top1, percent(data.top1)],
				top4: [data.top4, percent(data.top4)],
				pick: [data.pick, percent(data.pick)],
				armor: [data.armor, data.armor === null ? '—' : String(data.armor)]
			};
			COLUMNS.forEach(function (column) {
				var value = values[column[0]];
				var tier = column[0] === 'tier';
				var cell = element('td', tier ? 'hs-bgh-table__tier hs-bgh-tier--' + data.tier.toLowerCase() : '', tier ? undefined : value[1]);
				if (tier && TIERS.indexOf(data.tier) !== -1) {
					var badge = image(assetBase + 'tier-' + data.tier.toLowerCase() + '.webp', 'hs-bgh-badge', 80, 80);
					badge.alt = data.tier;
					cell.appendChild(badge);
				}
				cell.setAttribute('data-sort-' + column[0], value[0] === null ? '' : String(value[0]));
				row.appendChild(cell);
			});
			var dist = element('td', 'hs-bgh-table__dist');
			if (data.dist.length === 8) {
				dist.appendChild(distribution(data.dist));
			} else {
				dist.textContent = '—';
			}
			row.appendChild(dist);
			return row;
		}

		function buildTable() {
			if (!tableBox || tableBox.firstChild) {
				return;
			}
			var table = element('table');
			var headRow = element('tr');
			var first = element('th', 'hs-bgh-table__card');
			first.scope = 'col';
			first.appendChild(sortButton('name', 'Герой', ''));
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
			var distHead = element('th', 'hs-bgh-table__dist', 'Места 1–8');
			distHead.scope = 'col';
			headRow.appendChild(distHead);
			var thead = element('thead');
			var tbody = element('tbody');
			thead.appendChild(headRow);
			Array.prototype.slice.call(group.querySelectorAll('.hs-bgh-card')).sort(function (a, b) {
				return number(a.getAttribute('data-rank')) - number(b.getAttribute('data-rank'));
			}).forEach(function (card) {
				tbody.appendChild(tableRow(card));
			});
			table.appendChild(element('caption', 'screen-reader-text', tableBox.getAttribute('data-caption') || ''));
			table.appendChild(thead);
			table.appendChild(tbody);
			tableBox.appendChild(table);
		}

		function sortTable(button) {
			var key = button.getAttribute('data-hs-bgh-sort');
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

		// ---------- Shared pieces of the details and the hero window ----------

		function facts(data) {
			var list = element('dl', 'hs-bgh-facts');
			[
				['Тир', data.tier],
				['Место в рейтинге', data.rank === null ? '' : data.rank + (total ? ' из ' + total : '')],
				['Среднее место', data.avg === null ? '' : place(data.avg)],
				['Топ-1', data.top1 === null ? '' : percent(data.top1)],
				['Топ-4', data.top4 === null ? '' : percent(data.top4)],
				['Выбирают', percent(data.pick)],
				['Броня', data.armor === null ? '' : String(data.armor)]
			].forEach(function (pair) {
				if (!pair[1] || pair[1] === '—') {
					return;
				}
				var item = element('div');
				item.appendChild(element('dt', '', pair[0]));
				item.appendChild(element('dd', '', pair[1]));
				list.appendChild(item);
			});
			return list;
		}

		function buildLine(data) {
			if (!data.build.length) {
				return null;
			}
			var line = element('p', 'hs-bgh-build');
			data.build.forEach(function (tribe) {
				if (ICONS[tribe]) {
					line.appendChild(image(assetBase + ICONS[tribe], 'hs-bgh-build__icon', 88, 88));
				}
			});
			line.appendChild(document.createTextNode('Лучшая сборка: ' + buildLabel(data.build)));
			return line;
		}

		function powerText(data) {
			var box = element('div', 'hs-bgh-power__text');
			var title = element('p', 'hs-bgh-power__name', data.power.name);
			if (data.power.cost !== null) {
				title.appendChild(element('span', 'hs-bgh-power__cost', data.power.cost + ' ' + plural(data.power.cost, 'золотой', 'золотых', 'золотых')));
			}
			box.appendChild(title);
			if (data.power.text) {
				box.appendChild(element('p', '', data.power.text));
			}
			return box;
		}

		// ---------- Details on hover or keyboard focus ----------

		var tip = element('div', 'hs-bgh-tip');
		tip.id = 'hs-bgh-tip';
		tip.setAttribute('role', 'tooltip');

		function fillTip(card) {
			var data = stats(card);
			var body = element('div', 'hs-bgh-tip__body');
			body.appendChild(element('p', 'hs-bgh-tip__name', data.name));
			var build = buildLine(data);
			if (build) {
				body.appendChild(build);
			}
			if (data.power.name) {
				body.appendChild(powerText(data));
			}
			body.appendChild(facts(data));
			if (data.dist.length === 8) {
				var chart = distribution(data.dist);
				chart.setAttribute('preserveAspectRatio', 'none');
				body.appendChild(element('p', 'hs-bgh-tip__label', 'Итоговые места: 1 → 8'));
				body.appendChild(chart);
			}
			body.appendChild(element('p', 'hs-bgh-tip__hint', 'Нажмите, чтобы открыть героя'));
			tip.replaceChildren(body);
		}

		function between(value, low, high) {
			return Math.max(low, Math.min(value, high));
		}

		// Above the hero, else below, else beside it: the hero and its row stay in sight. The place
		// of the sticky site header stays free. With no room left on any side the details cover the hero.
		function placeTip(card) {
			var gap = 10;
			var header = document.querySelector('.td-header-menu-wrap');
			// The header slides in when the page is scrolled up: its place stays free before it has arrived.
			var ceiling = (header ? Math.max(header.offsetHeight, header.getBoundingClientRect().bottom) : 0) + gap;
			var floor = window.innerHeight - gap;
			var box = card.getBoundingClientRect();
			var width = tip.offsetWidth;
			var height = tip.offsetHeight;
			// Within the page column, off the side banners; a phone-wide column gives way to the window.
			var column = root.getBoundingClientRect();
			var roomy = column.width >= width;
			var start = roomy ? column.left : gap;
			var end = roomy ? column.right : document.documentElement.clientWidth - gap;
			var left = box.left + (box.width - width) / 2;
			var top = box.top - gap - height;
			if (top < ceiling) {
				top = box.bottom + gap;
			}
			if (top + height > floor) {
				top = box.top + (box.height - height) / 2;
				if (box.right + gap + width <= end) {
					left = box.right + gap;
				} else if (box.left - gap - width >= start) {
					left = box.left - gap - width;
				}
			}
			tip.style.left = Math.round(between(left, start, end - width) - box.left) + 'px';
			tip.style.top = Math.round(between(top, ceiling, floor - height) - box.top) + 'px';
		}

		function showTip(card) {
			if (tip.parentNode !== card) {
				fillTip(card);
				card.appendChild(tip);
			}
			var link = card.querySelector('.hs-bgh-card__link');
			if (link) {
				link.setAttribute('aria-describedby', tip.id);
			}
			card.classList.remove('is-tip-closed');
			placeTip(card);
		}

		function cardOf(event) {
			return event.target.closest ? event.target.closest('.hs-bgh-card') : null;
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
				// The hero window gives the focus back to its hero: after a click the details follow the pointer alone.
				card.classList.toggle('is-tip-focus', !byPointer && event.target.matches(':focus-visible'));
				showTip(card);
			}
		});
		root.addEventListener('focusout', function (event) {
			var card = cardOf(event);
			if (card) {
				card.classList.remove('is-tip-focus');
			}
		});

		// ---------- The hero window: portrait, numbers, hero power, key minions ----------

		var dialog = element('dialog', 'hs-bgh-window');
		dialog.setAttribute('aria-labelledby', 'hs-bgh-window-title');
		var windowBody = element('div', 'hs-bgh-window__body');
		var windowCount = element('p', 'hs-bgh-window__count');
		var previous = element('button', 'hs-bgh-window__nav hs-bgh-window__nav--previous');
		var next = element('button', 'hs-bgh-window__nav hs-bgh-window__nav--next');
		var close = element('button', 'hs-bgh-window__close');
		previous.type = 'button';
		next.type = 'button';
		close.type = 'button';
		previous.setAttribute('aria-label', 'Предыдущий герой');
		next.setAttribute('aria-label', 'Следующий герой');
		close.setAttribute('aria-label', 'Закрыть');
		var windowBar = element('div', 'hs-bgh-window__bar');
		windowBar.appendChild(windowCount);
		windowBar.appendChild(close);
		dialog.appendChild(windowBar);
		dialog.appendChild(previous);
		dialog.appendChild(windowBody);
		dialog.appendChild(next);
		root.appendChild(dialog);
		var windowCards = [];
		var windowAt = -1;

		function visibleCards() {
			return Array.prototype.slice.call(group.querySelectorAll('.hs-bgh-card:not([hidden])'));
		}

		function minionItem(minion) {
			var item = element('li', 'hs-bgh-minion');
			var src = art(minion.id, 256);
			if (src) {
				var frame = element('span', 'hs-bgh-minion__art');
				var portrait = image(src, '', 256, 256);
				portrait.loading = 'lazy';
				frame.appendChild(portrait);
				item.appendChild(frame);
			}
			var text = element('span', 'hs-bgh-minion__text');
			text.appendChild(element('span', 'hs-bgh-minion__name', minion.n));
			if (typeof minion.t === 'number' && minion.t >= 1 && minion.t <= 7) {
				text.appendChild(element('span', 'hs-bgh-minion__tier', minion.t + '-й уровень таверны'));
			}
			item.appendChild(text);
			return item;
		}

		function fillWindow(card) {
			var data = stats(card);
			var head = element('div', 'hs-bgh-window__head');
			var frame = element('span', 'hs-bgh-window__portrait hs-bgh-tier--' + data.tier.toLowerCase());
			// The crop clips the enlarged portrait to the rounded frame; the armor shield sits outside it.
			var crop = element('span', 'hs-bgh-window__crop');
			var src = art(data.id, 512);
			if (src) {
				crop.appendChild(image(src, '', 512, 512));
			}
			frame.appendChild(crop);
			if (data.armor !== null) {
				frame.appendChild(element('span', 'hs-bgh-card__armor', String(data.armor)));
			}
			head.appendChild(frame);
			var summary = element('div', 'hs-bgh-window__summary');
			var title = element('h2', 'hs-bgh-window__title', data.name);
			title.id = 'hs-bgh-window-title';
			summary.appendChild(title);
			if (data.en && data.en !== data.name) {
				summary.appendChild(element('p', 'hs-bgh-window__en', data.en));
			}
			if (TIERS.indexOf(data.tier) !== -1) {
				var badge = image(assetBase + 'tier-' + data.tier.toLowerCase() + '.webp', 'hs-bgh-window__tier', 80, 80);
				badge.alt = 'Тир ' + data.tier;
				summary.appendChild(badge);
			}
			summary.appendChild(facts(data));
			if (data.dist.length === 8) {
				summary.appendChild(element('p', 'hs-bgh-window__label', 'Итоговые места: 1 → 8'));
				var chart = distribution(data.dist, 248, 64);
				chart.setAttribute('preserveAspectRatio', 'none');
				summary.appendChild(chart);
			}
			head.appendChild(summary);
			var parts = [head];
			if (data.power.name) {
				var power = element('section', 'hs-bgh-power');
				power.appendChild(element('h3', '', 'Сила героя'));
				var card256 = render(data.power.id);
				if (card256) {
					var powerCard = image(data.power.hq || card256, 'hs-bgh-power__card', 256, 388);
					powerCard.onerror = function () {
						if (powerCard.getAttribute('src') === card256) powerCard.remove();
						else powerCard.src = card256;
					};
					power.appendChild(powerCard);
				}
				power.appendChild(powerText(data));
				parts.push(power);
			}
			if (data.keys.length || data.build.length) {
				var plan = element('section', 'hs-bgh-plan');
				plan.appendChild(element('h3', '', 'Как играть'));
				var build = buildLine(data);
				if (build) {
					plan.appendChild(build);
				}
				if (data.keys.length) {
					plan.appendChild(element('p', 'hs-bgh-plan__label', 'Ключевые существа'));
					var list = element('ul', 'hs-bgh-minions');
					data.keys.forEach(function (minion) {
						list.appendChild(minionItem(minion));
					});
					plan.appendChild(list);
				}
				parts.push(plan);
			}
			windowBody.replaceChildren.apply(windowBody, parts);
			windowCount.textContent = (windowAt + 1) + ' из ' + windowCards.length;
			previous.hidden = windowCards.length < 2;
			next.hidden = windowCards.length < 2;
		}

		function openWindow(card) {
			// The arrows follow what is on screen: the table rows in their sorted order, or the tiles.
			windowCards = state.view === 'table' && tableBox.firstChild
				? Array.prototype.slice.call(tableBox.querySelectorAll('tbody tr:not([hidden])')).map(function (row) {
					return row.hsCard;
				})
				: visibleCards();
			windowAt = windowCards.indexOf(card);
			if (windowAt === -1) {
				windowCards = [card];
				windowAt = 0;
			}
			fillWindow(card);
			if (!dialog.open) {
				if (typeof dialog.showModal === 'function') {
					dialog.showModal();
				} else {
					dialog.setAttribute('open', '');
				}
			}
			windowBody.scrollTop = 0;
		}

		function step(direction) {
			if (windowCards.length < 2) {
				return;
			}
			windowAt = (windowAt + direction + windowCards.length) % windowCards.length;
			fillWindow(windowCards[windowAt]);
			windowBody.scrollTop = 0;
		}

		previous.addEventListener('click', function () {
			step(-1);
		});
		next.addEventListener('click', function () {
			step(1);
		});
		function closeWindow() {
			if (typeof dialog.close === 'function') {
				dialog.close();
			} else {
				dialog.removeAttribute('open');
				dialog.dispatchEvent(new Event('close'));
			}
		}

		close.addEventListener('click', closeWindow);
		dialog.addEventListener('close', function () {
			var card = windowCards[windowAt];
			var link = card && state.view === 'tiers' ? card.querySelector('.hs-bgh-card__link') : null;
			var row = state.view === 'table' && card ? Array.prototype.find.call(tableBox.querySelectorAll('tbody tr'), function (item) {
				return item.hsCard === card;
			}) : null;
			// Back to the hero last shown (it may be far from where the window opened), kept in view.
			var target = link || (row && row.querySelector('.hs-bgh-table__open'));
			if (target) {
				// First into view: the focus opens the details where the hero then stands.
				target.scrollIntoView({ block: 'nearest' });
				target.focus({ preventScroll: true });
			}
		});
		// A click on the backdrop (outside the window box) closes it.
		dialog.addEventListener('click', function (event) {
			if (event.target === dialog) {
				var box = dialog.getBoundingClientRect();
				if (event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom) {
					closeWindow();
				}
			}
		});
		dialog.addEventListener('keydown', function (event) {
			if (event.key === 'ArrowRight') {
				event.preventDefault();
				step(1);
			} else if (event.key === 'ArrowLeft') {
				event.preventDefault();
				step(-1);
			}
		});

		// ---------- Keyboard: arrows move between visible heroes ----------

		function visibleLinks() {
			return Array.prototype.slice.call(group.querySelectorAll('.hs-bgh-card:not([hidden]) .hs-bgh-card__link'));
		}

		function nearestRow(links, from, direction) {
			var box = from.getBoundingClientRect();
			var center = box.left + box.width / 2;
			var best = null;
			var bestScore = Infinity;
			links.forEach(function (link) {
				var other = link.getBoundingClientRect();
				var dy = (other.top - box.top) * direction;
				if (dy < 8) {
					return;
				}
				var score = dy * 4 + Math.abs(other.left + other.width / 2 - center);
				if (score < bestScore) {
					bestScore = score;
					best = link;
				}
			});
			return best;
		}

		function target(links, at, key) {
			switch (key) {
				case 'ArrowRight':
					return links[at + 1];
				case 'ArrowLeft':
					return links[at - 1];
				case 'ArrowDown':
					return nearestRow(links, links[at], 1);
				case 'ArrowUp':
					return nearestRow(links, links[at], -1);
				case 'Home':
					return links[0];
				case 'End':
					return links[links.length - 1];
				default:
					return null;
			}
		}

		root.addEventListener('keydown', function (event) {
			var card = cardOf(event);
			if (!card || dialog.open) {
				return;
			}
			if (event.key === 'Escape') {
				card.classList.add('is-tip-closed');
				card.classList.remove('is-tip-focus');
				return;
			}
			var links = visibleLinks();
			var at = links.indexOf(event.target.closest('.hs-bgh-card__link'));
			var to = at === -1 ? null : target(links, at, event.key);
			if (to) {
				event.preventDefault();
				to.focus();
			}
		});

		root.addEventListener('animationend', function (event) {
			if (event.target.classList && event.target.classList.contains('is-switching')) {
				event.target.classList.remove('is-switching');
			}
		});

		state = readHash();
		root.classList.add('is-enhanced');
		apply(false);
		ready = true;
	}

	document.addEventListener('hs:swap', function (event) {
		if (event.detail && event.detail.key === 'bg-heroes') {
			init();
		}
	});

	init();
})();
