/*
 * hsUnfold(block, change) opens or closes a block without a jump: what stands below slides to its new place, the
 * block fades in. block lists its elements in page order. All that follows moves as one: no columns beside it.
 */
(function (w) {
	var running = [];
	function shown(element) {
		return element.getClientRects().length;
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
	function play(elements, frames) {
		elements.forEach(function (element) {
			running.push(element.animate(frames, { duration: 200, easing: 'cubic-bezier(.2, 0, 0, 1)' }));
		});
	}
	w.hsUnfold = function (block, change) {
		var below = after(block[block.length - 1]);
		var top = below.length && below[0].getBoundingClientRect().top;
		var shift;
		/* A quick second tap goes on from where the list is seen. */
		while (running.length) {
			running.pop().cancel();
		}
		change();
		if (!below.length || !below[0].animate || w.matchMedia('(prefers-reduced-motion: reduce)').matches) {
			return;
		}
		/* More than a screen of movement is not seen as movement. */
		shift = Math.max(-w.innerHeight, Math.min(w.innerHeight, top - below[0].getBoundingClientRect().top));
		if (Math.abs(shift) > 1) {
			play(below, { transform: ['translateY(' + shift + 'px)', 'none'] });
			play(block.filter(shown), { opacity: [0, 1] });
		}
	};
})(window);
