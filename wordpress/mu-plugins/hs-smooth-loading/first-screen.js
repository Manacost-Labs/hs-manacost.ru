/*
 * The browser draws the change of pages as soon as the new one has a body, when often only its menu has arrived:
 * the old page faded into an empty one. A reader who comes from a page of this site keeps the old page until the
 * first screen of the new one is there, at most a second. A first visit waits for nothing.
 */
(function (d, w) {
	var from = w.navigation && w.navigation.activation;
	var link;
	if (!('onpagereveal' in w) || w.matchMedia('(prefers-reduced-motion: reduce)').matches) {
		return;
	}
	if (!d.prerendering && !(from && from.from && 'reload' !== from.navigationType)) {
		return;
	}
	link = d.createElement('link');
	link.rel = 'expect';
	link.href = '#hs-first-screen';
	link.blocking = 'render';
	d.head.append(link);
	setTimeout(function () {
		link.remove();
	}, 1000);
})(document, window);
