/*
 * /archetypes/ — progressive enhancement over plain server-rendered links:
 * - filters (format, rank, period, class) update the page in place: a class filter on a table that already
 *   holds every class runs locally; other filters read the same server-rendered address (same origin only),
 *   swap the masthead and the list view, and push the real URL into the history;
 * - tables sort in place, the table of contents scrolls smoothly.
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

	// Every piece of work of a swap leaves a mark, so the browser suite can attribute long frames to it.
	function mark() {
		if (window.performance && performance.mark) {
			performance.mark('hs-arch:job');
		}
	}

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
			if (!row.hidden && !row.classList.contains('is-unmatched')) {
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
	// The search goes with every filter and sort link, never with the «show all» reset of an empty search.
	function retarget(name, value) {
		var selector = name === 'class' ? '.hs-arch-formats a, .hs-arch-switch a, [data-hs-arch-sort]' : (name === 'q' ? FILTERS + ', [data-hs-arch-sort]' : FILTERS);
		toArray(root.querySelectorAll(selector)).forEach(function (link) {
			if (name === 'q' && link.closest('[data-hs-arch-nomatch]')) {
				return;
			}
			if (link.tagName === 'A' && !(name === 'sort' && link.hasAttribute('data-hs-arch-sort'))) {
				link.setAttribute('href', setParam(link.getAttribute('href'), name, value));
			}
		});
	}

	function isList(url) {
		return url.origin === window.location.origin && LIST_PATH.test(url.pathname);
	}

	// History entries of the list carry the scroll offset: an in-page back or forward restores it after
	// the swap, while the browser keeps its own restoration ('auto') for real page loads.
	function state() {
		return { hsArchetypes: true, y: window.scrollY || 0 };
	}

	// History calls are rate-limited by some browsers (Safari: about 100 in 30 s) and then throw:
	// a refused call never stops a swap.
	function safely(call) {
		try {
			call();
		} catch (error) {
			// A refused history call leaves the address as it was.
		}
	}

	function remember() {
		var stored = window.history.state;
		if (stored && stored.hsArchetypes && stored.y === (window.scrollY || 0)) {
			return;
		}
		try {
			window.history.replaceState(state(), '');
		} catch (error) {
			// The entry keeps its older scroll offset.
		}
	}

	function push(url) {
		remember();
		try {
			window.history.pushState(state(), '', url.pathname + url.search);
		} catch (error) {
			// The view changes without its own entry.
		}
	}

	function bare(href) {
		return String(href).split('#')[0];
	}

	// A virtual page view for Yandex Metrika, only when it is loaded and only for a new history entry
	// (back and forward send nothing). Google Analytics 4 counts history changes on its own.
	function track(url, referer) {
		try {
			var metrika = window.Ya && (window.Ya.Metrika2 || window.Ya.Metrika);
			if (typeof window.ym === 'function' && metrika && typeof metrika.counters === 'function') {
				metrika.counters().forEach(function (counter) {
					if (counter && counter.id) {
						window.ym(counter.id, 'hit', url.href, { title: document.title, referer: referer });
					}
				});
			}
		} catch (error) {
			// A counter failure never breaks the page.
		}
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

	function highlight(group, item) {
		var box = group.getBoundingClientRect();
		var rect = item.getBoundingClientRect();
		return 'translate(' + (rect.left - box.left - group.clientLeft) + 'px,' + (rect.top - box.top - group.clientTop) + 'px) scale(' + rect.width + ',' + rect.height + ')';
	}

	// Move each group's highlight behind its current option; from: transforms to slide from, by group index.
	// Bars are created first, then every rect is read in one layout, then every bar is written.
	function placeBars(from) {
		var list = groups().map(function (group) {
			return { group: group, line: bar(group), current: group.querySelector('[aria-current]') };
		});
		list.forEach(function (item, index) {
			item.target = item.current ? highlight(item.group, item.current) : '';
			item.from = from && from[index] && animated() && from[index] !== item.target ? from[index] : item.target;
		});
		list.forEach(function (item) {
			item.line.hidden = !item.target;
			item.line.style.transition = 'none';
			item.line.style.transform = item.from;
		});
		if (list.length) {
			void window.getComputedStyle(list[0].line).transform;
		}
		list.forEach(function (item) {
			item.line.style.transition = '';
			item.line.style.transform = item.target;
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

	// Rows of an in-place class filter wait for the fade-out; a new choice shows them at once first.
	var pendingShow = null;

	function filterInPlace(url, y) {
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
		var caption = table.querySelector('caption');
		if (caption) {
			var base = caption.getAttribute('data-hs-arch-base') || caption.textContent;
			var label = strip.querySelector('a[aria-current] .hs-arch-classes__name');
			caption.setAttribute('data-hs-arch-base', base);
			caption.textContent = base + (chosen && label ? ', ' + label.textContent.toLowerCase() : '');
			live.textContent = caption.textContent;
		}
		var frame = table.closest('.hs-arch-scroll') || table;
		var timer = 0;
		var show = function () {
			mark();
			window.clearTimeout(timer);
			pendingShow = null;
			rows.forEach(function (row) {
				row.hidden = chosen !== '' && row.getAttribute('data-class') !== chosen;
			});
			// Renumbers the rows and shows the «nothing found» note when class and search leave none.
			markFound();
			frame.classList.remove('is-filtering');
			if (typeof y === 'number') {
				window.scrollTo(0, y);
			}
		};
		if (animated()) {
			frame.classList.add('is-filtering');
			pendingShow = show;
			timer = window.setTimeout(show, 120);
		} else {
			show();
		}
		return true;
	}

	// --- Swapping views ------------------------------------------------------------------------------------

	// Masthead and main of views already read, as text (small), for ten minutes; at most 16 views.
	var cache = new Map();
	var KEEP = 600000;
	var inflight = null;
	var slow = 0;
	var ticket = 0;
	var swaps = 0;
	var live = document.createElement('div');
	live.className = 'screen-reader-text';
	live.setAttribute('role', 'status');
	root.appendChild(live);

	// Keep only the title, the masthead and the main region: the rest of the page is dropped unparsed.
	function slice(text) {
		var start = text.search(/<div[^>]*\bhs-arch-head\b/);
		var end = text.lastIndexOf('</main>');
		var title = /<title[^>]*>([\s\S]*?)<\/title>/i.exec(text);
		var part = start >= 0 && end > start ? text.slice(start, end + 7) : text;
		return (title ? '<title>' + title[1] + '</title>' : '') + part;
	}

	function load(href, signal) {
		var hit = cache.get(href);
		if (hit && !(hit.signal && hit.signal.aborted) && Date.now() - hit.at < KEEP) {
			return hit.part;
		}
		cache.delete(href);
		var request = window.fetch(href, { credentials: 'same-origin', headers: { Accept: 'text/html' }, signal: signal }).then(function (response) {
			// A redirected answer belongs to another address: the browser loads that address itself (a
			// same-origin target directly, any other through the address asked for).
			var final = response.url ? new URL(response.url) : null;
			if (response.redirected || (final && final.pathname + final.search !== href)) {
				var moved = new Error('Redirected');
				moved.target = final && final.origin === window.location.origin ? final.href : null;
				throw moved;
			}
			if (!response.ok || !/text\/html/.test(response.headers.get('Content-Type') || '')) {
				throw new Error('Unexpected answer');
			}
			return response.text();
		}).then(slice);
		cache.set(href, { at: Date.now(), part: request, signal: signal });
		request.catch(function () {
			if (cache.has(href) && cache.get(href).part === request) cache.delete(href);
		});
		if (cache.size > 16) {
			cache.delete(cache.keys().next().value);
		}
		return request;
	}

	function parse(part) {
		return new DOMParser().parseFromString(part, 'text/html');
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

	// Bring old in line with next: equal children stay, changed ones are replaced, so the browser restyles
	// and lays out only what changed. Returns the children put in, or null when old itself was replaced.
	function patch(old, next) {
		var have = toArray(old.children).filter(function (child) {
			return !child.classList.contains('hs-arch-ind') && child.getAttribute('role') !== 'status';
		});
		var want = toArray(next.children);
		if (have.length !== want.length || have.some(function (child, index) { return child.tagName !== want[index].tagName; })) {
			old.replaceWith(document.adoptNode(next));
			return null;
		}
		var added = [];
		have.forEach(function (child, index) {
			if (!child.isEqualNode(want[index])) {
				var fresh = document.adoptNode(want[index]);
				child.replaceWith(fresh);
				added.push(fresh);
			}
		});
		return added;
	}

	// Option lists: only the items that changed (current option, links carrying the filters).
	function patchNav(selector, fresh) {
		var old = root.querySelector(selector);
		var next = fresh.querySelector(selector);
		if (!old || !next) {
			return !old && !next;
		}
		var lists = toArray(old.querySelectorAll('ul'));
		var nextLists = toArray(next.querySelectorAll('ul'));
		if (lists.length !== nextLists.length) {
			old.replaceWith(document.adoptNode(next));
			return true;
		}
		lists.forEach(function (list, index) {
			patch(list, nextLists[index]);
		});
		return true;
	}

	// Masthead: the facts line only, unless the title or art changed (format switch).
	function patchHead(doc) {
		var head = document.querySelector('.hs-arch-head');
		var next = doc.querySelector('.hs-arch-head');
		if (!head || !next) {
			return;
		}
		var art = head.querySelector('.hs-cat-head__art');
		var nextArt = next.querySelector('.hs-cat-head__art');
		var same = function (selector) {
			var a = head.querySelector(selector);
			var b = next.querySelector(selector);
			return a && b ? a.isEqualNode(b) : a === b;
		};
		var stats = head.querySelector('.hs-cat-head__stats');
		var nextStats = next.querySelector('.hs-cat-head__stats');
		if (same('.hs-cat-head__title') && same('.hs-cat-head__art') && stats && nextStats) {
			if (!stats.isEqualNode(nextStats)) {
				stats.replaceWith(document.adoptNode(nextStats));
			}
			return;
		}
		next = document.adoptNode(next);
		head.replaceWith(next);
		if (nextArt && (!art || art.getAttribute('src') !== nextArt.getAttribute('src'))) {
			reveal(next, nextArt);
		}
	}

	// Fade a new masthead in once its art is decoded (format switch).
	function reveal(head, art) {
		if (!animated() || !head.animate) {
			return;
		}
		var text = head.querySelector('.hs-cat-head__in');
		art.style.opacity = '0';
		var show = function () {
			art.style.opacity = '';
			art.animate([{ opacity: 0 }, { opacity: 1 }], { duration: 260, easing: 'ease-out' });
		};
		if (text) {
			text.animate([{ opacity: 0, transform: 'translateY(4px)' }, { opacity: 1, transform: 'none' }], { duration: 200, easing: 'ease-out' });
		}
		if (art.decode) {
			art.decode().then(show, show);
		} else {
			show();
		}
	}

	// A swap runs as a queue of small jobs, one per frame (light jobs join the previous one), so no task
	// grows long; a new choice runs what is left at once first.
	var queue = [];
	var frameId = 0;

	// One frame callback at a time: never two job chains.
	function schedule() {
		if (!frameId && queue.length) {
			frameId = window.requestAnimationFrame(step);
		}
	}

	// Run one job and leave a named measure of it (hs-arch:<label>) for the browser suite's report.
	function run(job) {
		var start = window.performance ? performance.now() : 0;
		job();
		if (window.performance && performance.measure) {
			try {
				performance.measure('hs-arch:' + (job.label || 'job'), { start: start, end: performance.now() });
			} catch (error) {
				// Older browsers take no measure options.
			}
		}
	}

	function step() {
		frameId = 0;
		mark();
		var job = queue.shift();
		while (job) {
			run(job);
			job = queue.length && queue[0].light ? queue.shift() : null;
		}
		schedule();
	}

	function flush() {
		if (frameId) {
			window.cancelAnimationFrame(frameId);
			frameId = 0;
		}
		while (queue.length) {
			run(queue.shift());
		}
	}

	function light(job) {
		job.light = true;
		return job;
	}

	function named(label, job) {
		job.label = label;
		return job;
	}

	// The search field the reader was typing in when a swap replaced it, read right before each replace: its
	// text and focus move to the new field.
	var typedField = null;

	function noteTyping(old) {
		var active = document.activeElement;
		if (active && active.hasAttribute && active.hasAttribute('data-hs-arch-search') && old.contains(active)) {
			typedField = active;
		}
	}

	// Jobs that bring the view in line with next: one per changed child, each fading in.
	function viewJobs(next) {
		var view = root.querySelector('.hs-arch-view');
		var fade = function (node) {
			if (animated() && node.animate) {
				node.animate([{ opacity: 0, transform: 'translateY(6px)' }, { opacity: 1, transform: 'none' }], { duration: 180, easing: 'ease-out' });
			}
		};
		var have = toArray(view.children);
		var want = toArray(next.children);
		if (have.length !== want.length || have.some(function (child, index) { return child.tagName !== want[index].tagName; })) {
			return [named('view', function () {
				var fresh = document.adoptNode(next);
				noteTyping(view);
				view.replaceWith(fresh);
				fade(fresh);
			})];
		}
		var jobs = [];
		have.forEach(function (child, index) {
			if (!child.isEqualNode(want[index])) {
				jobs.push(named('view:' + (want[index].className || want[index].tagName).split(' ')[0], function () {
					var fresh = document.adoptNode(want[index]);
					noteTyping(child);
					child.replaceWith(fresh);
					fade(fresh);
				}));
			}
		});
		return jobs;
	}

	// End the loading state. A swap replaces the changed parts inside the view, the view itself stays.
	function uncover() {
		var view = root.querySelector('.hs-arch-view.is-loading');
		if (view) {
			view.classList.remove('is-loading');
			view.setAttribute('aria-busy', 'false');
		}
	}

	// text: the sliced page; mine: the ticket of this swap. A newer choice runs the rest of these jobs at
	// once, without this swap's history entry or page view.
	function apply(text, url, add, y, mine) {
		var doc = null;
		var fresh = null;
		var nextView = null;
		var key = null;
		var from = null;
		// Only the choice still wanted may load a page; a superseded swap just stops.
		var fail = function () {
			queue = [];
			if (mine === ticket) {
				window.location.assign(url.href);
			}
		};
		// A swap superseded before it touched the page is dropped whole (flush() runs it at once otherwise).
		var dropped = function () {
			if (mine !== ticket) {
				queue = [];
				return true;
			}
			return false;
		};
		queue.push(
			// Parse in a frame of its own: a cached answer never lengthens the click.
			named('parse', function () {
				if (dropped()) {
					return;
				}
				doc = parse(text);
				fresh = doc.getElementById('hs-archetypes');
				nextView = fresh ? fresh.querySelector('.hs-arch-view') : null;
				if (!fresh || !root.querySelector('.hs-arch-view') || !nextView) {
					fail();
				}
			}),
			// Masthead facts, switches and their bars.
			// From here on the page changes: the swap is never dropped again, so the page stays whole.
			named('masthead', function () {
				if (dropped()) {
					return;
				}
				key = focusKey();
				patchHead(doc);
			}),
			named('switches', function () {
				from = barStates();
				var form = root.querySelector('.hs-arch-search');
				var incoming = fresh.querySelector('.hs-arch-search');
				if (form && incoming) {
					form.action = incoming.action;
					toArray(form.querySelectorAll('input[type="hidden"]')).forEach(function (input) { input.remove(); });
					toArray(incoming.querySelectorAll('input[type="hidden"]')).forEach(function (input) { form.appendChild(input); });
				}
				if (!patchNav('.hs-arch-formats', fresh) || !patchNav('.hs-arch-switch', fresh)) {
					fail();
				}
			}),
			// The bars read positions a frame later, once the browser has laid the switches out.
			// Superseded, the bars stay where the newer choice put them; its own swap places them.
			named('bars', function () {
				if (mine === ticket) {
					placeBars(from);
				}
			}),
			// Superseded, the swap gets no history entry or page view; shown and the title still name the view
			// on screen, for the next choice.
			named('history', function () {
				var current = mine === ticket;
				var referer = shown;
				if (doc.title) {
					document.title = doc.title;
				}
				if (current && add) {
					push(url);
				}
				shown = url.href;
				if (current && add) {
					track(url, referer);
				}
			}),
			// Compare the old and new view, then put in each changed part in a frame of its own: the rows
			// take their place at once and only fade in.
			named('plan', function () {
				queue = viewJobs(nextView).concat(queue);
			}),
			light(named('done', function () {
				uncover();
				var current = root.querySelector('.hs-arch-view');
				var caption = current.querySelector('caption');
				var note = current.querySelector('.hs-arch-note');
				live.textContent = caption ? caption.textContent : (note ? note.textContent : '');
				syncSearch(typedField);
				typedField = null;
				if (mine === ticket) {
					restoreFocus(key);
					if (typeof y === 'number') {
						window.scrollTo(0, y);
					}
				}
				swaps += 1;
				root.setAttribute('data-hs-arch-swaps', String(swaps));
			}))
		);
		schedule();
	}

	// y: scroll offset to restore after an in-page back or forward.
	function go(url, add, y) {
		// Whatever comes next wins: the request in flight is aborted and its answer ignored; a swap half
		// done is finished without its history entry.
		mark();
		var mine = ++ticket;
		flush();
		if (pendingShow) {
			pendingShow();
		}
		if (inflight) {
			inflight.abort();
			inflight = null;
		}
		window.clearTimeout(slow);
		uncover();
		if (filterInPlace(url, y)) {
			// A bar moved ahead for the aborted choice slides back to the option on screen.
			placeBars(barStates());
			var referer = shown;
			if (add) {
				push(url);
			}
			shown = url.href;
			if (add) {
				track(url, referer);
			}
			swaps += 1;
			root.setAttribute('data-hs-arch-swaps', String(swaps));
			return;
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
			apply(text, url, add, y, mine);
		}, function (error) {
			if (mine !== ticket) {
				return;
			}
			window.clearTimeout(slow);
			if (!error || error.name !== 'AbortError') {
				window.location.assign(error && error.target ? error.target : url.href);
			}
		});
	}

	// --- Search, unfold, deck view, card lightbox ----------------------------------------------------

	// The search text survives a swap of the list view; rows that do not match are only marked.
	var searchField = root.querySelector('[data-hs-arch-search]');
	var query = searchField ? String(searchField.value || '').trim().toLowerCase().slice(0, 60) : '';
	var searching = 0;

	function applySearch() {
		searching = 0;
		mark();
		var href = setParam(window.location.href, 'q', query);
		if (href !== window.location.pathname + window.location.search) {
			// The address keeps the search, so it can be shared. The server only marks rows, so a wider
			// search later still finds every row in place.
			window.history.replaceState(window.history.state, '', href + window.location.hash);
			shown = window.location.href;
		}
		// Every filter link carries the search, also links a swap has just put in.
		retarget('q', query);
		markFound();
	}

	function markFound() {
		var table = root.querySelector('.hs-arch-view table[data-hs-arch-sortable]');
		if (!table || !table.tBodies[0]) {
			return;
		}
		var found = 0;
		toArray(table.tBodies[0].rows).forEach(function (row) {
			var text = row.getAttribute('data-search') || '';
			var miss = query !== '' && text.indexOf(query) === -1;
			row.classList.toggle('is-unmatched', miss);
			found += miss || row.hidden ? 0 : 1;
		});
		renumber(table.tBodies[0]);
		var none = root.querySelector('.hs-arch-view [data-hs-arch-nomatch]');
		if (none) {
			none.hidden = found > 0;
		}
	}

	// After a swap (also back and forward) the address is the source of the search text, unless the reader
	// was typing in the field (typed: that field): then the text and focus move to the new field and the
	// address follows them.
	function syncSearch(typed) {
		var field = root.querySelector('[data-hs-arch-search]');
		// A field the swap left in place, focused: the reader is typing in it.
		typed = typed || (field && document.activeElement === field ? field : null);
		if (field && typed) {
			if (field !== typed) {
				field.value = typed.value;
				field.focus({ preventScroll: true });
				field.setSelectionRange(field.value.length, field.value.length);
			}
			query = String(field.value || '').trim().toLowerCase().slice(0, 60);
		} else {
			query = (new URL(window.location.href).searchParams.get('q') || '').trim().toLowerCase().slice(0, 60);
			if (field && field.value.trim().toLowerCase() !== query) {
				field.value = query;
			}
		}
		applySearch();
	}

	function unfold(button) {
		var section = button.closest('section') || root;
		var table = section.querySelector('table[data-hs-arch-folded]');
		if (!table) {
			return;
		}
		var open = !table.classList.contains('is-open');
		table.classList.toggle('is-open', open);
		button.setAttribute('aria-expanded', open ? 'true' : 'false');
		if (!button.hasAttribute('data-hs-arch-label')) {
			button.setAttribute('data-hs-arch-label', button.textContent);
		}
		button.textContent = open ? 'Свернуть' : button.getAttribute('data-hs-arch-label');
	}

	// Keep the archetype preference separate from the feed and card library.
	var VIEW_KEY = 'hs-decks-view-v2';

	// One class per deck block and no reads; no fade of the whole block, which would make the browser repaint
	// it as one layer. The cards switch one per frame from the next one: until its turn a card is
	// is-staged (content-visibility: hidden), so the browser neither styles nor lays it out, and no frame of
	// a switch lays out more than one card.
	var staging = 0;
	var staged = [];

	function revealNext() {
		staging = 0;
		mark();
		var card = staged.shift();
		if (card) {
			card.classList.remove('is-staged');
		}
		if (staged.length) {
			staging = window.requestAnimationFrame(revealNext);
		}
	}

	function deckView(button) {
		var view = button.getAttribute('data-hs-arch-view');
		var list = view === 'list';
		mark();
		if (staging) {
			window.cancelAnimationFrame(staging);
			staging = 0;
		}
		staged.forEach(function (card) {
			card.classList.remove('is-staged');
		});
		staged = [];
		toArray(root.querySelectorAll('.hs-decks-container-server[data-hs-decks-embed]')).forEach(function (box) {
			box.classList.toggle('hs-view-deckview', view === 'deckview');
			if (view === 'deckview') box.dispatchEvent(new CustomEvent('hs:deckview', { bubbles: true }));
			if (box.classList.contains('hs-view-list') === list) {
				return;
			}
			toArray(box.querySelectorAll('.hs-decks-grid > .deck-card')).forEach(function (card) {
				card.classList.add('is-staged');
				staged.push(card);
			});
			box.classList.toggle('hs-view-list', list);
		});
		if (staged.length) {
			// A frame callback asked for now runs before this frame's layout: ask again from there, so the
			// first card waits for the next frame and the click's frame lays out only the class change.
			staging = window.requestAnimationFrame(function () {
				staging = window.requestAnimationFrame(revealNext);
			});
		}
		markViews(view);
		try {
			window.localStorage.setItem(VIEW_KEY, view);
		} catch (error) {
			// Without storage the choice lasts until the next load.
		}
	}

	function markViews(view) {
		toArray(root.querySelectorAll('[data-hs-arch-view]')).forEach(function (other) {
			other.setAttribute('aria-pressed', other.getAttribute('data-hs-arch-view') === view ? 'true' : 'false');
		});
	}

	// Card tile art comes from the card CDN: where it does not load the tile keeps its colour, never a broken
	// image. The image stays in the link: the site lightbox opens links by their image.
	function dropArt(img) {
		if (img && img.matches && img.matches('.hs-arch-thumb picture img')) {
			img.closest('.hs-arch-thumb').classList.add('hs-arch-thumb--crest');
		}
		if (img && img.classList && img.classList.contains('hs-alg-tile__art') && !img.hasAttribute('data-fallback')) {
			img.style.visibility = 'hidden';
		}
	}

	document.addEventListener('error', function (event) {
		dropArt(event.target);
	}, true);
	toArray(root.querySelectorAll('img.hs-alg-tile__art, .hs-arch-thumb picture img')).forEach(function (img) {
		if (img.complete && img.naturalWidth === 0 && img.getAttribute('src')) {
			dropArt(img);
		}
	});
	// Only the active tile participates in the article plugin's proximity preloader.
	var preview = null;
	function dismissTile() {
		if (!preview) return;
		preview.dispatchEvent(new MouseEvent('mouseout', { bubbles: true }));
		preview.classList.remove('hs-card-tooltip');
		preview.removeAttribute('data-image');
		preview = null;
	}

	function previewTile(event) {
		var tile = event.target.closest('.hs-alg-tile[data-hs-lightbox]');
		if (!tile || tile === preview || !window.HS_TOOLTIP_LISTENERS_ATTACHED) return;
		dismissTile();
		preview = tile;
		tile.dataset.image = tile.href;
		tile.classList.add('hs-card-tooltip');
		var box = tile.getBoundingClientRect();
		tile.dispatchEvent(new MouseEvent('mouseover', {
			bubbles: true,
			clientX: event.clientX || box.right,
			clientY: event.clientY || box.top + box.height / 2
		}));
	}

	root.addEventListener('pointerover', function (event) {
		if (event.pointerType === 'mouse') previewTile(event);
	});
	root.addEventListener('focusin', function (event) {
		if (event.target.matches(':focus-visible')) previewTile(event);
	});
	['pointerout', 'focusout'].forEach(function (type) {
		root.addEventListener(type, function (event) {
			if (preview && !preview.contains(event.relatedTarget)) dismissTile();
		});
	});
	root.addEventListener('click', dismissTile, true);
	document.addEventListener('keydown', function (event) {
		if (event.key === 'Escape') dismissTile();
	});

	var firstBox = root.querySelector('.hs-decks-container-server[data-hs-decks-embed]');
	if (firstBox) {
		var initial = 'deckview';
		try {
			var saved = localStorage.getItem(VIEW_KEY);
			if (saved === 'cards' || saved === 'list') initial = saved;
		} catch { /* Session only. */ }
		root.querySelectorAll('[data-hs-decks-embed]').forEach(function (box) {
			box.classList.toggle('hs-view-list', initial === 'list');
			box.classList.toggle('hs-view-deckview', initial === 'deckview');
			if (initial === 'deckview') box.dispatchEvent(new CustomEvent('hs:deckview', { bubbles: true }));
		});
		markViews(initial);
	}

	root.addEventListener('input', function (event) {
		if (event.target.hasAttribute && event.target.hasAttribute('data-hs-arch-search')) {
			query = String(event.target.value || '').trim().toLowerCase().slice(0, 60);
			if (!searching) {
				searching = window.requestAnimationFrame(applySearch);
			}
		}
	});
	root.addEventListener('submit', function (event) {
		if (event.target.classList && event.target.classList.contains('hs-arch-search')) {
			event.preventDefault();
			applySearch();
		}
	});

	// Keep the view switch, delegated copy controls and the rest of the detail page in place.
	function mountPager(nav, grid) {
		var current = Number(nav.dataset.page);
		var wanted = current;
		var generation = 0;
		var timer;
		var controller;

		function show(url, add, page, step) {
			var id = ++generation;
			window.clearTimeout(timer);
			if (controller) controller.abort();
			wanted = page;
			grid.removeAttribute('aria-busy');
			if (page === current) {
				// Back changes the address before its response arrives. A click can cancel that swap.
				if (add && (Number(new URL(location.href).searchParams.get('builds')) || 1) !== current) {
					window.history.pushState(null, '', url.href);
				}
				return;
			}

			grid.setAttribute('aria-busy', 'true');
			// Collapse bursts of clicks into a single request for the final page.
			timer = window.setTimeout(function () {
				controller = window.AbortController ? new AbortController() : null;
				load(url.pathname + url.search, controller ? controller.signal : undefined).then(function (html) {
					if (id !== generation) return;
					var doc = parse(html);
					var next = doc.querySelector('#hs-arch-decks .hs-arch-builds .hs-decks-grid');
					var pager = doc.querySelector('#hs-arch-decks .hs-arch-all');
					if (!next || !pager || Number(pager.dataset.page) !== page) throw new Error('Invalid deck page');

					var top = nav.getBoundingClientRect().top;
					var focused = nav.contains(document.activeElement);
					if (add) window.history.pushState(null, '', url.href);
					grid.replaceChildren.apply(grid, toArray(next.children));
					grid.dispatchEvent(new CustomEvent('hs:deckview', { bubbles: true }));
					nav.replaceChildren.apply(nav, toArray(pager.children));
					nav.dataset.pages = pager.dataset.pages;
					nav.dataset.page = pager.dataset.page;
					current = page;
					controller = null;
					grid.removeAttribute('aria-busy');
					live.textContent = 'Сборки: ' + nav.querySelector('span').textContent;
					if (focused) {
						(nav.querySelector('[data-step="' + step + '"]') || nav.querySelector('a')).focus({ preventScroll: true });
					}
					if (add && top >= 0 && top < window.innerHeight) {
						window.scrollBy({ top: nav.getBoundingClientRect().top - top, behavior: 'instant' });
					}
					if (animated() && grid.animate) {
						grid.animate([{ opacity: .65, transform: 'translateX(' + step * 6 + 'px)' }, { opacity: 1, transform: 'none' }], { duration: 135, easing: 'ease-out' });
					}
				}).catch(function () {
					if (id !== generation) return;
					if (add) window.location.assign(url.href);
					else window.location.reload();
				});
			}, add ? 65 : 0);
		}

		nav.addEventListener('click', function (event) {
			var link = event.target.closest('a[data-step]');
			if (!link || event.defaultPrevented || event.button || event.ctrlKey || event.shiftKey || event.altKey || event.metaKey) return;
			var url = new URL(link.href);
			if (url.origin !== location.origin || url.pathname !== location.pathname) return;
			event.preventDefault();
			var step = Number(link.dataset.step);
			var page = Math.max(1, Math.min(Number(nav.dataset.pages), wanted + step));
			if (page === wanted) return;
			if (page === 1) url.searchParams.delete('builds');
			else url.searchParams.set('builds', page);
			show(url, true, page, step);
		});
		window.addEventListener('popstate', function () {
			var url = new URL(location.href);
			var page = Number(url.searchParams.get('builds')) || 1;
			show(url, false, page, page < current ? -1 : 1);
		});
	}

	var pager = root.querySelector('#hs-arch-decks .hs-arch-all[data-pages]');
	var builds = root.querySelector('#hs-arch-decks .hs-arch-builds .hs-decks-grid');
	if (canSwap && pager && builds && builds.replaceChildren) mountPager(pager, builds);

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
		var tool = event.target.closest('[data-hs-arch-unfold], [data-hs-arch-view]');
		if (tool && root.contains(tool)) {
			if (tool.hasAttribute('data-hs-arch-unfold')) {
				unfold(tool);
			} else {
				deckView(tool);
			}
			return;
		}
		var metrics = event.target.closest('.hs-arch-metrics');
		if (metrics) {
			metrics.setAttribute('aria-expanded', metrics.getAttribute('aria-expanded') === 'true' ? 'false' : 'true');
			return;
		}
		var control = event.target.closest('[data-hs-arch-sort]');
		if (control && root.contains(control)) {
			var table = control.closest('table[data-hs-arch-sortable]');
			var header = control.closest('th');
			if (table && header && table.tBodies[0]) {
				event.preventDefault();
				sortTable(table, header, control.getAttribute('data-hs-arch-sort'));
				if (control.tagName === 'A') {
					var sort = new URL(control.href).searchParams.get('sort') || DEFAULTS.sort;
					var direction = header.getAttribute('aria-sort') === 'ascending' ? 'asc' : 'desc';
					var standard = sort === 'name' ? 'asc' : 'desc';
					var order = direction === standard ? '' : direction;
					retarget('sort', sort);
					retarget('order', order);
					toArray(table.querySelectorAll('thead a[data-hs-arch-sort]')).forEach(function (link) {
						var next = link === control && !order ? (direction === 'asc' ? 'desc' : 'asc') : '';
						link.setAttribute('href', setParam(link.href, 'order', next));
					});
					if (canSwap) {
						safely(function () {
							window.history.replaceState(state(), '', setParam(setParam(window.location.href, 'sort', sort), 'order', order));
						});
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
					safely(function () {
						window.history.pushState(window.history.state, '', '#' + section.id);
					});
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
				bar(group).style.transform = highlight(group, filter.link);
			}
			go(filter.url, true);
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
		safely(function () {
			window.history.replaceState(state(), '', window.location.href);
		});
		// The entry on screen keeps its scroll offset up to date (at most every 250 ms, and on leaving).
		var saving = 0;
		var save = function () {
			saving = 0;
			if (window.history.state && window.history.state.hsArchetypes) {
				remember();
			}
		};
		window.addEventListener('scroll', function () {
			if (!saving) {
				saving = window.setTimeout(save, 1000);
			}
		}, { passive: true });
		window.addEventListener('pagehide', save);
		window.addEventListener('popstate', function (event) {
			window.clearTimeout(saving);
			saving = 0;
			// A change of the #fragment alone keeps the view on screen, unless a newer view is still on its
			// way: then Back or Forward wins over it.
			if (event.state && event.state.hsArchetypes && (bare(window.location.href) !== bare(shown) || inflight || queue.length)) {
				go(new URL(window.location.href), false, typeof event.state.y === 'number' ? event.state.y : undefined);
			}
		});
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

	// Keep focused header controls clear of the sticky first column on horizontal scroll.
	root.addEventListener('focusin', function (event) {
		var control = event.target.closest('thead :is(a, button)');
		if (!control || !root.contains(control)) {
			return;
		}
		var wrap = control.closest('.hs-arch-scroll');
		if (!wrap || wrap.scrollWidth <= wrap.clientWidth + 1) {
			return;
		}
		var sticky = wrap.querySelector('thead th.hs-arch-table__text');
		if (!sticky || sticky.contains(control) || window.getComputedStyle(sticky).position !== 'sticky') {
			return;
		}
		var stickyRight = sticky.getBoundingClientRect().right;
		var wrapRect = wrap.getBoundingClientRect();
		var rect = control.getBoundingClientRect();
		if (rect.left < stickyRight) {
			wrap.scrollLeft -= (stickyRight - rect.left + 8);
		} else if (rect.right > wrapRect.right) {
			wrap.scrollLeft += (rect.right - wrapRect.right + 8);
		}
	});

	root.classList.add('is-enhanced');
	placeBars(null);
})();
