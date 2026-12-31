/*
 * Finishes a skeleton: when the picture is ready its mark is removed and the picture fades in, once.
 * WP Rocket pictures are marked on the server, covers the browser loads itself are marked here.
 */
(function (d, w) {
	var mark = 'data-hs-skeleton';
	var animated = Element.prototype.animate && !w.matchMedia('(prefers-reduced-motion: reduce)').matches;
	var rockets = [];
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

	/*
	 * Once the reader scrolls, pictures start 1000 px ahead instead of the 300 px of WP Rocket and are
	 * ready in time. Not earlier: on the first screen they would take the line from its main picture.
	 * Both loaders let go of a picture as soon as it starts, or one would load it again on the way back.
	 */
	function release(image) {
		rockets.forEach(function (rocket) {
			if (rocket._observer) {
				rocket._observer.unobserve(image);
			}
		});
	}
	function lookAhead() {
		var options = w.lazyLoadOptions && w.lazyLoadOptions[0];
		if (!w.LazyLoad || !options) {
			return;
		}
		w.removeEventListener('scroll', lookAhead);
		new w.LazyLoad(Object.assign({}, options, {
			elements_selector: 'img[data-lazy-src],.rocket-lazyload',
			threshold: 1000,
			cancel_on_exit: false,
			unobserve_entered: true,
			callback_enter: release
		}));
	}
	w.addEventListener('LazyLoad::Initialized', function (event) {
		var rocket = event.detail.instance;
		rockets.push(rocket);
		/* Firefox and Safari still report a picture that was let go of in the same frame. WP Rocket would
		   take back its load, and nobody would start it again. */
		if (rocket._settings) {
			rocket._settings.cancel_on_exit = false;
		}
	});
	w.addEventListener('scroll', lookAhead, { passive: true });
})(document, window);
