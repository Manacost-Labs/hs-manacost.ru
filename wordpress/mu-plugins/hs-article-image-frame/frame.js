/*
 * Frame for pictures the server could not classify (uploaded before the frame existed):
 * once such a picture has loaded, read it and add .hs-img-full when every pixel is opaque.
 * A cut-out asset on a transparent background keeps the theme's look. The class only adds
 * corners and a shadow (the caption stays where the server put it), so the page never moves.
 *
 * Read like HS_Image_Opacity on the server: any pixel below 250 of 255 alpha is see-through.
 * The whole picture is read reduced to 48 px, the corners at full size, and each edge one pixel
 * deep, reduced along its length to at most 256 px, so rounded corners and thin transparent
 * borders are not averaged away.
 */
(function () {
	'use strict';

	var PROBE = 'hs-img-probe';
	var FULL = 'hs-img-full';
	var SIDE = 48;
	var CORNER = 8;
	var EDGE = 256;
	var OPAQUE_ALPHA = 250;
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
			if (pixels[index] < OPAQUE_ALPHA) {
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

	function classify(image) {
		try {
			if (canvasIsHonest() && isOpaque(image)) {
				image.classList.add(FULL);
			}
		} catch (error) {
			// A picture from another origin cannot be read: it stays as the theme shows it.
		}
		image.classList.remove(PROBE);
	}

	function probe(image) {
		var source = image.currentSrc || image.src || '';
		// A lazy-load placeholder (data: URI) is not the picture: wait for the real one.
		if (!image.complete || !image.naturalWidth || source.indexOf('data:') === 0) {
			return;
		}
		// Decoding first keeps the read off the main thread where the browser can.
		if (typeof image.decode === 'function') {
			image.decode().then(function () { classify(image); }, function () { classify(image); });
		} else {
			classify(image);
		}
	}

	document.addEventListener('load', function (event) {
		var target = event.target;
		if (target && target.tagName === 'IMG' && target.classList.contains(PROBE)) {
			probe(target);
		}
	}, true);

	var waiting = document.querySelectorAll('img.' + PROBE);
	for (var index = 0; index < waiting.length; index++) {
		probe(waiting[index]);
	}
}());
