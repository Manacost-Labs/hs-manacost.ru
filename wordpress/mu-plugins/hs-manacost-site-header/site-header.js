/*
 * Site header behaviour, inlined at the top of <head>: every listener sits on the document, so a click works as soon
 * as the header markup is parsed, before any deferred script.
 *
 * Desktop (≥1019px): the section name is a plain link; its arrow button opens the dropdown. A mouse opens it after a
 * short rest on the item (passing over the bar opens nothing) and closes it shortly after leaving; once one dropdown
 * is open, resting on the next section switches to it almost at once (90ms: a pointer grazing the next name on its
 * way down into the open dropdown keeps it). A click on the arrow right after the pointer opened its dropdown
 * keeps it open. Esc closes and returns focus to the arrow; a click outside
 * or focus leaving the item closes it.
 *
 * Phone and tablet (<1019px): «Меню» opens the panel under the first row. A section opens its own level; «Назад»
 * returns to the first level at the same scroll position and focus. Esc, a click outside or «Меню» again closes
 * it (that tap follows no link under the shade) and focus returns to «Меню». While the panel is open the bar is never tucked away (header.js checks hs-hdr-open).
 *
 * «НОВОЕ» (data-hs-new on this script: key, feature path, end): a mark goes once the reader has loaded the feature's
 * page (remembered per key, so a new version shows again) or once its time is up on a page that stayed in the cache.
 * Opening a menu keeps it.
 *
 * Motion lives in site-header.css; this script only says which way a phone level enters and when a dropdown switches
 * (no entry motion then). Pictures of a dropdown start loading when the pointer or focus reaches its section.
 *
 * A dropdown card may come with a stand-in, the next fresh article. On first opening the dropdown shows the first
 * article the page does not already link to, so the home page, which lists the newest posts, gets no duplicate.
 *
 * Every link of the menu that is followed is counted in the site's Plausible (`menu_click`): which part of the menu and
 * which page, nothing about the reader. Without the tracker nothing is sent.
 */
(function (w, d) {
	var OPEN_DELAY = 120, SWITCH_DELAY = 90, CLOSE_DELAY = 220, HOVER_GRACE = 600, SEEN = 'hs-hdr-new-seen', timer = 0, rootScroll = 0, hoverOpened = 0,
		news = [], seen = [], marks = null;

	// Both logos share a download. Limit retries by URL even when the second logo
	// joins an in-flight retry while the browser is still parsing the header.
	var logoSelector = '#hs-hdr .hs-hdr__logo > img, .site-masthead-mark > img', retriedLogos = new Set();
	d.addEventListener('error', function (event) {
		var image = event.target;
		if (image.tagName !== 'IMG' || image.srcset || !image.matches(logoSelector)) {
			return;
		}
		var src = image.src;
		if (src.indexOf(w.location.origin + '/wp-content/uploads/') !== 0 || retriedLogos.has(src)) {
			return;
		}
		retriedLogos.add(src);
		d.querySelectorAll(logoSelector).forEach(function (logo) {
			if (logo.src === src && !logo.srcset && !logo.naturalWidth) {
				logo.src = src;
			}
		});
	}, true);

	// «НОВОЕ» marks.
	try {
		news = JSON.parse((d.currentScript && d.currentScript.getAttribute('data-hs-new')) || '[]');
	} catch (err) {
		news = [];
	}

	function readSeen() {
		try {
			var list = JSON.parse(w.localStorage.getItem(SEEN) || '[]');
			return Array.isArray(list) ? list : [];
		} catch (err) {
			return [];
		}
	}

	function hideMarks() {
		var now = Date.now(), gone = news.filter(function (n) {
			return n && /^[a-z0-9_-]+:\d+$/.test(n.k) && (-1 !== seen.indexOf(n.k) || now >= n.u);
		});
		d.querySelectorAll('#hs-hdr .hs-hdr__section').forEach(function (section) {
			var fresh = Array.prototype.some.call(section.querySelectorAll('[data-hs-new]'), function (badge) {
				return !gone.some(function (item) { return item.k === badge.getAttribute('data-hs-new'); });
			});
			section.classList.toggle('has-news', fresh);
		});
		if (!gone.length) {
			return;
		}
		if (!marks) {
			marks = d.createElement('style');
			marks.id = 'hs-hdr-new';
			d.head.appendChild(marks);
		}
		marks.textContent = gone.map(function (n) {
			return '#hs-hdr [data-hs-new="' + n.k + '"]';
		}).join(',') + '{display:none!important}';
	}

	if (news.length) {
		seen = readSeen();
		hideMarks();
		// The feature's page has loaded: its mark has done its job.
		w.addEventListener('load', function () {
			var here = w.location.pathname, fresh = false;
			try {
				here = decodeURIComponent(here);
			} catch (err) {
				// Keep the raw path.
			}
			news.forEach(function (n) {
				if (n.p === here && -1 === seen.indexOf(n.k)) {
					seen.push(n.k);
					fresh = true;
				}
			});
			if (fresh) {
				try {
					w.localStorage.setItem(SEEN, JSON.stringify(seen.slice(-50)));
				} catch (err) {
					// Private mode: the mark comes back on the next page, nothing breaks.
				}
				hideMarks();
			}
		});
	}

	// Lazy pictures inside a closed dropdown or level load only once it opens; start them when it is about to.
	// A card stand-in that stays hidden downloads nothing.
	function warm(box) {
		if (box && !box.hsWarm) {
			box.hsWarm = true;
			pickCard(box);
			box.querySelectorAll('img[loading="lazy"]').forEach(function (img) {
				if (!img.closest('.hs-hdr__group--card > [hidden]')) {
					img.loading = 'eager';
				}
			});
		}
	}

	function desktop() {
		return w.matchMedia('(min-width: 1019px)').matches;
	}

	function header() {
		return d.getElementById('hs-hdr');
	}

	// Desktop dropdowns.
	function openItem() {
		var nav = header();
		return nav ? nav.querySelector('.hs-hdr__section.is-open') : null;
	}

	function pickCard(dd) {
		var box = dd.querySelector('.hs-hdr__group--card'), options, onPage = {}, pick;
		if (dd.hsPicked || !box) {
			return;
		}
		dd.hsPicked = true;
		options = [].slice.call(box.querySelectorAll(':scope > .hs-hdr__card'));
		if (options.length < 2) {
			return;
		}
		d.querySelectorAll('a[href]').forEach(function (a) {
			if (!a.closest('#hs-hdr')) {
				onPage[a.href.split('#')[0]] = true;
			}
		});
		pick = options.filter(function (option) {
			return !onPage[option.href.split('#')[0]];
		})[0] || options[0];
		options.forEach(function (option) {
			option.hidden = option !== pick;
		});
	}

	function setItem(li, open) {
		var caret = li.querySelector('.hs-hdr__caret'), dd = li.querySelector('.hs-hdr__dd');
		if (!caret || !dd) {
			return;
		}
		if (open) {
			pickCard(dd);
		}
		li.classList.toggle('is-open', open);
		caret.setAttribute('aria-expanded', open ? 'true' : 'false');
		dd.hidden = !open;
	}

	function show(li) {
		var current = openItem(), nav = header();
		w.clearTimeout(timer);
		// Moving from one open dropdown to the next swaps them in place; only a fresh open slides in.
		if (current && current !== li) {
			nav.setAttribute('data-hs-switch', '');
			setItem(current, false);
		} else {
			nav.removeAttribute('data-hs-switch');
		}
		setItem(li, true);
	}

	function hideOpen(focusCaret) {
		var current = openItem();
		w.clearTimeout(timer);
		if (current) {
			setItem(current, false);
			if (focusCaret) {
				current.querySelector('.hs-hdr__caret').focus();
			}
		}
	}

	d.addEventListener('pointerover', function (e) {
		var li = e.target.closest && e.target.closest('.hs-hdr__section');
		if ('mouse' !== e.pointerType || !desktop() || !li || li.contains(e.relatedTarget)) {
			return;
		}
		warm(li.querySelector('.hs-hdr__dd'));
		w.clearTimeout(timer);
		if (openItem() === li) {
			return;
		}
		// With a dropdown open, a brief wait only: on its way down into it the pointer may graze the next name.
		timer = w.setTimeout(function () {
			show(li);
			hoverOpened = Date.now();
		}, openItem() ? SWITCH_DELAY : OPEN_DELAY);
	});

	d.addEventListener('pointerout', function (e) {
		var li = e.target.closest && e.target.closest('.hs-hdr__section');
		if ('mouse' !== e.pointerType || !desktop() || !li || li.contains(e.relatedTarget)) {
			return;
		}
		w.clearTimeout(timer);
		timer = w.setTimeout(function () {
			var current = openItem();
			if (current && !current.contains(d.activeElement)) {
				setItem(current, false);
			}
		}, CLOSE_DELAY);
	});

	d.addEventListener('focusin', function (e) {
		var li = e.target.closest && e.target.closest('.hs-hdr__section');
		if (li) {
			warm(li.querySelector('.hs-hdr__dd'));
		}
		// Tab past the end of the open phone panel: it closes rather than leave focus on the shaded page.
		if (panelOpen() && e.target.closest && !e.target.closest('#hs-hdr-panel, #hs-hdr .hs-hdr__bar')) {
			setPanel(false);
		}
	});

	d.addEventListener('focusout', function (e) {
		var li = e.target.closest && e.target.closest('.hs-hdr__section.is-open');
		if (li && e.relatedTarget && !li.contains(e.relatedTarget)) {
			setItem(li, false);
		}
	});

	// Phone panel.
	function panel() {
		return d.getElementById('hs-hdr-panel');
	}

	function level(name) {
		var p = panel();
		return p ? p.querySelector('[data-hs-level="' + name + '"]') : null;
	}

	// way: `forward` (a section level slides in from the right), `back` (the first level from the left) or `none`.
	function showLevel(name, focus, way) {
		var p = panel();
		p.setAttribute('data-hs-way', way || 'none');
		p.querySelectorAll('[data-hs-level]').forEach(function (el) {
			el.hidden = el.getAttribute('data-hs-level') !== name;
		});
		p.querySelectorAll('.hs-hdr__next').forEach(function (b) {
			b.setAttribute('aria-expanded', b.getAttribute('data-hs-open') === name ? 'true' : 'false');
		});
		if (focus) {
			focus.focus({ preventScroll: true });
		}
	}

	function setPanel(open) {
		var nav = header(), p = panel(), button = nav && nav.querySelector('.hs-hdr__menu');
		if (!p || !button) {
			return;
		}
		if (open) {
			// The panel hangs from the first row; its height is whatever the window has left below it.
			nav.style.setProperty('--hs-hdr-panel-top', Math.round(nav.querySelector('.hs-hdr__bar').getBoundingClientRect().bottom) + 'px');
			showLevel('root');
			p.scrollTop = 0;
		}
		p.hidden = !open;
		button.setAttribute('aria-expanded', open ? 'true' : 'false');
		d.documentElement.classList.toggle('hs-hdr-open', open);
		d.body.classList.toggle('hs-hdr-open', open);
		if (open) {
			(p.querySelector('[data-hs-level="root"] a, [data-hs-level="root"] button') || p).focus({ preventScroll: true });
		}
	}

	function panelOpen() {
		var p = panel();
		return !!p && !p.hidden;
	}

	d.addEventListener('click', function (e) {
		var t = e.target, el;
		if (!t.closest) {
			return;
		}
		if ((el = t.closest('.hs-hdr__caret'))) {
			e.preventDefault();
			el = el.closest('.hs-hdr__section');
			// The pointer on its way to the arrow has just opened the dropdown: the click confirms it, not closes it.
			if (el.classList.contains('is-open') && e.detail && Date.now() - hoverOpened < HOVER_GRACE) {
				return;
			}
			if (el.classList.contains('is-open')) {
				setItem(el, false);
			} else {
				show(el);
			}
			return;
		}
		if ((el = t.closest('.hs-hdr__menu'))) {
			e.preventDefault();
			setPanel(!panelOpen());
			return;
		}
		if ((el = t.closest('.hs-hdr__next'))) {
			rootScroll = panel().scrollTop;
			warm(level(el.getAttribute('data-hs-open')));
			showLevel(el.getAttribute('data-hs-open'), level(el.getAttribute('data-hs-open')).querySelector('.hs-hdr__ltitle'), 'forward');
			panel().scrollTop = 0;
			return;
		}
		if ((el = t.closest('.hs-hdr__back'))) {
			var from = el.closest('[data-hs-level]').getAttribute('data-hs-level');
			showLevel('root', panel().querySelector('[data-hs-open="' + from + '"]'), 'back');
			panel().scrollTop = rootScroll;
			return;
		}
		if ((el = t.closest('.hs-hdr__search'))) {
			// The site search (hs-manacost-search) lives in the theme's own controls; they stay in the page, unseen.
			el = d.getElementById(desktop() ? 'td-header-search-button' : 'td-header-search-button-mob');
			if (el) {
				e.preventDefault();
				setPanel(false);
				// The search script closes its open box on any click outside it, this one included: a second click
				// closes. Otherwise open it once this click is over.
				if (!(desktop() && searchOpen())) {
					w.setTimeout(function () { el.click(); }, 0);
				}
			}
			return;
		}
		if ((el = t.closest('.hs-hdr__scheme'))) {
			// manacost-color-scheme owns the switch; its own button sits in the top strip.
			el = d.querySelector('.hs-scheme-toggle--top, .hs-scheme-toggle--header');
			if (el) {
				w.setTimeout(function () { el.click(); }, 0);
			}
			return;
		}
		if (openItem() && !t.closest('.hs-hdr__section.is-open')) {
			hideOpen(false);
		}
		// A tap on the shade (.hs-hdr__shade, part of the header) only closes the panel; nothing under it gets the tap.
		if (panelOpen() && !t.closest('#hs-hdr-panel')) {
			if (!t.closest('#hs-hdr')) {
				e.preventDefault();
			}
			setPanel(false);
		}
	});

	// Which parts of the menu readers use (the partner card in the phone panel is an ad with its own count). The part: `panel-<section>` or `dropdown-<section>` inside one, else its row.
	function countLink(e) {
		var a = e.target.closest && e.target.closest('#hs-hdr a[href]'), box, place;
		if (!a || a.closest('.hs-ad-menu') || 'function' !== typeof w.plausible || ('auxclick' === e.type && 1 !== e.button)) {
			return;
		}
		if ((box = a.closest('[data-hs-level]'))) {
			place = 'root' === box.getAttribute('data-hs-level') ? 'panel' : 'panel-' + box.getAttribute('data-hs-level');
		} else if (a.closest('.hs-hdr__dd')) {
			place = 'dropdown-' + a.closest('.hs-hdr__section').getAttribute('data-hs-section');
		} else {
			place = a.closest('.hs-hdr__row2') ? 'second-row' : a.closest('.hs-hdr__quick') ? 'quick' : 'bar';
		}
		try {
			w.plausible('menu_click', { interactive: false, props: { place: place, to: a.host === w.location.host ? a.pathname : a.host } });
		} catch (err) {
			// The tracker must never get in the way of a link.
		}
	}
	d.addEventListener('click', countLink);
	d.addEventListener('auxclick', countLink);

	d.addEventListener('keydown', function (e) {
		var button;
		if ('Escape' !== e.key) {
			return;
		}
		if (openItem()) {
			// Focus goes back to the arrow only from inside the dropdown; a reader typing elsewhere keeps their place.
			hideOpen(openItem().contains(d.activeElement));
		} else if (panelOpen()) {
			setPanel(false);
			button = header().querySelector('.hs-hdr__menu');
			button.focus();
		}
	});

	// Esc in the search box: the search script closes it and focuses the theme's hidden button, which cannot take focus.
	// This capture listener runs before the search script's (this script is earlier in the page) and, once the search
	// script is done, gives focus to the header's own search button.
	d.addEventListener('keydown', function (e) {
		var mine = d.querySelector('#hs-hdr .hs-hdr__search');
		if ('Escape' === e.key && mine && e.target.closest && e.target.closest('.td-drop-down-search, .td-search-wrap-mob')) {
			w.setTimeout(function () { mine.focus(); }, 0);
		}
	}, true);

	// The theme's desktop search box: the one around its search field (the page has another, unused copy).
	function searchDrop() {
		var input = d.getElementById('td-header-search');
		return input && input.closest ? input.closest('.td-drop-down-search') : null;
	}

	function searchOpen() {
		var drop = searchDrop();
		return !!drop && drop.classList.contains('td-drop-down-search-open');
	}

	// The header's search button says whether that box (opened and closed by hs-manacost-search) is open.
	function syncSearch() {
		var mine = d.querySelector('#hs-hdr .hs-hdr__search'), drop = searchDrop(), sync;
		if (!mine || !drop || !w.MutationObserver) {
			return;
		}
		sync = function () {
			mine.setAttribute('aria-expanded', searchOpen() ? 'true' : 'false');
		};
		sync();
		new w.MutationObserver(sync).observe(drop, { attributes: true, attributeFilter: ['class'] });
	}

	w.addEventListener('resize', function () {
		if (desktop() && panelOpen()) {
			setPanel(false);
		} else if (!desktop() && openItem()) {
			hideOpen(false);
		}
	});

	d.addEventListener('DOMContentLoaded', function () {
		// The theme bar did not get the header (another plugin answered first): give the theme back its phone menu.
		if (!header()) {
			d.body.classList.remove('hs-hdr2');
			return;
		}
		if (news.length) {
			hideMarks();
		}
		syncSearch();
		// Signed-in readers (hs-manacost-reader sets this non-secret hint) get a dot on the cabinet button.
		if (-1 !== d.cookie.split('; ').indexOf('mc_reader_signed_in=1')) {
			d.querySelectorAll('#hs-hdr .hs-hdr__account').forEach(function (a) {
				a.classList.add('is-signed-in');
			});
		}
	});
}(window, document));
