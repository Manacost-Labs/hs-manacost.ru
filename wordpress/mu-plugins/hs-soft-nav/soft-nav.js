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
	function get(href, key, signal) {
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
				const part = slice(html, key);
				if (!part) {
					throw new Error('no part');
				}
				await task();
				Object.assign(part, head(html));
				part.url = final.pathname + final.search;
				return part;
			});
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
		const meta = META.map((selector) => {
			const tag = parsed.head.querySelector(selector);
			return tag ? [...tag.attributes].map((attribute) => [attribute.name, attribute.value]) : null;
		});
		return { title: parsed.title.trim(), meta };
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
		const shell = html.slice(start, end).replace(/(<tbody\b[^>]*)>([\s\S]*?)<\/tbody>/gi, (match, open, inner) => {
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
		bar.classList.toggle('is-moving', Boolean(animate) && !motion.matches);
		bar.style.width = `${at.width}px`;
		bar.style.height = `${at.height}px`;
		bar.style.transform = `translate(${at.left}px, ${at.top}px)`;
		bar.hidden = false;
	}

	function bars(scope) {
		scope.querySelectorAll('[data-hs-swap-nav] ul').forEach((list) => {
			const item = active(list);
			if (!item || list.querySelector(':scope > .hs-swap-bar')) {
				return;
			}
			const bar = document.createElement('span');
			bar.className = 'hs-swap-bar';
			bar.setAttribute('aria-hidden', 'true');
			list.append(bar);
			list.classList.add('has-swap-bar');
			place(bar, item, false);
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
	function choose(link) {
		const list = link.closest('[data-hs-swap-nav] ul');
		const bar = list ? list.querySelector(':scope > .hs-swap-bar') : null;
		if (!bar) {
			return;
		}
		const at = box(link);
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
			const path = new URL(link.href, location.href);
			const here = path.origin === location.origin ? path.pathname + path.search : '';
			if (here === previous) {
				link.removeAttribute('aria-current');
			} else if (here === next) {
				link.setAttribute('aria-current', 'page');
			}
		});
	}

	/**
	 * Long tables of the part on its way out shed their lower rows (then taking the old part down costs little), from
	 * the bottom up, a few milliseconds a frame: taking hundreds of rows out at once is itself a long task.
	 */
	async function trim(scope, aborted, keep) {
		for (const body of scope.querySelectorAll('tbody')) {
			if (body.rows.length <= keep + ROWS_PER_FRAME / 2) {
				continue;
			}
			const entry = { body, rows: document.createDocumentFragment() };
			shed.push(entry);
			while (body.rows.length > keep) {
				const until = performance.now() + SHED_TIME;
				do {
					const range = document.createRange();
					range.setStartBefore(body.rows[Math.max(keep, body.rows.length - SHED_ROWS)]);
					range.setEndAfter(body.lastChild);
					entry.rows.prepend(range.extractContents());
				} while (body.rows.length > keep && performance.now() < until);
				await next();
				if (aborted()) {
					return;
				}
			}
		}
	}

	/** The shed rows go back where they were (a later shed holds earlier rows, so it goes back first). */
	function unshed() {
		shed.reverse().forEach(({ body, rows }) => body.append(rows));
		shed = [];
	}

	/**
	 * Rows of a long table that cover the view and one screen more: the view now, or at the stored scroll of
	 * Back/Forward. The old part keeps them while it waits, the new part comes with them.
	 */
	function reach(scope, scroll) {
		const body = [...scope.querySelectorAll('tbody')].find((item) => item.rows.length > FIRST_ROWS);
		if (!body) {
			return FIRST_ROWS;
		}
		const view = Math.max(window.scrollY, typeof scroll === 'number' ? scroll : 0) + window.innerHeight;
		const top = body.getBoundingClientRect().top + window.scrollY;
		const height = Math.max(1, (body.rows[FIRST_ROWS].getBoundingClientRect().top - body.getBoundingClientRect().top) / FIRST_ROWS);
		return Math.max(FIRST_ROWS, Math.ceil((view + window.innerHeight - top) / height));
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
		// Keep the height: what is below must not move while the part changes.
		const height = options.height || old.offsetHeight;
		old.style.minHeight = `${Math.max(height, parseFloat(old.style.minHeight) || 0)}px`;
		const keepRows = reach(old, options.scroll);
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
			// The shed rows are back before the height goes (no jump); a part still taking its rows keeps it until then.
			unshed();
			if (unfinished !== old) {
				old.style.minHeight = '';
			}
		};
		// Each step in a frame of its own: the answer is cut, the old long tables shed their lower rows (dimmed, held at
		// height), the new part is parsed, then put in place.
		let part = null;
		let element = null;
		try {
			part = await get(url.href, key, controller.signal);
			await next();
			// Rows the reader sees (or will see at the stored scroll of Back/Forward) stay; only those below go.
			if (!aborted()) {
				await trim(old, aborted, keepRows);
			}
			if (!aborted()) {
				element = build(part, key);
				await next();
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
		const address = part.url || url.pathname + url.search;
		const focused = old.contains(document.activeElement) ? document.activeElement.getAttribute('href') : null;
		const previous = shown;
		const keep = nav ? element.querySelector(`[data-hs-swap-nav="${CSS.escape(nav)}"]`) : null;
		const parts = dimmed(element, keep);
		const held = old.style.minHeight;
		element.style.minHeight = held;
		if (fade) {
			hold(parts, false);
		} else {
			hold([], false);
		}
		const later = part.batches.map((batches, index) => {
			const body = element.querySelector(`tbody[data-hs-swap-rows="${index}"]`);
			body?.removeAttribute('data-hs-swap-rows');
			return { body, batches: [...batches] };
		}).filter((table) => table.body);
		// The rows down to a screen below the view the reader gets go in with the part (deep in a table, one larger
		// task), so no empty area and nothing from below the table passes through the view.
		if (later.length) {
			const first = later[0];
			while (first.body.rows.length < keepRows && first.batches.length) {
				first.body.append(...adopt(first.batches.shift()));
			}
		}
		// A new history entry only for another address (a swap back to the address in the bar adds none).
		const push = options.push && address !== location.pathname + location.search;
		if (push) {
			// The entry left behind keeps its scroll position for Back.
			remember('replaceState', { ...(history.state || {}), hsSwap: key, hsScroll: window.scrollY });
		}
		old.replaceWith(element);
		shown = address;
		wanted = address;
		unfinished = element;
		if (part.title) {
			document.title = part.title;
		}
		syncMeta(part.meta);
		// After the first paint (layout done, reads are cheap): bars, header marks, focus, fade in; then the rest of long
		// tables a batch per frame; then history, and in a task of its own the page script on the whole new part (so its
		// hash or query rewrite lands on the new entry). A history entry added before the first paint makes Chrome lay
		// the whole new part out inside this task.
		// A newer click does not leave this part half built: while it is in the page it takes all its rows and its page
		// script. Only the history entry, scroll, read-out and fade belong to the newest choice (a newer swap or stay()
		// sees to them).
		await next();
		if (!element.isConnected) {
			return;
		}
		syncHeader(previous, address);
		watch(element);
		if (ticket === generation) {
			// The stored scroll of Back/Forward, now that the rows it needs are in.
			if (typeof options.scroll === 'number') {
				window.scrollTo(window.scrollX, options.scroll);
			}
			if (focused) {
				const again = [...element.querySelectorAll('a[href]')].find((link) => link.getAttribute('href') === focused);
				again?.focus({ preventScroll: true });
			}
			lift(parts, fade);
		}
		for (const { body, batches } of later) {
			for (const batch of batches) {
				// While a newer swap has this part's rows shed, the rest waits (rows keep their order if it is called off).
				while (shed.some((entry) => entry.body === body)) {
					await next();
					if (!element.isConnected) {
						return;
					}
				}
				body.append(...adopt(batch));
				await next();
				if (!element.isConnected) {
					return;
				}
			}
		}
		if (ticket === generation) {
			if (push) {
				remember('pushState', { hsSwap: key, hsScroll: window.scrollY }, address);
			}
			announce(part.title || document.title);
		}
		await task();
		if (!element.isConnected) {
			return;
		}
		unfinished = null;
		document.dispatchEvent(new CustomEvent('hs:swap', { detail: { key, element } }));
		// The kept height goes as soon as the new content fills it; a shorter part keeps it until the reader's next tap
		// or key, so the page below does not jump up on its own. A newer swap on its way holds the height itself.
		if (!pending) {
			const last = element.lastElementChild;
			const release = () => {
				element.style.minHeight = '';
			};
			if (!last || last.getBoundingClientRect().bottom - element.getBoundingClientRect().top >= parseFloat(held)) {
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
		choose(link);
		go(found.url, found.key, { push: true, nav: link.closest('[data-hs-swap-nav]'), height });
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
		if (link) {
			choose(link);
		}
		go(url, key, { push: false, nav, height, scroll: event.state.hsScroll });
	});

	const STYLE = '.has-swap-bar{position:relative}'
		+ '.hs-swap-bar{position:absolute;top:0;left:0;z-index:0;box-sizing:border-box;pointer-events:none}'
		+ '.hs-swap-bar.is-moving{transition:transform .2s cubic-bezier(.2,.8,.2,1),width .2s cubic-bezier(.2,.8,.2,1),height .2s cubic-bezier(.2,.8,.2,1)}'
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
