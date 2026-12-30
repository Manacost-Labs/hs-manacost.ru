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
	trailer.save = function (value) {
		memory = value;
		try {
			w.localStorage.setItem(trailer.key, value);
		} catch (err) {
			// Private mode: the choice lasts until the next page.
		}
		trailer.mark();
	};
	w.hsTrailer = trailer;
	trailer.mark();
	// A page prepared ahead, kept for «Назад» or open in another tab may be older than the choice.
	d.addEventListener('prerenderingchange', trailer.mark);
	w.addEventListener('pageshow', trailer.mark);
	w.addEventListener('storage', trailer.mark);
}(window, document, __CONFIG__));
