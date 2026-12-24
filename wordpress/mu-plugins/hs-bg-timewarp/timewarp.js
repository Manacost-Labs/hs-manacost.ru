/*
 * /battleground/timewarp/ — filters, card details, keyboard moves, animations and the table.
 * The page is complete without this script: every card and its key numbers are in the tier lists.
 * Everything here is built from the tiles' data attributes with DOM methods only.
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

		var root = document.getElementById('hs-bg-timewarp');
		var tools = root && root.querySelector('[data-hs-bgt-tools]');
		if (!tools) {
			return;
		}

		var SINGLE = ['warp', 'view'];
		var MULTI = ['cost', 'tribe'];
		var LISTS = ['type', 'mech'];
		var DEFAULTS = { warp: 'minor', view: 'tiers', type: '', mech: '', cost: [], tribe: [], q: '' };
		var TOKEN = /^[A-Za-z0-9_]{1,24}$/;
		var CARD_ID = /^[A-Za-z0-9_]{1,64}$/;
		var ART_BASE = /^https:\/\/art\.hearthstonejson\.com\//;
		var SVG = 'http://www.w3.org/2000/svg';
		var LOW_SAMPLE = 1000;
		var COLUMNS = [
			['tier', 'Тир', ''],
			['avg', 'Ср. место', 'Среднее итоговое место'],
			['top1', 'Топ-1', 'Доля первых мест'],
			['pick', 'Выбирают', 'Частота выбора'],
			['pop', 'Популярность', 'Доля партий с картой'],
			['games', 'Игр', 'Число игр с картой']
		];
		var TIERS = 'SABCDF';
		var calm = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
		var search = tools.querySelector('[data-hs-bgt-search]');
		var found = tools.querySelector('[data-hs-bgt-found]');
		var reset = tools.querySelector('.hs-bgt-reset');
		var none = root.querySelector('[data-hs-bgt-none]');
		var artBase = root.getAttribute('data-art-base') || '';
		var cardBase = root.getAttribute('data-card-base') || '';
		var assetBase = root.getAttribute('data-asset-base') || '';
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

		function count(value) {
			return value === null ? '—' : Math.round(value).toLocaleString('ru-RU');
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

		function normalize(text) {
			return String(text || '').toLowerCase().replace(/ё/g, 'е').trim();
		}

		function searchText(card) {
			if (card.hsSearch === undefined) {
				var name = ((card.querySelector('.hs-bgt-card__name') || {}).textContent || '').trim();
				card.hsSearch = normalize(name + ' ' + (card.getAttribute('data-en') || '') + ' ' + (card.getAttribute('data-text') || ''));
			}
			return card.hsSearch;
		}

		function stats(card) {
			return {
				name: ((card.querySelector('.hs-bgt-card__name') || {}).textContent || '').trim(),
				hq: card.dataset.hq,
				id: card.getAttribute('data-card') || '',
				meta: card.getAttribute('data-meta') || '',
				text: card.getAttribute('data-text') || '',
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
			svg.setAttribute('class', 'hs-bgt-dist');
			svg.setAttribute('viewBox', '0 0 62 24');
			svg.setAttribute('width', '62');
			svg.setAttribute('height', '24');
			svg.setAttribute('role', 'img');
			svg.setAttribute('aria-label', 'Итоговые места: ' + dist.map(function (share, index) {
				return (index + 1) + ' место ' + percent(share);
			}).join(', '));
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

		function emptyState(warp, view) {
			return { warp: warp, view: view, type: '', mech: '', cost: [], tribe: [], q: '' };
		}

		function readHash() {
			var result = emptyState(DEFAULTS.warp, DEFAULTS.view);
			var params = new URLSearchParams(window.location.hash.slice(1));
			SINGLE.concat(LISTS).forEach(function (key) {
				var value = params.get(key);
				if (value !== null && TOKEN.test(value)) {
					result[key] = value;
				}
			});
			MULTI.forEach(function (key) {
				result[key] = (params.get(key) || '').split(',').filter(function (value) {
					return TOKEN.test(value);
				}).slice(0, 12);
			});
			result.q = (params.get('q') || '').slice(0, 60);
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
			SINGLE.concat(LISTS).forEach(function (key) {
				if (state[key] !== DEFAULTS[key]) {
					params.set(key, state[key]);
				}
			});
			MULTI.forEach(function (key) {
				if (state[key].length) {
					params.set(key, state[key].join(','));
				}
			});
			if (state.q) {
				params.set('q', state.q);
			}
			var hash = params.toString();
			var next = hash ? '#' + hash : '';
			if (window.location.hash !== next) {
				window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search + next);
			}
		}

		function filtering() {
			return Boolean(state.type || state.mech || state.cost.length || state.tribe.length || state.q);
		}

		// ---------- Filters ----------

		function matches(item, query) {
			if (state.type && item.getAttribute('data-type') !== state.type) {
				return false;
			}
			if (state.mech && (' ' + (item.getAttribute('data-mech') || '') + ' ').indexOf(' ' + state.mech + ' ') === -1) {
				return false;
			}
			if (state.cost.length && state.cost.indexOf(item.getAttribute('data-cost') || '') === -1) {
				return false;
			}
			if (state.tribe.length) {
				// A minion of every type belongs to each chosen type.
				var tribes = (item.getAttribute('data-tribes') || '').split(' ');
				var hit = tribes.indexOf('ALL') !== -1 || tribes.some(function (tribe) {
					return state.tribe.indexOf(tribe) !== -1;
				});
				if (!hit) {
					return false;
				}
			}
			return !query || searchText(item).indexOf(query) !== -1;
		}

		function syncControls() {
			SINGLE.forEach(function (name) {
				tools.querySelectorAll('[data-hs-bgt-' + name + ']').forEach(function (button) {
					button.setAttribute('aria-pressed', String(button.getAttribute('data-hs-bgt-' + name) === state[name]));
				});
			});
			MULTI.forEach(function (name) {
				tools.querySelectorAll('[data-hs-bgt-' + name + ']').forEach(function (button) {
					button.setAttribute('aria-pressed', String(state[name].indexOf(button.getAttribute('data-hs-bgt-' + name)) !== -1));
					// With a choice made, the other icons of the group fade back.
					button.parentNode.classList.toggle('is-filtered', state[name].length > 0);
				});
			});
			LISTS.forEach(function (name) {
				var select = tools.querySelector('[data-hs-bgt-' + name + ']');
				if (select && select.value !== state[name]) {
					select.value = state[name];
					if (select.value !== state[name]) {
						state[name] = '';
					}
				}
			});
			if (search && search.value !== state.q) {
				search.value = state.q;
			}
			if (reset) {
				reset.hidden = !filtering();
			}
		}

		// FLIP: cards keep their place on screen and glide to the new one; new cards fade in.
		function positions(group) {
			var map = new Map();
			if (!ready || calm || !group || group.hidden || state.view !== 'tiers') {
				return map;
			}
			group.querySelectorAll('.hs-bgt-card:not([hidden])').forEach(function (card) {
				var box = card.getBoundingClientRect();
				if (box.bottom > -200 && box.top < window.innerHeight + 200) {
					map.set(card, box);
				}
			});
			return map;
		}

		function glide(group, before) {
			if (!ready || calm || !group || state.view !== 'tiers' || typeof Element.prototype.animate !== 'function') {
				return;
			}
			var shown = 0;
			group.querySelectorAll('.hs-bgt-card:not([hidden])').forEach(function (card) {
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

		function filterTiers(group) {
			var shown = 0;
			var query = normalize(state.q);
			group.querySelectorAll('[data-hs-bgt-tier]').forEach(function (tier) {
				var visible = 0;
				var cards = tier.querySelectorAll('.hs-bgt-card');
				cards.forEach(function (card) {
					var hide = !matches(card, query);
					if (card.hidden !== hide) {
						card.hidden = hide;
						// Hidden cards leave the lightbox gallery.
						card.toggleAttribute('data-no-lightbox', hide);
					}
					visible += hide ? 0 : 1;
				});
				if (tier.hidden !== (visible === 0)) {
					tier.hidden = visible === 0;
				}
				shown += visible;
			});
			group.querySelectorAll('.hs-bgt-row').forEach(function (row) {
				var hide = !matches(row, query);
				if (row.hidden !== hide) {
					row.hidden = hide;
					row.toggleAttribute('data-no-lightbox', hide);
				}
			});
			return shown;
		}

		function showView(group) {
			if (state.view === 'table') {
				buildTable(group);
			}
			var tiers = group.querySelector('[data-hs-bgt-tiers]');
			var table = group.querySelector('[data-hs-bgt-table]');
			if (tiers.hidden !== (state.view !== 'tiers')) {
				tiers.hidden = state.view !== 'tiers';
				table.hidden = state.view !== 'table';
				(state.view === 'tiers' ? tiers : table).classList.add('is-switching');
			}
		}

		function apply(animate) {
			var shown = 0;
			var active = root.querySelector('[data-hs-bgt-group="' + state.warp + '"]');
			var move = animate !== false;
			var before = move ? positions(active) : null;
			root.querySelectorAll('[data-hs-bgt-group]').forEach(function (group) {
				group.hidden = group !== active;
			});
			if (active) {
				if (!ready && !filtering() && state.view === 'tiers') {
					var tiers = active.querySelector('[data-hs-bgt-tiers]');
					shown = tiers ? parseInt(tiers.getAttribute('data-total') || '0', 10) : active.querySelectorAll('.hs-bgt-card').length;
				} else {
					showView(active);
					shown = filterTiers(active);
				}
			}
			if (found) {
				found.textContent = 'Показано ' + shown + ' ' + plural(shown, 'карта', 'карты', 'карт');
			}
			if (none) {
				none.hidden = shown > 0;
			}
			syncControls();
			writeHash();
			if (move && before) {
				glide(active, before);
			}
		}

		tools.addEventListener('click', function (event) {
			var button = event.target.closest('button');
			if (!button) {
				return;
			}
			SINGLE.forEach(function (name) {
				var value = button.getAttribute('data-hs-bgt-' + name);
				if (value !== null) {
					state[name] = value;
				}
			});
			MULTI.forEach(function (name) {
				var value = button.getAttribute('data-hs-bgt-' + name);
				if (value !== null) {
					var at = state[name].indexOf(value);
					if (at === -1) {
						state[name].push(value);
					} else {
						state[name].splice(at, 1);
					}
				}
			});
			apply();
		});

		tools.addEventListener('change', function (event) {
			LISTS.forEach(function (name) {
				if (event.target.matches('[data-hs-bgt-' + name + ']')) {
					state[name] = event.target.value;
				}
			});
			apply();
		});

		if (search) {
			search.addEventListener('input', function () {
				state.q = search.value.slice(0, 60);
				apply(false);
			});
		}

		root.addEventListener('click', function (event) {
			var sort = event.target.closest('[data-hs-bgt-sort]');
			if (sort) {
				sortTable(sort);
				return;
			}
			if (event.target.closest('[data-hs-bgt-reset]')) {
				state = emptyState(state.warp, state.view);
				apply();
				if (search) {
					search.focus();
				}
			}
		});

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

		function rowHead(data) {
			var head = element('th', 'hs-bgt-table__card');
			head.scope = 'row';
			var link = element('a');
			if (CARD_ID.test(data.id) && ART_BASE.test(cardBase)) {
				link.dataset.zoomLegacy = cardBase + '512x/' + data.id + '.png';
				link.href = data.hq ? data.hq.replace('_256.webp', '_512.webp') : link.dataset.zoomLegacy;
				link.setAttribute('data-hs-lightbox', '');
				link.setAttribute('data-caption', data.name + ' · ' + data.meta);
			}
			if (CARD_ID.test(data.id) && ART_BASE.test(artBase)) {
				// Real dimensions: the site lightbox skips images declared 96 px or smaller.
				var art = element('img');
				art.src = artBase + data.id + '.webp';
				art.alt = '';
				art.width = 256;
				art.height = 256;
				art.loading = 'lazy';
				art.decoding = 'async';
				var frame = element('span', 'hs-bgt-table__art');
				frame.appendChild(art);
				link.appendChild(frame);
			}
			var text = element('span');
			text.appendChild(element('span', 'hs-bgt-table__name', data.name));
			text.appendChild(element('span', 'hs-bgt-table__meta', data.meta));
			link.appendChild(text);
			head.appendChild(link);
			return head;
		}

		function tableRow(card) {
			var data = stats(card);
			var row = element('tr', 'hs-bgt-row');
			['type', 'cost', 'tribes', 'mech'].forEach(function (name) {
				row.setAttribute('data-' + name, card.getAttribute('data-' + name) || '');
			});
			row.hsSearch = searchText(card);
			row.setAttribute('data-sort-name', data.name.toLowerCase());
			row.appendChild(rowHead(data));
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
				if (tier && TIERS.indexOf(data.tier) !== -1 && data.tier) {
					var badge = element('img', 'hs-bgt-badge');
					badge.src = assetBase + 'tier-' + data.tier.toLowerCase() + '.webp';
					badge.alt = data.tier;
					badge.width = 80;
					badge.height = 80;
					badge.decoding = 'async';
					cell.appendChild(badge);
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
			// One lightbox gallery for the rows, in table order.
			var tbody = element('tbody', 'gallery');
			thead.appendChild(headRow);
			Array.prototype.slice.call(group.querySelectorAll('.hs-bgt-card')).sort(function (a, b) {
				return number(a.getAttribute('data-rank')) - number(b.getAttribute('data-rank'));
			}).forEach(function (card) {
				tbody.appendChild(tableRow(card));
			});
			table.appendChild(element('caption', 'screen-reader-text', holder.getAttribute('data-caption') || ''));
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

		// ---------- Card details on hover or keyboard focus ----------

		var tip = element('div', 'hs-bgt-tip');
		tip.id = 'hs-bgt-tip';
		tip.setAttribute('role', 'tooltip');

		// The rendered card already names itself, its type, price and text: next to it go only the numbers.
		function tipFacts(data) {
			var list = element('dl');
			[
				['Среднее место', place(data.avg)],
				['Топ-1', percent(data.top1)],
				['Выбирают', percent(data.pick)],
				['Игр', count(data.games)]
			].forEach(function (pair) {
				if (pair[1] === '—') {
					return;
				}
				var item = element('div');
				item.appendChild(element('dt', '', pair[0]));
				item.appendChild(element('dd', '', pair[1]));
				list.appendChild(item);
			});
			return list;
		}

		// The card in words stays until its picture arrives, when it never does, and for screen readers.
		function tipCard(data) {
			var frame = element('div', 'hs-bgt-tip__card');
			var words = element('div', 'hs-bgt-tip__words');
			words.appendChild(element('p', 'hs-bgt-tip__name', data.name));
			words.appendChild(element('p', 'hs-bgt-tip__meta', data.meta));
			if (data.text) {
				words.appendChild(element('p', 'hs-bgt-tip__text', data.text));
			}
			frame.appendChild(words);
			if (CARD_ID.test(data.id) && ART_BASE.test(cardBase)) {
				// The full card with its text loads only when its details are asked for.
				var image = element('img');
				var legacy = cardBase + '256x/' + data.id + '.png';
				image.onload = function () {
					frame.classList.add('is-loaded');
				};
				image.onerror = function () {
					if (image.getAttribute('src') === legacy) {
						image.remove();
						return;
					}
					image.removeAttribute('srcset');
					image.src = legacy;
				};
				image.alt = '';
				image.width = 256;
				image.height = 388;
				image.decoding = 'async';
				if (data.hq) {
					image.srcset = data.hq + ' 1x, ' + data.hq.replace('_256.webp', '_512.webp') + ' 2x';
				}
				image.src = data.hq || legacy;
				frame.appendChild(image);
			}
			return frame;
		}

		function fillTip(card) {
			var data = stats(card);
			var facts = element('div', 'hs-bgt-tip__facts');
			facts.appendChild(tipFacts(data));
			if (data.dist.length === 8) {
				var chart = distribution(data.dist);
				chart.setAttribute('preserveAspectRatio', 'none');
				facts.appendChild(chart);
				var ends = element('p', 'hs-bgt-tip__ends');
				ends.setAttribute('aria-hidden', 'true');
				ends.appendChild(element('span', '', '1-е место'));
				ends.appendChild(element('span', '', '8-е'));
				facts.appendChild(ends);
			}
			if (data.games !== null && data.games < LOW_SAMPLE) {
				facts.appendChild(element('p', 'hs-bgt-tip__low', 'Мало игр: оценка приблизительная.'));
			}
			tip.replaceChildren(tipCard(data), facts);
		}

		function between(value, low, high) {
			return Math.max(low, Math.min(value, high));
		}

		// Above the card, else below it, else beside it: the card and its row stay in sight. The place
		// of the sticky site header stays free. With no room left on any side the details cover the card.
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
			var link = card.querySelector('.hs-bgt-card__link');
			if (link) {
				link.setAttribute('aria-describedby', tip.id);
			}
			card.classList.remove('is-tip-closed');
			placeTip(card);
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
				// The lightbox gives the focus back to the clicked card: after a click the details follow the pointer alone.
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

		// ---------- Keyboard: arrows move between visible cards ----------

		function visibleLinks() {
			var group = root.querySelector('[data-hs-bgt-group="' + state.warp + '"]');
			return group ? Array.prototype.slice.call(group.querySelectorAll('.hs-bgt-card:not([hidden]) .hs-bgt-card__link')) : [];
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
			if (!card) {
				return;
			}
			if (event.key === 'Escape') {
				card.classList.add('is-tip-closed');
				card.classList.remove('is-tip-focus');
				return;
			}
			var links = visibleLinks();
			var at = links.indexOf(event.target.closest('.hs-bgt-card__link'));
			var next = at === -1 ? null : target(links, at, event.key);
			if (next) {
				event.preventDefault();
				next.focus();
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
		if (event.detail && event.detail.key === 'bg-timewarp') {
			init();
		}
	});

	init();
})();
