/*
 * /archetypes/ — progressive enhancement over plain server-rendered links:
 * - filters (format, rank, period, class) update the page in place: a class filter on a table that already
 *   holds every class runs locally; other filters read the same server-rendered address (same origin only),
 *   swap the masthead and the list view, and push the real URL into the history;
 * - tables sort in place, deck codes are copied, the table of contents scrolls smoothly.
 * Markup only comes from this site's own pages through DOMParser and adoptNode: no string HTML injection.
 * Without the script every link works as a normal page load.
 */
(function () {
	'use strict';

	var root = document.getElementById('hs-archetypes');
	if (!root) {
		return;
	}

	var motion = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : null;
	var LIST_PATH = /^\/archetypes\/(?:wild\/)?$/;
	var FILTERS = '.hs-arch-formats a, .hs-arch-switch a, .hs-arch-classes a, .hs-arch-view > .hs-arch-note a';
	var DEFAULTS = { rank: 'all', period: 'patch', 'class': '', sort: 'popularity' };
	// Address of the view on screen: on back and forward the location changes before the view does.
	var shown = window.location.href;
	var canSwap = !!(window.fetch && window.DOMParser && window.URL && window.Map && window.history && window.history.pushState && document.adoptNode);

	function animated() {
		return !(motion && motion.matches);
	}

	function toArray(list) {
		return Array.prototype.slice.call(list);
	}

	// --- Sorting ------------------------------------------------------------------------------------

	function cellValue(row, index, type) {
		var cell = row.children[index];
		if (!cell) {
			return type === 'text' ? '' : -Infinity;
		}
		var raw = cell.getAttribute('data-value');
		if (raw === null) {
			raw = cell.textContent || '';
		}
		if (type === 'text') {
			return raw.toLowerCase();
		}
		var number = parseFloat(String(raw).replace(/\s/g, '').replace(',', '.'));
		return isNaN(number) ? -Infinity : number;
	}

	function renumber(body) {
		var position = 0;
		toArray(body.rows).forEach(function (row) {
			var number = row.querySelector('.hs-arch-table__n');
			if (!row.hidden) {
				position += 1;
			}
			if (number) {
				number.textContent = String(position);
			}
		});
	}

	function sortTable(table, header, type) {
		var cells = toArray(header.parentNode.children);
		var index = cells.indexOf(header);
		var current = header.getAttribute('aria-sort');
		var ascending = current ? current === 'descending' : type === 'text';
		var body = table.tBodies[0];
		var rows = toArray(body.rows);
		rows.sort(function (a, b) {
			var left = cellValue(a, index, type);
			var right = cellValue(b, index, type);
			var order = type === 'text' ? left.localeCompare(right, 'ru') : left - right;
			return ascending ? order : -order;
		});
		cells.forEach(function (cell) {
			cell.removeAttribute('aria-sort');
		});
		header.setAttribute('aria-sort', ascending ? 'ascending' : 'descending');
		rows.forEach(function (row) {
			body.appendChild(row);
		});
		renumber(body);
	}

	// --- Addresses ------------------------------------------------------------------------------------

	function setParam(href, name, value) {
		var url = new URL(href, window.location.href);
		if (!value || value === DEFAULTS[name]) {
			url.searchParams.delete(name);
		} else {
			url.searchParams.set(name, value);
		}
		return url.pathname + url.search;
	}

	// Keep every filter link in step with a choice made in place (sort or class).
	function retarget(name, value) {
		var selector = name === 'class' ? '.hs-arch-switch a, [data-hs-arch-sort]' : FILTERS;
		toArray(root.querySelectorAll(selector)).forEach(function (link) {
			if (link.tagName === 'A' && !(name === 'sort' && link.hasAttribute('data-hs-arch-sort'))) {
				link.setAttribute('href', setParam(link.getAttribute('href'), name, value));
			}
		});
	}

	function isList(url) {
		return url.origin === window.location.origin && LIST_PATH.test(url.pathname);
	}

	function state() {
		return { hsArchetypes: true };
	}

	// --- Active option indicator ------------------------------------------------------------------------

	function groups() {
		return toArray(root.querySelectorAll('.hs-arch-formats, .hs-arch-switch__group'));
	}

	function bar(group) {
		var found = null;
		toArray(group.children).forEach(function (child) {
			if (child.classList.contains('hs-arch-ind')) {
				found = child;
			}
		});
		if (!found) {
			found = document.createElement('span');
			found.className = 'hs-arch-ind';
			found.setAttribute('aria-hidden', 'true');
			group.appendChild(found);
		}
		return found;
	}

	function under(group, item) {
		var box = group.getBoundingClientRect();
		var rect = item.getBoundingClientRect();
		return 'translate(' + (rect.left - box.left) + 'px,' + (rect.bottom - box.top - 3) + 'px) scaleX(' + rect.width + ')';
	}

	// Move each group's bar under its current option; from: transforms to slide from, by group index.
	function placeBars(from) {
		groups().forEach(function (group, index) {
			var current = group.querySelector('[aria-current]');
			var line = bar(group);
			if (!current) {
				line.hidden = true;
				return;
			}
			line.hidden = false;
			var target = under(group, current);
			var slide = from && from[index] && animated() && from[index] !== target;
			line.style.transition = 'none';
			line.style.transform = slide ? from[index] : target;
			void line.offsetWidth;
			line.style.transition = '';
			line.style.transform = target;
		});
	}

	function barStates() {
		return groups().map(function (group) {
			return bar(group).style.transform;
		});
	}

	// --- Class filter in place ----------------------------------------------------------------------------

	function sameExcept(a, b, name) {
		var left = new URLSearchParams(a.search);
		var right = new URLSearchParams(b.search);
		left.delete(name);
		right.delete(name);
		left.sort();
		right.sort();
		return a.pathname === b.pathname && left.toString() === right.toString();
	}

	function filterInPlace(url) {
		var table = root.querySelector('table[data-hs-arch-all]');
		var strip = root.querySelector('.hs-arch-classes');
		if (!table || !strip || !table.tBodies[0] || !sameExcept(new URL(shown), url, 'class')) {
			return false;
		}
		var chosen = url.searchParams.get('class') || '';
		var rows = toArray(table.tBodies[0].rows);
		if (chosen && !rows.some(function (row) { return row.getAttribute('data-class') === chosen; })) {
			return false;
		}
		toArray(strip.querySelectorAll('a')).forEach(function (link) {
			var value = new URL(link.href).searchParams.get('class') || '';
			if (value === chosen) {
				link.setAttribute('aria-current', 'true');
			} else {
				link.removeAttribute('aria-current');
			}
		});
		retarget('class', chosen);
		var frame = table.closest('.hs-arch-scroll') || table;
		var show = function () {
			rows.forEach(function (row) {
				row.hidden = chosen !== '' && row.getAttribute('data-class') !== chosen;
			});
			renumber(table.tBodies[0]);
			frame.classList.remove('is-filtering');
		};
		if (animated()) {
			frame.classList.add('is-filtering');
			window.setTimeout(show, 120);
		} else {
			show();
		}
		return true;
	}

	// --- Swapping views ------------------------------------------------------------------------------------

	var cache = new Map();
	var inflight = null;
	var slow = 0;
	var ticket = 0;
	var swaps = 0;
	var live = document.createElement('div');
	live.className = 'screen-reader-text';
	live.setAttribute('role', 'status');
	root.appendChild(live);

	function load(href, signal) {
		var hit = cache.get(href);
		if (hit) {
			return hit;
		}
		var request = window.fetch(href, { credentials: 'same-origin', headers: { Accept: 'text/html' }, signal: signal }).then(function (response) {
			if (!response.ok || !/text\/html/.test(response.headers.get('Content-Type') || '')) {
				throw new Error('Unexpected answer');
			}
			return response.text();
		});
		cache.set(href, request);
		request.catch(function () {
			cache.delete(href);
		});
		if (cache.size > 24) {
			cache.delete(cache.keys().next().value);
		}
		return request;
	}

	// Parse only the masthead and the main region: the rest of the page never reaches the parser.
	function parse(text) {
		var start = text.search(/<div[^>]*\bhs-arch-head\b/);
		var end = text.lastIndexOf('</main>');
		var title = /<title[^>]*>([\s\S]*?)<\/title>/i.exec(text);
		var part = start >= 0 && end > start ? text.slice(start, end + 7) : text;
		return new DOMParser().parseFromString((title ? '<title>' + title[1] + '</title>' : '') + part, 'text/html');
	}

	function focusKey() {
		var active = document.activeElement;
		if (!active || !root.contains(active)) {
			return null;
		}
		var nav = active.closest('nav[aria-label]');
		return nav ? { nav: nav.getAttribute('aria-label'), text: (active.textContent || '').trim() } : null;
	}

	function restoreFocus(key) {
		if (!key) {
			return;
		}
		toArray(root.querySelectorAll('nav[aria-label] a, nav[aria-label] [aria-current]')).some(function (item) {
			if (item.closest('nav').getAttribute('aria-label') !== key.nav || (item.textContent || '').trim() !== key.text) {
				return false;
			}
			if (item.tagName !== 'A') {
				item.setAttribute('tabindex', '-1');
			}
			item.focus({ preventScroll: true });
			return true;
		});
	}

	function replace(selector, fresh) {
		var old = root.querySelector(selector);
		var next = fresh.querySelector(selector);
		if (old && next) {
			old.replaceWith(document.adoptNode(next));
			return true;
		}
		return !old && !next;
	}

	function apply(doc, url, push) {
		var fresh = doc.getElementById('hs-archetypes');
		var view = root.querySelector('.hs-arch-view');
		var nextView = fresh ? fresh.querySelector('.hs-arch-view') : null;
		if (!fresh || !view || !nextView) {
			window.location.assign(url.href);
			return;
		}
		var key = focusKey();
		var from = barStates();
		var height = view.offsetHeight;
		var head = document.querySelector('.hs-arch-head');
		var nextHead = doc.querySelector('.hs-arch-head');
		if (head && nextHead) {
			head.replaceWith(document.adoptNode(nextHead));
		}
		if (!replace('.hs-arch-formats', fresh) || !replace('.hs-arch-switch', fresh)) {
			window.location.assign(url.href);
			return;
		}
		nextView = document.adoptNode(nextView);
		// Hold the old height through the fade so the footer does not jump while the rows come in.
		nextView.style.minHeight = height + 'px';
		if (animated()) {
			nextView.classList.add('is-entering');
		}
		view.replaceWith(nextView);
		if (animated()) {
			void nextView.offsetWidth;
			nextView.classList.remove('is-entering');
		}
		window.setTimeout(function () {
			nextView.style.minHeight = '';
		}, animated() ? 200 : 0);
		placeBars(from);
		if (doc.title) {
			document.title = doc.title;
		}
		if (push) {
			window.history.pushState(state(), '', url.pathname + url.search);
		}
		shown = url.href;
		var caption = nextView.querySelector('caption');
		var note = nextView.querySelector('.hs-arch-note');
		live.textContent = caption ? caption.textContent : (note ? note.textContent : '');
		restoreFocus(key);
		swaps += 1;
		root.setAttribute('data-hs-arch-swaps', String(swaps));
	}

	function go(url, push) {
		window.clearTimeout(slow);
		var busy = root.querySelector('.hs-arch-view.is-loading');
		if (busy) {
			busy.classList.remove('is-loading');
			busy.setAttribute('aria-busy', 'false');
		}
		if (filterInPlace(url)) {
			if (push) {
				window.history.pushState(state(), '', url.pathname + url.search);
			}
			shown = url.href;
			swaps += 1;
			root.setAttribute('data-hs-arch-swaps', String(swaps));
			return;
		}
		var mine = ++ticket;
		if (inflight) {
			inflight.abort();
		}
		inflight = window.AbortController ? new AbortController() : null;
		var view = root.querySelector('.hs-arch-view');
		slow = window.setTimeout(function () {
			if (view) {
				view.classList.add('is-loading');
				view.setAttribute('aria-busy', 'true');
			}
		}, 150);
		load(url.pathname + url.search, inflight ? inflight.signal : undefined).then(function (text) {
			if (mine !== ticket) {
				return;
			}
			window.clearTimeout(slow);
			inflight = null;
			apply(parse(text), url, push);
		}, function (error) {
			if (mine !== ticket) {
				return;
			}
			window.clearTimeout(slow);
			if (!error || error.name !== 'AbortError') {
				window.location.assign(url.href);
			}
		});
	}

	function filterLink(target) {
		var link = target.closest ? target.closest(FILTERS) : null;
		if (!link || !root.contains(link)) {
			return null;
		}
		var url = new URL(link.href);
		return isList(url) ? { link: link, url: url } : null;
	}

	// --- Events ----------------------------------------------------------------------------------------------

	root.addEventListener('click', function (event) {
		var control = event.target.closest('[data-hs-arch-sort]');
		if (control && root.contains(control)) {
			var table = control.closest('table[data-hs-arch-sortable]');
			var header = control.closest('th');
			if (table && header && table.tBodies[0]) {
				event.preventDefault();
				sortTable(table, header, control.getAttribute('data-hs-arch-sort'));
				if (control.tagName === 'A') {
					var sort = new URL(control.href).searchParams.get('sort') || DEFAULTS.sort;
					retarget('sort', sort);
					if (canSwap) {
						window.history.replaceState(state(), '', setParam(window.location.href, 'sort', sort));
						shown = window.location.href;
					}
				}
			}
			return;
		}
		var toc = event.target.closest('.hs-arch-toc a[href^="#"]');
		if (toc && root.contains(toc)) {
			var section = document.getElementById(toc.getAttribute('href').slice(1));
			if (section) {
				event.preventDefault();
				section.scrollIntoView({ behavior: animated() ? 'smooth' : 'auto', block: 'start' });
				if (window.history && window.history.pushState) {
					window.history.pushState(window.history.state, '', '#' + section.id);
				}
			}
			return;
		}
		var filter = canSwap && event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey ? filterLink(event.target) : null;
		if (filter) {
			event.preventDefault();
			// The bar slides to the chosen option at once; the view follows when its rows arrive.
			var group = filter.link.closest('.hs-arch-formats, .hs-arch-switch__group');
			if (group) {
				bar(group).style.transform = under(group, filter.link);
			}
			go(filter.url, true);
			return;
		}
		var copy = event.target.closest('[data-hs-arch-copy]');
		if (!copy || !root.contains(copy)) {
			return;
		}
		var code = copy.getAttribute('data-hs-arch-copy') || '';
		var deck = copy.closest('.hs-arch-deck');
		var status = deck ? deck.querySelector('.hs-arch-copied') : null;
		var field = deck ? deck.querySelector('.hs-arch-code') : null;
		function done(text) {
			if (status) {
				status.textContent = text;
				window.setTimeout(function () {
					status.textContent = '';
				}, 2500);
			}
		}
		function fallback() {
			if (field) {
				field.hidden = false;
				field.focus();
				field.select();
				done('Код выделен — нажмите Ctrl+C');
			}
		}
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(code).then(function () {
				done('Код скопирован');
			}, fallback);
		} else {
			fallback();
		}
	});

	if (canSwap && root.classList.contains('hs-arch--list')) {
		// Read the next view ahead on hover or focus; a class filter in place needs no request.
		var intent = null;
		var ahead = function (event) {
			var filter = filterLink(event.target);
			if (!filter || filter.link.hasAttribute('aria-current')) {
				return;
			}
			var table = root.querySelector('table[data-hs-arch-all]');
			if (table && filter.link.closest('.hs-arch-classes')) {
				return;
			}
			window.clearTimeout(intent);
			intent = window.setTimeout(function () {
				load(filter.url.pathname + filter.url.search).catch(function () {});
			}, 60);
		};
		root.addEventListener('pointerover', ahead);
		root.addEventListener('focusin', ahead);
		window.history.replaceState(state(), '', window.location.href);
		window.addEventListener('popstate', function (event) {
			if (event.state && event.state.hsArchetypes) {
				go(new URL(window.location.href), false);
			}
		});
		if ('scrollRestoration' in window.history) {
			window.history.scrollRestoration = 'manual';
		}
	}

	var resizing = 0;
	window.addEventListener('resize', function () {
		window.cancelAnimationFrame(resizing);
		resizing = window.requestAnimationFrame(function () {
			placeBars(null);
		});
	});
	if (document.fonts && document.fonts.ready) {
		document.fonts.ready.then(function () {
			placeBars(null);
		});
	}

	// Without the script the code fields stay visible for manual copying; with it the button copies.
	toArray(root.querySelectorAll('.hs-arch-code')).forEach(function (field) {
		field.hidden = true;
	});
	root.classList.add('is-enhanced');
	placeBars(null);
})();
