/* Choice between two home pages (switch.php). */
(function (w, d) {
	var key = '__KEY__', here = '__HERE__', path = '__PATH__', root = d.documentElement, choice = '';
	function read() {
		try {
			return w.localStorage.getItem(key) || '';
		} catch (err) {
			return '';
		}
	}
	function show(value) {
		choice = value;
		root.classList.toggle('hs-home-new', 'new' === value);
		d.querySelectorAll('[data-hs-home]').forEach(function (a) {
			if (a.getAttribute('data-hs-home') === ('new' === value ? value : 'old')) {
				a.setAttribute('aria-current', 'true');
			} else {
				a.removeAttribute('aria-current');
			}
		});
	}
	function mark() {
		show('other' === here ? read() : here);
	}
	function start() {
		if ('old' === here && 'new' === read()) {
			root.style.visibility = 'hidden';
			w.location.replace(path + w.location.search + w.location.hash);
			return;
		}
		mark();
	}
	// Runs for the middle button as well, before the browser follows the link.
	function follow(e) {
		var a = e.button < 2 && e.target.closest && e.target.closest('a[href]'), next;
		if (!a) {
			return;
		}
		if ((next = a.getAttribute('data-hs-home'))) {
			try {
				w.localStorage.setItem(key, next);
			} catch (err) {
				// Private mode: the link still opens the page.
			}
			// This page is left for the other one: the mark moves at once. A new tab leaves it as it is.
			if (!e.button && !e.ctrlKey && !e.metaKey && !e.shiftKey) {
				show(next);
			} else {
				mark();
			}
		} else if ('new' === choice && a.origin === w.location.origin && '/' === a.pathname && !a.search && !a.hash) {
			a.pathname = path;
		}
	}
	if (d.prerendering) {
		// Chrome loads a page while its link is only hovered; the choice counts when the reader really comes.
		mark();
		d.addEventListener('prerenderingchange', start, { once: true });
	} else {
		start();
	}
	// The header comes after this script.
	d.addEventListener('DOMContentLoaded', function () {
		show(choice);
	});
	d.addEventListener('click', follow, true);
	d.addEventListener('auxclick', follow, true);
	// A page kept in the back-forward cache may be older than the choice.
	w.addEventListener('pageshow', function (e) {
		if (e.persisted) {
			mark();
		}
	});
}(window, document));
