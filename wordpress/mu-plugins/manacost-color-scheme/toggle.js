/**
 * Manacost dark theme toggle.
 *
 * Adds the toggle (top-right strip on tablets and desktop, next to search on phones), remembers
 * the reader's choice in localStorage and runs a safety pass over the page content: light
 * surfaces that dark.css does not know get the dark surface, and text that became hard to read
 * is lifted until it reaches WCAG contrast. Every change is undone verbatim on the way back.
 * The saved choice is applied before first paint by the inline starter (manacost-color-scheme-boot).
 */
(function () {
	'use strict';

	var STORAGE_KEY = 'hs-color-scheme';
	var ROOT = document.documentElement;
	var ORIGINAL = 'data-hs-light-style';
	// Page content only: header, footer, menus and the advertising strip keep their own colours.
	var CONTENT = '.td-theme-wrap > :not(.tdc-header-wrap):not(.tdc-footer-wrap):not(.site-partnership):not(.manacost-telegram-news)';
	// Never recolour ads, partner placements, embeds, media or the site header (it has its own dark tokens; its icons are
	// masks painted with background-color, which this pass took for light boxes).
	// The matchup matrix also owns its palette. Avoid walking every rate on each filter change.
	var SKIP = 'img, picture, video, iframe, svg, canvas, ins, .manacost-rsya-inline, .site-partnership, .hs-decks-ad-card, [id^="yandex_rtb"], [class*="partner-placement"], .hs-scheme-toggle, .hs-hdr, [data-hs-swap="matchups"]';
	// These switches own both contrast pairs, including dark text on a gold selection.
	SKIP += ', .hscl-modes, .hscl-kinds, .hs-arch-formats, .hs-filter-chips--modes, .hsa-tabs, #hs-meta [data-hs-swap-nav], .hs-ctl-switch, .hs-ctl-seg, .hs-act-switch, .hs-alg-classes, .ah-classes, .hs-bgh-switch, .hs-bgh-seg, .hs-bgt-switch, .hs-bgt-seg, #hs-bg-catalog .switch, #hs-bg-catalog .sections, .hs-bgg-filters, .hs-bgv-item__now';
	// The new home page has a full set of dark colours of its own.
	SKIP += ', .hs-home, .hs-side';
	// The parchment bubble of a reader profile keeps its dark letters.
	SKIP += ', .mc-profile__say';
	var MAX_ELEMENTS = 8000;
	var ICONS =
		'<svg class="hs-scheme-toggle__moon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M20.4 14.6A8.5 8.5 0 0 1 9.4 3.6a.6.6 0 0 0-.8-.7 9.7 9.7 0 1 0 12.5 12.5.6.6 0 0 0-.7-.8Z"/></svg>' +
		'<svg class="hs-scheme-toggle__sun" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="4.5" fill="currentColor"/><path stroke="currentColor" stroke-width="2" stroke-linecap="round" d="M12 2v2.2M12 19.8V22M2 12h2.2M19.8 12H22M4.9 4.9l1.6 1.6M17.5 17.5l1.6 1.6M4.9 19.1l1.6-1.6M17.5 6.5l1.6-1.6"/></svg>';

	var observer = null;
	var pending = [];
	var timer = 0;

	function isDark() {
		return ROOT.getAttribute('data-hs-theme') === 'dark';
	}

	function save(scheme) {
		try {
			window.localStorage.setItem(STORAGE_KEY, scheme);
		} catch (error) {
			// Private mode or blocked storage: the choice lasts for this page only.
		}
	}

	/** Loads the dark stylesheet for a reader who switches during this visit. */
	function ensureStylesheet(done) {
		var existing = document.getElementById('manacost-color-scheme-dark-css');
		if (existing) {
			done();
			return;
		}
		var boot = document.getElementById('manacost-color-scheme-boot');
		var href = boot && boot.getAttribute('data-manacost-dark-css');
		if (!href) {
			return;
		}
		var link = document.createElement('link');
		link.rel = 'stylesheet';
		link.id = 'manacost-color-scheme-dark-css';
		link.href = href;
		link.addEventListener('load', done);
		document.head.appendChild(link);
	}

	function parseColor(value) {
		var scale = 1;
		var match = /rgba?\(([\d.]+),\s*([\d.]+),\s*([\d.]+)(?:,\s*([\d.]+))?/.exec(value || '');
		if (!match) {
			// A colour made by color-mix() is reported as "color(srgb 0.98 0.94 0.88 / 0.5)".
			scale = 255;
			match = /color\(srgb ([\d.e-]+) ([\d.e-]+) ([\d.e-]+)(?: \/ ([\d.e-]+))?\)/.exec(value || '');
		}
		if (!match) {
			return null;
		}
		return { r: match[1] * scale, g: match[2] * scale, b: match[3] * scale, a: match[4] === undefined ? 1 : +match[4] };
	}

	function luminance(color) {
		function channel(value) {
			var c = value / 255;
			return c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4);
		}
		return 0.2126 * channel(color.r) + 0.7152 * channel(color.g) + 0.0722 * channel(color.b);
	}

	function contrast(first, second) {
		var a = luminance(first);
		var b = luminance(second);
		return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
	}

	/** First opaque background behind an element, or null when text sits on an image. */
	function backgroundOf(element) {
		for (var node = element; node && node !== document.body; node = node.parentElement) {
			var style = getComputedStyle(node);
			if (style.backgroundImage !== 'none' && style.backgroundImage.indexOf('url(') !== -1) {
				return null;
			}
			var color = parseColor(style.backgroundColor);
			if (color && color.a > 0.5) {
				return color;
			}
		}
		return null;
	}

	/** Mixes a colour toward white until it is readable on the background. */
	function readableOn(color, background, minimum) {
		for (var step = 1; step <= 10; step++) {
			var mix = step / 10;
			var candidate = {
				r: Math.round(color.r + (255 - color.r) * mix),
				g: Math.round(color.g + (255 - color.g) * mix),
				b: Math.round(color.b + (255 - color.b) * mix),
			};
			if (contrast(candidate, background) >= minimum) {
				return 'rgb(' + candidate.r + ', ' + candidate.g + ', ' + candidate.b + ')';
			}
		}
		return 'rgb(255, 255, 255)';
	}

	/** Keeps the exact style attribute so the light theme gets it back verbatim. */
	function remember(node) {
		if (!node.hasAttribute(ORIGINAL)) {
			node.setAttribute(ORIGINAL, node.getAttribute('style') || '');
		}
	}

	function hasOwnText(node) {
		for (var child = node.firstChild; child; child = child.nextSibling) {
			if (child.nodeType === 3 && child.nodeValue.trim().length > 0) {
				return true;
			}
		}
		return false;
	}

	function collect(roots) {
		var elements = [];
		roots.forEach(function (root) {
			if (root.nodeType !== 1 || root.closest(SKIP) || !root.closest(CONTENT)) {
				return;
			}
			elements.push(root);
			Array.prototype.push.apply(elements, root.querySelectorAll('*'));
		});
		return elements.slice(0, MAX_ELEMENTS).filter(function (node) {
			return !node.closest(SKIP);
		});
	}

	function isVivid(color) {
		return Math.max(color.r, color.g, color.b) - Math.min(color.r, color.g, color.b) > 60;
	}

	/** An empty element in a vivid colour is a mark (the fill of a rate bar, a legend dot), not a light surface. */
	function isMark(node, color) {
		return isVivid(color) && !node.firstElementChild && !node.textContent.trim();
	}

	/** A vivid button or current item with readable text (the site's gold) owns both colours: repainted, it looks switched off. */
	function isAccent(node, color, background) {
		return isVivid(background) && node.matches('a, button, input, [aria-current]') && !!color && contrast(color, background) >= 4.5;
	}

	/** Colours change at once: a box that fades into its new fill still answers with the old light one, and its text stayed dark. */
	function settle() {
		(document.getAnimations ? document.getAnimations() : []).forEach(function (move) {
			if (/color$/.test(move.transitionProperty || '')) {
				move.finish();
			}
		});
	}

	/** Dark surface for unknown light boxes, then lifts every unreadable text colour. */
	function adapt(roots) {
		if (!isDark()) {
			return;
		}
		settle();
		var elements = collect(roots);
		elements.forEach(function (node) {
			var style = getComputedStyle(node);
			var background = parseColor(style.backgroundColor);
			if (background && background.a > 0.5 && luminance(background) > 0.45 && style.backgroundImage === 'none' &&
				!isMark(node, background) && !isAccent(node, parseColor(style.color), background)) {
				remember(node);
				node.style.setProperty('background-color', 'var(--hs-dark-surface-2)', 'important');
				node.style.setProperty('border-color', 'var(--hs-dark-line)', 'important');
			}
		});
		settle();
		elements.forEach(function (node) {
			if (!hasOwnText(node)) {
				return;
			}
			var style = getComputedStyle(node);
			var color = parseColor(style.color);
			var surface = backgroundOf(node);
			if (!color || !surface) {
				return;
			}
			var size = parseFloat(style.fontSize);
			var large = size >= 24 || (size >= 18.6 && parseInt(style.fontWeight, 10) >= 700);
			var minimum = large ? 3 : 4.5;
			if (contrast(color, surface) >= minimum) {
				return;
			}
			remember(node);
			node.style.setProperty('color', readableOn(color, surface, minimum), 'important');
		});
	}

	function adaptPage() {
		adapt(Array.prototype.slice.call(document.querySelectorAll(CONTENT)));
	}

	/** Content loaded later (feeds, comments, lazy blocks) gets the same pass. */
	function watch() {
		if (observer || !window.MutationObserver) {
			return;
		}
		observer = new MutationObserver(function (records) {
			records.forEach(function (record) {
				Array.prototype.forEach.call(record.addedNodes, function (node) {
					if (node.nodeType === 1) {
						pending.push(node);
					}
				});
			});
			if (pending.length && !timer) {
				timer = window.setTimeout(function () {
					var roots = pending;
					pending = [];
					timer = 0;
					adapt(roots);
				}, 250);
			}
		});
		observer.observe(document.body, { childList: true, subtree: true });
	}

	function unwatch() {
		if (observer) {
			observer.disconnect();
			observer = null;
		}
		pending = [];
	}

	function restore() {
		Array.prototype.forEach.call(document.querySelectorAll('[' + ORIGINAL + ']'), function (node) {
			var original = node.getAttribute(ORIGINAL);
			if (original) {
				node.setAttribute('style', original);
			} else {
				node.removeAttribute('style');
			}
			node.removeAttribute(ORIGINAL);
		});
	}

	function syncButtons() {
		var dark = isDark();
		Array.prototype.forEach.call(document.querySelectorAll('.hs-scheme-toggle'), function (button) {
			button.setAttribute('aria-pressed', dark ? 'true' : 'false');
			button.setAttribute('aria-label', dark ? 'Включить светлую тему' : 'Включить тёмную тему');
			button.title = dark ? 'Светлая тема' : 'Тёмная тема';
			var label = button.querySelector('.hs-scheme-toggle__label');
			if (label) {
				label.textContent = dark ? 'Светлая тема' : 'Тёмная тема';
			}
		});
	}

	function apply(scheme) {
		if (scheme === 'dark') {
			ensureStylesheet(function () {
				ROOT.setAttribute('data-hs-theme', 'dark');
				syncButtons();
				adaptPage();
				watch();
			});
		} else {
			unwatch();
			restore();
			ROOT.removeAttribute('data-hs-theme');
			syncButtons();
		}
		save(scheme);
	}

	function createButton(modifier, withLabel) {
		var button = document.createElement('button');
		button.type = 'button';
		button.className = 'hs-scheme-toggle hs-scheme-toggle--' + modifier;
		button.innerHTML = ICONS + (withLabel ? '<span class="hs-scheme-toggle__label" aria-hidden="true"></span>' : '');
		button.addEventListener('click', function () {
			apply(isDark() ? 'light' : 'dark');
		});
		return button;
	}

	/** Top-right strip on tablets and desktop; next to search on phones (CSS shows one of them). */
	function addButtons() {
		var strip = document.querySelector('.td-header-sp-top-widget');
		if (strip && !strip.querySelector('.hs-scheme-toggle')) {
			strip.appendChild(createButton('top', true));
		}
		Array.prototype.forEach.call(document.querySelectorAll('.td-search-btns-wrap'), function (wrap) {
			if (!wrap.querySelector('.hs-scheme-toggle')) {
				wrap.insertBefore(createButton('header', false), wrap.firstChild);
			}
		});
		syncButtons();
	}

	addButtons();
	if (isDark()) {
		adaptPage();
		watch();
		// Images, fonts and late styles can change what sits behind text.
		window.addEventListener('load', adaptPage, { once: true });
	}
})();
