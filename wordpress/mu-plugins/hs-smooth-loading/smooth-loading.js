/*
 * Finishes a skeleton: when the picture is ready its mark is removed and the picture fades in, once.
 * WP Rocket pictures are marked on the server, covers the browser loads itself are marked here.
 */
(function (d, w) {
	var mark = 'data-hs-skeleton';
	var animated = Element.prototype.animate && !w.matchMedia('(prefers-reduced-motion: reduce)').matches;
	var covers = '.td-post-content img, .td-module-thumb img, .manacost-native-thumbnail, .hs-cat-row__thumb img, .hs-home img';

	/* The placeholder WP Rocket puts in src is a data: picture and reports its own load. */
	function inline(image) {
		return 0 === (image.currentSrc || image.src).indexOf('data:');
	}
	function finish(image, fade) {
		if (!image.hasAttribute(mark) || inline(image)) {
			return;
		}
		image.removeAttribute(mark);
		if (fade) {
			/* No last frame: the picture ends at the opacity its own component gives it. */
			image.animate([{ opacity: 0, offset: 0 }], { duration: 280, easing: 'ease-out' });
		}
	}
	function settle(event) {
		if ('IMG' === event.target.tagName) {
			finish(event.target, animated && 'load' === event.type && w.scrollY > 0);
		}
	}
	d.addEventListener('load', settle, true);
	d.addEventListener('error', settle, true);

	d.querySelectorAll('img').forEach(function (image) {
		if (image.complete) {
			finish(image, false);
		} else if (image.width >= 64 && !inline(image) && image.matches(covers) && ('lazy' !== image.loading || image.getBoundingClientRect().top > w.innerHeight)) {
			/* The style hides only lazy pictures, so one on the first screen that is lazy stays unmarked. */
			image.setAttribute(mark, '');
		}
	});
})(document, window);
