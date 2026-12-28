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
	function mark() {
		root.classList.toggle('hs-home-new', 'new' === (choice = 'other' === here ? read() : here));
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
		} else if ('new' === choice && a.origin === w.location.origin && '/' === a.pathname && !a.search && !a.hash) {
			a.pathname = path;
		}
	}
	if (d.prerendering) {
		// Chrome loads a page while its link is only hovered; the choice counts when the reader really comes.
		d.addEventListener('prerenderingchange', start, { once: true });
	} else {
		start();
	}
	d.addEventListener('click', follow, true);
	d.addEventListener('auxclick', follow, true);
	// A page kept in the back-forward cache may be older than the choice.
	w.addEventListener('pageshow', function (e) {
		if (e.persisted) {
			mark();
		}
	});
}(window, document));
