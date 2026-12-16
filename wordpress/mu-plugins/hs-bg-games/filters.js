/*
 * /battleground/games/: filters and pages without a page reload. The links stay ordinary links
 * (they work without JavaScript and every state has an address); here a click on a filter, the
 * reset or a page number fetches that address, swaps the feed below the heading band, updates the
 * address bar, the title, canonical and robots, and announces the result. Back and forward work.
 * Any failure falls back to a normal page load.
 */
(() => {
	'use strict';

	const root = document.getElementById('hs-bg-games');
	if (!root || !root.querySelector('.hs-bgg-filters') || !window.fetch || !window.DOMParser || !window.history.pushState) {
		return;
	}

	const FEED = /^\/battleground\/games\/(?:page\/[1-9][0-9]?\/)?$/;
	const LINKS = '.hs-bgg-filters a, .hs-bgg-pager a, .hs-bgg__empty a';
	const live = document.createElement('p');
	live.className = 'screen-reader-text';
	live.setAttribute('aria-live', 'polite');
	root.append(live);

	let controller = null;
	// Address of the feed now on screen (path and query), to tell real back/forward steps from hash changes.
	let shown = window.location.pathname + window.location.search;

	const feedUrl = (href) => {
		try {
			const url = new URL(href, window.location.href);
			return url.origin === window.location.origin && FEED.test(url.pathname) ? url : null;
		} catch (error) {
			return null;
		}
	};

	// Title, canonical, robots, description and the band's heading and art follow the shown selection.
	function syncHead(doc) {
		document.title = doc.title;
		const head = doc.querySelector('#hs-bg-games .hs-bgg-head');
		const shownHead = root.querySelector('.hs-bgg-head');
		if (head && shownHead) {
			shownHead.className = head.className;
			const freshArt = head.querySelector('.hs-bgg-head__art');
			const shownArt = shownHead.querySelector('.hs-bgg-head__art');
			if (freshArt && shownArt && freshArt.getAttribute('src') !== shownArt.getAttribute('src')) {
				shownArt.replaceWith(document.importNode(freshArt, false));
			}
			const band = head.querySelector('.hs-bgg-head__text');
			const shownBand = shownHead.querySelector('.hs-bgg-head__text');
			if (band && shownBand) {
				shownBand.replaceWith(document.importNode(band, true));
			}
		}
		['link[rel="canonical"]', 'meta[name="robots"]', 'meta[name="description"]'].forEach((selector) => {
			const fresh = doc.querySelector(selector);
			const current = document.querySelector(selector);
			if (fresh && current) {
				current.replaceWith(document.importNode(fresh, false));
			}
		});
	}

	// Report the swap as a page view to Yandex.Metrika, like a page load would (same as the category pages).
	function count(url, referer) {
		Object.keys(window).forEach((key) => {
			const counter = /^yaCounter\d+$/.test(key) ? window[key] : null;
			if (counter && typeof counter.hit === 'function') {
				try {
					counter.hit(url, { title: document.title, referer });
				} catch (error) {
					// A counter failure must not break the feed.
				}
			}
		});
	}

	function announce(body) {
		const summary = body.querySelector('.hs-bgg-filters__summary');
		const cards = body.querySelectorAll('.hs-bgg-card').length;
		live.textContent = summary ? summary.textContent.split('·')[0].trim() : `Показано партий: ${cards}`;
	}

	async function load(url, push, focus) {
		const body = root.querySelector('.hs-bgg-body');
		if (!body) {
			window.location.assign(url.href);
			return;
		}
		if (controller) {
			controller.abort();
		}
		controller = new AbortController();
		body.setAttribute('aria-busy', 'true');
		body.classList.add('is-loading');
		try {
			const response = await window.fetch(url.href, { credentials: 'same-origin', signal: controller.signal, headers: { Accept: 'text/html' } });
			if (!response.ok) {
				throw new Error(`HTTP ${response.status}`);
			}
			const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
			const fresh = doc.querySelector('#hs-bg-games .hs-bgg-body');
			if (!fresh) {
				throw new Error('No feed in the answer');
			}
			const next = document.importNode(fresh, true);
			const referer = window.location.href;
			const changed = push && focus && focus !== 'page' && url.search !== window.location.search;
			const detail = changed ? {
				filter: ['hero', 'type', 'rating'][focus.group] || 'reset',
				found: Number(next.querySelector('.hs-bgg-filters')?.dataset.found),
			} : null;
			// The new games rise in (games.css, off for reduced motion); the class goes after the last of them.
			next.classList.add('is-entering');
			window.setTimeout(() => next.classList.remove('is-entering'), 700);
			body.replaceWith(next);
			syncHead(doc);
			if (push && url.href !== window.location.href) {
				window.history.pushState({ hsBgg: true }, '', url.href);
			}
			shown = url.pathname + url.search;
			count(url.href, referer);
			announce(next);
			next.dispatchEvent(new CustomEvent('hs-bgg:content', { bubbles: true, detail }));
			placeFocus(next, focus);
		} catch (error) {
			if (error.name !== 'AbortError') {
				window.location.assign(url.href);
			}
		}
	}

	// Keyboard users stay where they were: on the chosen filter, or on the first game after a page change.
	function placeFocus(body, focus) {
		if (!focus) {
			return;
		}
		if (focus === 'page') {
			const filters = body.querySelector('.hs-bgg-filters');
			if (filters && filters.getBoundingClientRect().top < 0) {
				filters.scrollIntoView({ block: 'start' });
			}
			body.querySelector('.hs-bgg-card__name a')?.focus({ preventScroll: true });
			return;
		}
		// Look in the group of the clicked option first: «Любой» and «Все типы» can share one address. The same
		// address can also sit in the closed hero list (hidden, not focusable): prefer the selected option.
		const group = body.querySelectorAll('.hs-bgg-filter')[focus.group];
		const same = [...(group || body).querySelectorAll('a')]
			.filter((link) => link.href === focus.href && link.getClientRects().length > 0)
			.sort((left, right) => Number(right.hasAttribute('aria-current')) - Number(left.hasAttribute('aria-current')))[0];
		(same || group?.closest('details')?.querySelector('summary') || body.querySelector('.hs-bgg-filters__summary a, .hs-bgg-drop__toggle'))?.focus({ preventScroll: true });
	}

	root.addEventListener('click', (event) => {
		if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
			return;
		}
		const link = event.target instanceof Element ? event.target.closest(LINKS) : null;
		const url = link ? feedUrl(link.href) : null;
		if (!url || link.target) {
			return;
		}
		event.preventDefault();
		link.closest('details')?.removeAttribute('open');
		const groups = [...root.querySelectorAll('.hs-bgg-filter')];
		load(url, true, link.closest('.hs-bgg-pager') ? 'page' : { href: link.href, group: groups.indexOf(link.closest('.hs-bgg-filter')) });
	});

	try {
		window.history.replaceState(Object.assign({}, window.history.state, { hsBgg: true }), '');
	} catch (error) {
		// History state is optional; back and forward still compare addresses below.
	}
	window.addEventListener('popstate', () => {
		const url = feedUrl(window.location.href);
		if (!url) {
			return;
		}
		if (url.pathname + url.search !== shown) {
			load(url, false, '');
			return;
		}
		// Back and forward again before the answer: keep what is shown.
		if (controller) {
			controller.abort();
			controller = null;
		}
		const body = root.querySelector('.hs-bgg-body');
		body?.removeAttribute('aria-busy');
		body?.classList.remove('is-loading');
	});
})();
