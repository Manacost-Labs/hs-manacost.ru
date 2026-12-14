/*
 * /archetypes/ — progressive enhancement only: tables sort in place (the server-side sort links keep working
 * without the script) and deck codes are copied to the clipboard. No network requests, no HTML injection.
 */
(function () {
	'use strict';

	var root = document.getElementById('hs-archetypes');
	if (!root) {
		return;
	}

	function cellValue(row, index, type) {
		var cell = row.children[index];
		if (!cell) {
			return type === 'text' ? '' : -Infinity;
		}
		var raw = cell.getAttribute('data-value');
		if (raw === null) {
			raw = cell.textContent || '';
		}
		if (type === 'text') {
			return raw.toLowerCase();
		}
		var number = parseFloat(String(raw).replace(/\s/g, '').replace(',', '.'));
		return isNaN(number) ? -Infinity : number;
	}

	function sortTable(table, header, type) {
		var cells = Array.prototype.slice.call(header.parentNode.children);
		var index = cells.indexOf(header);
		var current = header.getAttribute('aria-sort');
		var ascending = current ? current === 'descending' : type === 'text';
		var body = table.tBodies[0];
		var rows = Array.prototype.slice.call(body.rows);
		rows.sort(function (a, b) {
			var left = cellValue(a, index, type);
			var right = cellValue(b, index, type);
			var order = type === 'text' ? left.localeCompare(right, 'ru') : left - right;
			return ascending ? order : -order;
		});
		cells.forEach(function (cell) {
			cell.removeAttribute('aria-sort');
		});
		header.setAttribute('aria-sort', ascending ? 'ascending' : 'descending');
		rows.forEach(function (row, position) {
			var number = row.querySelector('.hs-arch-table__n');
			if (number) {
				number.textContent = String(position + 1);
			}
			body.appendChild(row);
		});
	}

	root.addEventListener('click', function (event) {
		var control = event.target.closest('[data-hs-arch-sort]');
		if (control && root.contains(control)) {
			var table = control.closest('table[data-hs-arch-sortable]');
			var header = control.closest('th');
			if (table && header && table.tBodies[0]) {
				event.preventDefault();
				sortTable(table, header, control.getAttribute('data-hs-arch-sort'));
				if (control.tagName === 'A' && window.history && window.history.replaceState) {
					window.history.replaceState(window.history.state, '', control.getAttribute('href'));
				}
			}
			return;
		}
		var copy = event.target.closest('[data-hs-arch-copy]');
		if (!copy || !root.contains(copy)) {
			return;
		}
		var code = copy.getAttribute('data-hs-arch-copy') || '';
		var deck = copy.closest('.hs-arch-deck');
		var status = deck ? deck.querySelector('.hs-arch-copied') : null;
		var field = deck ? deck.querySelector('.hs-arch-code') : null;
		function done(text) {
			if (status) {
				status.textContent = text;
				window.setTimeout(function () {
					status.textContent = '';
				}, 2500);
			}
		}
		function fallback() {
			if (field) {
				field.hidden = false;
				field.focus();
				field.select();
				done('Код выделен — нажмите Ctrl+C');
			}
		}
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(code).then(function () {
				done('Код скопирован');
			}, fallback);
		} else {
			fallback();
		}
	});

	// Without the script the code fields stay visible for manual copying; with it the button copies.
	Array.prototype.forEach.call(root.querySelectorAll('.hs-arch-code'), function (field) {
		field.hidden = true;
	});
	root.classList.add('is-enhanced');
})();
