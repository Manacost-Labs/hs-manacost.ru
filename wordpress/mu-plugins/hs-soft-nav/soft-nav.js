/*
 * Switches between server-rendered pages of one tool without reloading the page (hs-soft-nav.php).
 *
 * A page marks the part that changes: <div class="hs-swap" data-hs-swap="key">…</div><template data-hs-swap-end="key">.
 * Links in a [data-hs-swap-nav] block of that part, or with data-hs-soft, fetch the same address the link names (the
 * page cache answers it), and only the marked part is cut out of the answer, parsed and put in place: header, footer,
 * scripts and styles stay. The address goes into history (Back and Forward swap the part again), the tab title
 * follows. A newer click cancels an older request; answers are kept in memory for a few minutes, and a link is fetched
 * ahead when the pointer rests on it or it gets focus. The part keeps its height while it changes (nothing below it
 * jumps); everything but the clicked switcher dims at once and the new content fades in over 180 ms (no fading with
 * reduced motion); a slow answer marks the part busy. In each [data-hs-swap-nav] list a bar (.hs-swap-bar, drawn by
 * the page's CSS) slides to the chosen item right on the click. The new title is read out through a polite status
 * line, and the scroll position goes with each history entry. The site counter (Plausible) records the address change
 * itself, as it does for any history.pushState, so no separate page view is sent here.
 *
 * Page scripts start again on the new part: they listen for `hs:swap` on the document (detail: key and the new
 * element) and drop their old document-level listeners. Anything unexpected (another site, a failed or foreign answer,
 * a part missing from it) falls back to an ordinary page load, so without this script, or when it fails, every link
 * works as before.
 *
 * A small fixed-size view may set region.hsSwapPatch(next) to update its own DOM synchronously. It receives
 * the complete detached answer and returns true to keep the live root, or false for normal replacement.
 */
(() => {
	'use strict';

	const FADE = 180;
	const DIM = '0.45';
	const SLOW = 250;
	const TTL = 10 * 60 * 1000;
	const KEEP = 16;
	// A long table goes in by parts: the first rows with the new part, the rest a few rows a frame (each frame's work
	// stays well under 50 ms on a slow phone).
	const FIRST_ROWS = 10;
	const ROWS_PER_FRAME = 12;
	// The old table sheds its rows SHED_ROWS at a time, for up to SHED_TIME ms a frame.
	const SHED_ROWS = 24;
	const SHED_TIME = 6;
	// The new part comes with the batches of the view, at least this many (a frame each); spacers hold the rest.
	const MAX_FIRST = 3;
	const cache = new Map();
	const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
	let pending = null;
	// Each swap takes a number; a newer swap stops an older one wherever it is.
	let generation = 0;
	let shown = location.pathname + location.search;
	// The address the reader asked for last: the one on its way, or the one shown.
	let wanted = shown;
	// Puts the waiting part back as it was when its swap is called off.
	let restore = null;
	// Elements dimmed right now (by the swap on its way, or a new part still to fade in); a newer swap takes them over.
	let dimmedNow = new Set();
	// Lower rows the waiting part shed (they go back if its swap is called off).
	let shed = [];
	// The part put in place whose rows, history entry or page script are still to come.
	let unfinished = null;
	// That part while a newer swap is on its way: its rows wait (the newer swap measures and trims it as it is).
	let frozen = null;
	let status = null;

	// History calls can throw (Safari limits how often they run); a failed one must not stop a swap half way.
	function remember(method, state, href) {
		try {
			history[method](state, '', href);
		} catch (error) {
			// The part is still swapped; only the address bar lags behind.
		}
	}

	const region = (key) => document.querySelector(`.hs-swap[data-hs-swap="${CSS.escape(key)}"]`);
	const frame = () => new Promise((resolve) => {
		window.requestAnimationFrame(() => resolve());
	});
	// A fresh task: the work after it does not lengthen the one before (no task over 50 ms on a slow phone).
	const task = () => new Promise((resolve) => {
		window.setTimeout(() => resolve(), 0);
	});
	// The next frame, then a task after its paint: one piece of work per frame.
	const next = async () => {
		await frame();
		await task();
	};

	/** Same-site address of a link that this script may handle, or null. */
	function target(link) {
		if (!link || link.target && link.target !== '_self' || link.hasAttribute('download')) {
			return null;
		}
		const part = link.closest('.hs-swap');
		if (!part || !(link.closest('[data-hs-swap-nav]') || link.hasAttribute('data-hs-soft'))) {
			return null;
		}
		const url = new URL(link.href, location.href);
		if (url.origin !== location.origin) {
			return null;
		}
		url.hash = '';
		return { url, key: part.dataset.hsSwap };
	}

	/** The marked part of an address ({html, title}), from memory or the network; only that part is kept. */
	function get(href, key, signal, extract) {
		const hit = cache.get(href);
		if (hit && hit.key === key && Date.now() - hit.time < TTL) {
			return hit.text;
		}
		let final = null;
		const text = fetch(href, { credentials: 'same-origin', headers: { Accept: 'text/html' }, signal })
			.then((response) => {
				const type = response.headers.get('content-type') || '';
				// A redirect may only lead to this site; its final address is the one that goes into history.
				final = new URL(response.url || href, location.href);
				if (!response.ok || !type.includes('text/html') || final.origin !== location.origin) {
					throw new Error('unexpected answer');
				}
				return response.text();
			})
			.then(async (html) => {
				// Cutting the part out and reading the head tags are two tasks (each short on a slow phone).
				const part = (extract || slice)(html, key);
				if (!part) {
					throw new Error('no part');
				}
				await task();
				Object.assign(part, head(html));
				part.url = final.pathname + final.search;
				return part;
			});
		// Custom renderers manage prefetch ownership and aborts in their own cache.
		if (extract) return text;
		cache.delete(href);
		cache.set(href, { key, text, time: Date.now() });
		if (cache.size > KEEP) {
			cache.delete(cache.keys().next().value);
		}
		// A failed or cancelled request is not kept.
		text.catch(() => {
			if (cache.get(href)?.text === text) {
				cache.delete(href);
			}
		});
		return text;
	}

	// Head tags that describe the address; they follow the swap (sharing, extensions and the like read them).
	const META = [
		'link[rel="canonical"]',
		'meta[name="robots"]',
		'meta[name="description"]',
		'meta[property="og:title"]',
		'meta[property="og:description"]',
		'meta[property="og:url"]',
	];

	/** Title and head tags of an answer. */
	function head(html) {
		const top = html.slice(0, Math.max(0, html.indexOf('</head>')));
		const title = /<title[^>]*>[\s\S]*?<\/title>/i.exec(top);
		const tags = top.match(/<(?:link|meta)\b[^>]*>/gi) || [];
		const parsed = new DOMParser().parseFromString(`<head>${title ? title[0] : ''}${tags.join('')}</head>`, 'text/html');
		return { title: parsed.title.trim(), meta: metadata(parsed.head) };
	}

	function metadata(source) {
		return META.map((selector) => {
			const tag = source.querySelector(selector);
			return tag ? [...tag.attributes].map((attribute) => [attribute.name, attribute.value]) : null;
		});
	}

	/** Markup of the marked part of an answer; null when the part is missing. */
	function slice(html, key) {
		const at = html.indexOf(`data-hs-swap="${key}"`);
		const start = at < 0 ? -1 : html.lastIndexOf('<', at);
		const end = at < 0 ? -1 : html.indexOf(`<template data-hs-swap-end="${key}"`, at);
		if (start < 0 || end < 0) {
			return null;
		}
		// Long tables keep a screen of rows in the part; the rest goes in batches, each parsed in a frame of its own.
		const batches = [];
		const markup = html.slice(start, end);
		// A bounded view with an in-place updater needs the whole server rectangle, without row spacers.
		if (region(key)?.hsSwapPatch) {
			return { html: markup, batches };
		}
		const shell = markup.replace(/(<tbody\b[^>]*)>([\s\S]*?)<\/tbody>/gi, (match, open, inner) => {
			const rows = inner.split(/(?=<tr[\s>])/);
			const lead = rows.length && !rows[0].startsWith('<tr') ? rows.shift() : '';
			if (rows.length <= FIRST_ROWS + ROWS_PER_FRAME / 2) {
				return match;
			}
			const rest = rows.slice(FIRST_ROWS);
			const list = [];
			for (let at = 0; at < rest.length; at += ROWS_PER_FRAME) {
				list.push(rest.slice(at, at + ROWS_PER_FRAME).join(''));
			}
			batches.push(list);
			return `${open} data-hs-swap-rows="${batches.length - 1}">${lead}${rows.slice(0, FIRST_ROWS).join('')}</tbody>`;
		});
		return { html: shell, batches };
	}

	/** The head tags of the new address replace those of the old one. */
	function syncMeta(meta) {
		META.forEach((selector, index) => {
			const tags = [...document.head.querySelectorAll(selector)];
			if (!meta[index]) {
				tags.forEach((tag) => tag.remove());
				return;
			}
			if (!tags.length) {
				tags.push(document.head.appendChild(document.createElement(selector.slice(0, selector.indexOf('[')))));
			}
			tags.forEach((tag) => meta[index].forEach(([name, value]) => tag.setAttribute(name, value)));
		});
	}

	/** The part as an element of this document; DOMParser keeps its scripts inert. */
	function build(part, key) {
		const parsed = new DOMParser().parseFromString(part.html, 'text/html').body.firstElementChild;
		return parsed && parsed.dataset.hsSwap === key ? document.adoptNode(parsed) : null;
	}

	/** Rows of a batch as rows of this document. */
	function adopt(batch) {
		const parsed = new DOMParser().parseFromString(`<table><tbody>${batch}</tbody></table>`, 'text/html');
		return [...parsed.querySelectorAll('tbody > tr')].map((row) => document.adoptNode(row));
	}

	/** A polite status line that reads out the new page title. */
	function announce(text) {
		if (!status) {
			status = document.createElement('div');
			status.className = 'hs-swap-status';
			status.setAttribute('role', 'status');
			status.setAttribute('aria-live', 'polite');
			document.body.append(status);
		}
		status.textContent = text;
	}

	/* ---------- Sliding bar of the chosen item ---------- */

	function active(list) {
		return list.querySelector('[aria-current]:not([aria-current="false"]), .is-active');
	}

	/** Box of an item in its list; read it before changing anything, so the read costs no layout. */
	function box(item) {
		return { width: item.offsetWidth, height: item.offsetHeight, left: item.offsetLeft, top: item.offsetTop };
	}

	function place(bar, item, animate) {
		const at = item instanceof Element ? box(item) : item;
		// Plain underlines can change width on the compositor. Keep decorated bars at their natural size.
		const scale = bar.closest('[data-hs-swap-scale]');
		bar.classList.toggle('is-moving', Boolean(animate) && !motion.matches);
		bar.style.width = scale ? '1px' : `${at.width}px`;
		bar.style.height = `${at.height}px`;
		bar.style.transform = `translate(${at.left}px, ${at.top}px)` + (scale ? ` scaleX(${at.width})` : '');
		bar.hidden = false;
	}

	function bars(scope) {
		// All boxes are read first, then the bars are written (no read after a write: no forced layout).
		const found = [...scope.querySelectorAll('[data-hs-swap-nav] ul')].map((list) => {
			const item = active(list);
			return item && !list.querySelector(':scope > .hs-swap-bar') ? { list, at: box(item) } : null;
		}).filter(Boolean);
		found.forEach(({ list, at }) => {
			const bar = document.createElement('span');
			bar.className = 'hs-swap-bar';
			bar.setAttribute('aria-hidden', 'true');
			list.append(bar);
			list.classList.add('has-swap-bar');
			place(bar, at, false);
		});
	}

	// Keep bars under their items when the lists reflow (resize, fonts).
	const observer = 'ResizeObserver' in window ? new ResizeObserver((entries) => {
		entries.forEach((entry) => {
			const bar = entry.target.querySelector(':scope > .hs-swap-bar');
			const item = bar ? active(entry.target) : null;
			if (item) {
				place(bar, item, false);
			}
		});
	}) : null;

	function watch(scope) {
		bars(scope);
		if (observer) {
			scope.querySelectorAll('[data-hs-swap-nav] ul.has-swap-bar').forEach((list) => observer.observe(list));
		}
	}

	/** The clicked item becomes the chosen one at once; the answer confirms it. */
	function choose(link, at = box(link)) {
		const list = link.closest('[data-hs-swap-nav] ul');
		const bar = list ? list.querySelector(':scope > .hs-swap-bar') : null;
		if (!bar) {
			return;
		}
		list.querySelectorAll('[aria-current]').forEach((item) => item.removeAttribute('aria-current'));
		list.querySelectorAll('.is-active').forEach((item) => item.classList.remove('is-active'));
		link.setAttribute('aria-current', 'page');
		place(bar, at, true);
	}

	/* ---------- Swapping ---------- */

	/** What dims while the part changes: all of it but the switcher in use (and the path up to it). */
	function dimmed(root, keep) {
		if (!keep || !root.contains(keep)) {
			return [...root.children];
		}
		const parts = [];
		for (let node = keep; node !== root; node = node.parentElement) {
			[...node.parentElement.children].forEach((sibling) => {
				if (sibling !== node) {
					parts.push(sibling);
				}
			});
		}
		return parts;
	}

	function dim(parts, value, animate) {
		parts.forEach((part) => {
			part.style.transition = animate ? `opacity ${FADE}ms ease-out` : '';
			part.style.opacity = value;
		});
	}

	/** Dims parts for a swap; what an older swap left dimmed and this one does not dim comes back at once. */
	function hold(parts, animate) {
		const next = new Set(parts);
		dim([...dimmedNow].filter((part) => !next.has(part)), '', false);
		dimmedNow = next;
		dim(parts, DIM, animate);
	}

	/** Parts back to full opacity; their transition goes after the fade unless a newer swap dimmed them again. */
	function lift(parts, animate) {
		parts.forEach((part) => dimmedNow.delete(part));
		dim(parts, '', animate);
		if (animate) {
			window.setTimeout(() => parts.forEach((part) => {
				if (!dimmedNow.has(part)) {
					part.style.transition = '';
				}
			}), FADE + 50);
		}
	}

	function syncHeader(previous, next) {
		const header = document.getElementById('hs-hdr');
		if (!header) {
			return;
		}
		header.querySelectorAll('a[href]').forEach((link) => {
			const here = link.origin === location.origin ? link.pathname + link.search : '';
			if (here === previous) {
				link.removeAttribute('aria-current');
			} else if (here === next) {
				link.setAttribute('aria-current', 'page');
			}
		});
	}

	/* ---------- Long tables: never many rows in one task ---------- */

	const SPACER = 'hs-swap-spacer';

	/** An empty row of a given height that holds the place of rows not (or no longer) in the table. */
	function spacer(body, height) {
		const row = document.createElement('tr');
		const cell = document.createElement('td');
		row.className = SPACER;
		row.setAttribute('aria-hidden', 'true');
		const head = body.closest('table')?.rows[0];
		cell.colSpan = head ? Math.max(1, head.cells.length) : 1;
		cell.style.cssText = 'padding:0;border:0;background:none;box-shadow:none';
		row.append(cell);
		grow(row, height);
		return row;
	}

	function grow(row, height) {
		const cell = row.firstChild;
		cell.style.height = `${Math.max(0, (parseFloat(cell.style.height) || 0) + height)}px`;
	}

	const rowCount = (batch) => (batch.match(/<tr[\s>]/g) || []).length;

	/**
	 * Runs once after the browser's next layout and before that frame is painted (a resize observer's first call): its
	 * reads cost no layout, and a scroll it makes is painted with the change, so the reader never sees a jump.
	 */
	function afterLayout(scope, run) {
		if (!('ResizeObserver' in window)) {
			return;
		}
		const once = new ResizeObserver(() => {
			once.disconnect();
			run();
		});
		once.observe(scope);
	}

	/**
	 * The long table of a part and where the view is in it, read before anything changes (the reads cost no layout
	 * then): the rows the view needs (with half a screen around it), the height of each row (0 for rows a filter hides)
	 * and the height of a shown row.
	 */
	function measure(scope) {
		if (scope.hsSwapPatch) {
			return null;
		}
		const body = [...scope.querySelectorAll('tbody')].find((item) => item.rows.length > FIRST_ROWS + ROWS_PER_FRAME / 2)
			|| scope.querySelector('tbody');
		if (!body) {
			return null;
		}
		const margin = window.innerHeight / 2;
		const from = -margin;
		const to = window.innerHeight + margin;
		const heights = [];
		let first = -1;
		let last = -1;
		let row = 0;
		[...body.rows].forEach((item, index) => {
			const box = item.getBoundingClientRect();
			heights.push(box.height);
			if (!box.height) {
				return;
			}
			if (!row && !item.classList.contains(SPACER)) {
				row = box.height;
			}
			if (box.bottom > from && box.top < to) {
				first = first < 0 ? index : first;
				last = index;
			}
		});
		const top = body.getBoundingClientRect().top;
		// A view above the table keeps the first rows; a view below it keeps none of the rows above.
		const keepFrom = first >= 0 ? first : (top >= to ? 0 : body.rows.length);
		const keepTo = last >= 0 ? last + 1 : (top >= to ? Math.min(body.rows.length, FIRST_ROWS) : body.rows.length);
		return { body, heights, keepFrom, keepTo, row: row || 40, top: top + window.scrollY };
	}

	/**
	 * The long table of the part on its way out keeps only the rows in view (then taking the old part down costs
	 * little). The rows below go from the bottom up, those above from the view upwards into a spacer that grows by
	 * exactly their height (nothing in view moves); a few milliseconds a frame.
	 */
	async function trim(geo, aborted) {
		if (!geo) {
			return;
		}
		const { body, heights } = geo;
		const keepTo = Math.max(geo.keepTo, geo.keepFrom);
		if (body.rows.length > keepTo + ROWS_PER_FRAME / 2) {
			const entry = { body, rows: document.createDocumentFragment() };
			shed.push(entry);
			while (body.rows.length > keepTo) {
				const until = performance.now() + SHED_TIME;
				do {
					const range = document.createRange();
					range.setStartBefore(body.rows[Math.max(keepTo, body.rows.length - SHED_ROWS)]);
					range.setEndAfter(body.lastChild);
					entry.rows.prepend(range.extractContents());
				} while (body.rows.length > keepTo && performance.now() < until);
				await next();
				if (aborted()) {
					return;
				}
			}
		}
		let at = Math.min(geo.keepFrom, body.rows.length);
		if (at <= ROWS_PER_FRAME / 2) {
			return;
		}
		const hold = spacer(body, 0);
		if (at < body.rows.length) {
			body.rows[at].before(hold);
		} else {
			body.append(hold);
		}
		const entry = { body, rows: document.createDocumentFragment(), hold };
		shed.push(entry);
		while (at > 0) {
			const until = performance.now() + SHED_TIME;
			do {
				const from = Math.max(0, at - SHED_ROWS);
				const range = document.createRange();
				range.setStartBefore(body.rows[from]);
				range.setEndBefore(hold);
				entry.rows.prepend(range.extractContents());
				grow(hold, heights.slice(from, at).reduce((sum, height) => sum + height, 0));
				at = from;
			} while (at > 0 && performance.now() < until);
			await next();
			if (aborted()) {
				return;
			}
		}
	}

	/** The shed rows go back where they were (a later shed holds rows nearer the view, so it goes back first). */
	function unshed() {
		shed.reverse().forEach(({ body, rows, hold }) => {
			if (hold) {
				hold.before(rows);
				hold.remove();
			} else {
				body.append(rows);
			}
		});
		shed = [];
	}

	/**
	 * The new part comes with the rows of the view the reader gets (the stored scroll of Back/Forward, otherwise the
	 * view now): at most MAX_FIRST batches, parsed a batch per frame before it goes in, between spacers that hold the
	 * place of the rows still to come, so the table has its full height at once and nothing below it passes through
	 * the view. Returns the rest: the rows below the view first, then those above, each batch in a frame of its own.
	 */
	async function prepare(element, part, geo, view, aborted) {
		const steps = [];
		const spacers = [];
		const tables = part.batches.map((batches, index) => {
			const body = element.querySelector(`tbody[data-hs-swap-rows="${index}"]`);
			body?.removeAttribute('data-hs-swap-rows');
			return { body, batches };
		}).filter((table) => table.body);
		for (const [index, { body, batches }] of tables.entries()) {
			const counts = batches.map(rowCount);
			if (index > 0 || !geo || !batches.length) {
				batches.forEach((batch) => steps.push({ body, batch }));
				continue;
			}
			const offset = (y) => Math.floor((y - geo.top) / geo.row) - FIRST_ROWS;
			const lead = Math.max(0, offset(view) - 2);
			// Leave three rows below the fold. The next batch follows immediately after focus is restored.
			const tail = offset(view + window.innerHeight) + 3;
			// Enough batches to cover the view on a tall screen too (each is still parsed in a frame of its own).
			const most = Math.max(MAX_FIRST, Math.ceil((window.innerHeight / geo.row + 4) / ROWS_PER_FRAME));
			let low = 0;
			let at = 0;
			while (low < batches.length - 1 && at + counts[low] <= lead) {
				at += counts[low];
				low += 1;
			}
			if (tail < 0) {
				low = 0;
			}
			let last = low;
			for (let total = at + counts[low]; last < batches.length - 1 && total <= tail; last += 1) {
				total += counts[last + 1];
			}
			const high = Math.min(last, low + most - 1);
			const now = [];
			if (tail >= 0) {
				for (let batch = low; batch <= high; batch += 1) {
					now.push(...adopt(batches[batch]));
					await next();
					if (aborted()) {
						return null;
					}
				}
			}
			const loaded = tail >= 0 ? high : -1;
			const sum = (from, to) => counts.slice(from, to).reduce((total, count) => total + count, 0);
			const above = low > 0 ? spacer(body, sum(0, low) * geo.row) : null;
			const below = loaded + 1 < batches.length ? spacer(body, sum(loaded + 1, batches.length) * geo.row) : null;
			body.append(...[above, ...now, below].filter(Boolean));
			for (let batch = loaded + 1; batch < batches.length; batch += 1) {
				steps.push({ body, batch: batches[batch], before: below, height: counts[batch] * geo.row });
			}
			for (let batch = 0; batch < low; batch += 1) {
				steps.push({ body, batch: batches[batch], before: above, height: counts[batch] * geo.row });
			}
			spacers.push(above, below);
		}
		return { steps, spacers: spacers.filter(Boolean) };
	}

	async function go(url, key, options) {
		const old = region(key);
		if (!old) {
			location.assign(url.href);
			return;
		}
		pending?.abort();
		const controller = new AbortController();
		pending = controller;
		const ticket = ++generation;
		const aborted = () => controller.signal.aborted;
		wanted = url.pathname + url.search;
		// The span of a swap for performance tools (and the browser suites' frame budget).
		performance.mark('hs-soft-nav:start', { detail: { key, href: url.href } });
		const fade = !motion.matches;
		const nav = options.nav ? options.nav.getAttribute('data-hs-swap-nav') : null;
		// Back/Forward: the view goes to the stored scroll first (as the browser itself does), so the old part keeps
		// the rows of that view. The view the new part comes with: that scroll, or the view now.
		const scrolled = typeof options.scroll === 'number';
		if (scrolled) {
			window.scrollTo(window.scrollX, options.scroll);
		}
		// The old part too short for the stored scroll: the new part is scrolled once it is in.
		const clamped = scrolled && Math.abs(window.scrollY - options.scroll) > 1;
		// Read before anything is written (the reads cost no layout then).
		const height = options.height || old.offsetHeight;
		// A part still taking its rows stops taking them now: it is measured and trimmed as it stands. Its height
		// holds place holders sized by estimate, so it is no measure for when the kept height may go.
		const estimated = unfinished === old;
		if (estimated) {
			frozen = old;
		}
		options.before?.();
		// Keep the height: what is below must not move while the part changes.
		old.style.minHeight = `${Math.max(height, parseFloat(old.style.minHeight) || 0)}px`;
		const waiting = dimmed(old, options.nav);
		hold(waiting, fade);
		const slow = window.setTimeout(() => {
			old.classList.add('is-loading');
			old.setAttribute('aria-busy', 'true');
		}, SLOW);
		restore = () => {
			window.clearTimeout(slow);
			lift(waiting, fade);
			old.classList.remove('is-loading');
			old.removeAttribute('aria-busy');
			// The shed rows are back before the height goes (no jump); a part still taking its rows keeps it until then,
			// and takes the rest of them again.
			unshed();
			if (frozen === old) {
				frozen = null;
			}
			if (unfinished !== old) {
				old.style.minHeight = '';
			}
		};
		// Each step in a frame of its own: the answer is cut, the old long table sheds the rows out of view (dimmed, held
		// at height), the new part is parsed, the rows of its view a batch per frame, then it is put in place.
		let part = null;
		let element = null;
		let rest = null;
		let geo = null;
		let view = 0;
		try {
			part = await get(url.href, key, controller.signal);
			await next();
			if (!aborted()) {
				// Measured just before the trim, right after a painted frame (the reads cost no layout): the part as it is
				// now and the view the reader has now (or the stored scroll of Back/Forward).
				geo = measure(old);
				view = scrolled ? options.scroll : window.scrollY;
				await trim(geo, aborted);
			}
			if (!aborted()) {
				element = build(part, key);
				await next();
			}
			if (!aborted() && element) {
				rest = await prepare(element, part, geo, view, aborted);
			}
		} catch (error) {
			element = null;
		} finally {
			window.clearTimeout(slow);
		}
		// Called off: a newer swap takes the part over as it is, or stay() put it back.
		if (aborted()) {
			return;
		}
		pending = null;
		restore = null;
		if (!element) {
			location.assign(url.href);
			return;
		}
		shed = [];
		// Read while layout is still clean (the frame just painted; only the detached new part was written since).
		const leftAt = window.scrollY;
		const address = part.url || url.pathname + url.search;
		const mark = (item) => item.getAttribute('href') || (item.matches('select') ? item.name : null);
		const focused = old.contains(document.activeElement) ? mark(document.activeElement) : null;
		const previous = shown;
		// Opt in only at commit, after cancellation checks. An interrupted or batched swap still gets a fresh root.
		try {
			if (!estimated && !rest.steps.length && old.hsSwapPatch?.(element)) {
				old.classList.remove('is-loading');
				old.removeAttribute('aria-busy');
				element = old;
			}
		} catch (error) {
			// A mismatched template may already have handed some nodes to the live page.
			location.assign(url.href);
			return;
		}
		const keep = nav ? element.querySelector(`[data-hs-swap-nav="${CSS.escape(nav)}"]`) : null;
		// The current URL can occur in every filter group. Restore focus in the group that owned it.
		const focusScope = keep && options.nav.contains(document.activeElement) ? keep : element;
		if (keep && options.nav.closest('details[open]')) {
			keep.closest('details')?.setAttribute('open', '');
		}
		// Lists the reader unfolded in the form stay unfolded: a folded one could not take the focus back.
		if (old.querySelector('form[data-hs-soft] details[open]')) {
			element.querySelector('form[data-hs-soft] details')?.setAttribute('open', '');
		}
		const parts = dimmed(element, keep);
		const held = old.style.minHeight;
		element.style.minHeight = held;
		if (fade) {
			hold(parts, false);
		} else {
			hold([], false);
		}
		// A new history entry only for another address (a swap back to the address in the bar adds none).
		const push = options.push && address !== location.pathname + location.search;
		if (push) {
			// The entry left behind keeps its scroll position for Back.
			remember('replaceState', { ...(history.state || {}), hsSwap: key, hsScroll: leftAt });
		}
		if (old !== element) {
			old.replaceWith(element);
		}
		frozen = null;
		// A stored scroll the old part was too short for (only then: it costs a layout of the new part here).
		if (clamped) {
			window.scrollTo(window.scrollX, options.scroll);
		}
		shown = address;
		wanted = address;
		unfinished = element;
		if (part.title) {
			document.title = part.title;
		}
		syncMeta(part.meta);
		// After the first paint (layout done, reads are cheap): bars, header marks, focus and fade in.
		// A newer click does not leave this part half built: while it is in the page it takes all its rows and its page
		// script. Only the history entry, scroll, read-out and fade belong to the newest choice (a newer swap or stay()
		// sees to them).
		await next();
		if (!element.isConnected) {
			return;
		}
		// Changing the URL makes Chrome revisit links and images. For batched tables do it after the first
		// paint, before inserting hundreds of offscreen rows. In-place updates still finish focus first.
		const pushAddress = () => remember('pushState', { hsSwap: key, hsScroll: window.scrollY }, address);
		if (rest.steps.length && ticket === generation && push) {
			pushAddress();
			// Give URL-dependent styles a paint before measuring the switcher and restoring focus.
			await next();
			if (!element.isConnected) {
				return;
			}
		}
		// Reads first (layout is clean right after the paint), writes after.
		const off = scrolled && ticket === generation && Math.abs(window.scrollY - options.scroll) > 1;
		watch(element);
		syncHeader(previous, address);
		if (ticket === generation) {
			if (off) {
				window.scrollTo(window.scrollX, options.scroll);
			}
			if (focused) {
				const again = [...focusScope.querySelectorAll('a[href], select')].find((item) => mark(item) === focused);
				again?.focus({ preventScroll: true });
			}
			lift(parts, fade);
		}
		// While a newer swap is on its way, the rest waits: that swap measures and trims this part as it stands (rows
		// keep their order if it is called off). False once the part has left the page.
		const settled = async () => {
			while (frozen === element) {
				await next();
				if (!element.isConnected) {
					return false;
				}
			}
			return element.isConnected;
		};
		// The rest of the rows, a batch per frame: below the view first, then above it, each in place of its share of a
		// spacer. Scroll anchoring does not follow a part put in place by script, so the helper keeps the view still
		// itself (and keeps the browser's anchoring off the part meanwhile): rows put in above the view move the view
		// by the difference between their real height and their share.
		element.style.overflowAnchor = 'none';
		if (rest.steps.length) {
			// The first batch reads the spacers after a frame of its own (this task has written).
			await next();
		}
		for (const { body, batch, before, height: share } of rest.steps) {
			if (!await settled()) {
				return;
			}
			// Read right after a painted frame (no layout to force).
			const was = before && before.isConnected ? before.getBoundingClientRect() : null;
			const from = window.scrollY;
			const rows = adopt(batch);
			if (was) {
				before.before(...rows);
				grow(before, -share);
				// Above the view, what follows the spacer moves by the rows' real height less their share: the view
				// follows it after the layout of this change, before its paint.
				if (was.top < 0 && was.bottom < window.innerHeight) {
					afterLayout(element, () => {
						const shift = before.isConnected ? before.getBoundingClientRect().bottom + window.scrollY - (was.bottom + from) : 0;
						if (Math.abs(shift) >= 0.5) {
							window.scrollBy(0, shift);
						}
					});
				}
			} else {
				body.append(...rows);
			}
			await next();
			if (!element.isConnected) {
				return;
			}
		}
		if (rest.spacers.length) {
			if (!await settled()) {
				return;
			}
			// What a spacer above the view still holds (its estimate against the real rows) goes with it.
			const left = rest.spacers.map((row) => row.getBoundingClientRect())
				.filter((box) => box.top < 0 && box.bottom < window.innerHeight)
				.reduce((sum, box) => sum + box.height, 0);
			rest.spacers.forEach((row) => row.remove());
			if (left >= 0.5) {
				afterLayout(element, () => window.scrollBy(0, -left));
			}
			await next();
			if (!element.isConnected) {
				return;
			}
		}
		element.style.overflowAnchor = '';
		if (ticket === generation) {
			if (push && !rest.steps.length) {
				pushAddress();
			}
			announce(part.title || document.title);
		}
		await task();
		if (!element.isConnected) {
			return;
		}
		unfinished = null;
		document.dispatchEvent(new CustomEvent('hs:swap', { detail: { key, element } }));
		// The page script has written; its layout is the next frame's, not a read here.
		await next();
		if (!element.isConnected) {
			return;
		}
		// The kept height goes as soon as the new content fills it; a shorter part keeps it until the reader's next tap
		// or key, so the page below does not jump up on its own. A newer swap on its way holds the height itself.
		// The height of a part still taking its rows was partly an estimate: it goes after the fill whatever it is. The
		// height is read in whole pixels, so a pixel short still fills it.
		if (!pending) {
			const last = element.lastElementChild;
			const release = () => {
				element.style.minHeight = '';
			};
			if (estimated || !last || last.getBoundingClientRect().bottom - element.getBoundingClientRect().top >= parseFloat(held) - 1) {
				release();
			} else {
				['pointerdown', 'keydown'].forEach((type) => document.addEventListener(type, release, { once: true, capture: true }));
			}
		}
		performance.mark('hs-soft-nav:end', { detail: { key, href: url.href } });
	}

	/**
	 * Back to the page shown while a swap is on its way: the swap is called off, nothing loads. The address bar
	 * follows the shown page (after Back, or when the shown part was put in place but its entry not yet added).
	 */
	function stay(link) {
		pending?.abort();
		pending = null;
		generation += 1;
		wanted = shown;
		restore?.();
		restore = null;
		const part = document.querySelector('.hs-swap');
		if (part && location.pathname + location.search !== shown) {
			remember('pushState', { hsSwap: part.dataset.hsSwap, hsScroll: window.scrollY }, shown);
			announce(document.title);
		}
		if (link) {
			choose(link);
		}
	}

	// A custom renderer owns events, history and batching. Share the page request without a second controller.
	if (document.getElementById('hscl-root')) {
		window.hsSoftNav = { get, metadata, syncMeta };
		return;
	}

	document.addEventListener('click', (event) => {
		if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
			return;
		}
		const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
		const found = target(link);
		if (!found) {
			return;
		}
		event.preventDefault();
		const here = found.url.pathname + found.url.search;
		if (here === wanted) {
			return;
		}
		if (pending && here === shown) {
			stay(link);
			return;
		}
		const height = region(found.key)?.offsetHeight;
		const at = box(link);
		// The bar moves once the swap has read the page (a write before those reads would force a layout).
		go(found.url, found.key, { push: true, nav: link.closest('[data-hs-swap-nav]'), height, before: () => choose(link, at) });
	});

	// Fetch ahead on intent: pointer resting on a link, keyboard focus, a touch starting.
	let rest = 0;
	function warm(event, delay) {
		const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
		const found = target(link);
		if (!found || navigator.connection?.saveData || found.url.pathname + found.url.search === location.pathname + location.search) {
			return;
		}
		window.clearTimeout(rest);
		rest = window.setTimeout(() => {
			get(found.url.href, found.key).catch(() => {});
		}, delay);
	}
	document.addEventListener('pointerover', (event) => warm(event, event.pointerType === 'mouse' ? 80 : 0), { passive: true });
	document.addEventListener('pointerout', () => window.clearTimeout(rest), { passive: true });
	document.addEventListener('focusin', (event) => warm(event, 0));

	// A GET form with data-hs-soft leads where a link with its filled fields would.
	document.addEventListener('change', ({ target: field }) => field.matches('form[data-hs-soft] select') && field.form.requestSubmit());
	document.addEventListener('submit', (event) => {
		const form = event.target;
		if (event.defaultPrevented || !form.matches('.hs-swap form[data-hs-soft]')) return;
		event.preventDefault();
		const link = Object.assign(document.createElement('a'), { href: form.getAttribute('action') });
		link.search = new URLSearchParams([...new FormData(form)].filter(([, value]) => value.trim()));
		link.dataset.hsSoft = '';
		form.append(link);
		link.click();
		link.remove();
	});

	// Only entries of this script (the first one and those it added) swap; a hash-only entry is the page's own.
	window.addEventListener('popstate', (event) => {
		const here = location.pathname + location.search;
		const key = event.state?.hsSwap;
		if (!key || !region(key)) {
			return;
		}
		if (here === shown) {
			// Back to the page still shown while a swap was on its way: call it off.
			if (pending) {
				const nav = region(key).querySelector('[data-hs-swap-nav]');
				stay(nav ? [...nav.querySelectorAll('a[href]')].find((item) => item.pathname + item.search === here) : null);
			}
			return;
		}
		const url = new URL(location.href);
		url.hash = '';
		const nav = region(key).querySelector('[data-hs-swap-nav]');
		const link = nav ? [...nav.querySelectorAll('a[href]')].find((item) => item.href === url.href) : null;
		const height = region(key).offsetHeight;
		const at = link ? box(link) : null;
		go(url, key, { push: false, nav, height, scroll: event.state.hsScroll, before: link ? () => choose(link, at) : null });
	});

	const STYLE = '.has-swap-bar{position:relative}'
		+ '.hs-swap-bar{position:absolute;top:0;left:0;z-index:0;box-sizing:border-box;pointer-events:none}'
		+ '.hs-swap-bar.is-moving{transition-property:transform,width,height;transition-duration:var(--hs-motion-control,145ms);transition-timing-function:var(--hs-motion-ease,cubic-bezier(.2,.7,.2,1))}'
		+ '.hs-swap.is-loading{cursor:progress}'
		+ '.hs-swap-status{position:absolute;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;border:0}'
		+ '.hs-swap.is-loading .hs-swap-bar{animation:hs-swap-wait .6s ease-in-out infinite alternate}'
		+ '@keyframes hs-swap-wait{to{opacity:.5}}'
		+ '@media (prefers-reduced-motion:reduce){.hs-swap-bar.is-moving{transition:none}.hs-swap.is-loading .hs-swap-bar{animation:none}}';

	const first = document.querySelector('.hs-swap');
	if (first) {
		const style = document.createElement('style');
		style.id = 'hs-soft-nav-style';
		style.textContent = STYLE;
		document.head.append(style);
		remember('replaceState', { ...(history.state || {}), hsSwap: first.dataset.hsSwap });
		watch(document);
	}
})();
