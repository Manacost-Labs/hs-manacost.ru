/*
 * Frame for pictures the server could not classify (uploaded before the frame existed):
 * once such a picture has loaded, read a small copy of it and add .hs-img-full when every
 * pixel is opaque. A cut-out asset on a transparent background keeps the theme's look.
 * The rule matches HS_Image_Opacity: any pixel below 250 of 255 alpha is see-through.
 */
(function () {
	'use strict';

	var PROBE = 'hs-img-probe';
	var FULL = 'hs-img-full';
	var SIDE = 48;
	var OPAQUE_ALPHA = 250;

	function isOpaque(image) {
		var width = Math.min(SIDE, image.naturalWidth);
		var height = Math.min(SIDE, image.naturalHeight);
		var canvas = document.createElement('canvas');
		canvas.width = width;
		canvas.height = height;
		var context = canvas.getContext('2d', { willReadFrequently: true });
		if (!context) {
			return false;
		}
		context.drawImage(image, 0, 0, width, height);
		var pixels = context.getImageData(0, 0, width, height).data;
		for (var index = 3; index < pixels.length; index += 4) {
			if (pixels[index] < OPAQUE_ALPHA) {
				return false;
			}
		}
		return true;
	}

	function probe(image) {
		var source = image.currentSrc || image.src || '';
		// A lazy-load placeholder (data: URI) is not the picture: wait for the real one.
		if (!image.complete || !image.naturalWidth || source.indexOf('data:') === 0) {
			return;
		}
		image.classList.remove(PROBE);
		try {
			if (isOpaque(image)) {
				image.classList.add(FULL);
			}
		} catch (error) {
			// A picture from another origin cannot be read: it stays as the theme shows it.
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
