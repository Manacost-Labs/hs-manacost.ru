/**
 * Inside a shortcode preview: tell the gallery the height and state, and keep the reader in
 * the preview (links and forms do nothing; the head guard already stops data-writing requests).
 */
(function () {
	'use strict';

	var config = window.mcsPreview || {};
	var root = document.getElementById('mcs-preview');
	var content = root ? root.querySelector('.mcs-preview__content') : null;
	var parentWindow = window.parent !== window ? window.parent : null;
	var lastHeight = -1;
	var animated = false;
	var ready = false;
	var noticeTimer = 0;

	function height() {
		if (!root) {
			return document.documentElement.scrollHeight;
		}
		return Math.ceil(root.getBoundingClientRect().bottom + window.pageYOffset);
	}

	function isEmpty() {
		if (!content) {
			return true;
		}
		if (content.textContent.replace(/\s+/g, '') !== '') {
			return false;
		}
		return !content.querySelector('img, svg, iframe, video, audio, canvas, object, input, button, select, textarea, [style*="background"]');
	}

	function hasAnimations() {
		if (!document.getAnimations) {
			return false;
		}
		// Only the shortcode's own markup counts, not the theme around it; overlays such as splash
		// screens are marked as animated in the catalog.
		return document.getAnimations().some(function (animation) {
			var target = animation.effect && animation.effect.target;
			// Transitions follow hover and resizing; only animations are worth replaying.
			if (typeof CSSTransition !== 'undefined' && animation instanceof CSSTransition) {
				return false;
			}
			if (!target || !target.closest || target.closest('.mcs-preview__notice')) {
				return false;
			}
			return Boolean(content && content.contains(target));
		});
	}

	function post(message) {
		if (!parentWindow) {
			return;
		}
		message.type = message.type || 'mcs-preview';
		message.tag = config.tag;
		try {
			// The gallery checks the origin of this frame; the data is only sizes and states.
			parentWindow.postMessage(message, '*');
		} catch (error) {
			/* The gallery is gone. */
		}
	}

	function report(state) {
		var value = height();
		if (state === 'resize' && Math.abs(value - lastHeight) < 2) {
			return;
		}
		lastHeight = value;
		post({ state: state, height: value, empty: isEmpty(), animated: animated });
	}

	function notice() {
		post({ type: 'mcs-preview-blocked' });
		var box = document.querySelector('.mcs-preview__notice');
		if (!box) {
			box = document.createElement('div');
			box.className = 'mcs-preview__notice';
			box.setAttribute('role', 'status');
			document.body.appendChild(box);
		}
		box.textContent = config.blocked || '';
		box.hidden = false;
		window.clearTimeout(noticeTimer);
		noticeTimer = window.setTimeout(function () {
			box.hidden = true;
		}, 2600);
	}

	// The head guard reports every data-writing request it stopped.
	window.addEventListener('mcs-preview-blocked', function () {
		notice();
	});

	function keepInside() {
		// Registered last, so lightboxes and tabs that handle their own links run first.
		document.addEventListener('click', function (event) {
			if (event.defaultPrevented) {
				return;
			}
			var link = event.target.closest ? event.target.closest('a[href]') : null;
			if (!link) {
				return;
			}
			var href = link.getAttribute('href') || '';
			if (href === '' || href.charAt(0) === '#' || /^javascript:/i.test(href)) {
				return;
			}
			event.preventDefault();
			notice();
		});
		document.addEventListener('submit', function (event) {
			event.preventDefault();
			notice();
		}, true);
	}

	function start() {
		keepInside();
		window.setTimeout(function () {
			animated = config.animated === true || hasAnimations();
			ready = true;
			report('ready');
		}, 250);
		// Carousels and counters often start a moment later.
		window.setTimeout(function () {
			if (!animated && hasAnimations()) {
				animated = true;
				lastHeight = -1;
				report('resize');
			}
		}, 1500);
	}

	if ('ResizeObserver' in window) {
		var scheduled = false;
		new ResizeObserver(function () {
			if (!ready || scheduled) {
				return;
			}
			scheduled = true;
			window.requestAnimationFrame(function () {
				scheduled = false;
				report('resize');
			});
		}).observe(document.body);
	}

	if (document.readyState === 'complete') {
		start();
	} else {
		window.addEventListener('load', start);
	}
})();
