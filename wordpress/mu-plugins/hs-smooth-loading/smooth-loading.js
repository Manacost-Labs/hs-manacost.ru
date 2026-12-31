/*
 * Finishes a skeleton: when the picture is ready its mark is removed and the picture fades in, once.
 * WP Rocket pictures are marked on the server. Covers that use the browser's own lazy loading are
 * marked here, only below the first screen: there the reader must see them as soon as possible.
 */
(function (d, w) {
	var mark = 'data-hs-skeleton';
	var animated = Element.prototype.animate && !w.matchMedia('(prefers-reduced-motion: reduce)').matches;
	var covers = '.td-post-content img, .td-module-thumb img, .hs-cat-row__thumb img, .hs-home img';

	function settle(event) {
		var image = event.target;
		// The placeholder WP Rocket puts in src is a data: picture and reports its own load.
		if ('IMG' !== image.tagName || !image.hasAttribute(mark) || 0 === (image.currentSrc || image.src).indexOf('data:')) {
			return;
		}
		image.removeAttribute(mark);
		if (animated && 'load' === event.type && w.scrollY > 0) {
			// No last frame: the picture ends at the opacity its own component gives it.
			image.animate([{ opacity: 0, offset: 0 }], { duration: 280, easing: 'ease-out' });
		}
	}
	d.addEventListener('load', settle, true);
	d.addEventListener('error', settle, true);

	d.querySelectorAll(covers).forEach(function (image) {
		if ('lazy' === image.loading && !image.complete && image.width >= 64 && image.getBoundingClientRect().top > w.innerHeight) {
			image.setAttribute(mark, '');
		}
	});
})(document, window);
