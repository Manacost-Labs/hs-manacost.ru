/*
 * Header behaviour, inlined at the top of <head> so it works before the theme's scripts run.
 *
 * Menu toggle: the theme binds its open/close handler on DOM ready, after every deferred script, so a tap while
 * the page was still loading did nothing; the toggle is also an href="#" link that jumped the page to the top.
 * One capture listener opens and closes the sheet immediately and keeps the theme's handler from undoing it.
 *
 * Sticky logo bar: the theme's "smart snap" slid the bar in by exactly the distance scrolled up (a slow scroll
 * revealed it over a second) and on iOS hid it with display:none from a stale animation frame. An inline script
 * right before the theme's (HS_Manacost_Nav_Menu::theme_snap) makes the theme only pin the bar and sets
 * hsSmartSnap; any scroll up then shows the whole bar at once, scrolling down tucks it away (`hs-hdr-away`).
 *
 * Pinning (every width): the theme pinned the bar late, by half of what its own one-row bar loses when pinned, and
 * left the admin bar out, so the bar went 24px (56px for staff) off the screen and jumped back. pinOnTime() pins it at
 * the very edge, and a scroll step that overshoots the edge ends in a short glide instead of a jump.
 */
(function (w, d) {
	// Keyboard mode for the desktop dropdowns (legacy.css: .hs-nav-kbd … li:focus-within keeps a panel open while
	// focus moves through it). Tab turns it on, any pointer press turns it off. Capture phase, so a theme handler that
	// stops the event cannot skip it.
	d.addEventListener('keydown', function (e) {
		if ('Tab' === e.key) {
			d.documentElement.classList.add('hs-nav-kbd');
		}
	}, true);
	d.addEventListener('pointerdown', function () {
		d.documentElement.classList.remove('hs-nav-kbd');
	}, true);

	d.addEventListener('click', function (e) {
		var t = e.target.closest && e.target.closest('#td-top-mobile-toggle a, #td-top-mobile-toggle span, .td-mobile-close span');
		if (!t) {
			return;
		}
		e.preventDefault();
		e.stopPropagation();
		if ('disabled' !== w.tdMobileMenu) {
			d.body.classList.toggle('td-menu-mob-open-menu');
		}
	}, true);

	// Back to a page left from the open menu: show the page at once, not the sheet kept by the back/forward cache
	// fading out.
	w.addEventListener('pageshow', function (e) {
		var sheet;
		if (!e.persisted || !d.body.classList.contains('td-menu-mob-open-menu')) {
			return;
		}
		sheet = d.querySelectorAll('#td-mobile-nav, .td-menu-background');
		sheet.forEach(function (el) {
			el.style.transition = 'none';
		});
		d.body.classList.remove('td-menu-mob-open-menu');
		sheet.forEach(function (el) {
			w.getComputedStyle(el).opacity;
			el.style.transition = '';
		});
	});

	// Menu sections: the theme toggles td-sub-menu-open and the section jumped open or shut. Whoever changes the
	// class, the height, padding and gap now move from where the section is (also when tapped again mid-way) to
	// where the stylesheet puts it.
	d.addEventListener('DOMContentLoaded', function () {
		var menu = d.querySelector('#td-mobile-nav .td-mobile-main-menu'), still = w.matchMedia && w.matchMedia('(prefers-reduced-motion: reduce)'), watch;
		if (!menu || !w.MutationObserver || !menu.animate) {
			return;
		}

		function box(el) {
			var c = w.getComputedStyle(el);
			return { height: c.height, paddingTop: c.paddingTop, paddingBottom: c.paddingBottom, marginTop: c.marginTop };
		}

		watch = new w.MutationObserver(function (records) {
			records.forEach(function (r) {
				var li = r.target, sub = li.parentNode === menu && li.querySelector(':scope > .sub-menu'), open, was, from, move;
				if (!sub) {
					return;
				}
				open = li.classList.contains('td-sub-menu-open');
				was = (' ' + (r.oldValue || '') + ' ').indexOf(' td-sub-menu-open ') >= 0;
				if (open === was || (still && still.matches)) {
					return;
				}
				if (sub.hsMove) {
					from = box(sub);
					sub.hsMove.cancel();
				} else {
					li.classList.toggle('td-sub-menu-open', was);
					from = box(sub);
					li.classList.toggle('td-sub-menu-open', open);
					watch.takeRecords();
				}
				move = sub.animate([from, box(sub)], open ? { duration: 420, easing: 'cubic-bezier(0.16, 1, 0.3, 1)' } : { duration: 300, easing: 'cubic-bezier(0.4, 0, 0.2, 1)' });
				sub.hsMove = move;
				move.onfinish = function () {
					if (sub.hsMove === move) {
						sub.hsMove = null;
					}
				};
			});
		});
		watch.observe(menu, { attributes: true, attributeFilter: ['class'], attributeOldValue: true, subtree: true });
	});

	// Dropdown article cards: their images are lazy and a closed panel is display:none, so the picture only started
	// loading when the panel opened and popped in afterwards. The pointer reaching the menu bar (or keyboard focus
	// entering it) loads them, a moment before any panel can open.
	d.addEventListener('DOMContentLoaded', function () {
		var menu = d.querySelector('#td-header-menu');
		function warm() {
			menu.removeEventListener('pointerover', warm);
			menu.removeEventListener('focusin', warm);
			menu.querySelectorAll('.hs-nav-latest-card img[loading="lazy"]').forEach(function (img) {
				img.loading = 'eager';
			});
		}
		if (menu) {
			menu.addEventListener('pointerover', warm);
			menu.addEventListener('focusin', warm);
		}
	});

	d.addEventListener('DOMContentLoaded', function () {
		var bar = d.querySelector('.td-header-menu-wrap'), last = w.pageYOffset, run = 0, away = false;
		// Only the theme's "smart snap on phones" mode hid the bar; other sticky modes stay as configured.
		if (!w.hsSmartSnap || !bar) {
			return;
		}

		// The bar moves from where the reader last saw it to its place, with the transition of shared.css.
		function settle(from) {
			bar.style.transition = 'none';
			bar.style.translate = '0 ' + from + 'px';
			w.getComputedStyle(bar).translate;
			bar.style.transition = '';
			bar.style.translate = '';
		}

		function pinOnTime(theme) {
			var pin = theme.td_events_scroll, frame = bar.parentNode, admin = d.getElementById('wpadminbar'), seen = w.pageYOffset;
			// The theme adds half the difference of these two heights to its threshold.
			theme._get_menu_affix_height = function () {
				return theme.main_menu_height;
			};
			theme.td_events_scroll = function () {
				var y = w.pageYOffset, pinned = theme.is_menu_affix, edge = admin && 'fixed' === w.getComputedStyle(admin).position ? admin.offsetHeight : 0,
					gap = frame.getBoundingClientRect().top - edge;
				// Measured now, not once after load: a banner above the bar may change its height later.
				theme.top_offset = y + gap;
				pin.call(theme, y);
				if (gap < 0 && y !== seen && !pinned && theme.is_menu_affix) {
					settle(Math.max(gap, -bar.offsetHeight));
				}
				seen = y;
			};
		}

		if (w.tdAffix && w.tdAffix.td_events_scroll) {
			pinOnTime(w.tdAffix);
		}

		// The theme's own phone test (tdDetect.runIsPhoneScreen).
		function phone() {
			return (w.innerWidth < 768 || w.innerHeight < 768) && !/iPad/i.test(navigator.userAgent);
		}

		function tuck(value) {
			if (value !== away) {
				away = value;
				bar.classList.toggle('hs-hdr-away', value);
			}
		}

		w.addEventListener('scroll', function () {
			// Capped at the bottom: the iOS bounce back from overscroll there is not a scroll up.
			var y = Math.min(w.pageYOffset, d.documentElement.scrollHeight - w.innerHeight), dy = y - last;
			last = y;
			if (y <= 0 || !phone() || !bar.classList.contains('td-affix') || d.body.classList.contains('td-menu-mob-open-menu') || d.body.classList.contains('hs-hdr-open')) {
				run = 0;
				tuck(false);
				return;
			}
			// Distance travelled in the current direction; a reversal starts over, so small jitters change nothing.
			run = (dy > 0) === (run > 0) ? run + dy : dy;
			if (run > 12) {
				tuck(true);
			} else if (run < -4) {
				tuck(false);
			}
		}, { passive: true });
	});
}(window, document));
