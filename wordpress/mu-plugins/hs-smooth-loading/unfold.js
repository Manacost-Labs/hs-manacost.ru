/*
 * Opens or closes a block inside the page without a jump: what stands below slides to its new place, the block
 * fades in. hsUnfold(block, change): block lists the elements that open, in page order, change opens or closes them.
 */
(function (w) {
	function shown(element) {
		return element.getClientRects().length > 0;
	}
	/* Everything after the block, up to the end of the page content. */
	function after(element) {
		var list = [];
		var next;
		while (element && !element.matches('main, body, .td-main-content-wrap')) {
			for (next = element.nextElementSibling; next; next = next.nextElementSibling) {
				list.push(next);
			}
			element = element.parentElement;
		}
		return list.filter(shown);
	}
	w.hsUnfold = function (block, change) {
		var below = after(block[block.length - 1]);
		var top = below.length && below[0].getBoundingClientRect().top;
		var time = { duration: 200, easing: 'cubic-bezier(.2, 0, 0, 1)' };
		var shift;
		change();
		if (!below.length || !below[0].animate || w.matchMedia('(prefers-reduced-motion: reduce)').matches) {
			return;
		}
		/* More than a screen of movement is not seen as movement. */
		shift = Math.max(-w.innerHeight, Math.min(w.innerHeight, top - below[0].getBoundingClientRect().top));
		if (Math.abs(shift) > 1) {
			below.forEach(function (element) {
				element.animate([{ transform: 'translateY(' + shift + 'px)' }, { transform: 'none' }], time);
			});
			block.filter(shown).forEach(function (element) {
				element.animate([{ opacity: 0 }, { opacity: 1 }], time);
			});
		}
	};
})(window);
