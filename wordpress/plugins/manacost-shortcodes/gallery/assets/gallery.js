/**
 * «Шорткоды → Все шорткоды»: search and filters, lazy live previews, copy and replay.
 *
 * Previews are iframes that load only when their card comes near the screen, at most
 * `concurrency` at a time. Each preview reports its height and state with postMessage.
 */
(function () {
	'use strict';

	var settings = window.mcsGallery || {};
	var text = settings.text || {};
	var root = document.getElementById('mcs-gallery');
	if (!root) {
		return;
	}

	var cards = Array.prototype.slice.call(root.querySelectorAll('.mcs-card'));
	var activeCount = cards.filter(function (card) {
		return card.dataset.deprecated !== '1';
	}).length;
	var groups = Array.prototype.slice.call(root.querySelectorAll('.mcs-group'));
	var search = document.getElementById('mcs-search');
	var groupSelect = document.getElementById('mcs-group');
	var showSelect = document.getElementById('mcs-show');
	var count = document.getElementById('mcs-count');
	var empty = document.getElementById('mcs-empty');
	var status = document.getElementById('mcs-status');
	var concurrency = Math.max(1, parseInt(settings.concurrency, 10) || 3);
	var MAX_HEIGHT = 720;
	var MIN_HEIGHT = 96;
	var READY_TIMEOUT = 30000;
	var LOAD_GRACE = 4000;

	function format(template) {
		var args = Array.prototype.slice.call(arguments, 1);
		var index = 0;
		return String(template).replace(/%(\d+\$)?s/g, function (match, position) {
			var value = position ? args[parseInt(position, 10) - 1] : args[index++];
			return value === undefined ? '' : String(value);
		});
	}

	function announce(message) {
		status.textContent = '';
		window.setTimeout(function () {
			status.textContent = message;
		}, 30);
	}

	/* ---------- Filters (state kept in the URL) ---------- */

	function readUrl() {
		var params = new URLSearchParams(window.location.search);
		search.value = params.get('s') || '';
		var group = params.get('group') || '';
		groupSelect.value = groupSelect.querySelector('option[value="' + CSS.escape(group) + '"]') ? group : '';
		var show = params.get('show') || '';
		showSelect.value = showSelect.querySelector('option[value="' + CSS.escape(show) + '"]') ? show : '';
	}

	function writeUrl() {
		var url = new URL(window.location.href);
		[['s', search.value.trim()], ['group', groupSelect.value], ['show', showSelect.value]].forEach(function (pair) {
			if (pair[1]) {
				url.searchParams.set(pair[0], pair[1]);
			} else {
				url.searchParams.delete(pair[0]);
			}
		});
		window.history.replaceState(null, '', url.toString());
	}

	function matchesShow(card, show, hasQuery) {
		var isDeprecated = card.dataset.deprecated === '1';
		if (show === 'deprecated') {
			return isDeprecated;
		}
		if (show === 'all') {
			return true;
		}
		if (!show) {
			return hasQuery || !isDeprecated;
		}
		if (isDeprecated) {
			return false;
		}
		if (show === 'animated') {
			return card.dataset.animated === '1';
		}
		return card.dataset.mode === show;
	}

	function applyFilters(updateUrl) {
		var words = search.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
		var hasQuery = words.length > 0;
		var group = groupSelect.value;
		var show = showSelect.value;
		var visible = 0;

		cards.forEach(function (card) {
			var haystack = card.dataset.search || '';
			var inGroup = !group || card.closest('.mcs-group').dataset.group === group;
			var hit = inGroup && matchesShow(card, show, hasQuery) && words.every(function (word) {
				return haystack.indexOf(word) !== -1;
			});
			card.hidden = !hit;
			if (hit) {
				visible++;
			}
		});
		groups.forEach(function (section) {
			section.hidden = !section.querySelector('.mcs-card:not([hidden])');
		});
		var total = show === 'all' || show === 'deprecated' || (!show && hasQuery) ? cards.length : activeCount;
		count.textContent = format(text.count || 'Показано: %1$s из %2$s', visible, total);
		empty.hidden = visible !== 0;
		if (updateUrl) {
			writeUrl();
		}
	}

	var debounce = 0;
	search.addEventListener('input', function () {
		window.clearTimeout(debounce);
		debounce = window.setTimeout(function () {
			applyFilters(true);
		}, 150);
	});
	groupSelect.addEventListener('change', function () {
		applyFilters(true);
	});
	showSelect.addEventListener('change', function () {
		applyFilters(true);
	});
	document.getElementById('mcs-reset').addEventListener('click', function () {
		search.value = '';
		groupSelect.value = '';
		showSelect.value = '';
		applyFilters(true);
		search.focus();
	});
	document.getElementById('mcs-toolbar').addEventListener('submit', function (event) {
		event.preventDefault();
	});

	/* ---------- Copy ---------- */

	function copyText(value) {
		if (navigator.clipboard && window.isSecureContext) {
			return navigator.clipboard.writeText(value);
		}
		return new Promise(function (resolve, reject) {
			var area = document.createElement('textarea');
			area.value = value;
			area.setAttribute('readonly', '');
			area.style.position = 'fixed';
			area.style.opacity = '0';
			document.body.appendChild(area);
			area.select();
			var done = false;
			try {
				done = document.execCommand('copy');
			} catch (error) {
				done = false;
			}
			document.body.removeChild(area);
			if (done) {
				resolve();
			} else {
				reject(new Error('copy'));
			}
		});
	}

	root.addEventListener('click', function (event) {
		var button = event.target.closest('.mcs-copy');
		if (!button) {
			return;
		}
		var code = document.getElementById(button.dataset.copy);
		var card = button.closest('.mcs-card');
		copyText(code.textContent).then(function () {
			button.textContent = text.copied || 'Скопировано';
			button.classList.add('is-done');
			announce(format(text.copiedOf || 'Пример %s скопирован.', '[' + card.dataset.tag + ']'));
			window.setTimeout(function () {
				button.textContent = text.copy || 'Копировать';
				button.classList.remove('is-done');
			}, 2000);
		}, function () {
			announce(text.copyFail || '');
			var range = document.createRange();
			range.selectNodeContents(code);
			var selection = window.getSelection();
			selection.removeAllRanges();
			selection.addRange(range);
		});
	});

	/* ---------- Previews ---------- */

	var frames = new Map();
	var queue = [];
	var active = 0;
	var observer = null;

	function setStatus(frame, state, message) {
		var box = frame.querySelector('.mcs-frame__status');
		frame.dataset.state = state;
		if (!box) {
			box = document.createElement('p');
			box.className = 'mcs-frame__status';
			frame.appendChild(box);
		}
		box.textContent = message || '';
		box.hidden = !message;
	}

	function release(record) {
		if (record.busy) {
			record.busy = false;
			active--;
			window.clearTimeout(record.timer);
			window.clearTimeout(record.grace);
			pump();
		}
	}

	function showError(record, title, details) {
		var frame = record.frame;
		release(record);
		if (record.iframe) {
			record.iframe.remove();
			record.iframe = null;
		}
		setStatus(frame, 'error', '');
		var box = frame.querySelector('.mcs-frame__status');
		box.hidden = false;
		box.textContent = '';
		var strong = document.createElement('strong');
		strong.textContent = title;
		box.appendChild(strong);
		if (details) {
			box.appendChild(document.createTextNode(' ' + details));
		}
		var retry = document.createElement('button');
		retry.type = 'button';
		retry.className = 'button button-small mcs-retry';
		retry.textContent = text.retry || 'Повторить';
		box.appendChild(document.createTextNode(' '));
		box.appendChild(retry);
	}

	function load(record) {
		var frame = record.frame;
		var iframe = document.createElement('iframe');
		record.busy = true;
		record.ready = false;
		active++;
		setStatus(frame, 'loading', text.loading || 'Загрузка предпросмотра…');
		iframe.className = 'mcs-frame__iframe';
		iframe.title = 'Предпросмотр [' + record.card.dataset.tag + ']';
		// The sandbox only takes away forms, pop-ups and top navigation. It does not isolate
		// scripts: with allow-scripts and allow-same-origin on the site's own origin, a preview's
		// scripts run with the editor's session and could reach this page or remove the sandbox.
		// That is accepted because previews run only reviewed shortcodes (MCS_Gallery_Catalog).
		iframe.setAttribute('sandbox', 'allow-scripts allow-same-origin');
		iframe.setAttribute('referrerpolicy', 'same-origin');
		// A replay keeps the previous height, so the page does not jump while it reloads.
		iframe.style.height = (record.height || 0) + 'px';
		iframe.addEventListener('load', function () {
			// A page without the ready message (PHP fatal error page) becomes an error.
			window.clearTimeout(record.grace);
			record.grace = window.setTimeout(function () {
				if (!record.ready && record.iframe === iframe) {
					showError(record, text.timeout || 'Предпросмотр не ответил.', '');
				}
			}, LOAD_GRACE);
		});
		record.timer = window.setTimeout(function () {
			if (!record.ready && record.iframe === iframe) {
				showError(record, text.timeout || 'Предпросмотр не ответил.', '');
			}
		}, READY_TIMEOUT);
		var old = frame.querySelector('iframe');
		if (old) {
			old.remove();
		}
		record.iframe = iframe;
		frames.set(iframe, record);
		iframe.src = frame.dataset.src;
		frame.appendChild(iframe);
	}

	function pump() {
		while (active < concurrency && queue.length) {
			var record = queue.shift();
			record.queued = false;
			if (!record.card.hidden) {
				load(record);
			} else if (observer) {
				// Filtered out while waiting: load when it is shown and scrolled to again.
				observer.observe(record.frame);
			}
		}
	}

	function enqueue(record) {
		if (record.queued || record.busy || record.iframe) {
			return;
		}
		record.queued = true;
		queue.push(record);
		pump();
	}

	var records = new Map();
	cards.forEach(function (card) {
		var frame = card.querySelector('.mcs-frame');
		if (frame) {
			records.set(frame, { card: card, frame: frame, iframe: null, queued: false, busy: false, ready: false, height: 0 });
		}
	});

	if ('IntersectionObserver' in window) {
		observer = new IntersectionObserver(function (entries) {
			entries.forEach(function (entry) {
				if (entry.isIntersecting) {
					var record = records.get(entry.target);
					observer.unobserve(entry.target);
					enqueue(record);
				}
			});
		}, { rootMargin: '400px 0px' });
		records.forEach(function (record) {
			observer.observe(record.frame);
		});
	} else {
		records.forEach(enqueue);
	}

	function recordFor(source) {
		var found = null;
		frames.forEach(function (record, iframe) {
			if (source && iframe.contentWindow === source) {
				found = record;
			}
		});
		return found;
	}

	window.addEventListener('message', function (event) {
		var data = event.data;
		if (!data || typeof data !== 'object' || typeof data.type !== 'string' || data.type.indexOf('mcs-preview') !== 0) {
			return;
		}
		var record = recordFor(event.source);
		if (!record || !record.iframe || new URL(record.frame.dataset.src, window.location.href).origin !== event.origin) {
			return;
		}
		if (data.type === 'mcs-preview-blocked') {
			announce(text.blocked || '');
			return;
		}
		if (data.state === 'error') {
			record.ready = true;
			showError(record, String(data.title || ''), String(data.text || ''));
			return;
		}
		if (data.state === 'ready' || data.state === 'resize') {
			var height = Math.max(MIN_HEIGHT, Math.min(MAX_HEIGHT, Math.ceil(Number(data.height) || 0)));
			record.iframe.style.height = height + 'px';
			record.height = height;
			record.iframe.scrolling = Number(data.height) > MAX_HEIGHT ? 'yes' : 'no';
			if (data.state === 'ready') {
				record.ready = true;
				release(record);
				setStatus(record.frame, data.empty ? 'empty' : 'ready', data.empty ? (text.empty || '') : '');
			}
			if (data.animated || (record.ready && record.card.dataset.animated === '1')) {
				record.card.querySelector('.mcs-replay').hidden = false;
			}
		}
	});

	root.addEventListener('click', function (event) {
		var replay = event.target.closest('.mcs-replay, .mcs-retry');
		if (!replay) {
			return;
		}
		var card = replay.closest('.mcs-card');
		var record = records.get(card.querySelector('.mcs-frame'));
		if (!record || record.busy) {
			return;
		}
		if (record.iframe) {
			frames.delete(record.iframe);
		}
		record.queued = false;
		record.iframe = null;
		enqueue(record);
	});

	readUrl();
	applyFilters(false);
})();
