/**
 * /arena/class-tier-list/: metric and class switches of the trend chart, its day readout
 * (pointer and keyboard) and table sorting. The page is complete without this script; it never
 * requests anything and builds every node with textContent.
 */
(function () {
	'use strict';

	var root = document.getElementById('hs-arena-class-tiers');
	if (!root) {
		return;
	}

	function each(nodes, callback) {
		Array.prototype.forEach.call(nodes, callback);
	}

	function make(tag, className, text) {
		var node = document.createElement(tag);
		if (className) {
			node.className = className;
		}
		if (text !== undefined) {
			node.textContent = text;
		}
		return node;
	}

	function percent(value) {
		return value.toFixed(1).replace('.', ',') + '%';
	}

	/* ---------- Trend chart ---------- */

	function trend(box) {
		var data;
		try {
			data = JSON.parse(box.getAttribute('data-history') || '{}');
		} catch (error) {
			return;
		}
		if (!data || !Array.isArray(data.days) || !Array.isArray(data.x) || !data.metrics || !data.names) {
			return;
		}
		var frame = box.querySelector('.hs-act-trend__box');
		var activeName = box.querySelector('[data-active-name]');
		var state = { metric: 'winrate', active: box.getAttribute('data-active') || '', day: -1 };
		var cross = make('span', 'hs-act-cross');
		var tip = make('div', 'hs-act-tip');
		cross.hidden = true;
		tip.hidden = true;
		tip.setAttribute('aria-live', 'polite');
		frame.appendChild(cross);
		frame.appendChild(tip);
		frame.tabIndex = 0;
		frame.setAttribute('role', 'group');
		frame.setAttribute('aria-label', 'График по дням. Стрелки влево и вправо выбирают день.');

		function plot() {
			return frame.querySelector('.hs-act-plot--trend:not([hidden])');
		}

		function setMetric(metric) {
			if (!data.metrics[metric]) {
				return;
			}
			state.metric = metric;
			each(box.querySelectorAll('.hs-act-plot--trend'), function (panel) {
				panel.hidden = panel.getAttribute('data-metric') !== metric;
			});
			each(box.querySelectorAll('.hs-act-switch button'), function (button) {
				button.setAttribute('aria-pressed', button.getAttribute('data-metric') === metric ? 'true' : 'false');
			});
			render();
		}

		function setActive(key) {
			if (!data.names[key]) {
				return;
			}
			state.active = key;
			box.setAttribute('data-active', key);
			each(box.querySelectorAll('.hs-act-line, .hs-act-end'), function (node) {
				node.classList.toggle('is-active', node.getAttribute('data-class') === key);
			});
			// The highlighted line is drawn last, above the grey ones.
			each(box.querySelectorAll('.hs-act-line.is-active'), function (line) {
				line.parentNode.appendChild(line);
			});
			each(box.querySelectorAll('.hs-act-pick'), function (button) {
				button.setAttribute('aria-pressed', button.getAttribute('data-class') === key ? 'true' : 'false');
			});
			if (activeName) {
				activeName.textContent = data.names[key];
			}
			render();
		}

		function nearest(fraction) {
			var best = 0;
			data.x.forEach(function (x, index) {
				if (Math.abs(x - fraction) < Math.abs(data.x[best] - fraction)) {
					best = index;
				}
			});
			return best;
		}

		function render() {
			var panel = plot();
			if (state.day < 0 || !panel) {
				cross.hidden = true;
				tip.hidden = true;
				return;
			}
			var values = data.metrics[state.metric];
			var rows = Object.keys(values).filter(function (key) {
				return typeof values[key][state.day] === 'number';
			}).sort(function (a, b) {
				return values[b][state.day] - values[a][state.day];
			});
			while (tip.firstChild) {
				tip.removeChild(tip.firstChild);
			}
			tip.appendChild(make('p', '', data.days[state.day]));
			var list = make('ol');
			rows.forEach(function (key) {
				var item = make('li', key === state.active ? 'is-active' : '');
				item.appendChild(make('i'));
				item.appendChild(make('b', '', percent(values[key][state.day])));
				item.appendChild(make('span', '', data.names[key] || key));
				list.appendChild(item);
			});
			tip.appendChild(list);
			var frameBox = frame.getBoundingClientRect();
			var plotBox = panel.getBoundingClientRect();
			var left = plotBox.left - frameBox.left + plotBox.width * data.x[state.day] / 100;
			cross.style.left = left + 'px';
			cross.style.top = (plotBox.top - frameBox.top) + 'px';
			cross.style.height = plotBox.height + 'px';
			cross.hidden = false;
			tip.hidden = false;
			var width = tip.offsetWidth;
			var place = left + 12;
			if (place + width > frameBox.width) {
				place = Math.max(0, left - 12 - width);
			}
			tip.style.left = place + 'px';
		}

		box.addEventListener('click', function (event) {
			var metric = event.target.closest('.hs-act-switch button');
			var pick = event.target.closest('.hs-act-pick');
			if (metric) {
				setMetric(metric.getAttribute('data-metric'));
			} else if (pick) {
				setActive(pick.getAttribute('data-class'));
			}
		});

		function pick(event) {
			var panel = plot();
			if (!panel) {
				return;
			}
			var plotBox = panel.getBoundingClientRect();
			if (plotBox.width <= 0) {
				return;
			}
			var fraction = Math.min(100, Math.max(0, (event.clientX - plotBox.left) / plotBox.width * 100));
			state.day = nearest(fraction);
			render();
		}

		function hide() {
			state.day = -1;
			render();
		}

		// Day shown before the current press, and whether a pen is hovering (not touching) the chart.
		var before = -1;
		var penHover = false;

		frame.addEventListener('pointermove', function (event) {
			if (event.pointerType === 'pen' && event.buttons === 0) {
				penHover = true;
			}
			pick(event);
		});

		// A tap sends no pointermove: pointerdown picks the day under the finger.
		frame.addEventListener('pointerdown', function (event) {
			before = state.day;
			pick(event);
		});

		// A finger, or a pen that cannot hover, "leaves" right after the tap, before the chart gets focus:
		// only a mouse or a hovering pen hides the readout by leaving; a tapped day stays until a tap
		// elsewhere or Escape.
		frame.addEventListener('pointerleave', function (event) {
			var hovered = event.pointerType === 'mouse' || (event.pointerType === 'pen' && penHover);
			penHover = false;
			if (hovered && document.activeElement !== frame) {
				hide();
			}
		});

		// A swipe that starts on the chart scrolls the page and the browser cancels the pointer: the readout
		// goes back to what it showed before the swipe (nothing, or the day tapped earlier).
		frame.addEventListener('pointercancel', function () {
			state.day = before;
			render();
		});

		// A tap elsewhere hides it even where a tap does not focus the chart (iOS).
		document.addEventListener('pointerdown', function (event) {
			if (state.day >= 0 && !frame.contains(event.target)) {
				hide();
			}
		}, true);

		frame.addEventListener('focus', function () {
			if (state.day < 0) {
				state.day = data.days.length - 1;
			}
			render();
		});

		frame.addEventListener('blur', hide);

		frame.addEventListener('keydown', function (event) {
			var last = data.days.length - 1;
			var moves = { ArrowLeft: -1, ArrowRight: 1, Home: -last, End: last };
			if (event.key === 'Escape') {
				hide();
				return;
			}
			if (!(event.key in moves)) {
				return;
			}
			event.preventDefault();
			state.day = Math.min(last, Math.max(0, (state.day < 0 ? last : state.day) + moves[event.key]));
			render();
		});

		window.addEventListener('resize', render);
	}

	each(root.querySelectorAll('.hs-act-trend[data-history]'), trend);

	/* ---------- Table sorting ---------- */

	function sortable(table) {
		var body = table.tBodies[0];
		if (!body) {
			return;
		}
		table.addEventListener('click', function (event) {
			var button = event.target.closest('th[data-sort] button');
			if (!button) {
				return;
			}
			var head = button.parentNode;
			var key = head.getAttribute('data-sort');
			var order = head.getAttribute('aria-sort') === 'descending' ? 'ascending' : 'descending';
			var sign = order === 'descending' ? -1 : 1;
			var rows = Array.prototype.slice.call(body.rows);
			rows.sort(function (a, b) {
				var cellA = a.querySelector('[data-' + key + ']');
				var cellB = b.querySelector('[data-' + key + ']');
				var valueA = parseFloat(cellA ? cellA.getAttribute('data-' + key) : '');
				var valueB = parseFloat(cellB ? cellB.getAttribute('data-' + key) : '');
				if (isNaN(valueA) || isNaN(valueB)) {
					return isNaN(valueA) ? (isNaN(valueB) ? 0 : 1) : -1;
				}
				return sign * (valueA - valueB);
			});
			rows.forEach(function (row) {
				body.appendChild(row);
			});
			each(table.querySelectorAll('th[data-sort]'), function (cell) {
				if (cell === head) {
					cell.setAttribute('aria-sort', order);
				} else {
					cell.removeAttribute('aria-sort');
				}
			});
		});
	}

	each(root.querySelectorAll('table[data-sortable]'), sortable);
}());
