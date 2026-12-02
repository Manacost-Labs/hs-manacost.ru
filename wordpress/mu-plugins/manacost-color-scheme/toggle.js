/**
 * Manacost dark theme toggle.
 *
 * Adds the header button, remembers the reader's choice in localStorage and keeps
 * hand-coloured article text readable on the dark surface. The saved choice is applied
 * before first paint by the inline starter printed in <head> (manacost-color-scheme-boot).
 */
(function () {
	'use strict';

	var STORAGE_KEY = 'hs-color-scheme';
	var ROOT = document.documentElement;
	var CONTENT = '.td-post-content';
	var MIN_CONTRAST = 4.5;
	var ORIGINAL = 'data-hs-light-style';
	var ICONS =
		'<svg class="hs-scheme-toggle__moon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M20.4 14.6A8.5 8.5 0 0 1 9.4 3.6a.6.6 0 0 0-.8-.7 9.7 9.7 0 1 0 12.5 12.5.6.6 0 0 0-.7-.8Z"/></svg>' +
		'<svg class="hs-scheme-toggle__sun" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="4.5" fill="currentColor"/><path stroke="currentColor" stroke-width="2" stroke-linecap="round" d="M12 2v2.2M12 19.8V22M2 12h2.2M19.8 12H22M4.9 4.9l1.6 1.6M17.5 17.5l1.6 1.6M4.9 19.1l1.6-1.6M17.5 6.5l1.6-1.6"/></svg>';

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
		var match = /rgba?\(([\d.]+),\s*([\d.]+),\s*([\d.]+)(?:,\s*([\d.]+))?/.exec(value || '');
		if (!match) {
			return null;
		}
		return { r: +match[1], g: +match[2], b: +match[3], a: match[4] === undefined ? 1 : +match[4] };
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

	function backgroundOf(element) {
		for (var node = element; node && node !== document.body; node = node.parentElement) {
			var color = parseColor(getComputedStyle(node).backgroundColor);
			if (color && color.a > 0.5) {
				return color;
			}
		}
		return null;
	}

	/** Mixes a colour toward white until it is readable on the background. */
	function readableOn(color, background) {
		for (var step = 1; step <= 10; step++) {
			var mix = step / 10;
			var candidate = {
				r: Math.round(color.r + (255 - color.r) * mix),
				g: Math.round(color.g + (255 - color.g) * mix),
				b: Math.round(color.b + (255 - color.b) * mix),
			};
			if (contrast(candidate, background) >= MIN_CONTRAST) {
				return 'rgb(' + candidate.r + ', ' + candidate.g + ', ' + candidate.b + ')';
			}
		}
		return 'rgb(255, 255, 255)';
	}

	/** Keeps the editor's exact style attribute so the light theme gets it back verbatim. */
	function remember(node) {
		if (!node.hasAttribute(ORIGINAL)) {
			node.setAttribute(ORIGINAL, node.getAttribute('style') || '');
		}
	}

	/** Replaces light inline backgrounds and lifts dark inline text inside articles. */
	function adaptInlineColors() {
		var nodes = document.querySelectorAll(CONTENT + ' [style*="background"], ' + CONTENT + ' [style*="color"]');
		Array.prototype.forEach.call(nodes, function (node) {
			var background = parseColor(node.style.backgroundColor);
			if (background && background.a > 0.5 && luminance(background) > 0.35) {
				remember(node);
				node.style.setProperty('background-color', 'var(--hs-dark-note)', 'important');
			}
		});
		Array.prototype.forEach.call(nodes, function (node) {
			if (!node.style.color) {
				return;
			}
			var color = parseColor(getComputedStyle(node).color);
			var surface = backgroundOf(node);
			if (!color || !surface || contrast(color, surface) >= MIN_CONTRAST) {
				return;
			}
			remember(node);
			node.style.setProperty('color', readableOn(color, surface), 'important');
		});
	}

	function restoreInlineColors() {
		Array.prototype.forEach.call(document.querySelectorAll('[' + ORIGINAL + ']'), function (node) {
			node.setAttribute('style', node.getAttribute(ORIGINAL));
			node.removeAttribute(ORIGINAL);
		});
	}

	function syncButtons() {
		var dark = isDark();
		Array.prototype.forEach.call(document.querySelectorAll('.hs-scheme-toggle'), function (button) {
			button.setAttribute('aria-pressed', dark ? 'true' : 'false');
			button.setAttribute('aria-label', dark ? 'Включить светлую тему' : 'Включить тёмную тему');
			button.title = dark ? 'Светлая тема' : 'Тёмная тема';
		});
	}

	function apply(scheme) {
		if (scheme === 'dark') {
			ensureStylesheet(function () {
				ROOT.setAttribute('data-hs-theme', 'dark');
				syncButtons();
				adaptInlineColors();
			});
		} else {
			restoreInlineColors();
			ROOT.removeAttribute('data-hs-theme');
			syncButtons();
		}
		save(scheme);
	}

	function createButton() {
		var button = document.createElement('button');
		button.type = 'button';
		button.className = 'hs-scheme-toggle';
		button.innerHTML = ICONS;
		button.addEventListener('click', function () {
			apply(isDark() ? 'light' : 'dark');
		});
		return button;
	}

	/** Next to search on desktop and phones; as the last menu item on tablets (CSS shows one of them). */
	function addButtons() {
		Array.prototype.forEach.call(document.querySelectorAll('.td-search-btns-wrap'), function (wrap) {
			if (!wrap.querySelector('.hs-scheme-toggle')) {
				wrap.insertBefore(createButton(), wrap.firstChild);
			}
		});
		var menu = document.querySelector('.td-header-main-menu .sf-menu');
		if (menu && !menu.querySelector('.hs-scheme-toggle-item')) {
			var item = document.createElement('li');
			item.className = 'menu-item hs-scheme-toggle-item';
			item.appendChild(createButton());
			menu.appendChild(item);
		}
		syncButtons();
	}

	addButtons();
	if (isDark()) {
		adaptInlineColors();
	}
})();
