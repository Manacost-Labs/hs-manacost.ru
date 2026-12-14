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
	// A long table goes in by parts: the first rows with the new part, the rest a frame at a time (no long task).
	const FIRST_ROWS = 20;
	const ROWS_PER_FRAME = 30;
	const cache = new Map();
	const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
	let pending = null;
	// Each swap takes a number; a newer swap stops an older one wherever it is.
	let generation = 0;
	let shown = location.pathname + location.search;
	let status = null;

	const region = (key) => document.querySelector(`.hs-swap[data-hs-swap="${CSS.escape(key)}"]`);
	const frame = () => new Promise((resolve) => {
		window.requestAnimationFrame(() => resolve());
	});
	// A fresh task: the work after it does not lengthen the one before (no task over 50 ms on a slow phone).
	const task = () => new Promise((resolve) => {
		window.setTimeout(resolve, 0);
	});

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
		const text = fetch(href, { credentials: 'same-origin', headers: { Accept: 'text/html' }, signal })
			.then((response) => {
				const type = response.headers.get('content-type') || '';
				if (!response.ok || !type.includes('text/html') || new URL(response.url).origin !== location.origin) {
					throw new Error('unexpected answer');
				}
				return response.text();
			})
			.then((html) => {
				const part = slice(html, key);
				if (!part) {
					throw new Error('no part');
				}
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

	/** Markup of the marked part of an answer, its title and head tags; null when the part is missing. */
	function slice(html, key) {
		const at = html.indexOf(`data-hs-swap="${key}"`);
		const start = at < 0 ? -1 : html.lastIndexOf('<', at);
		const end = at < 0 ? -1 : html.indexOf(`<template data-hs-swap-end="${key}"`, at);
		if (start < 0 || end < 0) {
			return null;
		}
		const top = html.slice(0, Math.max(0, html.indexOf('</head>')));
		const title = /<title[^>]*>[\s\S]*?<\/title>/i.exec(top);
		const tags = top.match(/<(?:link|meta)\b[^>]*>/gi) || [];
		const head = new DOMParser().parseFromString(`<head>${title ? title[0] : ''}${tags.join('')}</head>`, 'text/html');
		const meta = META.map((selector) => {
			const tag = head.head.querySelector(selector);
			return tag ? [...tag.attributes].map((attribute) => [attribute.name, attribute.value]) : null;
		});
		return { html: html.slice(start, end), title: head.title.trim(), meta };
	}

	/** The head tags of the new address replace those of the old one. */
	function syncMeta(meta) {
		META.forEach((selector, index) => {
			const now = document.head.querySelector(selector);
			if (!meta[index]) {
				now?.remove();
				return;
			}
			const tag = now || document.head.appendChild(document.createElement(selector.slice(0, selector.indexOf('['))));
			meta[index].forEach(([name, value]) => tag.setAttribute(name, value));
		});
	}

	/** The part as an element of this document; DOMParser keeps its scripts inert. */
	function build(part, key) {
		const parsed = new DOMParser().parseFromString(part.html, 'text/html').body.firstElementChild;
		return parsed && parsed.dataset.hsSwap === key ? document.adoptNode(parsed) : null;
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

	/** Tables of a part with more rows than go in at once, and those extra rows taken out. */
	function trim(scope) {
		return [...scope.querySelectorAll('tbody')]
			.filter((body) => body.rows.length > FIRST_ROWS + ROWS_PER_FRAME / 2)
			.map((body) => {
				const rows = [...body.rows].slice(FIRST_ROWS);
				rows.forEach((row) => row.remove());
				return { body, rows };
			});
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
		const fade = !motion.matches;
		const nav = options.nav ? options.nav.getAttribute('data-hs-swap-nav') : null;
		// Keep the height: what is below must not move while the part changes.
		const height = options.height || old.offsetHeight;
		old.style.minHeight = `${Math.max(height, parseFloat(old.style.minHeight) || 0)}px`;
		dim(dimmed(old, options.nav), DIM, fade);
		const slow = window.setTimeout(() => {
			old.classList.add('is-loading');
			old.setAttribute('aria-busy', 'true');
		}, SLOW);
		let part = null;
		let element = null;
		try {
			part = await get(url.href, key, controller.signal);
			if (!controller.signal.aborted) {
				// Parse in a task of its own, put in place in the next one; the old long tables shed their lower rows
				// meanwhile (dimmed, held at height), so taking the old part down costs little.
				await frame();
				element = build(part, key);
				trim(old);
				await task();
			}
		} catch (error) {
			element = null;
		} finally {
			window.clearTimeout(slow);
		}
		if (controller.signal.aborted) {
			return;
		}
		pending = null;
		if (!element) {
			location.assign(url.href);
			return;
		}
		const focused = old.contains(document.activeElement) ? document.activeElement.getAttribute('href') : null;
		const previous = shown;
		const keep = nav ? element.querySelector(`[data-hs-swap-nav="${CSS.escape(nav)}"]`) : null;
		const parts = dimmed(element, keep);
		const held = old.style.minHeight;
		element.style.minHeight = held;
		if (fade) {
			dim(parts, DIM, false);
		}
		const later = trim(element);
		if (options.push) {
			// The entry left behind keeps its scroll position for Back.
			history.replaceState({ ...(history.state || {}), hsSwap: key, hsScroll: window.scrollY }, '');
		}
		old.replaceWith(element);
		shown = url.pathname + url.search;
		if (part.title) {
			document.title = part.title;
		}
		syncMeta(part.meta);
		// After the first paint (layout done, reads are cheap): bars, header marks, focus, fade in; then the rest of long
		// tables a frame at a time; then the page script on the whole new part, and history. A history entry added
		// before the paint makes Chrome lay the whole new part out inside this task.
		await frame();
		await task();
		if (ticket !== generation) {
			return;
		}
		syncHeader(previous, shown);
		watch(element);
		if (focused) {
			const again = [...element.querySelectorAll('a[href]')].find((link) => link.getAttribute('href') === focused);
			again?.focus({ preventScroll: true });
		}
		if (fade) {
			dim(parts, '', true);
			window.setTimeout(() => dim(parts, '', false), FADE + 50);
		}
		for (const { body, rows } of later) {
			for (let at = 0; at < rows.length; at += ROWS_PER_FRAME) {
				body.append(...rows.slice(at, at + ROWS_PER_FRAME));
				await frame();
				await task();
				if (ticket !== generation) {
					return;
				}
			}
		}
		document.dispatchEvent(new CustomEvent('hs:swap', { detail: { key, element } }));
		if (options.push) {
			history.pushState({ hsSwap: key, hsScroll: window.scrollY }, '', url.href);
		} else if (typeof options.scroll === 'number') {
			window.scrollTo(window.scrollX, options.scroll);
		}
		announce(part.title || document.title);
		// The kept height goes as soon as the new content fills it; a shorter part keeps it until the reader's next tap
		// or key, so the page below does not jump up on its own.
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
		if (found.url.pathname + found.url.search === location.pathname + location.search) {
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
		if (!key || here === shown || !region(key)) {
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
		history.replaceState({ ...(history.state || {}), hsSwap: first.dataset.hsSwap }, '');
		watch(document);
	}
})();
