/**
 * /arena/class-tier-list/: order of the class list. The rows and the charts under them work without
 * this script; it moves the server-rendered rows and never requests or builds content.
 */
(function () {
	'use strict';

	var root = document.getElementById('hs-arena-class-tiers');
	var list = root && root.querySelector('.hs-act-list');
	if (!list) {
		return;
	}

	var tiers = Array.prototype.slice.call(list.children);
	var buttons = Array.prototype.slice.call(root.querySelectorAll('button[data-sort]'));
	// In the order of the page: by win rate, inside their tiers.
	var rows = Array.prototype.map.call(list.querySelectorAll('.hs-act-class'), function (node) {
		return { node: node, home: node.parentNode, tier: node.closest('.hs-act-tier') };
	});

	function value(row, order) {
		return parseFloat(row.node.getAttribute('data-' + order));
	}

	/** Highest first; a class without the figure goes last. */
	function sorted(order) {
		return rows.slice().sort(function (a, b) {
			var one = value(a, order);
			var two = value(b, order);
			if (isNaN(one) || isNaN(two)) {
				return (isNaN(one) ? 1 : 0) - (isNaN(two) ? 1 : 0);
			}
			return two - one;
		});
	}

	/** A tier of one class: the emblem of its tier beside the row. */
	function alone(row) {
		var item = row.tier.cloneNode(false);
		var place = row.home.cloneNode(false);
		item.appendChild(row.tier.querySelector('.hs-act-tier__label').cloneNode(true));
		place.appendChild(row.node);
		item.appendChild(place);
		return item;
	}

	function show(order) {
		var items = tiers;
		if (order === 'winrate') {
			rows.forEach(function (row) {
				row.home.appendChild(row.node);
			});
		} else {
			items = sorted(order).map(alone);
		}
		list.replaceChildren.apply(list, items);
		list.classList.toggle('is-flat', order !== 'winrate');
		list.setAttribute('data-order', order);
		buttons.forEach(function (button) {
			button.setAttribute('aria-pressed', button.getAttribute('data-sort') === order ? 'true' : 'false');
		});
	}

	buttons.forEach(function (button) {
		button.disabled = false;
		button.addEventListener('click', function () {
			show(button.getAttribute('data-sort'));
		});
	});
}());
