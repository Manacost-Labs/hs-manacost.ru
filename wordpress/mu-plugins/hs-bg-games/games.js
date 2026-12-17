/*
 * /battleground/games/ and games embedded in articles: the rendered card of a minion, chronomal
 * card or purchase appears next to it on mouse hover or keyboard focus; a click or tap opens it in
 * the site lightbox. Charts get a per-turn tooltip and, on line charts, a crosshair. The hero
 * filter dropdown closes on Escape or a click elsewhere.
 */
(() => {
	'use strict';

	const ROOTS = '#hs-bg-games, .hs-bgg-embed';
	const roots = [...document.querySelectorAll(ROOTS)];
	const base = roots.length ? roots[0].dataset.cardBase || '' : '';
	if (!roots.length || !/^https:\/\/art\.hearthstonejson\.com\//.test(base)) {
		return;
	}
	const inside = (element) => (element && element.closest(ROOTS) ? element : null);

	const WIDTH = 220;
	const RATIO = 388 / 256;
	const GAP = 8;

	/* ---------- Card preview ---------- */

	const preview = document.createElement('div');
	const image = document.createElement('img');
	preview.className = 'hs-bgg-preview';
	preview.hidden = true;
	preview.setAttribute('aria-hidden', 'true');
	image.alt = '';
	image.width = 256;
	image.height = 388;
	image.decoding = 'async';
	preview.append(image);
	document.body.append(preview);

	let anchor = null;

	const cardOf = (target) => (target instanceof Element ? inside(target.closest('[data-card]')) : null);

	function hide() {
		anchor = null;
		preview.hidden = true;
	}

	function place() {
		if (!anchor || !anchor.isConnected) {
			hide();
			return;
		}
		const rect = anchor.getBoundingClientRect();
		const viewportWidth = document.documentElement.clientWidth;
		const viewportHeight = window.innerHeight;
		const width = Math.min(WIDTH, viewportWidth - GAP * 2);
		const height = width * RATIO;
		let top = (viewportHeight - height) / 2;
		if (rect.top - GAP * 2 >= height) {
			top = rect.top - height - GAP;
		} else if (viewportHeight - rect.bottom - GAP * 2 >= height) {
			top = rect.bottom + GAP;
		}
		const left = Math.max(GAP, Math.min(rect.left + rect.width / 2 - width / 2, viewportWidth - width - GAP));
		preview.style.width = `${width}px`;
		preview.style.left = `${Math.round(left)}px`;
		preview.style.top = `${Math.round(Math.max(GAP, top))}px`;
	}

	function show(target) {
		const id = target.dataset.card || '';
		if (!/^[A-Za-z0-9_]{1,64}$/.test(id)) {
			return;
		}
		const legacy = base + encodeURIComponent(id) + '.png';
		const source = target.dataset.hq || legacy;
		image.onerror = () => {
			image.onerror = hide;
			if (source !== legacy) image.src = target.dataset.previewLegacy || legacy;
			else hide();
		};
		anchor = target;
		if (image.getAttribute('src') !== source) {
			preview.classList.remove('is-ready');
			image.src = source;
		}
		preview.hidden = false;
		place();
		if (image.complete && image.naturalWidth > 0) {
			preview.classList.add('is-ready');
		}
	}

	image.addEventListener('load', () => {
		preview.classList.add('is-ready');
		place();
	});

	document.addEventListener('pointerover', (event) => {
		const target = cardOf(event.target);
		if (event.pointerType === 'mouse' && target && target !== anchor) {
			show(target);
		}
	});
	document.addEventListener('pointerout', (event) => {
		if (event.pointerType === 'mouse' && anchor && cardOf(event.target) === anchor && !anchor.contains(event.relatedTarget)) {
			hide();
		}
	});
	document.addEventListener('focusin', (event) => {
		const target = cardOf(event.target);
		if (target && target.matches(':focus-visible')) {
			show(target);
		}
	});
	document.addEventListener('focusout', (event) => {
		if (cardOf(event.target)) {
			hide();
		}
	});
	// The lightbox takes over on a click or tap.
	document.addEventListener('click', (event) => {
		if (cardOf(event.target)) {
			hide();
		}
		document.querySelectorAll('details.hs-bgg-drop[open]').forEach((drop) => {
			if (!drop.contains(event.target)) {
				drop.open = false;
			}
		});
	});
	document.addEventListener('keydown', (event) => {
		if (event.key !== 'Escape') {
			return;
		}
		hide();
		document.querySelectorAll('details.hs-bgg-drop[open]').forEach((drop) => {
			drop.open = false;
			drop.querySelector('summary')?.focus();
		});
	});
	// The card follows its anchor while the page scrolls under the pointer.
	['scroll', 'resize'].forEach((type) => window.addEventListener(type, () => {
		if (anchor) {
			place();
		}
	}, { passive: true }));

	/* ---------- Chart tooltips ---------- */

	const tip = document.createElement('div');
	tip.className = 'hs-bgg-tip';
	tip.hidden = true;
	tip.setAttribute('aria-hidden', 'true');
	document.body.append(tip);
	let tipTarget = null;

	const tipOf = (target) => (target instanceof Element ? inside(target.closest('[data-tip]')) : null);

	function hideTip() {
		if (tipTarget) {
			const cross = tipTarget.closest('.hs-bgg-plot__area')?.querySelector('.hs-bgg-plot__cross');
			if (cross) {
				cross.hidden = true;
			}
			tipTarget.classList.remove('is-active');
		}
		tipTarget = null;
		tip.hidden = true;
	}

	function showTip(target, x, y) {
		if (tipTarget !== target) {
			hideTip();
			tipTarget = target;
			target.classList.add('is-active');
			const lines = (target.dataset.tip || '').split('\n');
			tip.replaceChildren();
			lines.forEach((line, index) => {
				const row = document.createElement(index === 0 ? 'strong' : 'span');
				row.textContent = line;
				tip.append(row);
			});
			const cross = target.closest('.hs-bgg-plot__area')?.querySelector('.hs-bgg-plot__cross');
			if (cross && target.dataset.x) {
				cross.style.left = `${target.dataset.x}%`;
				cross.hidden = false;
			}
		}
		tip.hidden = false;
		const viewportWidth = document.documentElement.clientWidth;
		const box = tip.getBoundingClientRect();
		const left = Math.max(GAP, Math.min(x + 14, viewportWidth - box.width - GAP));
		const top = y - box.height - 14 < GAP ? y + 18 : y - box.height - 14;
		tip.style.left = `${Math.round(left)}px`;
		tip.style.top = `${Math.round(top)}px`;
	}

	document.addEventListener('pointermove', (event) => {
		const target = tipOf(event.target);
		if (target) {
			showTip(target, event.clientX, event.clientY);
		} else if (tipTarget) {
			hideTip();
		}
	});
	document.addEventListener('pointerdown', (event) => {
		const target = tipOf(event.target);
		if (target && event.pointerType !== 'mouse') {
			showTip(target, event.clientX, event.clientY);
		} else if (!target) {
			hideTip();
		}
	}, { passive: true });
	window.addEventListener('scroll', hideTip, { passive: true });
	// The pointer left the window.
	document.addEventListener('pointerout', (event) => {
		if (!event.relatedTarget) {
			hideTip();
		}
	});
})();
