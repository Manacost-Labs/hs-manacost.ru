/* [su_countdown] — Manacost Shortcodes. Counts against the visitor clock to an absolute moment
 * (data-timestamp, seconds); years and months are calendar-aware in the site time zone. */
(function () {
	'use strict';

	var UNITS = ['years', 'months', 'days', 'hours', 'minutes', 'seconds'];
	var PADDED = { hours: true, minutes: true, seconds: true };

	/** Wall-clock parts of an instant in the site time zone. */
	function makeZone(el) {
		var name = el.getAttribute('data-timezone') || '';
		var fixed = parseInt(el.getAttribute('data-timezone-offset'), 10) || 0;
		var fmt = null;
		if (name.indexOf('/') > -1 || name === 'UTC') {
			try {
				fmt = new Intl.DateTimeFormat('en-US', {
					timeZone: name, hourCycle: 'h23', year: 'numeric', month: 'numeric', day: 'numeric',
					hour: 'numeric', minute: 'numeric', second: 'numeric'
				});
			} catch (e) { fmt = null; }
		}
		function parts(ms) {
			if (fmt) {
				var p = {};
				fmt.formatToParts(new Date(ms)).forEach(function (x) { p[x.type] = parseInt(x.value, 10); });
				return { y: p.year, mo: p.month - 1, d: p.day, h: p.hour % 24, mi: p.minute, s: p.second };
			}
			var t = new Date(ms + fixed * 60000);
			return { y: t.getUTCFullYear(), mo: t.getUTCMonth(), d: t.getUTCDate(), h: t.getUTCHours(), mi: t.getUTCMinutes(), s: t.getUTCSeconds() };
		}
		/** Instant for wall-clock parts (offset of the neighbourhood is reused). */
		function instant(w, nearMs) {
			var guess = Date.UTC(w.y, w.mo, w.d, w.h, w.mi, w.s);
			var p = parts(nearMs);
			var offset = Date.UTC(p.y, p.mo, p.d, p.h, p.mi, p.s) - Math.floor(nearMs / 1000) * 1000;
			return guess - offset;
		}
		return { parts: parts, instant: instant };
	}

	function daysIn(y, mo) { return new Date(Date.UTC(y, mo + 1, 0)).getUTCDate(); }

	/** Add whole years/months to a wall-clock time, clamping the day to the target month length. */
	function addMonths(w, n) {
		var total = w.y * 12 + w.mo + n;
		var y = Math.floor(total / 12), mo = total - y * 12;
		return { y: y, mo: mo, d: Math.min(w.d, daysIn(y, mo)), h: w.h, mi: w.mi, s: w.s };
	}

	function wholeMonths(zone, nowMs, endMs) {
		var a = zone.parts(nowMs), b = zone.parts(endMs);
		var n = (b.y - a.y) * 12 + (b.mo - a.mo);
		while (n > 0 && zone.instant(addMonths(a, n), endMs) > endMs) n--;
		return n;
	}

	function compute(el, zone, show, nowMs, endMs) {
		var out = { years: 0, months: 0, days: 0, hours: 0, minutes: 0, seconds: 0 };
		if (endMs <= nowMs) return out;
		var cursor = nowMs;
		if (show.years) {
			out.years = Math.floor(wholeMonths(zone, cursor, endMs) / 12);
			cursor = zone.instant(addMonths(zone.parts(cursor), out.years * 12), cursor);
		}
		if (show.months) {
			out.months = wholeMonths(zone, cursor, endMs);
			cursor = zone.instant(addMonths(zone.parts(cursor), out.months), cursor);
		}
		var rest = Math.max(0, Math.floor((endMs - cursor) / 1000));
		if (show.days) { out.days = Math.floor(rest / 86400); rest -= out.days * 86400; }
		if (show.hours) { out.hours = Math.floor(rest / 3600); rest -= out.hours * 3600; }
		out.minutes = Math.floor(rest / 60);
		out.seconds = rest % 60;
		return out;
	}

	function init(el) {
		if (el.getAttribute('data-sue-countdown-ready')) return;
		el.setAttribute('data-sue-countdown-ready', '1');
		el.classList.add('sue-countdown-ready');

		var endMs = parseInt(el.getAttribute('data-timestamp'), 10) * 1000;
		var shown = (el.getAttribute('data-show') || 'years,months,days,hours').split(',');
		var show = { years: false, months: false, days: false, hours: false };
		shown.forEach(function (u) { if (u in show) show[u] = true; });
		var after = el.getAttribute('data-after-expiration') || 'show_empty_text';
		var autoHide = el.getAttribute('data-auto-hide-zero-digits') === 'yes';
		var inner = el.querySelector('.sue-countdown-inner');
		var expiredText = el.querySelector('.sue-countdown-expired-text');
		var zone = makeZone(el);
		var digits = {};
		UNITS.forEach(function (u) {
			var unit = el.querySelector('.sue-countdown-unit-' + u);
			if (unit) digits[u] = { unit: unit, digit: unit.querySelector('.sue-countdown-digit') };
		});
		var timer = null;

		function expire() {
			if (timer) clearInterval(timer);
			if (after === 'show_zeros') return;
			if (after === 'hide') { el.classList.add('sue-countdown-hidden'); return; }
			if (after === 'redirect') {
				var url = el.getAttribute('data-redirect-url') || '';
				if (/^https?:\/\//i.test(url)) { window.location.href = url; } else { el.classList.add('sue-countdown-hidden'); }
				return;
			}
			if (inner) inner.hidden = true;
			if (expiredText) expiredText.hidden = false;
		}

		function render() {
			var now = Date.now();
			var v = compute(el, zone, show, now, endMs);
			var leading = true;
			UNITS.forEach(function (u) {
				var d = digits[u];
				if (!d) return;
				var text = PADDED[u] ? (v[u] < 10 ? '0' : '') + v[u] : String(v[u]);
				if (d.digit.textContent !== text) {
					d.digit.textContent = text;
					d.digit.setAttribute('data-value', v[u]);
					d.digit.classList.remove('sue-countdown-digit-changed');
					void d.digit.offsetWidth; // restart the animation
					d.digit.classList.add('sue-countdown-digit-changed');
				}
				if (autoHide) {
					var hide = leading && v[u] === 0 && u !== 'minutes' && u !== 'seconds';
					d.unit.hidden = hide;
					var sep = d.unit.nextElementSibling;
					if (sep && sep.classList.contains('sue-countdown-separator')) sep.hidden = hide;
					if (!hide) leading = false;
				}
			});
			if (now >= endMs) expire();
		}

		render();
		if (Date.now() < endMs) timer = setInterval(render, 1000);
	}

	function initAll(root) {
		var list = (root || document).querySelectorAll('.sue-countdown');
		for (var i = 0; i < list.length; i++) init(list[i]);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function () { initAll(); });
	} else {
		initAll();
	}
	// Countdowns inserted later (tabs loaded by AJAX, popups, lightbox content).
	if (window.MutationObserver) {
		new MutationObserver(function (records) {
			records.forEach(function (r) {
				r.addedNodes.forEach(function (n) {
					if (n.nodeType === 1) {
						if (n.classList.contains('sue-countdown')) init(n); else initAll(n);
					}
				});
			});
		}).observe(document.documentElement, { childList: true, subtree: true });
	}
})();
