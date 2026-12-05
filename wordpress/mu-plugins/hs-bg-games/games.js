/*
 * /battleground/games/: the rendered card of a minion, chronomal card or purchase
 * appears next to it on mouse hover, keyboard focus or a tap (a second tap closes it).
 */
(() => {
	'use strict';

	const root = document.getElementById('hs-bg-games');
	const base = root ? root.dataset.cardBase || '' : '';
	if (!root || !/^https:\/\/art\.hearthstonejson\.com\//.test(base)) {
		return;
	}

	const WIDTH = 220;
	const RATIO = 388 / 256;
	const GAP = 8;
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
	let pinned = false;
	let pointer = 'mouse';

	const cardOf = (target) => (target instanceof Element ? target.closest('#hs-bg-games [data-card]') : null);

	function hide() {
		anchor = null;
		pinned = false;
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

	function show(target, pin) {
		const id = target.dataset.card || '';
		if (!/^[A-Za-z0-9_]{1,64}$/.test(id)) {
			return;
		}
		const source = `${base}${encodeURIComponent(id)}.png`;
		anchor = target;
		pinned = pin;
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
	image.addEventListener('error', hide);

	root.addEventListener('pointerdown', (event) => {
		pointer = event.pointerType || 'mouse';
	}, { passive: true });
	root.addEventListener('pointerover', (event) => {
		const target = cardOf(event.target);
		if (event.pointerType === 'mouse' && !pinned && target && target !== anchor) {
			show(target, false);
		}
	});
	root.addEventListener('pointerout', (event) => {
		if (event.pointerType === 'mouse' && !pinned && anchor && cardOf(event.target) === anchor && !anchor.contains(event.relatedTarget)) {
			hide();
		}
	});
	root.addEventListener('focusin', (event) => {
		const target = cardOf(event.target);
		if (target && target.matches(':focus-visible')) {
			show(target, false);
		}
	});
	root.addEventListener('focusout', () => {
		if (!pinned) {
			hide();
		}
	});
	// Touch and pen have no hover: a tap opens the card, a second tap or a tap elsewhere closes it.
	root.addEventListener('click', (event) => {
		const target = cardOf(event.target);
		if (!target || pointer === 'mouse') {
			return;
		}
		if (pinned && anchor === target) {
			hide();
		} else {
			show(target, true);
		}
	});
	document.addEventListener('pointerdown', (event) => {
		if (pinned && !cardOf(event.target)) {
			hide();
		}
	}, { passive: true });
	document.addEventListener('keydown', (event) => {
		if (event.key === 'Escape') {
			hide();
		}
	});
	window.addEventListener('scroll', () => {
		if (anchor && pinned) {
			place();
		} else if (anchor) {
			hide();
		}
	}, { passive: true });
	window.addEventListener('resize', () => {
		if (anchor) {
			place();
		}
	});
})();
