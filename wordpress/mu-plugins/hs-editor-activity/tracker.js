(function () {
	'use strict';

	var cfg = window.hsEditorActivityConfig;
	if (!cfg || !cfg.ajaxUrl || !cfg.action || !cfg.nonce) {
		return;
	}

	var idleCutoffMs = (Number(cfg.idleCutoffSec) || 60) * 1000;
	var flushIntervalSec = Number(cfg.flushIntervalSec) || 60;
	var minHideFlushSec = Number(cfg.minHideFlushSec) || 15;

	var lastActivityAt = 0;
	var lastPointerMoveAt = 0;
	var accumulatedSeconds = 0;
	var editorFocused = false;
	var inFlight = false;
	var boundEditors = {};

	function isTabFocused() {
		return document.visibilityState === 'visible' && (document.hasFocus() || editorFocused);
	}

	function recordActivity() {
		if (document.visibilityState === 'visible') {
			lastActivityAt = Date.now();
		}
	}

	function recordPointerMove() {
		var now = Date.now();
		if (now - lastPointerMoveAt >= 1000) {
			lastPointerMoveAt = now;
			recordActivity();
		}
	}

	function isActiveNow() {
		if (!isTabFocused() || lastActivityAt <= 0) {
			return false;
		}
		return Date.now() - lastActivityAt < idleCutoffMs;
	}

	function buildPayload(seconds) {
		var params = new URLSearchParams();
		params.set('action', cfg.action);
		params.set('nonce', cfg.nonce);
		params.set('seconds', String(seconds));
		return params;
	}

	function flush(useBeacon) {
		if (accumulatedSeconds <= 0) {
			return;
		}
		if (!useBeacon && inFlight) {
			return;
		}

		var secondsToSend = Math.min(accumulatedSeconds, 120);
		accumulatedSeconds = Math.max(0, accumulatedSeconds - secondsToSend);

		var payload = buildPayload(secondsToSend);

		if (useBeacon && typeof navigator.sendBeacon === 'function') {
			var blob = new Blob([payload.toString()], {
				type: 'application/x-www-form-urlencoded; charset=UTF-8',
			});
			var queued = navigator.sendBeacon(cfg.ajaxUrl, blob);
			if (!queued) {
				accumulatedSeconds = Math.min(120, accumulatedSeconds + secondsToSend);
			}
			return;
		}

		inFlight = true;
		window
			.fetch(cfg.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				keepalive: Boolean(useBeacon),
				headers: {
					'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
				},
				body: payload.toString(),
			})
			.then(function (response) {
				if (!response.ok) {
					accumulatedSeconds = Math.min(120, accumulatedSeconds + secondsToSend);
				}
			})
			.catch(function () {
				accumulatedSeconds = Math.min(120, accumulatedSeconds + secondsToSend);
			})
			.finally(function () {
				inFlight = false;
			});
	}

	function bindTinyMceEditor(editor) {
		if (!editor || !editor.id || boundEditors[editor.id]) {
			return;
		}
		boundEditors[editor.id] = true;

		editor.on('focus', function () {
			editorFocused = true;
			recordActivity();
		});
		editor.on('blur', function () {
			editorFocused = false;
		});
		editor.on('keydown click input change NodeChange ExecCommand', recordActivity);
		editor.on('mousemove', recordPointerMove);
	}

	function hookTinyMce() {
		if (!window.tinymce) {
			return;
		}
		if (Array.isArray(window.tinymce.editors)) {
			window.tinymce.editors.forEach(bindTinyMceEditor);
		}
		if (typeof window.tinymce.on === 'function') {
			window.tinymce.on('AddEditor', function (event) {
				if (event && event.editor) {
					bindTinyMceEditor(event.editor);
				}
			});
		}
	}

	['keydown', 'pointerdown', 'input', 'change'].forEach(function (evt) {
		document.addEventListener(evt, recordActivity, true);
	});
	document.addEventListener('pointermove', recordPointerMove, { passive: true, capture: true });
	window.addEventListener('wheel', recordPointerMove, { passive: true });
	window.addEventListener('scroll', recordPointerMove, { passive: true });

	window.addEventListener('focus', recordActivity);
	window.addEventListener('blur', function () {
		editorFocused = false;
	});

	document.addEventListener('visibilitychange', function () {
		if (document.visibilityState === 'hidden') {
			editorFocused = false;
			if (accumulatedSeconds >= minHideFlushSec) {
				flush(true);
			}
		} else if (document.hasFocus()) {
			recordActivity();
		}
	});

	window.addEventListener('pagehide', function () {
		editorFocused = false;
		if (accumulatedSeconds >= 5) {
			flush(true);
		}
	});

	hookTinyMce();
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', hookTinyMce);
	}
	window.addEventListener('load', hookTinyMce);

	window.setInterval(function () {
		if (isActiveNow()) {
			accumulatedSeconds += 1;
			if (accumulatedSeconds >= flushIntervalSec) {
				flush(false);
			}
		}
	}, 1000);
})();
