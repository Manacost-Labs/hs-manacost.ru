/*
 * /library/ — filters, tabs and pages without a full reload. The script fetches the same server-rendered
 * address, cuts the library out of it and swaps only the parts that changed; the address, title and
 * history follow. Without the script the GET form and links work as before.
 */
(function () {
	'use strict';
	var root = document.getElementById('hscl-root');
	if (!root || !window.fetch || !window.DOMParser || !window.history.pushState || !window.AbortController) {
		return;
	}
	var reduce = window.matchMedia('(prefers-reduced-motion: reduce)');
	var cache = new Map();
	var CACHE_SIZE = 24;
	var CACHE_AGE = 10 * 60 * 1000;
	var SEARCH_DELAY = 250;
	var KEY_DELAY = 700;
	var current = null; // The navigation in flight: { key, controller, slow }.
	var searching = false; // Searches typed in a row share one history entry.
	var token = 0;
	var heldHeight = null;
	var searchTimer = 0;
	var selectTimer = 0;
	var keyed = null;
	var SOFT = '.hscl-modes a, .hscl-kinds a, .hscl-links a, .hscl-pages a, .hscl-view a, .hscl-summary a, .hscl-empty a';
	var PREFETCH = '.hscl-modes a, .hscl-kinds a, .hscl-pages a[rel="next"]';

	document.documentElement.classList.add('hscl-js');

	function strip(href) {
		return String(href).split('#')[0];
	}

	// Address of the list on screen; a history step to the same address (a hash change) swaps nothing.
	var shown = strip(location.href);
	// Last scroll position, kept by the scroll listener: reading it in a swap would force a layout.
	var scrolledTo = window.scrollY;
	var previous = document.referrer;

	function main() {
		return document.getElementById('hs-card-library');
	}

	function libraryUrl(href) {
		var url;
		try {
			url = new URL(href, location.href);
		} catch (e) {
			return null;
		}
		return url.origin === location.origin && /^\/library\//.test(url.pathname) ? url : null;
	}

	/* ---------- Fetching ---------- */

	// The library part of a page and its title; the slice keeps parsing to the region the page needs.
	function extract(text) {
		var start = text.indexOf('id="hscl-root"');
		var end = text.indexOf('id="hscl-root-end"');
		var title = /<title[^>]*>([\s\S]*?)<\/title>/i.exec(text);
		if (start < 0 || end < start) {
			return null;
		}
		start = text.lastIndexOf('<div', start);
		end = text.lastIndexOf('<i', end);
		return { html: text.slice(start, end) + '</div>', title: title ? title[1] : '' };
	}

	function remember(key, request) {
		cache.delete(key);
		cache.set(key, request);
		while (cache.size > CACHE_SIZE) {
			cache.delete(cache.keys().next().value);
		}
	}

	// One request per address; a prefetch and a click share it. Each request has its own controller, so a
	// caller never aborts a request someone else still waits for; failed and aborted requests leave the
	// cache at once.
	function load(url) {
		var key = strip(url.href);
		var hit = cache.get(key);
		if (hit && Date.now() - hit.at < CACHE_AGE) {
			remember(key, hit);
			return hit;
		}
		var controller = new AbortController();
		var request = fetch(key, { credentials: 'same-origin', signal: controller.signal, headers: { Accept: 'text/html' } }).then(function (response) {
			if (!response.ok) {
				throw new Error('status ' + response.status);
			}
			// A redirect out of the library is a different page: the browser opens it in full.
			if (response.url && !libraryUrl(response.url)) {
				throw new Error('left the library');
			}
			return response.text().then(function (text) {
				var part = extract(text);
				if (!part) {
					throw new Error('no library');
				}
				part.url = response.url || key;
				return part;
			});
		});
		var entry = { at: Date.now(), request: request, controller: controller, key: key };
		request.catch(function () {
			forget(entry);
		});
		remember(key, entry);
		return entry;
	}

	function forget(entry) {
		if (cache.get(entry.key) === entry) {
			cache.delete(entry.key);
		}
	}

	// Stop a request nobody needs any more: it leaves the cache before anyone else can pick it up.
	function drop(entry) {
		if (entry && entry.controller) {
			forget(entry);
			entry.controller.abort();
		}
	}

	function prefetch(link) {
		var url = libraryUrl(link.href);
		if (url && strip(url.href) !== shown && !cache.has(strip(url.href))) {
			load(url).request.catch(function () {});
		}
	}

	/* ---------- Swapping ---------- */

	function field(el) {
		return el && /^(INPUT|SELECT|TEXTAREA)$/.test(el.tagName) && el.type !== 'hidden';
	}

	function signature(el) {
		return el.tagName + '.' + el.className;
	}

	// Path of child indexes from the root to an element, to find its twin after a swap.
	function pathOf(el) {
		var path = [];
		while (el && el !== root) {
			var parent = el.parentElement;
			if (!parent) {
				return null;
			}
			path.unshift(Array.prototype.indexOf.call(parent.children, el));
			el = parent;
		}
		return el === root ? path : null;
	}

	function byPath(path) {
		var el = root;
		for (var i = 0; el && i < path.length; i++) {
			el = el.children[path[i]];
		}
		return el;
	}

	// Whether a part is unchanged. The tab bar the script adds is set aside while comparing; the native tree
	// comparison is much cheaper than serialising both sides.
	function unchanged(old, next) {
		var added = Array.prototype.map.call(old.querySelectorAll('.hscl-tabbar'), function (bar) {
			return [bar, bar.parentNode];
		});
		added.forEach(function (pair) {
			pair[0].remove();
		});
		var classes = ['hscl-fade', 'hscl-enter'].filter(function (name) {
			return old.classList.contains(name);
		});
		classes.forEach(function (name) {
			old.classList.remove(name);
		});
		var same = old.isEqualNode(next);
		classes.forEach(function (name) {
			old.classList.add(name);
		});
		added.forEach(function (pair) {
			pair[1].appendChild(pair[0]);
		});
		return same;
	}

	function sameShape(old, next) {
		if (old.tagName !== next.tagName || old.children.length !== next.children.length) {
			return false;
		}
		for (var i = 0; i < old.children.length; i++) {
			if (signature(old.children[i]) !== signature(next.children[i])) {
				return false;
			}
		}
		return true;
	}

	// Replace only what changed. The way down to the list and to the field being typed in is walked, so
	// the field keeps its value and caret; everything else that differs is replaced whole.
	function patch(old, next, keep, changed) {
		if (old === keep) {
			return;
		}
		var region = main();
		var walk = old === root || (region && old.contains(region)) || (keep && old.contains(keep));
		// Containers on the way down are walked without serialising them; only the parts are compared.
		if (!(walk && sameShape(old, next)) && unchanged(old, next)) {
			return;
		}
		if (walk && sameShape(old, next)) {
			if (old !== root && old.className !== next.className) {
				old.className = next.className;
			}
			for (var i = old.children.length - 1; i >= 0; i--) {
				patch(old.children[i], next.children[i], keep, changed);
			}
			return;
		}
		if (old === root) {
			root.replaceChildren();
			Array.prototype.slice.call(next.childNodes).forEach(function (node) {
				if (node.nodeType === 1) {
					later(node);
				}
				root.appendChild(entering(document.adoptNode(node)));
				changed.push(node);
			});
			return;
		}
		// The parsed node moves into the page instead of being copied; a long list keeps only its first
		// items for now, the rest follow in later tasks.
		later(next);
		var fresh = entering(document.adoptNode(next));
		old.replaceWith(fresh);
		changed.push(fresh);
	}

	// Lists of the new part beyond the first screen, { list, items } waiting to be appended; null while a
	// swap needs the whole list at once (Back and Forward restore a scroll position).
	var FIRST = 12;
	var BATCH = 12;
	var filling = null;

	function later(node) {
		if (!filling) {
			return;
		}
		node.querySelectorAll('.hscl-grid, .hscl-table tbody').forEach(function (list) {
			if (list.children.length > FIRST) {
				var items = Array.prototype.slice.call(list.children, FIRST);
				items.forEach(function (item) {
					item.remove();
				});
				filling.push({ list: list, items: items });
			}
		});
	}

	// One batch per task. A list stays whole even when a newer navigation starts meanwhile (that one may be
	// cancelled and leave this list on screen); a list a newer swap has replaced is skipped.
	function appendRest(queue, done) {
		while (queue.length && !queue[0].list.isConnected) {
			queue.shift();
		}
		var next = queue[0];
		if (!next) {
			done();
			return;
		}
		var fragment = document.createDocumentFragment();
		next.items.splice(0, BATCH).forEach(function (item) {
			fragment.appendChild(document.adoptNode(item));
		});
		next.list.appendChild(fragment);
		if (!next.items.length) {
			queue.shift();
		}
		window.setTimeout(function () {
			appendRest(queue, done);
		}, 0);
	}

	// New parts start faded before they are inserted, which costs no extra style pass.
	function entering(node) {
		if (!reduce.matches && node.nodeType === 1) {
			node.classList.add('hscl-fade', 'hscl-enter');
		}
		return node;
	}

	function fade(nodes) {
		if (reduce.matches) {
			return;
		}
		requestAnimationFrame(function () {
			requestAnimationFrame(function () {
				nodes.forEach(function (node) {
					if (node.nodeType === 1) {
						node.classList.remove('hscl-enter');
					}
				});
				window.setTimeout(function () {
					nodes.forEach(function (node) {
						if (node.nodeType === 1) {
							node.classList.remove('hscl-fade');
						}
					});
				}, 260);
			});
		});
	}

	// The list keeps its height through a swap, so nothing below jumps; the hold ends with the next input,
	// or at once when the bottom of the list is below the screen.
	// The height comes from a resize observer, so holding it forces no layout in the swap.
	var shownHeight = 0;
	var watched = null;
	var sizes = window.ResizeObserver ? new ResizeObserver(function (entries) {
		shownHeight = entries[entries.length - 1].borderBoxSize && entries[entries.length - 1].borderBoxSize[0] ? entries[entries.length - 1].borderBoxSize[0].blockSize : entries[entries.length - 1].contentRect.height;
	}) : null;

	function watch() {
		var region = main();
		if (sizes && region && region !== watched) {
			if (watched) {
				sizes.unobserve(watched);
			}
			watched = region;
			sizes.observe(region);
		}
	}

	function hold() {
		var region = main();
		if (!region || !shownHeight) {
			return;
		}
		heldHeight = Math.max(heldHeight || 0, shownHeight);
		region.style.minHeight = heldHeight + 'px';
	}

	function letGo() {
		var region = main();
		heldHeight = null;
		if (region) {
			region.style.minHeight = '';
		}
	}

	function settle() {
		var region = main();
		if (region && region.getBoundingClientRect().bottom > window.innerHeight + 200) {
			letGo();
		}
	}

	function busy(on) {
		var region = main();
		if (region) {
			region.classList.toggle('hscl-loading', on);
			if (on) {
				region.setAttribute('aria-busy', 'true');
			} else {
				region.removeAttribute('aria-busy');
			}
		}
	}

	/* ---------- Screen readers and counters ---------- */

	// One polite status outside the swapped markup says what the new list shows.
	function announce() {
		var live = document.getElementById('hscl-live');
		if (!live) {
			live = document.createElement('p');
			live.id = 'hscl-live';
			live.className = 'hscl-sr';
			live.setAttribute('role', 'status');
			live.setAttribute('aria-live', 'polite');
			document.body.appendChild(live);
		}
		var status = root.querySelector('.hscl-summary [role="status"]');
		var heading = root.querySelector('h1');
		var page = root.querySelector('.hscl-pages [aria-current="page"]');
		var text = (status ? status.textContent : heading ? heading.textContent : '').trim();
		if (page && !status) {
			text += ', страница ' + page.textContent.trim();
		}
		live.textContent = '';
		window.setTimeout(function () {
			live.textContent = text;
		}, 60);
	}

	// A swapped list is a page view for Yandex Metrika, when its counter is on the page.
	function count(url) {
		var referer = previous;
		previous = url;
		Object.keys(window).forEach(function (name) {
			if (/^yaCounter\d+$/.test(name) && window[name] && typeof window[name].hit === 'function') {
				window[name].hit(url, { title: document.title, referer: referer });
			}
		});
		// GA4 enhanced measurement already counts history changes; a manual page_view would count twice.
	}

	/* ---------- Tabs: the gold bar slides to the current tab ---------- */

	function bars() {
		root.querySelectorAll('.hscl-modes ul, .hscl-kinds ul').forEach(function (list) {
			var bar = list.querySelector('.hscl-tabbar');
			if (!bar) {
				bar = document.createElement('span');
				bar.className = 'hscl-tabbar';
				bar.setAttribute('aria-hidden', 'true');
				list.appendChild(bar);
			}
			place(bar, list.querySelector('a[aria-current]'));
		});
	}

	function place(bar, link) {
		if (!link) {
			bar.style.opacity = '0';
			return;
		}
		bar.style.opacity = '1';
		bar.style.width = link.offsetWidth + 'px';
		bar.style.transform = 'translate(' + link.offsetLeft + 'px,' + (link.offsetTop + link.offsetHeight - 3) + 'px)';
	}

	// Geometry of every bar before a swap, so the new bars start where the old ones were.
	function barState() {
		var state = {};
		root.querySelectorAll('.hscl-tabbar').forEach(function (bar) {
			state[bar.parentElement.parentElement.className] = { width: bar.style.width, transform: bar.style.transform };
		});
		return state;
	}

	function slideFrom(state) {
		root.querySelectorAll('.hscl-modes ul, .hscl-kinds ul').forEach(function (list) {
			var before = state[list.parentElement.className];
			if (!before || list.querySelector('.hscl-tabbar')) {
				return;
			}
			var bar = document.createElement('span');
			bar.className = 'hscl-tabbar hscl-tabbar--still';
			bar.setAttribute('aria-hidden', 'true');
			bar.style.width = before.width;
			bar.style.transform = before.transform;
			list.appendChild(bar);
			void bar.offsetWidth;
			bar.classList.remove('hscl-tabbar--still');
		});
		bars();
	}

	/* ---------- Navigation ---------- */

	function parse(part) {
		var doc = new DOMParser().parseFromString('<!doctype html><title>' + part.title + '</title><body>' + part.html, 'text/html');
		return { next: doc.getElementById('hscl-root'), title: doc.title };
	}

	// The swap itself reads no layout, so the browser renders the new list in its own frame; what needs
	// measurements (tab bar, scroll, focus) runs in that frame before it is painted.
	function apply(parsed, part, url, how, done) {
		var next = parsed.next;
		var queue = typeof how.y === 'number' ? null : [];
		if (!next) {
			location.assign(url.href);
			return;
		}
		var active = document.activeElement;
		var keep = field(active) && root.contains(active) ? active : null;
		var focusPath = !keep && active && root.contains(active) ? pathOf(active) : null;
		var anchor = how.anchor && document.contains(how.anchor) ? how.anchor : null;
		var anchorTop = how.anchorTop || 0;
		var anchorPath = anchor ? pathOf(anchor) : null;
		var anchorClass = anchor ? anchor.className : '';
		var tabs = barState();
		var changed = [];
		var caret = keep && typeof keep.selectionStart === 'number' ? keep.selectionStart : null;
		var y = scrolledTo;
		hold();
		var push = how.push && !(how.search && searching);
		searching = !!how.search;
		filling = queue;
		patch(root, next, keep, changed);
		filling = null;
		watch();
		shown = strip(part.url);
		document.title = parsed.title || document.title;
		fade(changed);
		announce();
		count(part.url);
		requestAnimationFrame(function () {
			if (keep && !document.contains(keep)) {
				// The form changed shape: the same field in the new form takes the focus and caret.
				var same = root.querySelector('.hscl-filters [name="' + keep.name + '"]');
				if (same) {
					same.focus({ preventScroll: true });
					if (null !== caret && same.setSelectionRange) {
						same.setSelectionRange(caret, caret);
					}
				}
			}
			// Tab bars are measured only when a tab row was replaced.
			if (changed.some(function (node) {
				return node.nodeType === 1 && (node.matches('.hscl-modes, .hscl-kinds') || node.querySelector('.hscl-modes, .hscl-kinds'));
			})) {
				slideFrom(tabs);
			}
			if (focusPath) {
				var twin = byPath(focusPath);
				if (twin && twin.focus) {
					twin.focus({ preventScroll: true });
				}
			}
			if (typeof how.y === 'number') {
				window.scrollTo(0, how.y);
			} else if (anchor) {
				// A tab keeps its place on the screen when the banner above changes.
				var twinAnchor = anchorPath ? byPath(anchorPath) : null;
				if (!twinAnchor || twinAnchor.className !== anchorClass) {
					twinAnchor = root.querySelector('.' + anchorClass.split(' ')[0]);
				}
				if (twinAnchor) {
					window.scrollBy(0, twinAnchor.getBoundingClientRect().top - anchorTop);
				}
			}
			if (how.toResults) {
				var results = document.getElementById('hscl-results') || main();
				if (results && results.getBoundingClientRect().top < 0) {
					results.scrollIntoView({ block: 'start', behavior: reduce.matches ? 'auto' : 'smooth' });
				}
			}
			// The address follows in its own task once the new list has been laid out for its first frame:
			// the browser records the scroll position with each entry, and updating the address restyles
			// every link, which would otherwise add to the swap itself. The swap is done by now, so the
			// address is updated even if a newer navigation has started meanwhile; that one records its own.
			window.setTimeout(function () {
				if (push) {
					history.replaceState({ hscl: 1, y: y }, '', location.href);
					history.pushState({ hscl: 1, y: 0 }, '', part.url);
				} else if (how.push) {
					history.replaceState({ hscl: 1, y: y }, '', part.url);
				}
				window.setTimeout(function () {
					appendRest(queue || [], function () {
						settle();
						done();
					});
				}, 0);
			}, 0);
			document.dispatchEvent(new CustomEvent('hscl:navigated', { detail: { url: part.url } }));
		});
	}

	// Address the page is going to: the request in flight, or the list on screen.
	function wanted() {
		return current ? current.key : shown;
	}

	function idle() {
		if (current) {
			window.clearTimeout(current.slow);
		}
		current = null;
		busy(false);
		document.documentElement.removeAttribute('data-hscl-busy');
	}

	// Back to the list on screen while a request is in flight: it is dropped and nothing swaps.
	function cancel() {
		if (current) {
			drop(current.entry);
			token++;
			idle();
		}
	}

	function go(url, how) {
		how = how || {};
		var key = strip(url.href);
		if (current && current.key === key) {
			// The same address again (a double click, Enter during a pending search): one request serves both.
			return;
		}
		if (current) {
			drop(current.entry);
			window.clearTimeout(current.slow);
		}
		if (key === shown) {
			idle();
			token++;
			return;
		}
		var mine = ++token;
		var entry = load(url);
		current = {
			key: key,
			entry: entry,
			slow: window.setTimeout(function () {
				if (token === mine) {
					busy(true);
				}
			}, 120),
		};
		document.documentElement.setAttribute('data-hscl-busy', '1');
		entry.request.then(function (part) {
			if (token !== mine) {
				return;
			}
			window.clearTimeout(current.slow);
			busy(false);
			// Parsing, swapping and painting run in separate tasks, so none blocks input for long.
			var parsed = parse(part);
			window.setTimeout(function () {
				if (token === mine) {
					apply(parsed, part, url, how, function () {
						if (token === mine) {
							current = null;
							document.documentElement.removeAttribute('data-hscl-busy');
						}
					});
				}
			}, 0);
		}, function (error) {
			if (token !== mine) {
				return;
			}
			idle();
			if (!error || error.name !== 'AbortError') {
				location.assign(url.href);
			}
		});
	}

	/* ---------- Filter form ---------- */

	function form() {
		return root.querySelector('.hscl-filters');
	}

	// The address of the form: empty and default fields are left out, like the server's own links.
	function formUrl(target) {
		var url = new URL(target.action, location.href);
		url.search = '';
		target.querySelectorAll('input[name], select[name]').forEach(function (input) {
			var fallback = input.getAttribute('data-default');
			if (input.value !== '' && !(fallback !== null && input.value === fallback)) {
				url.searchParams.append(input.name, input.value);
			}
		});
		return url;
	}

	// Compared with where the page is going, not with the address bar, which changes only after a swap.
	function navigate(url, how) {
		var key = strip(url.href);
		if (key === wanted()) {
			return;
		}
		if (key === shown) {
			cancel();
			return;
		}
		go(url, how);
	}

	function submitNow(target, search) {
		window.clearTimeout(searchTimer);
		window.clearTimeout(selectTimer);
		var url = libraryUrl(formUrl(target).href);
		if (!url) {
			target.submit();
			return;
		}
		navigate(url, { push: true, search: !!search });
	}

	root.addEventListener('submit', function (event) {
		var target = event.target.closest('.hscl-filters');
		if (!target) {
			return;
		}
		event.preventDefault();
		submitNow(target);
	});

	function typed(event) {
		var input = event.target;
		if (input.name !== 'q' || event.isComposing) {
			return;
		}
		window.clearTimeout(searchTimer);
		searchTimer = window.setTimeout(function () {
			var target = input.closest('.hscl-filters');
			if (target) {
				submitNow(target, true);
			}
		}, SEARCH_DELAY);
	}
	root.addEventListener('input', typed);
	// An input method fires its last input while composing; the finished word arrives here.
	root.addEventListener('compositionend', typed);

	// A select chosen with the mouse applies at once; moving through it with the keyboard applies after a
	// pause or when the focus leaves, never one request per key.
	root.addEventListener('keydown', function (event) {
		if (event.target.tagName === 'SELECT') {
			keyed = { select: event.target, at: Date.now() };
		}
	});

	root.addEventListener('change', function (event) {
		var select = event.target;
		if (select.tagName !== 'SELECT' || !select.closest('.hscl-filters')) {
			return;
		}
		var target = select.closest('.hscl-filters');
		window.clearTimeout(selectTimer);
		if (keyed && keyed.select === select && Date.now() - keyed.at < 1000) {
			selectTimer = window.setTimeout(function () {
				keyed = null;
				submitNow(target);
			}, KEY_DELAY);
			return;
		}
		submitNow(target);
	});

	root.addEventListener('focusout', function (event) {
		var select = event.target;
		if (select.tagName === 'SELECT' && keyed && keyed.select === select) {
			keyed = null;
			var target = select.closest('.hscl-filters');
			if (target && formUrl(target).href !== location.href) {
				submitNow(target);
			}
		}
	});

	/* ---------- Links ---------- */

	root.addEventListener('click', function (event) {
		if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
			return;
		}
		var link = event.target.closest(SOFT);
		var url = link && !link.target && !link.hasAttribute('download') ? libraryUrl(link.href) : null;
		if (!url) {
			return;
		}
		event.preventDefault();
		var tab = link.closest('.hscl-modes, .hscl-kinds');
		if (tab) {
			var bar = tab.querySelector('.hscl-tabbar');
			if (bar) {
				place(bar, link);
			}
		}
		// The row clicked is measured now, while the page is laid out, and kept in place after the swap.
		var anchor = tab || link.closest('.hscl-links');
		navigate(url, { push: true, anchor: anchor, anchorTop: anchor ? anchor.getBoundingClientRect().top : 0, toResults: !!link.closest('.hscl-pages') });
	});

	var intent = 0;
	function preload(event) {
		var link = event.target.closest && event.target.closest(PREFETCH);
		if (!link) {
			return;
		}
		window.clearTimeout(intent);
		intent = window.setTimeout(function () {
			prefetch(link);
		}, event.type === 'focusin' ? 0 : 80);
	}
	root.addEventListener('pointerover', preload);
	root.addEventListener('focusin', preload);
	root.addEventListener('pointerout', function () {
		window.clearTimeout(intent);
	});

	/* ---------- History ---------- */

	// The page itself is the first cache entry: going back to it needs no request.
	remember(strip(location.href), { at: Date.now(), request: Promise.resolve({ html: root.outerHTML, title: document.title, url: strip(location.href) }) });
	previous = location.href;
	history.replaceState({ hscl: 1, y: window.scrollY }, '', location.href);
	var saveScroll = 0;
	window.addEventListener('scroll', function () {
		scrolledTo = window.scrollY;
		window.clearTimeout(saveScroll);
		saveScroll = window.setTimeout(function () {
			if (history.state && history.state.hscl) {
				history.replaceState({ hscl: 1, y: window.scrollY }, '', location.href);
			}
		}, 150);
	}, { passive: true });

	window.addEventListener('popstate', function (event) {
		var url = libraryUrl(location.href);
		if (!url || !event.state || !event.state.hscl || strip(location.href) === shown) {
			return;
		}
		go(url, { y: event.state.y || 0 });
	});

	['pointerdown', 'keydown'].forEach(function (type) {
		window.addEventListener(type, function () {
			if (null !== heldHeight) {
				letGo();
			}
		}, { capture: true, passive: true });
	});

	window.addEventListener('resize', bars, { passive: true });
	watch();
	if (document.fonts && document.fonts.ready) {
		document.fonts.ready.then(bars);
	}

	// The back button may restore a page whose form fields were left disabled by an older script version.
	window.addEventListener('pageshow', function () {
		root.querySelectorAll('.hscl-filters [disabled]').forEach(function (input) {
			input.disabled = false;
		});
	});

	bars();
})();
