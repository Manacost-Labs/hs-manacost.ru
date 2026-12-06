/*
 * Frame for pictures the server could not classify (uploaded before the frame existed, or
 * inserted by URL, such as Blizzard's patch-note GIFs): once such a picture has loaded, read it
 * and add .hs-img-full when it is opaque. A cut-out asset on a transparent background keeps the
 * theme's look. The class only adds corners and a shadow (the caption stays where the server put
 * it), so the page never moves.
 *
 * A picture from another site can be read only when that site allows it (CORS); the server asks
 * for it on such hosts, and if that request fails the picture is loaded again normally. Another
 * unreadable picture is framed only if it is a JPEG, which cannot be transparent.
 *
 * Read like HS_Image_Opacity on the server: a pixel more than half transparent (alpha below
 * 128 of 255) is see-through; soft, slightly translucent edges of a full picture are not.
 * The whole picture is read reduced to 48 px, the corners at full size and each edge one pixel
 * deep at full length (up to 4096 px), so rounded corners and transparent edges are not averaged
 * away, as on the server, which reads every edge pixel.
 */
(function () {
	'use strict';

	var PROBE = 'hs-img-probe';
	var FULL = 'hs-img-full';
	var SIDE = 48;
	var CORNER = 8;
	var EDGE = 4096;
	var SEE_THROUGH_BELOW = 128;
	var MIN_WIDTH = 120;
	var MIN_HEIGHT = 80;
	var honest = null;

	function canvas(width, height) {
		var element = document.createElement('canvas');
		element.width = width;
		element.height = height;
		return element.getContext('2d', { willReadFrequently: true });
	}

	// Draw one region of the picture on a clear canvas and check its alpha.
	function regionIsOpaque(context, image, source, width, height) {
		context.clearRect(0, 0, width, height);
		context.drawImage(image, source[0], source[1], source[2], source[3], 0, 0, width, height);
		var pixels = context.getImageData(0, 0, width, height).data;
		for (var index = 3; index < pixels.length; index += 4) {
			if (pixels[index] < SEE_THROUGH_BELOW) {
				return false;
			}
		}
		return true;
	}

	// Anti-fingerprinting browsers return made-up canvas data: an empty canvas must read as clear.
	function canvasIsHonest() {
		if (honest === null) {
			var context = canvas(1, 1);
			honest = !!context && context.getImageData(0, 0, 1, 1).data[3] === 0;
		}
		return honest;
	}

	function isOpaque(image) {
		var width = image.naturalWidth;
		var height = image.naturalHeight;
		var side = [Math.min(SIDE, width), Math.min(SIDE, height)];
		var context = canvas(side[0], side[1]);
		if (!context || !regionIsOpaque(context, image, [0, 0, width, height], side[0], side[1])) {
			return false;
		}

		var corner = Math.min(CORNER, width, height);
		context = canvas(corner, corner);
		var corners = [[0, 0], [width - corner, 0], [0, height - corner], [width - corner, height - corner]];
		for (var index = 0; index < corners.length; index++) {
			if (!regionIsOpaque(context, image, [corners[index][0], corners[index][1], corner, corner], corner, corner)) {
				return false;
			}
		}

		var across = Math.min(EDGE, width);
		var down = Math.min(EDGE, height);
		var rows = canvas(across, 1);
		var columns = canvas(1, down);
		return regionIsOpaque(rows, image, [0, 0, width, 1], across, 1) &&
			regionIsOpaque(rows, image, [0, height - 1, width, 1], across, 1) &&
			regionIsOpaque(columns, image, [0, 0, 1, height], 1, down) &&
			regionIsOpaque(columns, image, [width - 1, 0, 1, height], 1, down);
	}

	function isJpeg(source) {
		try {
			return /\.jpe?g$/i.test(new URL(source, document.baseURI).pathname);
		} catch (error) {
			return false;
		}
	}

	// A picture inserted by URL has no size the server could check: one that is small as a file or
	// as drawn on the page (an icon in a line of text) stays as it is.
	function isTooSmall(image) {
		return !/(^|\s)wp-image-\d+(\s|$)/.test(image.className) &&
			(image.naturalWidth < MIN_WIDTH || image.naturalHeight < MIN_HEIGHT ||
				image.width < MIN_WIDTH || image.height < MIN_HEIGHT);
	}

	function classify(image, source) {
		var full = false;
		try {
			full = canvasIsHonest() && isOpaque(image);
		} catch (error) {
			// Another site's picture that cannot be read: only a JPEG is known to be opaque.
			full = isJpeg(source);
		}
		if (full) {
			image.classList.add(FULL);
		}
		image.classList.remove(PROBE);
	}

	function probe(image) {
		var source = image.currentSrc || image.src || '';
		// A lazy-load placeholder (data: URI) is not the picture: wait for the real one.
		if (!image.complete || !image.naturalWidth || source.indexOf('data:') === 0) {
			return;
		}
		if (isTooSmall(image)) {
			image.classList.remove(PROBE);
			return;
		}
		// Decoding first keeps the read off the main thread where the browser can.
		if (typeof image.decode === 'function') {
			image.decode().then(function () { classify(image, source); }, function () { classify(image, source); });
		} else {
			classify(image, source);
		}
	}

	// A host that stops allowing CORS must not break the picture: load it again without CORS.
	// A picture that cannot load at all keeps the theme's look.
	function failed(image) {
		if (image.hasAttribute('crossorigin') && !image.hasAttribute('data-hs-frame-retried')) {
			image.setAttribute('data-hs-frame-retried', '');
			image.removeAttribute('crossorigin');
			return;
		}
		image.classList.remove(PROBE);
	}

	document.addEventListener('error', function (event) {
		var target = event.target;
		if (target && target.tagName === 'IMG' && target.classList.contains(PROBE)) {
			failed(target);
		}
	}, true);

	document.addEventListener('load', function (event) {
		var target = event.target;
		if (target && target.tagName === 'IMG' && target.classList.contains(PROBE)) {
			probe(target);
		}
	}, true);

	// This script is deferred: pictures that loaded or failed before it ran are handled here.
	var waiting = document.querySelectorAll('img.' + PROBE);
	for (var index = 0; index < waiting.length; index++) {
		var image = waiting[index];
		var source = image.currentSrc || image.src || '';
		if (image.complete && !image.naturalWidth && source && source.indexOf('data:') !== 0) {
			failed(image);
		} else {
			probe(image);
		}
	}
}());
