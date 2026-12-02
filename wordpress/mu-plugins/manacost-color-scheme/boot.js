/* manacost-color-scheme-boot: printed inline at the top of <head> by manacost-color-scheme.php. */
(function (d) {
	try {
		if (window.localStorage.getItem('hs-color-scheme') !== 'dark') {
			return;
		}
	} catch (error) {
		return;
	}
	var href = d.currentScript && d.currentScript.getAttribute('data-manacost-dark-css');
	if (!href) {
		return;
	}
	d.documentElement.setAttribute('data-hs-theme', 'dark');
	// A parser-inserted stylesheet blocks the first paint, unlike one appended from script.
	d.write('<link rel="stylesheet" id="manacost-color-scheme-dark-css" href="' + href.replace(/"/g, '&quot;') + '">');
})(document);
