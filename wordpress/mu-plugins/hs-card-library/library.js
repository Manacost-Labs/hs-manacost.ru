/*
 * /library/ — filters, tabs and pages without a full reload. The script fetches the same server-rendered
 * address, cuts the library out of it and swaps only the parts that changed; the address, title and
 * history follow. Without the script the GET form and links work as before.
 */
(function () {
	'use strict';
	var root = document.getElementById('hscl-root');
	// Keep native controls until the keyboard-accessible player is ready.
	function soundPlayer(audio) {
		const label = audio.getAttribute('aria-label');
		const controls = document.createElement('div');
		controls.className = 'hscl-player';
		const play = document.createElement('button');
		const seek = document.createElement('input');
		const time = document.createElement('span');
		play.type = 'button';
		seek.type = 'range';
		seek.min = '0';
		seek.step = '0.01';
		seek.setAttribute('aria-label', 'Позиция: ' + label);
		seek.disabled = true;
		function clock(seconds) {
			return Math.floor(seconds / 60) + ':' + String(Math.floor(seconds % 60)).padStart(2, '0');
		}
		function update() {
			play.textContent = audio.paused ? '▶' : 'Ⅱ';
			play.setAttribute('aria-label', (audio.paused ? 'Воспроизвести: ' : 'Пауза: ') + label);
			const ready = Number.isFinite(audio.duration) && audio.duration > 0;
			seek.disabled = !ready;
			if (ready) seek.max = audio.duration;
			seek.value = audio.currentTime;
			time.textContent = clock(audio.currentTime) + (ready ? ' / ' + clock(audio.duration) : '');
			seek.setAttribute('aria-valuetext', time.textContent);
		}
		function fallback() {
			audio.dataset.native = 'true';
			controls.remove();
			audio.hidden = false;
			audio.controls = true;
			audio.focus();
		}
		play.addEventListener('click', () => {
			if (!audio.paused) return audio.pause();
			root.querySelectorAll('.hscl-audio audio').forEach(other => {
				if (other !== audio) other.pause();
			});
			audio.play().catch(error => {
				if (error.name !== 'AbortError' && audio.isConnected) fallback();
			});
		});
		seek.addEventListener('input', () => { audio.currentTime = Number(seek.value); });
		['play', 'pause', 'timeupdate', 'durationchange', 'ended'].forEach(event => audio.addEventListener(event, update));
		update();
		controls.append(play, seek, time);
		audio.before(controls);
		audio.controls = false;
		audio.hidden = true;
	}

	function prepareSounds() {
		root.querySelectorAll('.hscl-audio audio[controls]:not([data-native])').forEach(soundPlayer);
	}

	if (root) {
		prepareSounds();
		document.addEventListener('hscl:navigated', prepareSounds);
		document.documentElement.classList.add('hscl-decks-ready');
	}

	if (!root || !window.hsSoftNav || !window.fetch || !window.DOMParser || !window.history.pushState || !window.AbortController) {
		return;
	}
	// Keep the ordinary headings and rank links as the no-script view.
	var preferredFormat;
	function deckStats(container) {
		var rank = container.querySelector('#hscl-rank')?.closest('.hscl-links');
		if (!rank || rank.closest('.hscl-stat-controls')) return;
		var section = rank.closest('section');
		var headings = Array.from(section.querySelectorAll(':scope > h3')).filter(function (heading) {
			return heading.nextElementSibling?.matches('.hscl-sample') &&
				heading.nextElementSibling.nextElementSibling?.matches('.hscl-metrics');
		});
		if (!headings.length) return;
		var controls = document.createElement('div');
		controls.className = 'hscl-stat-controls';
		var formats = document.createElement('div');
		formats.setAttribute('role', 'group');
		formats.setAttribute('aria-label', 'Формат');
		rank.before(controls);
		controls.append(formats, rank);
		var stack = document.createElement('div');
		stack.className = 'hscl-stat-stack';
		controls.after(stack);
		var buttons = headings.map(function (heading, index) {
			var sample = heading.nextElementSibling;
			var panel = document.createElement('div');
			panel.id = 'hscl-format-' + index;
			panel.setAttribute('role', 'group');
			panel.setAttribute('aria-label', heading.textContent);
			panel.append(sample, sample.nextElementSibling);
			stack.append(panel);
			var button = document.createElement('button');
			button.type = 'button';
			button.textContent = heading.textContent;
			button.setAttribute('aria-controls', panel.id);
			button.disabled = headings.length === 1;
			button.addEventListener('click', function () {
				preferredFormat = button.textContent;
				select(button);
			});
			formats.append(button);
			heading.remove();
			return button;
		});
		function select(active) {
			buttons.forEach(function (button, index) {
				button.setAttribute('aria-pressed', String(button === active));
				stack.children[index].setAttribute('aria-hidden', String(button !== active));
			});
		}
		select(buttons.find(function (b) { return b.textContent === preferredFormat; }) || buttons[0]);
	}
	deckStats(root);

	var reduce = window.matchMedia('(prefers-reduced-motion: reduce)');
	var cache = new Map();
	var CACHE_SIZE = 24;
	var CACHE_AGE = 10 * 60 * 1000;
	var SEARCH_DELAY = 250;
	var KEY_DELAY = 700;
	var current = null; // The navigation in flight: { key, controller, slow }.
	var searching = false; // Searches typed in a row share one history entry.
	var addressStep = 0; // The scheduled address update of the last swap.
	var pendingAddress = null; // That update, kept while a newer request may still be cancelled.
	var token = 0;
	var heldHeight = null;
	var heldRegion = null;
	var searchTimer = 0;
	var selectTimer = 0;
	var keyed = null;
	var SOFT = '.hscl-overview a, .hscl-more, .hscl-modes a, .hscl-kinds a, .hscl-links a, .hscl-setpick a, .hscl-pages a, .hscl-order, .hscl-view a, .hscl-summary a, .hscl-empty a';
	var PREFETCH = '.hscl-modes a, .hscl-kinds a, .hscl-pages a[rel="next"]';
	var NEIGHBOUR = '.hscl-neighbours a';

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

	// Any other plain link to a library address (a card, a crumb, a neighbour) opens in place too.
	function pageLink(target) {
		var link = target.closest('a[href]');
		return link && !link.target && !link.hash && !link.matches('[download], [data-hs-lightbox]') && libraryUrl(link.href) ? link : null;
	}

	/* ---------- Fetching ---------- */

	// The library part of a page; the slice keeps parsing to the region the page needs.
	function extract(text) {
		var start = text.indexOf('id="hscl-root"');
		var end = text.indexOf('id="hscl-root-end"');
		if (start < 0 || end < start) {
			return null;
		}
		start = text.lastIndexOf('<div', start);
		end = text.lastIndexOf('<i', end);
		return { html: text.slice(start, end) + '</div>' };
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
		var request = window.hsSoftNav.get(key, 'library', controller.signal, extract).then(function (part) {
			var final = libraryUrl(part.url);
			if (!final) {
				throw new Error('left the library');
			}
			return { html: part.html, title: part.title, meta: part.meta, url: final.href, styles: addStyles(part.html) };
		});
		var entry = { at: Date.now(), request: request, controller: controller, key: key };
		request.then(function () {
			entry.loaded = true;
		}, function () {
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

	// Stop a request nobody needs any more: it leaves the cache before anyone else can pick it up. An answer
	// that has already arrived stays cached for the next visit.
	function drop(entry) {
		if (entry && entry.controller && !entry.loaded) {
			forget(entry);
			entry.controller.abort();
		}
	}

	// Pages asked for ahead and not opened yet: address → time. nginx gives one reader 60 library pages a minute
	// (20 on the mirror), so a look over the grid must leave room for the cards the reader opens.
	var ahead = new Map();
	var AHEAD = 12;
	var MINUTE = 60 * 1000;
	var aheadAfter = 0; // A refused or lost request stops these for a minute.
	function prefetch(link) {
		var url = libraryUrl(link.href);
		var key = url && strip(url.href);
		var now = Date.now();
		ahead.forEach(function (at, old) {
			if (now - at > MINUTE) ahead.delete(old);
		});
		if (!url || key === shown || cache.has(key) || ahead.size >= AHEAD || now < aheadAfter) {
			return;
		}
		ahead.set(key, now);
		load(url).request.then(function (part) { warmCard(part.html); }, function (error) {
			if (error.name !== 'AbortError') aheadAfter = Date.now() + MINUTE;
		});
	}

	// The picture of a card about to open: the page then appears with it.
	function warmCard(html) {
		var at = html.indexOf('hscl-detail__card');
		var tag = at < 0 ? null : /<img\b[^>]*>/.exec(html.slice(at, at + 4000));
		var source = tag && new DOMParser().parseFromString(tag[0], 'text/html').querySelector('img');
		if (!source) return;
		var image = new Image();
		image.referrerPolicy = 'no-referrer';
		image.srcset = source.srcset;
		image.src = source.src;
	}

	/* ---------- Files a card page needs beyond a list ---------- */

	// The server names them on the root of a card page. Styles are in place before the page is shown (a slow
	// file does not hold it for more than a second and a half), scripts start after it.
	function filesOf(html) {
		var tag = /^<div\b[^>]*\bdata-hscl-files="[^"]*"/.exec(html);
		var holder = tag && new DOMParser().parseFromString(tag[0] + '>', 'text/html').body.firstElementChild;
		return holder ? JSON.parse(holder.dataset.hsclFiles) : { styles: [], scripts: [] };
	}

	function addStyles(html) {
		var missing = filesOf(html).styles.filter(function (file) { return !document.getElementById(file.id); });
		return missing.length ? Promise.all(missing.map(function (file) {
			return new Promise(function (resolve) {
				var link = document.createElement('link');
				link.rel = 'stylesheet';
				link.id = file.id;
				link.href = file.url;
				link.onload = link.onerror = resolve;
				window.setTimeout(resolve, 1500);
				// Their place on a card page is before the library's own styles, which adjust them.
				var own = document.getElementById('hs-category-archive-css') || document.getElementById('hs-card-library-css');
				if (own) own.before(link);
				else document.head.appendChild(link);
			});
		})) : null;
	}

	function addScripts(files) {
		files.forEach(function (file) {
			if (document.getElementById(file.id)) return;
			if (file.config) window[file.config[0]] = file.config[1];
			var script = document.createElement('script');
			script.id = file.id;
			script.src = file.url;
			script.async = false;
			document.body.appendChild(script);
		});
	}

	/* ---------- Swapping ---------- */

	function field(el) {
		return el && /^(INPUT|SELECT|TEXTAREA)$/.test(el.tagName) && el.type !== 'hidden';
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

	// Keep the tab row and its moving selection when only the current link changes.
	function updateTabs(old, next, changed) {
		var links = old.querySelectorAll('a');
		var fresh = next.querySelectorAll('a');
		if (links.length !== fresh.length || !Array.from(links).every(function (link, i) {
			return link.href === fresh[i].href && link.textContent === fresh[i].textContent;
		})) {
			return false;
		}
		links.forEach(function (link, i) {
			if (fresh[i].hasAttribute('aria-current')) {
				if (!link.hasAttribute('aria-current')) {
					link.setAttribute('aria-current', 'page');
					// Measure once in finish(), after the new results have painted.
					changed.push(old);
				}
			} else {
				link.removeAttribute('aria-current');
			}
		});
		return true;
	}

	function unchanged(old, next, changed) {
		if (old.matches('.hscl-modes, .hscl-kinds') && updateTabs(old, next, changed)) {
			return true;
		}
		// Removing a focused crest forces layout in the middle of the swap. When the
		// choices are stable, only their URLs, rel and current selection change.
		if (old.matches('.hscl-icons') && old.contains(document.activeElement)) {
			var icons = old.querySelectorAll('a');
			var fresh = next.querySelectorAll('a');
			if (icons.length === fresh.length && Array.from(icons).every(function (link, i) {
				var children = fresh[i].childNodes;
				return link.childNodes.length === children.length && Array.from(link.childNodes).every(function (child, j) {
					return child.isEqualNode(children[j]);
				});
			})) {
				icons.forEach(function (link, i) { attributes(link, fresh[i]); });
				return true;
			}
		}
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
		return same;
	}

	// Replace only what changed. Containers on the way down to the list and to the field being typed in are
	// walked: their children are matched by tag and class, so a part that appears or disappears (the page
	// links, the reset link) is inserted or removed alone, and the form with its focused field stays in place.
	// Everything else that differs is replaced whole. Returns the node now in the page.
	function patch(old, next, keep, changed) {
		if (old === keep) {
			return old;
		}
		if (resultsLater && old.id === 'hscl-results') {
			resultsLater.push([old, next]);
			return old;
		}
		var region = main();
		var walk = old === root || (region && old.contains(region)) || (keep && old.contains(keep));
		if (walk) {
			attributes(old, next);
			reconcile(old, next, keep, changed);
			return old;
		}
		if (unchanged(old, next, changed)) {
			return old;
		}
		// The parsed node moves into the page instead of being copied; a long list keeps only its first
		// items for now, the rest follow in later tasks.
		var fresh = insertable(next);
		// The same banner keeps its decoded picture.
		var art = old.querySelector('.hs-cat-head__art');
		var freshArt = art && fresh.querySelector('.hs-cat-head__art');
		if (freshArt && art.isEqualNode(freshArt)) freshArt.replaceWith(art);
		if (old.id === 'hscl-results' && filling && !filling.prepared) reuseCards(old, fresh, filling.queue);
		old.replaceWith(fresh);
		changed.push(fresh);
		return fresh;
	}

	// A walked container takes the new attributes (a form's action, a class) without being replaced.
	function attributes(old, next) {
		Array.prototype.slice.call(old.attributes).forEach(function (attr) {
			if (!next.hasAttribute(attr.name)) {
				old.removeAttribute(attr.name);
			}
		});
		Array.prototype.forEach.call(next.attributes, function (attr) {
			if (old.getAttribute(attr.name) !== attr.value) {
				old.setAttribute(attr.name, attr.value);
			}
		});
	}

	// Keep decoded art for cards that survived a filter.
	// Only the pending batches for this response may receive detached nodes.
	function reuseCards(old, fresh, queue) {
		var grid = old.querySelector('.hscl-grid');
		var next = fresh.querySelector('.hscl-grid');
		if (!grid || !next || !grid.firstElementChild?.hasAttribute('data-rarity') ||
			!next.firstElementChild?.hasAttribute('data-rarity')) return;
		var cards = new Map();
		Array.from(grid.children).forEach(function (item) {
			var link = item.querySelector('.hscl-card__link');
			if (link) cards.set(link.getAttribute('href'), item);
		});
		function reuse(item) {
			var incomingLink = item.querySelector('.hscl-card__link');
			var key = incomingLink && incomingLink.getAttribute('href');
			var previous = key ? cards.get(key) : null;
			if (!previous) return item;
			var previousLink = previous.querySelector('.hscl-card__link');
			var image = previous.querySelector('img');
			var incoming = item.querySelector('img');
			if (!previousLink || !image || !incoming || image.classList.contains('is-broken') ||
				image.getAttribute('src') !== incoming.getAttribute('src') ||
				image.getAttribute('srcset') !== incoming.getAttribute('srcset') ||
				image.alt !== incoming.alt) return item;
			cards.delete(key);
			var prevName = previousLink.querySelector('.hscl-card__name');
			var nextName = incomingLink.querySelector('.hscl-card__name');
			if (prevName && nextName && !prevName.isEqualNode(nextName)) {
				prevName.replaceWith(nextName);
			}
			var prevStats = previousLink.querySelector('.hscl-card__stats');
			var nextStats = incomingLink.querySelector('.hscl-card__stats');
			if (prevStats && nextStats) {
				if (!prevStats.isEqualNode(nextStats)) prevStats.replaceWith(nextStats);
			} else if (nextStats) {
				previousLink.append(nextStats);
			} else if (prevStats) {
				prevStats.remove();
			}
			image.loading = incoming.loading;
			image.fetchPriority = incoming.fetchPriority;
			return previous;
		}
		var first = Array.from(next.children).map(reuse);
		grid.replaceChildren(...first);
		next.replaceWith(grid);
		queue.forEach(function (entry) {
			if (entry.list !== next) return;
			entry.list = grid;
			entry.items = entry.items.map(reuse);
		});
	}

	function insertable(node) {
		later(node, filling);
		return entering(document.adoptNode(node));
	}

	// Classes the script adds while a part fades in are not part of its identity.
	function identity(el) {
		var id = el.tagName + '.' + el.className.replace(/\bhscl-(fade|enter)\b/g, '').replace(/\s+/g, ' ').trim();
		// Form fields share a class; each is told apart by its control.
		var control = el.classList.contains('hscl-field') ? el.querySelector('[name]') : null;
		return control ? id + '#' + control.name : id;
	}

	function reconcile(old, next, keep, changed) {
		var olds = Array.prototype.slice.call(old.children);
		var news = Array.prototype.slice.call(next.children);
		var used = [];
		var from = 0;
		var pairs = news.map(function (fresh) {
			var id = identity(fresh);
			for (var k = from; k < olds.length; k++) {
				if (identity(olds[k]) === id) {
					used[k] = true;
					from = k + 1;
					return [olds[k], fresh];
				}
			}
			return [null, fresh];
		});
		olds.forEach(function (node, k) {
			if (!used[k]) {
				node.remove();
			}
		});
		var previous = null;
		pairs.forEach(function (pair) {
			var node;
			if (pair[0]) {
				node = patch(pair[0], pair[1], keep, changed);
			} else {
				node = insertable(pair[1]);
				if (previous) {
					previous.after(node);
				} else {
					old.prepend(node);
				}
				changed.push(node);
			}
			previous = node;
		});
	}

	// Lists of the new part beyond the first screen, { list, items } waiting to be appended; null while a
	// swap needs the whole list at once (Back and Forward restore a scroll position).
	var FIRST = 8;
	var TAB_FIRST = 4;
	var BATCH = 4;
	var filling = null;
	// While the controls are patched, the results box waits here for the next task: [old, next] pairs.
	var resultsLater = null;

	// The next task: scheduler.postTask where there is one, otherwise a zero timer.
	function soon(callback) {
		if (window.scheduler && typeof window.scheduler.postTask === 'function') {
			window.scheduler.postTask(callback, { priority: 'user-visible' });
			return;
		}
		window.setTimeout(callback, 0);
	}

	function later(node, batch) {
		if (!batch || (batch.prepared && node.contains(batch.prepared))) {
			return;
		}
		var lists = node.querySelectorAll('.hscl-grid, .hscl-table tbody');
		var deferred = false;
		// Share the first paint across separate overview sections as well as tier groups.
		lists.forEach(function (list) {
			var shownItems = Math.min(batch.remaining, list.children.length);
			batch.remaining -= shownItems;
			if (list.children.length > shownItems) {
				var items = Array.prototype.slice.call(list.children, shownItems);
				items.forEach(function (item) {
					item.remove();
				});
				batch.queue.push({ list: list, items: items });
				deferred = true;
			}
		});
		if (!deferred) {
			return;
		}
		// What follows the last list inside the new part (the page links) comes after every list of the part
		// is complete, so it never moves down while the lists grow.
		var tail = [];
		for (var el = lists[lists.length - 1]; el && el !== node; el = el.parentNode) {
			while (el.nextSibling) {
				tail.push([el.parentNode, el.nextSibling]);
				el.nextSibling.remove();
			}
		}
		batch.queue.push({ part: node, tail: tail });
	}

	// A file that came while its card waited off the page told nobody, so the placeholder would stay.
	function arrived(item) {
		item.querySelectorAll('img[data-hs-skeleton]').forEach(function (image) {
			if (image.complete && image.naturalWidth) image.removeAttribute('data-hs-skeleton');
		});
		return item;
	}

	// One batch per task. A list stays whole even when a newer navigation starts meanwhile (that one may be
	// cancelled and leave this list on screen); a list a newer swap has replaced is skipped.
	function appendRest(queue, done) {
		// A hidden tab renders nothing, so the rest goes in at once.
		if (document.hidden) {
			queue.forEach(function (entry) {
				if (entry.tail) {
					(entry.part.isConnected ? entry.tail : []).forEach(function (pair) {
						pair[0].appendChild(document.adoptNode(pair[1]));
					});
				} else if (entry.list.isConnected) {
					entry.list.append.apply(entry.list, entry.items.splice(0).map(function (item) {
						return document.adoptNode(arrived(item));
					}));
				}
			});
			queue.length = 0;
		}
		while (queue.length && !(queue[0].list || queue[0].part).isConnected) {
			queue.shift();
		}
		var next = queue[0];
		if (!next) {
			done();
			return;
		}
		if (next.tail) {
			next.tail.forEach(function (pair) {
				pair[0].appendChild(document.adoptNode(pair[1]));
			});
			queue.shift();
		} else {
			var fragment = document.createDocumentFragment();
			next.items.splice(0, BATCH).forEach(function (item) {
				fragment.appendChild(arrived(item));
			});
			next.list.appendChild(fragment);
			if (!next.items.length) {
				queue.shift();
			}
		}
		// The next batch waits for this one to be rendered, so a frame never lays out more than one batch
		// (a hidden tab renders no frames: the rest went in at once above).
		afterFrame(function () {
			appendRest(queue, done);
		});
	}

	// New parts start faded before they are inserted, which costs no extra style pass. Another page is
	// shown at once.
	var opening = false;
	function entering(node) {
		if (!opening && performance.now() >= slowFramesUntil && !reduce.matches && node.nodeType === 1 && node.matches('.hscl-results, .hscl-section, .hscl-detail, .hscl-overview, .hscl-empty')) {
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

	// The list keeps its height through a swap, so nothing below it (the related links, the footer) jumps
	// while the new list fills in; the hold ends with the next input, or once the list is complete and its
	// bottom is below the screen. The held box is the results list, or the whole library on pages without
	// one. Its height is read when the answer arrives, in a task separate from the swap (layout is usually
	// still valid there; if not, it is laid out once, not the new list); no observer runs while the new list
	// renders.
	function box() {
		return document.getElementById('hscl-results') || main();
	}

	function measure() {
		var region = box();
		return region ? { id: region.id, height: region.getBoundingClientRect().height, total: main().getBoundingClientRect().height } : null;
	}

	// Detail pages and lists may share only the outer frame.
	function hold(shownBox) {
		var region = box();
		if (!region || !shownBox) return;
		var same = shownBox.id === region.id;
		heldRegion = same ? region : main();
		heldHeight = same ? shownBox.height : shownBox.total;
		heldRegion.style.minHeight = heldHeight + 'px';
	}

	function letGo() {
		if (heldRegion) heldRegion.style.minHeight = '';
		heldHeight = null;
		heldRegion = null;
	}

	// A visible but occluded tab can receive one animation frame per second. Yield
	// between batches as usual, without waiting a dozen seconds for those frames.
	var slowFramesUntil = 0;
	function afterFrame(callback, filter) {
		var start = performance.now();
		if (document.hidden || start < slowFramesUntil) {
			soon(callback);
			return;
		}
		var frame = requestAnimationFrame(function () {
			if (filter) window.clearTimeout(timer);
			if (performance.now() - start > 200) slowFramesUntil = performance.now() + 2500;
			soon(callback);
		});
		// Cap only the initial filter wait. Full tab swaps keep their frame budget.
		if (!filter) return;
		var timer = window.setTimeout(function () {
			window.cancelAnimationFrame(frame);
			slowFramesUntil = performance.now() + 2500;
			soon(callback);
		}, 100);
	}

	// Read after a frame has rendered the complete list, so the measurement forces no layout.
	function settle(then) {
		afterFrame(function () {
			var region = heldRegion;
			if (null !== heldHeight && region && region.getBoundingClientRect().bottom > window.innerHeight + 200) {
				letGo();
				afterFrame(then);
				return;
			}
			then();
		});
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
	// What the new list shows, read from the parsed page before it is inserted: the page links of a long
	// list join the page only after its last items.
	function message(scope) {
		var status = scope.querySelector('.hscl-summary [role="status"]');
		var heading = scope.querySelector('h1');
		var page = scope.querySelector('.hscl-pages [aria-current="page"]');
		var text = (status ? status.textContent : heading ? heading.textContent : '').trim();
		if (page && !status) {
			text += ', страница ' + page.textContent.trim();
		}
		return text;
	}

	function announce(text) {
		var live = document.getElementById('hscl-live');
		if (!live) {
			live = document.createElement('p');
			live.id = 'hscl-live';
			live.className = 'hscl-sr';
			live.setAttribute('role', 'status');
			live.setAttribute('aria-live', 'polite');
			document.body.appendChild(live);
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
		// GA4 enhanced measurement and Plausible already count history changes; a manual view would count twice.
		// Counters that know only loaded documents (Umami, LiveInternet, the ad places) take this event.
		if (new URL(url).pathname !== new URL(referer).pathname) {
			document.dispatchEvent(new CustomEvent('hs:pageview', { detail: { url: url, referrer: referer } }));
		}
	}

	/* ---------- Tabs: the highlight slides to the current tab ---------- */

	// Read both rows before writing either one. A wrapped row may move in two dimensions.
	function geometry(link) {
		return 'translate(' + link.offsetLeft + 'px,' + link.offsetTop + 'px) scale(' + link.offsetWidth + ',' + link.offsetHeight + ')';
	}

	function bars() {
		var rows = Array.from(root.querySelectorAll('.hscl-modes ul, .hscl-kinds ul'), function (list) {
			var link = list.querySelector('a[aria-current]');
			return { list: list, position: link && geometry(link) };
		});
		scrollers();
		rows.forEach(function (row) {
			if (!row.position) return;
			var bar = row.list.querySelector('.hscl-tabbar');
			if (!bar) {
				bar = document.createElement('span');
				bar.className = 'hscl-tabbar';
				bar.setAttribute('aria-hidden', 'true');
				row.list.appendChild(bar);
			}
			bar.style.transform = row.position;
		});
	}

	// A table box takes the keyboard focus only while it scrolls (phones): on a desktop the table fits
	// and a focus stop on it would lead nowhere.
	function scrollers() {
		root.querySelectorAll('.hscl-table-wrap').forEach(function (wrap) {
			if (wrap.scrollWidth > wrap.clientWidth + 1) {
				wrap.setAttribute('tabindex', '0');
			} else {
				wrap.removeAttribute('tabindex');
			}
		});
	}

	// Keep focused sort links clear of the sticky card column during Tab and Shift+Tab.
	root.addEventListener('focusin', function (event) {
		var link = event.target.closest('.hscl-order');
		if (!link || !root.contains(link)) {
			return;
		}
		var wrap = link.closest('.hscl-table-wrap');
		if (!wrap || wrap.scrollWidth <= wrap.clientWidth + 1) {
			return;
		}
		var sticky = wrap.querySelector('thead th:first-child');
		if (!sticky || sticky.contains(link) || window.getComputedStyle(sticky).position !== 'sticky') {
			return;
		}
		var stickyRight = sticky.getBoundingClientRect().right;
		var wrapRect = wrap.getBoundingClientRect();
		var rect = link.getBoundingClientRect();
		if (rect.left < stickyRight) {
			wrap.scrollLeft -= (stickyRight - rect.left + 8);
		} else if (rect.right > wrapRect.right) {
			wrap.scrollLeft += (rect.right - wrapRect.right + 8);
		}
	});

	/* ---------- Navigation ---------- */

	function parse(part) {
		var next = new DOMParser().parseFromString(part.html, 'text/html').getElementById('hscl-root');
		var waiting = next ? next.querySelectorAll('img[data-hs-skeleton]') : [];
		if (waiting.length) {
			// A picture already shown has lost its loading mark; with it the same part would count as changed.
			var shown = new Set(Array.from(root.querySelectorAll('img:not([data-hs-skeleton])'), function (image) { return image.getAttribute('src'); }));
			waiting.forEach(function (image) {
				if (shown.has(image.getAttribute('src'))) image.removeAttribute('data-hs-skeleton');
			});
		}
		return { next: next };
	}

	// A tab can replace the whole library. Measure its anchor and restore focus after the
	// browser lays out the new controls and cards. History restores scroll before paint.
	function apply(parsed, part, url, how, done) {
		var next = parsed.next;
		var batch = parsed.batch;
		var queue = batch ? batch.queue : [];
		if (!next) {
			location.assign(url.href);
			return;
		}
		var mine = token;
		var leaving = shown;
		pendingAddress = null;
		var text = parsed.text;
		var active = document.activeElement;
		var keep = field(active) && root.contains(active) ? active : null;
		// When the focus was in the page links, they are replaced by new ones, which arrive after the last items.
		var fromPages = !keep && active && root.contains(active) && !!active.closest('.hscl-pages');
		var focusPath = !how.page && !keep && !fromPages && active && root.contains(active) ? pathOf(active) : null;
		var anchor = how.anchor && document.contains(how.anchor) ? how.anchor : null;
		var anchorTop = how.anchorTop || 0;
		var anchorPath = anchor ? pathOf(anchor) : null;
		var anchorClass = anchor ? anchor.className : '';
		dismissPreview();
		closeCompare();
		// A server-made tooltip would stay on screen after its card is gone.
		root.querySelectorAll('.hs-card-tooltip:hover').forEach(function (card) {
			card.dispatchEvent(new MouseEvent('mouseout', { bubbles: true }));
		});
		var changed = [];
		var caret = keep && typeof keep.selectionStart === 'number' ? keep.selectionStart : null;
		var y = scrolledTo;
		var order = null; // The list this card was opened from.
		var push = how.push && !(how.search && searching);
		// Only a committed search entry may be replaced by further typing.
		// A later request can cancel the first push after the scroll save.
		if (!how.search) searching = false;
		function pushEntry() {
			searching = address('pushState', Object.assign({ hscl: 1, y: how.page ? scrolledTo : 0 }, order && { hsclOrder: order }), part.url) && !!how.search;
		}
		// Two tasks: the controls (form, tabs, heading, links) first, then the results with their first items.
		// Once the first has run the swap is committed: the second always follows.
		var results = [];
		filling = batch;
		resultsLater = results;
		opening = !!how.page;
		// The picture is shown together with the page.
		var portrait = next.querySelector('.hscl-detail__card img');
		if (portrait) portrait.decoding = 'sync';
		var toggle = next.querySelector('.hscl-filter-toggle');
		if (toggle && !how.tab && root.querySelector('.hscl-filter-toggle[aria-expanded="true"]')) {
			toggle.setAttribute('aria-expanded', 'true');
		}
		// Match the live controls before the first paint and focus path restoration.
		deckStats(next);
		// Rank changes replace the article. Its live figure and the cards it creates own decoded pictures and handlers.
		var figure = root.querySelector('.hscl-detail__card[data-render-id]');
		var media = root.querySelector('.hscl-media');
		var created = root.querySelector('.hscl-created');
		patch(root, next, keep, changed);
		var replacement = figure && root.querySelector('.hscl-detail__card[data-render-id]');
		if (replacement && replacement.dataset.renderId === figure.dataset.renderId) {
			if (replacement !== figure) replacement.replaceWith(figure);
			var freshMedia = media && root.querySelector('.hscl-media');
			if (freshMedia && freshMedia !== media) freshMedia.replaceWith(media);
			// This section exists only in the page, the server does not send it.
			if (created && !created.isConnected) figure.closest('article').after(created);
		}
		resultsLater = null;
		filling = null;
		// Different controls move the outgoing grid. Keep its measured space for the
		// intervening frame without laying out or painting cards about to be replaced.
		if (how.tab && batch && parsed.shown && parsed.shown.id === 'hscl-results' && results.length) {
			var outgoing = results[0][0];
			outgoing.style.minHeight = parsed.shown.height + 'px';
			outgoing.style.contentVisibility = 'hidden';
		}
		shown = strip(part.url);
		document.title = part.title || document.title;
		window.hsSoftNav.syncMeta(part.meta);
		// Another page starts at its heading, unless that is on screen already.
		var banner = root.firstElementChild;
		if (how.page && !how.rel && banner && banner.getBoundingClientRect().top < 0) {
			banner.scrollIntoView({ block: 'start', behavior: 'instant' });
		} else if (typeof how.y === 'number' && !results.length) {
			// Back to a list: no frame of it at the wrong place.
			window.scrollTo({ top: how.y, left: 0, behavior: 'instant' });
		}
		if (how.page) scrolledTo = window.scrollY;
		// A tab replaces both the shell and the results. Give the shell a paint before filling it.
		var scheduleResults = results.length && typeof how.y !== 'number' ? afterFrame : soon;
		scheduleResults(function () {
			filling = batch;
			results.forEach(function (pair) {
				patch(pair[0], pair[1], keep, changed);
			});
			filling = null;
			opening = false;
			syncDensity();
			order = neighbours(libraryUrl(part.url).pathname);
			if (!how.page) hold(parsed.shown);
			fade(changed);
			// The focused heading of another page is read out by itself.
			if (!how.page || how.rel) announce(text);
			count(part.url);
			addScripts(root.dataset.hsclFiles ? JSON.parse(root.dataset.hsclFiles).scripts : []);
			finish();
		});
		function finish() {
			var schedule = how.tab || performance.now() < slowFramesUntil ? afterFrame : requestAnimationFrame;
			schedule(function () {
				// Read tab geometry before focus, history and the next batch invalidate layout.
				if (changed.some(function (node) {
					return node.nodeType === 1 && (node.matches('.hscl-modes, .hscl-kinds') || node.querySelector('.hscl-modes, .hscl-kinds'));
				})) {
					bars();
				}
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
				if (focusPath) {
					var twin = byPath(focusPath);
					if (twin && twin.focus) {
						twin.focus({ preventScroll: true });
					}
				}
				if (how.page || how.from) pageFocus(how);
				if (typeof how.y === 'number') {
					// History must take precedence over a still-running smooth page transition.
					window.scrollTo({ top: how.y, left: 0, behavior: 'instant' });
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
					// Do not race a long smooth scroll against appending the remaining cards.
					if (results) {
						results.scrollIntoView({ block: 'start', behavior: 'instant' });
					}
				}
				// The address follows in its own task, after the new list has been laid out for its first frame
				// and before the next batch dirties it: the browser records the scroll position with each entry,
				// and each address change restyles every link (about 15 ms at a 4× slowdown), which would
				// otherwise add to the swap itself. A newer request holds it back (a newer swap writes its own,
				// a cancelled one returns here and writes this one); Back/Forward drops it.
				pendingAddress = function () {
					if (push) {
						// Save the departing scroll position separately from the navigation.
						// Each native history write is synchronous. Keep the second write
						// cancellable by a newer request or Back, just like the first.
						if (strip(location.href) === leaving && (how.page || !history.state || history.state.y !== y)) {
							address('replaceState', Object.assign({}, history.state, { hscl: 1, y: y, from: how.page ? libraryUrl(part.url).pathname : undefined }), location.href);
							pendingAddress = pushEntry;
							writeAddress();
							return;
						}
						pushEntry();
					} else if (how.push) {
						address('replaceState', { hscl: 1, y: y }, part.url);
					}
				};
				// Let focus, scrolling and the tab indicator paint before changing the URL.
				// A new request may take over during that frame. Cancellation flushes the
				// pending address itself, and history navigation must never push a new entry.
				var pending = pendingAddress;
				if (how.tab && how.push) {
					afterFrame(commitAddress);
				} else {
					commitAddress();
				}
				function commitAddress() {
					if (pendingAddress === pending && (token === mine || !current)) {
						writeAddress();
					}
					afterFrame(fillList);
				}
				function fillList() {
					appendRest(queue, function () {
						// A swap a newer one has replaced leaves the newer one's height hold alone.
						if (token !== mine) {
							done();
							return;
						}
						if (fromPages) {
							pagesFocus();
						}
						// The swap ends after the frame that shows the complete list (and any released hold).
						settle(function () {
							done();
							if (token === mine) {
								document.dispatchEvent(new CustomEvent('hscl:navigated', { detail: { url: part.url } }));
							}
						});
					});
				}
			});
		}
	}

	// The same arrow after a step to the next card, the card the reader went from on the way back,
	// otherwise the heading.
	var placing = false;
	function pageFocus(how) {
		var target = how.rel ? root.querySelector(NEIGHBOUR + '[rel="' + how.rel + '"]:not([hidden])') : null;
		if (how.from) {
			target = Array.from(root.querySelectorAll(cardLinks)).find(function (link) { return link.pathname === how.from; });
		} else if (!target) {
			target = root.querySelector('h1');
			if (target) target.setAttribute('tabindex', '-1');
		}
		// A card the script focuses keeps its picture and comparison closed.
		placing = true;
		if (target) target.focus({ preventScroll: true });
		placing = false;
	}

	function writeAddress() {
		window.clearTimeout(addressStep);
		addressStep = window.setTimeout(function () {
			var write = pendingAddress;
			addressStep = 0;
			pendingAddress = null;
			if (write) {
				write();
			}
		}, 0);
	}

	// Safari limits history calls per period and throws past it; the list is already shown, and the next swap
	// or a reload corrects the address.
	function address(method, state, url) {
		try {
			history[method](state, '', url);
		} catch (error) {
			return false;
		}
		return true;
	}

	// When the focus was in the page links, it goes to the current page in the new ones (or the list), unless
	// it has moved somewhere else meanwhile.
	function pagesFocus() {
		var active = document.activeElement;
		if (active && active !== document.body) {
			return;
		}
		var target = root.querySelector('.hscl-pages [aria-current="page"]') || document.getElementById('hscl-results');
		if (!target) {
			return;
		}
		if (!target.matches('a[href], button')) {
			target.setAttribute('tabindex', '-1');
		}
		target.focus({ preventScroll: true });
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
			// The list on screen may not have its address yet: the cancelled request held it back.
			if (pendingAddress) {
				writeAddress();
			}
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
		window.clearTimeout(addressStep);
		var mine = ++token;
		var entry = load(url);
		ahead.delete(key);
		current = {
			key: key,
			entry: entry,
			// Another page keeps this one readable while it loads; the line at the top of the window tells.
			slow: how.page ? 0 : window.setTimeout(function () {
				if (token === mine) {
					busy(true);
				}
			}, 120),
		};
		document.documentElement.setAttribute('data-hscl-busy', how.page ? 'page' : '1');
		entry.request.then(function (part) {
			return part.styles ? part.styles.then(function () { return part; }) : part;
		}).then(function (part) {
			if (token !== mine) {
				return;
			}
			window.clearTimeout(current.slow);
			busy(false);
			// Receiving, parsing, the controls, the results and painting run in separate tasks, so none
			// blocks input for long.
			soon(function () {
				if (token !== mine) {
					return;
				}
				var parsed = parse(part);
				// Trim the incoming grid while it is still detached. Keep the queue local
				// to this response so a superseded request cannot feed the next swap.
				parsed.text = parsed.next ? message(parsed.next) : '';
				if (typeof how.y !== 'number') {
					parsed.batch = { queue: [], remaining: how.tab ? TAB_FIRST : FIRST };
					var grid = how.tab && parsed.next && parsed.next.querySelector('#hscl-results');
					if (grid) {
						later(grid, parsed.batch);
						parsed.batch.prepared = grid;
					}
				}
				parsed.shown = measure();
				// A task boundary alone can still put parsing, controls and cards in one frame.
				var schedule = how.page || typeof how.y === 'number' ? soon : afterFrame;
				schedule(function () {
					if (token === mine) {
						apply(parsed, part, url, how, function () {
							if (token === mine) {
								current = null;
								document.documentElement.removeAttribute('data-hscl-busy');
							}
						});
					}
				}, how.filter && !how.tab);
			});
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

	// A filter link changes fields the form keeps hidden: they follow it at once, so a field changed
	// before the slow answer comes builds on the link chosen, not on the list still shown.
	function follow(url) {
		var target = form();
		if (!target || new URL(target.action, location.href).pathname !== url.pathname) {
			return;
		}
		target.querySelectorAll('input[type="hidden"]').forEach(function (input) {
			input.remove();
		});
		url.searchParams.forEach(function (value, name) {
			if (name !== 'page' && !target.querySelector('[name="' + CSS.escape(name) + '"]')) {
				var input = document.createElement('input');
				input.type = 'hidden';
				input.name = name;
				input.value = value;
				target.appendChild(input);
			}
		});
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
		navigate(url, { push: true, filter: true, search: !!search });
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
		if (select.name === 'sort') target.querySelector('[name="reverse"]')?.remove();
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

	root.addEventListener('keydown', function (event) {
		if (event.isComposing || event.altKey || event.ctrlKey || event.metaKey) return;
		if (event.key === 'Escape') {
			dismissPreview();
			if (event.target.matches('input[name="q"]')) {
				event.preventDefault();
				event.target.value = '';
				submitNow(event.target.form);
			}
			return;
		}
		var row = event.target.closest('.hscl-modes, .hscl-kinds');
		if (!row || !['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
		event.preventDefault();
		var tabs = Array.from(row.querySelectorAll('a'));
		var index = tabs.indexOf(event.target) + (event.key === 'ArrowLeft' ? -1 : 1);
		if (event.key === 'Home') index = 0;
		if (event.key === 'End') index = -1;
		tabs[(index + tabs.length) % tabs.length].focus();
	});

	/* ---------- Filters on a phone ---------- */

	function switchFilters(toggle) {
		var open = toggle.getAttribute('aria-expanded') !== 'true';
		function change() {
			toggle.setAttribute('aria-expanded', String(open));
			// The row is pinned only while the filters are closed: opened from the middle of the list they stay far above.
			var top = toggle.getBoundingClientRect().top;
			if (open && top < 0) {
				window.scrollBy({ top: top - 12, behavior: 'instant' });
			}
		}
		var fields = Array.from(root.querySelectorAll('.hscl-filter-toggle ~ .hscl-field, .hscl-filters ~ .hscl-links'));
		if (window.hsUnfold && fields.length) {
			window.hsUnfold(fields, change);
		} else {
			change();
		}
	}

	/* ---------- Links ---------- */

	root.addEventListener('click', function (event) {
		if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
			return;
		}
		var toggle = event.target.closest('.hscl-filter-toggle');
		if (toggle) {
			switchFilters(toggle);
			return;
		}
		var link = event.target.closest(SOFT);
		var url = link && !link.target && !link.hasAttribute('download') ? libraryUrl(link.href) : null;
		if (!url) {
			link = pageLink(event.target);
			if (!link) return;
			event.preventDefault();
			if (link.matches(cardLinks)) saveListOrder(link);
			var step = link.matches(NEIGHBOUR);
			navigate(libraryUrl(link.href), { push: true, page: true, rel: step ? link.rel : '', anchor: step ? link.parentElement : null, anchorTop: step ? link.parentElement.getBoundingClientRect().top : 0 });
			return;
		}
		event.preventDefault();
		// Links were rendered for the last completed request. Change only the chosen
		// facet in the live form, which already carries any outstanding choices.
		var icons = link.closest('.hscl-icons');
		var filters = form();
		if (icons && filters && new URL(filters.action).pathname === url.pathname) {
			var facet = icons.querySelector('.hscl-links__label').id.slice('hscl-'.length);
			var combined = formUrl(filters);
			if (url.searchParams.has(facet)) {
				combined.searchParams.set(facet, url.searchParams.get(facet));
			} else {
				combined.searchParams.delete(facet);
			}
			url.search = combined.search;
		}
		var tab = link.closest('.hscl-modes, .hscl-kinds');
		var anchor = tab || link.closest('.hscl-links');
		var anchorTop = anchor ? anchor.getBoundingClientRect().top : 0;
		if (tab) {
			// A programmatic click (or a tap in Safari) may leave focus on a
			// filter that disappears when the new mode replaces its form.
			if (root.contains(document.activeElement) && document.activeElement !== link) {
				link.focus({ preventScroll: true });
			}
			var bar = tab.querySelector('.hscl-tabbar');
			if (bar) {
				bar.style.transform = geometry(link);
			}
		}
		if (link.matches('.hscl-order') && filters && new URL(filters.action).pathname === url.pathname) {
			var sorted = formUrl(filters);
			sorted.searchParams.delete('page');
			['sort', 'reverse'].forEach(function (key) {
				if (url.searchParams.has(key)) sorted.searchParams.set(key, url.searchParams.get(key));
				else sorted.searchParams.delete(key);
			});
			url = sorted;
			filters.elements.sort.value = url.searchParams.get('sort') || 'popular';
		}
		if (link.closest('.hscl-links, .hscl-setpick, .hscl-view, .hscl-order')) {
			follow(url);
		}
		navigate(url, { push: true, filter: !!link.closest('.hscl-links, .hscl-setpick'), tab: !!tab || !!link.closest('.hscl-overview'), anchor: anchor, anchorTop: anchorTop, toResults: !!link.closest('.hscl-pages') });
	});

	// The set list closes on a click elsewhere and on Escape (focus goes back to its field).
	document.addEventListener('click', function (event) {
		var open = root.querySelector('.hscl-setpick[open]');
		if (open && !open.contains(event.target)) {
			open.removeAttribute('open');
		}
	});
	root.addEventListener('keydown', function (event) {
		var open = event.key === 'Escape' && event.target.closest && event.target.closest('.hscl-setpick[open]');
		if (open) {
			open.removeAttribute('open');
			open.querySelector('summary').focus();
		}
	});

	var intent = 0;
	function preload(event) {
		// The script moves the focus to the next arrow: after a tap that is no sign of interest.
		if (!event.target.closest || (placing && touch)) {
			return;
		}
		var link = event.target.closest(PREFETCH);
		// A whole page is fetched ahead for a mouse at rest or pressed and for the keyboard, not for a scrolling finger.
		if (!link && event.pointerType !== 'touch' && !navigator.connection?.saveData) {
			link = pageLink(event.target);
		}
		if (!link) {
			return;
		}
		window.clearTimeout(intent);
		// A press asks at once: it moves the focus too, and that would start the wait again.
		if (event.type === 'pointerdown') {
			prefetch(link);
			return;
		}
		intent = window.setTimeout(function () {
			prefetch(link);
		}, 150);
	}
	root.addEventListener('pointerover', preload);
	root.addEventListener('pointerdown', preload);
	root.addEventListener('focusin', preload);
	root.addEventListener('pointerout', function () {
		window.clearTimeout(intent);
	});

	/* ---------- Grid preference ---------- */

	var columns = document.documentElement.style.getPropertyValue('--hscl-initial-6') || '6';
	var cap;
	// Read the CSS breakpoint only at startup and resize, never while dragging or swapping lists.
	function resizeDensity() {
		var limit = Number(getComputedStyle(root).getPropertyValue('--hscl-cap')) || 6;
		if (limit !== cap) {
			cap = limit;
			syncDensity();
		}
	}
	function syncDensity() {
		var count = Math.min(cap, Number(columns));
		// Never invalidate inherited properties on the entire site during a drag.
		root.querySelectorAll('.hscl-grid').forEach(function (grid) {
			grid.style.gridTemplateColumns = 'repeat(' + count + ', minmax(0, 1fr))';
		});
		var slider = root.querySelector('.hscl-density input');
		if (slider && cap > 3) {
			slider.max = cap;
			slider.value = count;
			slider.nextElementSibling.textContent = count;
		}
	}
	root.addEventListener('input', function (event) {
		if (!event.target.matches('.hscl-density input')) return;
		columns = event.target.value;
		syncDensity();
		try {
			localStorage.setItem('hscl-columns', columns);
		} catch (error) {
			// Private browsing may disable storage. Keep the current view usable.
		}
	});

	/* ---------- Versions of a minion, compared next to its card ---------- */

	// One panel serves the whole page: it is built once and refilled, so going from card to card changes only
	// texts and pictures. Pictures stay decoded between cards, and the golden ones on screen are asked for
	// after the first mouse move. Returns the function that closes the panel.
	var closeCompare = (function () {
		var panel, art, fan, gold, closer, title, rows;
		var owner, timer, pinned, initialY, focusFrame, dwell;
		var narrow = window.matchMedia('(max-width: 700px)');
		var hintsKey = 'hscl-minion-hints';
		var hints = true;
		function syncHints() {
			try { hints = localStorage.getItem(hintsKey) !== 'off'; } catch (error) { /* Session only. */ }
			var summary = root.querySelector('.hscl-summary');
			if (!summary || !root.querySelector('[data-minion]')) return;
			var toggle = summary.querySelector('.hscl-hints');
			if (!toggle) {
				toggle = element(summary, 'button', 'hscl-hints', 'Подсказки');
				toggle.type = 'button';
				toggle.setAttribute('role', 'switch');
				toggle.setAttribute('aria-label', 'Подсказки при наведении');
				element(toggle, 'span').setAttribute('aria-hidden', 'true');
			}
			toggle.setAttribute('aria-checked', String(hints));
			toggle.lastElementChild.textContent = hints ? 'вкл' : 'выкл';
		}
		root.addEventListener('click', function (event) {
			var toggle = event.target.closest('.hscl-hints');
			if (!toggle) return;
			hints = !hints;
			toggle.setAttribute('aria-checked', String(hints));
			toggle.lastElementChild.textContent = hints ? 'вкл' : 'выкл';
			if (!hints) close();
			watch();
			try { localStorage.setItem(hintsKey, hints ? 'on' : 'off'); } catch (error) { /* Session only. */ }
		});

		function element(parent, tag, className, text) {
			var node = document.createElement(tag);
			if (className) node.className = className;
			if (text) node.textContent = text;
			if (parent) parent.appendChild(node);
			return node;
		}

		/* Pictures: address → element, the latest ones only. */

		var pictures = new Map();
		var used = new Set();
		function keep(url, image) {
			pictures.delete(url);
			pictures.set(url, image);
			if (pictures.size > 60) pictures.delete(pictures.keys().next().value);
		}
		function request(url) {
			var image = new Image();
			// The panel shows its cards together with the texts, not a frame later.
			image.decoding = 'sync';
			image.referrerPolicy = 'no-referrer';
			keep(url, image);
			return image;
		}
		function small(url) {
			return url ? url.replace(/_512\.webp(?=\?|$)/, '_256.webp') : '';
		}
		function picture(url, name, fallback) {
			var image = pictures.get(url);
			// The normal card, the golden one and a token may share one address.
			if (!image || used.has(image)) {
				image = request(url);
				image.src = url;
			} else {
				keep(url, image);
			}
			used.add(image);
			image.alt = name;
			image.onerror = function () {
				image.onerror = null;
				pictures.delete(url);
				if (fallback && fallback !== url) image.src = fallback;
				else image.replaceWith(document.createTextNode(name));
			};
			return image;
		}
		// The small picture is on screen at once; a dense display gets the large one when the reader stays.
		function sharpen(image, url) {
			if (!image || !url || image.src === url) return;
			var probe = new Image();
			probe.referrerPolicy = 'no-referrer';
			probe.src = url;
			probe.decode().then(function () { image.src = url; }, function () { /* Keep the small one. */ });
		}

		/* Golden pictures of the cards on screen, four at a time, for a mouse only. */

		var watcher;
		var waiting = [];
		var loads = 0;
		function warm() {
			while (loads < 4 && waiting.length) {
				var link = waiting.pop();
				var url = link.isConnected ? small(JSON.parse(link.dataset.minion).golden?.url) : '';
				if (url && !pictures.has(url)) warmOne(url);
			}
		}
		function warmOne(url) {
			var image = request(url);
			loads++;
			['load', 'error'].forEach(function (type) {
				image.addEventListener(type, function () {
					loads--;
					if (type === 'error') pictures.delete(url);
					warm();
				}, { once: true });
			});
			image.fetchPriority = 'low';
			image.src = url;
		}
		function watch() {
			if (!watcher) return;
			watcher.disconnect();
			waiting = [];
			if (hints) root.querySelectorAll('[data-minion]').forEach(function (link) { watcher.observe(link); });
		}
		function firstMove(event) {
			if (event.pointerType !== 'mouse') return;
			document.removeEventListener('pointermove', firstMove);
			if (!window.IntersectionObserver || navigator.connection?.saveData) return;
			watcher = new IntersectionObserver(function (entries) {
				entries.reverse().forEach(function (entry) {
					if (!entry.isIntersecting) return;
					watcher.unobserve(entry.target);
					waiting.push(entry.target);
				});
				waiting = waiting.slice(-40);
				warm();
			});
			watch();
		}
		document.addEventListener('pointermove', firstMove, { passive: true });

		/* The panel. */

		function build() {
			panel = element(null, 'aside', 'hscl-compare');
			panel.id = 'hscl-compare';
			panel.addEventListener('pointerenter', function () { clearTimeout(timer); });
			panel.addEventListener('pointerleave', leave);
			closer = element(panel, 'button', 'hscl-compare__close', '×');
			closer.type = 'button';
			closer.setAttribute('aria-label', 'Закрыть сравнение');
			closer.addEventListener('click', dismiss);
			art = element(panel, 'div', 'hscl-compare__art');
			fan = element(art, 'div', 'hscl-compare__fan');
			gold = element(null, 'button', 'hscl-compare__gold');
			gold.type = 'button';
			gold.addEventListener('pointerenter', function (event) {
				if (event.pointerType === 'mouse') gold.classList.add('is-hover');
			});
			gold.addEventListener('pointerleave', function () { gold.classList.remove('is-hover'); });
			gold.addEventListener('click', function () {
				gold.setAttribute('aria-pressed', String(gold.getAttribute('aria-pressed') !== 'true'));
			});
			var info = element(panel, 'div', 'hscl-compare__info');
			title = element(info, 'a');
			title.addEventListener('click', function () { saveListOrder(owner); });
			var table = element(info, 'table', 'hscl-compare__stats');
			var header = element(element(table, 'thead'), 'tr');
			['Версия', 'Доля побед', 'Влияние', 'Популярность'].forEach(function (label) {
				element(header, 'th', '', label).scope = 'col';
			});
			rows = element(table, 'tbody');
		}
		function stats(label, row) {
			var tr = element(rows, 'tr');
			element(tr, 'th', '', label).scope = 'row';
			if (!row?.available) {
				element(tr, 'td', 'hscl-compare__empty', 'Недостаточно данных').colSpan = 3;
				return;
			}
			function percent(value) {
				return value.toFixed(1).replace('.', ',') + '%';
			}
			element(tr, 'td', '', percent(row.winrate));
			var impact = element(tr, 'td');
			var value = row.impact.toFixed(2);
			if (Number(value)) element(impact, 'span', row.impact > 0 ? 'is-up' : 'is-down', row.impact > 0 ? '+' : '−');
			impact.append(value.replace('-', '').replace('.', ','));
			element(tr, 'td', '', percent(row.popularity));
		}
		function fill(link, sheet) {
			var data = JSON.parse(link.dataset.minion);
			var name = link.querySelector('.hscl-card__name').textContent;
			var grid = link.closest('.hscl-card').querySelector('img');
			var shownUrl = grid.currentSrc || grid.src;
			// The grid card is already decoded.
			var normal = !sheet && grid.naturalWidth ? shownUrl : data.normal?.url || shownUrl;
			var golden = data.golden?.url;
			var tokens = data.tokens || [];
			var dense = window.devicePixelRatio > 256 / 180;
			var large = [];
			function show(url, label) {
				var image = picture(small(url), label, url);
				if (dense) large.push([image, url]);
				return image;
			}
			used.clear();
			panel.setAttribute('aria-label', name);
			panel.style.setProperty('--cp-cards', Math.min(3, (golden ? 2 : 1) + tokens.length));
			closer.hidden = !sheet;
			gold.setAttribute('aria-label', 'Золотая карта «' + name + '»');
			gold.setAttribute('aria-pressed', 'false');
			gold.classList.remove('is-hover');
			var cards = [picture(normal, name, normal === shownUrl ? data.normal?.url : shownUrl)];
			if (golden) {
				gold.replaceChildren(show(golden, name + ' (золотая)'));
				cards.unshift(gold);
			}
			fan.replaceChildren(...cards);
			art.replaceChildren(fan, ...tokens.map(function (token) {
				return token.url ? show(token.url, token.name) : element(null, 'span', '', token.name);
			}));
			title.textContent = name;
			title.href = link.href;
			rows.replaceChildren();
			stats('Обычная', data.normal);
			stats('Золотая', data.golden);
			dwell = setTimeout(function () {
				large.forEach(function (pair) { sharpen(pair[0], pair[1]); });
			}, 80);
		}
		// The theme moves the menu and the strip under it on scroll.
		function ceilingOf() {
			var ceiling = 8;
			document.querySelectorAll('#wpadminbar, .hs-hdr, .manacost-telegram-news, .hs-trailer-strip').forEach(function (bar) {
				var box = bar.getBoundingClientRect();
				if (box.height && box.bottom > 0 && box.top < innerHeight) {
					ceiling = Math.max(ceiling, Math.ceil(box.bottom) + 8);
				}
			});
			return ceiling;
		}
		function focusInside() {
			(closer.hidden ? gold.isConnected ? gold : title : closer).focus({ preventScroll: true });
		}
		function close() {
			clearTimeout(timer);
			clearTimeout(dwell);
			cancelAnimationFrame(focusFrame);
			if (!owner) return;
			owner.removeAttribute('aria-describedby');
			panel.remove();
			owner = null;
			pinned = false;
		}
		function dismiss() {
			// Restore focus before close cancels the focus-triggered preview frame.
			if (owner && panel.contains(document.activeElement)) owner.focus({ preventScroll: true });
			close();
		}
		function open(link, pin) {
			clearTimeout(timer);
			if (owner === link) {
				pinned = pinned || pin;
				if (pin) focusInside();
				return;
			}
			if (!panel) build();
			// Read the page before the panel changes it.
			var sheet = narrow.matches;
			var ceiling = ceilingOf();
			var rect = link.getBoundingClientRect();
			initialY = window.scrollY;
			clearTimeout(dwell);
			if (owner) owner.removeAttribute('aria-describedby');
			owner = link;
			pinned = pin;
			fill(link, sheet);
			link.setAttribute('aria-describedby', panel.id);
			panel.style.maxHeight = ceiling > 8 ? 'min(' + (sheet ? '90dvh' : '100dvh') + ', calc(100dvh - ' + (ceiling + (sheet ? 0 : 8)) + 'px))' : '';
			// WebKit can leave decoded artwork blank in a top-layer mobile sheet.
			var layer = !sheet && !!panel.showPopover;
			if (!layer) panel.removeAttribute('popover');
			else if (!panel.popover) panel.popover = 'manual';
			if (!panel.isConnected) link.closest('#hs-card-library').appendChild(panel);
			if (layer && !panel.matches(':popover-open')) panel.showPopover();
			panel.scrollTop = 0;
			if (sheet) {
				panel.style.left = panel.style.top = '';
			} else {
				var bounds = panel.getBoundingClientRect();
				var above = rect.top - ceiling;
				var below = innerHeight - rect.bottom - 8;
				var top = above > below ? rect.top - bounds.height : rect.bottom;
				var left = rect.left + (rect.width - bounds.width) / 2;
				panel.style.left = Math.max(8, Math.min(left, document.documentElement.clientWidth - bounds.width - 8)) + 'px';
				panel.style.top = Math.max(ceiling, Math.min(top, innerHeight - bounds.height - 8)) + 'px';
			}
			if (pin) focusInside();
		}
		function inside(node) {
			return owner && (owner.contains(node) || panel.contains(node));
		}
		function leave(event) {
			clearTimeout(timer);
			if (owner && !pinned && !inside(event.relatedTarget)) timer = setTimeout(close, 130);
		}
		root.addEventListener('pointerover', function (event) {
			var link = event.target.closest('[data-minion]');
			if (hints && link && event.pointerType === 'mouse' && !pinned) open(link, false);
		});
		root.addEventListener('pointerout', function (event) {
			if (owner?.contains(event.target)) leave(event);
		});
		root.addEventListener('focusin', function (event) {
			if (!placing && event.target.matches('[data-minion]:focus-visible')) {
				var target = event.target;
				focusFrame = requestAnimationFrame(function () {
					if (hints && target.matches(':focus-visible')) open(target, false);
				});
			}
		});
		root.addEventListener('click', function (event) {
			var link = event.target.closest('[data-minion]');
			if (!touch || !link || !event.detail) return;
			event.preventDefault();
			open(link, true);
		}, true);
		document.addEventListener('pointerdown', function (event) {
			if (!inside(event.target)) close();
		}, true);
		document.addEventListener('focusin', function (event) {
			if (!event.target.matches?.('[data-minion]') && !inside(event.target)) close();
		});
		document.addEventListener('keydown', function (event) {
			if (event.key === 'Escape') dismiss();
			if (event.key === ' ' && event.target.matches?.('[data-minion]')) {
				event.preventDefault();
				open(event.target, true);
			}
		});
		window.addEventListener('resize', close);
		window.addEventListener('scroll', function () {
			if (owner && initialY !== window.scrollY) close();
		}, { passive: true });
		window.addEventListener('pagehide', close);
		window.addEventListener('pageshow', syncHints);
		document.addEventListener('hscl:navigated', function () {
			close();
			syncHints();
			watch();
		});
		syncHints();
		return close;
	}());

	/* ---------- Article tooltip ---------- */

	// The article plugin delegates mouse events on body. Mark only the active card so its
	// proximity preloader never requests a table of renders. Reuse its popup for focus and taps.

	var preview = null;
	var touch = false;
	var cardSelector = '[data-hscl-art]';

	// Warm only the intended medium picture. Never download full-size neighbours.
	var warmTimer;
	root.addEventListener('focusin', function (event) {
		var medium = event.target.dataset.zoomMedium;
		if (medium && event.target.matches(':focus-visible') && !navigator.connection?.saveData) {
			new Image().src = medium;
		}
	});
	document.addEventListener('pointerover', function (event) {
		if (event.pointerType !== 'mouse' || navigator.connection?.saveData) return;
		clearTimeout(warmTimer);
		var link = event.target.closest('#hs-card-library a[data-zoom-medium]');
		if (!link) return;
		warmTimer = setTimeout(function () {
			if (!link.matches(':hover')) return;
			var probe = new Image();
			probe.fetchPriority = 'low';
			probe.src = link.dataset.zoomMedium;
		}, 65);
	});

	function dismissPreview() {
		if (!preview) return;
		preview.dispatchEvent(new MouseEvent('mouseout', { bubbles: true }));
		preview.classList.remove('hs-card-tooltip');
		preview.removeAttribute('data-image');
		preview = null;
	}

	function showPreview(card, point) {
		if (!card || !window.HS_TOOLTIP_LISTENERS_ATTACHED) return;
		if (preview !== card) {
			dismissPreview();
			var src = card.dataset.hsclArt;
			if (!src || src.includes('hs_tooltip_img=')) return;
			preview = card;
			card.dataset.image = src;
			card.classList.add('hs-card-tooltip');
		}
		if (point) {
			card.dispatchEvent(new MouseEvent('mouseover', { bubbles: true, clientX: point.x, clientY: point.y }));
		}
	}

	document.addEventListener('pointerdown', function (event) {
		touch = event.pointerType === 'touch';
		if (preview && (!preview.contains(event.target) || event.target.closest('[data-hs-lightbox]'))) dismissPreview();
	}, { passive: true });
	root.addEventListener('pointerover', function (event) {
		if (event.pointerType === 'mouse') {
			touch = false;
			showPreview(event.target.closest(cardSelector));
		}
	});
	root.addEventListener('pointerout', function (event) {
		if (!touch && preview && !preview.contains(event.relatedTarget)) dismissPreview();
	});
	root.addEventListener('focusin', function (event) {
		if (touch || placing) return;
		var card = event.target.closest(cardSelector);
		if (card) {
			var rect = event.target.getBoundingClientRect();
			showPreview(card, { x: rect.right, y: rect.top + rect.height / 2 });
		}
	});
	root.addEventListener('focusout', function (event) {
		if (preview && !preview.contains(event.relatedTarget)) dismissPreview();
	});
	root.addEventListener('click', function (event) {
		if (!touch || !event.detail || event.target.closest('[data-hs-lightbox]')) return;
		var card = event.target.closest(cardSelector);
		if (!card || preview === card) return;
		showPreview(card, { x: event.clientX, y: event.clientY });
		if (preview) event.preventDefault();
	}, true);
	document.addEventListener('keydown', function () { touch = false; });
	window.addEventListener('pagehide', dismissPreview);

	/* ---------- Previous and next in the order the reader saw ---------- */

	var cardLinks = '.hscl-card__link, .hs-alg-tile[href]';
	function listOrder(region) {
		var order = { cards: Array.from(region.querySelectorAll(cardLinks), function (link) { return link.pathname; }) };
		['prev', 'next'].forEach(function (rel) {
			var link = region.querySelector('.hscl-pages a[rel="' + rel + '"]');
			if (link) order[rel] = link.href;
		});
		return order;
	}

	function rememberOrder(link, order) {
		try {
			sessionStorage.setItem('hscl-order', JSON.stringify({ path: link.pathname, order: order }));
		} catch (error) {
			// The server links still browse the same class or pool.
		}
	}

	function saveListOrder(link) {
		var region = link.closest('#hscl-results, .hscl-section');
		if (region) rememberOrder(link, listOrder(region));
	}

	root.addEventListener('click', function (event) {
		var link = event.target.closest(cardLinks);
		if (link && !event.defaultPrevented) saveListOrder(link);
	});

	// The list of the history entry comes first: Back to a card must restore its own list, even after
	// following another set of similar cards. Returns the list used, for the entry of the page.
	function neighbours(path) {
		var nav = root.querySelector('.hscl-neighbours');
		if (!nav) return null;
		var lists = [history.state?.hsclOrder];
		try {
			lists.push(JSON.parse(sessionStorage.getItem('hscl-order')));
		} catch (error) {
			// The server links still browse the same class or pool.
		}
		var saved = lists.find(function (list) {
			return list && list.path === path && Array.isArray(list.order?.cards) && list.order.cards.includes(path);
		});
		if (!saved) return null;
		var order = saved.order;
		var index = order.cards.indexOf(path);
		nav.querySelectorAll('a').forEach(function (link) {
			var step = link.rel === 'prev' ? -1 : 1;
			function pointTo(path, list) {
				var url = path && libraryUrl(path);
				if (!url) return;
				link.href = url.href;
				link.hidden = false;
				link.onclick = function () { rememberOrder(link, list); };
			}
			link.hidden = true;
			if (order.cards[index + step]) {
				pointTo(order.cards[index + step], order);
				return;
			}
			// Fetch an adjacent list only at a page boundary. Its cards stay in an inert document.
			var page = order[link.rel] && libraryUrl(order[link.rel]);
			if (page) load(page).request.then(function (part) {
				var region = parse(part).next.querySelector('#hscl-results');
				if (!region) return;
				var adjacent = listOrder(region);
				pointTo(adjacent.cards[step < 0 ? adjacent.cards.length - 1 : 0], adjacent);
			}).catch(function () {});
		});
		return saved;
	}

	/* ---------- History ---------- */

	// The list itself is the first cache entry: going back to it needs no request. A card page already has its
	// players and switches here, a copy of them would be dead: it is fetched again.
	if (!root.querySelector('.hscl-detail')) remember(strip(location.href), { at: Date.now(), request: Promise.resolve({ html: root.outerHTML, title: document.title, meta: window.hsSoftNav.metadata(document.head), url: strip(location.href) }) });
	resizeDensity();
	previous = location.href;
	address('replaceState', { hscl: 1, y: window.scrollY, hsclOrder: neighbours(location.pathname) || undefined }, location.href);
	var saveScroll = 0;
	window.addEventListener('scroll', function () {
		scrolledTo = window.scrollY;
		window.clearTimeout(saveScroll);
		saveScroll = window.setTimeout(savePosition, 150);
	}, { passive: true });

	function savePosition() {
		// Scroll events already captured the offset. Reading scrollY again while
		// a batch is being inserted can synchronously lay out the entire grid.
		if (!history.state?.hscl || history.state.y === scrolledTo || strip(location.href) !== shown) {
			return;
		}
		if (current) {
			saveScroll = window.setTimeout(savePosition, 150);
			return;
		}
		address('replaceState', Object.assign({}, history.state, { y: scrolledTo }), location.href);
	}

	window.addEventListener('popstate', function (event) {
		var url = libraryUrl(location.href);
		window.clearTimeout(addressStep);
		pendingAddress = null;
		if (!url || !event.state || !event.state.hscl) {
			return;
		}
		// Back to the list on screen (or a hash change) while another list is loading: that request stops.
		if (strip(location.href) === shown) {
			cancel();
			return;
		}
		go(url, { y: event.state.y || 0, from: event.state.from });
	});

	['pointerdown', 'keydown'].forEach(function (type) {
		window.addEventListener(type, function () {
			if (null !== heldHeight) {
				letGo();
			}
		}, { capture: true, passive: true });
	});

	window.addEventListener('resize', bars, { passive: true });
	window.addEventListener('resize', resizeDensity, { passive: true });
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
