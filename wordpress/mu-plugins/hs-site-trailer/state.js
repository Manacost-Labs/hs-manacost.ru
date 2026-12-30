/* What this reader still sees of the trailer (trailer.php). Values: '' or the number of pages that have shown the
   window, 'strip' when only the strip is left, 'done' when the trailer was watched or put away. */
(function (w, d, trailer) {
	var memory = '';
	trailer.state = function () {
		if (Date.now() >= trailer.until) {
			return 'done';
		}
		try {
			return w.localStorage.getItem(trailer.key) || memory;
		} catch (err) {
			return memory;
		}
	};
	trailer.mark = function () {
		d.documentElement.classList.toggle('hs-trailer-on', 'done' !== trailer.state());
	};
	/** Whether the browser keeps the choice; private mode may hold it only until the next page. */
	trailer.save = function (value) {
		var kept = true;
		// Another tab may have finished with the trailer; nothing brings it back.
		if ('done' !== trailer.state()) {
			memory = value;
			try {
				w.localStorage.setItem(trailer.key, value);
			} catch (err) {
				kept = false;
			}
		}
		trailer.mark();
		return kept;
	};
	w.hsTrailer = trailer;
	trailer.mark();
	// A page prepared ahead, kept for «Назад» or open in another tab may be older than the choice.
	d.addEventListener('prerenderingchange', trailer.mark);
	w.addEventListener('pageshow', trailer.mark);
	w.addEventListener('storage', trailer.mark);
}(window, document, __CONFIG__));
