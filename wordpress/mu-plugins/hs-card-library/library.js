/*
 * /library/ — filter form enhancements. The form submits only with its button, so moving through a
 * select with the keyboard never reloads the page; empty and default fields are left out of the address.
 */
(function () {
	'use strict';
	var root = document.getElementById('hs-card-library');
	if (!root) {
		return;
	}
	var form = root.querySelector('.hscl-filters');
	if (!form) {
		return;
	}
	function clean() {
		var fields = form.querySelectorAll('input[name], select[name]');
		for (var i = 0; i < fields.length; i++) {
			var fallback = fields[i].getAttribute('data-default');
			if (fields[i].value === '' || (fallback !== null && fields[i].value === fallback)) {
				fields[i].disabled = true;
			}
		}
	}
	form.addEventListener('submit', clean);
	// Back navigation restores a form whose fields were disabled before leaving the page.
	window.addEventListener('pageshow', function () {
		var fields = form.querySelectorAll('[disabled]');
		for (var i = 0; i < fields.length; i++) {
			fields[i].disabled = false;
		}
	});
})();
