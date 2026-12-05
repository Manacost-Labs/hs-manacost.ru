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

	const feedUrl = (href) => {
		try {
			const url = new URL(href, window.location.href);
			return url.origin === window.location.origin && FEED.test(url.pathname) ? url : null;
		} catch (error) {
			return null;
		}
	};

	// Title, canonical and robots follow the shown selection.
	function syncHead(doc) {
		document.title = doc.title;
		['link[rel="canonical"]', 'meta[name="robots"]'].forEach((selector) => {
			const fresh = doc.querySelector(selector);
			const current = document.querySelector(selector);
			if (fresh && current) {
				current.replaceWith(document.importNode(fresh, false));
			}
		});
	}

	function announce(body) {
		const summary = body.querySelector('.hs-bgg-filters__summary');
		const cards = body.querySelectorAll('.hs-bgg-card').length;
		live.textContent = summary ? summary.textContent.split('·')[0].trim() : `Показано партий: ${cards}`;
	}

	async function load(url, push, focusList) {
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
			body.replaceWith(next);
			syncHead(doc);
			if (push) {
				window.history.pushState({ hsBgg: true }, '', url.href);
			}
			announce(next);
			next.dispatchEvent(new CustomEvent('hs-bgg:content', { bubbles: true }));
			if (focusList) {
				const filters = next.querySelector('.hs-bgg-filters');
				if (filters && filters.getBoundingClientRect().top < 0) {
					filters.scrollIntoView({ block: 'start' });
				}
				next.querySelector('.hs-bgg-card__name a')?.focus({ preventScroll: true });
			}
		} catch (error) {
			if (error.name !== 'AbortError') {
				window.location.assign(url.href);
			}
		}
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
		load(url, true, Boolean(link.closest('.hs-bgg-pager')));
	});

	window.history.replaceState({ hsBgg: true }, '', window.location.href);
	window.addEventListener('popstate', (event) => {
		const url = feedUrl(window.location.href);
		if (url && event.state && event.state.hsBgg) {
			load(url, false, false);
		}
	});
})();
