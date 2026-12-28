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
	if ('old' === here && 'new' === read()) {
		root.style.visibility = 'hidden';
		w.location.replace(path + w.location.search + w.location.hash);
		return;
	}
	mark();
	d.addEventListener('click', function (e) {
		var a = e.target.closest && e.target.closest('a[href]'), next;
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
	}, true);
	// A page kept in the back-forward cache may be older than the choice.
	w.addEventListener('pageshow', function (e) {
		if (e.persisted) {
			mark();
		}
	});
}(window, document));
