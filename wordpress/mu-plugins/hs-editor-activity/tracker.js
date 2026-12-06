(function () {
	'use strict';

	var cfg = window.hsEditorActivityConfig;
	if (!cfg || !cfg.ajaxUrl || !cfg.action || !cfg.nonce) {
		return;
	}

	var idleCutoffMs = (Number(cfg.idleCutoffSec) || 60) * 1000;
	var flushIntervalSec = Number(cfg.flushIntervalSec) || 60;
	var minHideFlushSec = Number(cfg.minHideFlushSec) || 5;

	var lastActivityAt = 0;
	var lastPointerMoveAt = 0;
	var accumulatedSeconds = 0;
	var editorFocused = false;
	var inFlight = false;
	var nonceExpired = false;
	var tinymceHooked = false;
	var heartbeatHooked = false;
	var boundEditors = {};
	var boundEditorWindows = {};

	function hasIframeDocFocus(iframeEl) {
		if (!iframeEl) {
			return false;
		}
		try {
			var doc = iframeEl.contentDocument;
			if (doc && typeof doc.hasFocus === 'function') {
				return doc.hasFocus();
			}
		} catch (err) {
			// Ignore cross-origin frame access errors.
		}
		return document.hasFocus();
	}

	function isTinyMceIframeFocused() {
		var active = document.activeElement;
		if (active && active.tagName === 'IFRAME') {
			var isMceFrame =
				(typeof active.id === 'string' && /_ifr$/.test(active.id)) ||
				(typeof active.closest === 'function' && Boolean(active.closest('.mce-edit-area')));
			if (isMceFrame && hasIframeDocFocus(active)) {
				return true;
			}
		}
		if (window.tinymce && Array.isArray(window.tinymce.editors)) {
			for (var i = 0; i < window.tinymce.editors.length; i += 1) {
				var ed = window.tinymce.editors[i];
				if (!ed) {
					continue;
				}
				try {
					var edDoc = typeof ed.getDoc === 'function' ? ed.getDoc() : null;
					if (edDoc && typeof edDoc.hasFocus === 'function') {
						if (edDoc.hasFocus()) {
							return true;
						}
						continue;
					}
				} catch (err) {
					// Ignore detached editor errors.
				}
				if (document.hasFocus() && typeof ed.hasFocus === 'function' && ed.hasFocus()) {
					return true;
				}
			}
		}
		return false;
	}

	function isTabFocused() {
		return (
			document.visibilityState === 'visible' &&
			(document.hasFocus() || isTinyMceIframeFocused())
		);
	}

	function recordActivity() {
		if (document.visibilityState === 'visible' && isTabFocused()) {
			lastActivityAt = Date.now();
		}
	}

	function recordEditorActivity() {
		if (document.visibilityState === 'visible') {
			editorFocused = true;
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

	function recordEditorPointerMove() {
		if (isTinyMceIframeFocused()) {
			editorFocused = true;
		}
		recordPointerMove();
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

	function refreshNonce(nextNonce) {
		if (typeof nextNonce === 'string' && nextNonce.length > 0) {
			cfg.nonce = nextNonce;
			nonceExpired = false;
		}
	}

	function flush(useBeacon) {
		if (accumulatedSeconds <= 0 || nonceExpired) {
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
				if (response.status === 403) {
					nonceExpired = true;
					accumulatedSeconds = Math.min(120, accumulatedSeconds + secondsToSend);
					return null;
				}
				if (!response.ok) {
					accumulatedSeconds = Math.min(120, accumulatedSeconds + secondsToSend);
					return null;
				}
				return typeof response.json === 'function' ? response.json().catch(function () { return null; }) : null;
			})
			.then(function (body) {
				if (body && body.success && body.data && body.data.nonce) {
					refreshNonce(body.data.nonce);
				}
			})
			.catch(function () {
				accumulatedSeconds = Math.min(120, accumulatedSeconds + secondsToSend);
			})
			.finally(function () {
				inFlight = false;
			});
	}

	function bindEditorWindow(editor) {
		if (!editor || !editor.id || boundEditorWindows[editor.id] || typeof editor.getWin !== 'function') {
			return;
		}
		try {
			var edWin = editor.getWin();
			if (!edWin || typeof edWin.addEventListener !== 'function') {
				return;
			}
			boundEditorWindows[editor.id] = true;
			edWin.addEventListener('wheel', recordEditorPointerMove, { passive: true });
			edWin.addEventListener('scroll', recordEditorPointerMove, { passive: true });
		} catch (err) {
			// Ignore cross-origin or detached iframe errors cleanly.
		}
	}

	function bindTinyMceEditor(editor) {
		if (!editor || !editor.id || boundEditors[editor.id]) {
			return;
		}
		boundEditors[editor.id] = true;

		editor.on('focus', recordEditorActivity);
		editor.on('blur', function () {
			editorFocused = isTinyMceIframeFocused();
		});
		editor.on('keydown click input change ExecCommand', recordEditorActivity);
		editor.on('NodeChange', function () {
			if (editorFocused && isTinyMceIframeFocused()) {
				recordActivity();
			}
		});
		editor.on('mousemove', recordEditorPointerMove);
		editor.on('init', function () {
			bindEditorWindow(editor);
		});
		bindEditorWindow(editor);
	}

	function hookTinyMce() {
		if (!window.tinymce) {
			return;
		}
		if (Array.isArray(window.tinymce.editors)) {
			window.tinymce.editors.forEach(bindTinyMceEditor);
		}
		if (!tinymceHooked && typeof window.tinymce.on === 'function') {
			tinymceHooked = true;
			window.tinymce.on('AddEditor', function (event) {
				if (event && event.editor) {
					bindTinyMceEditor(event.editor);
				}
			});
		}
	}

	function hookHeartbeatNonceRefresh() {
		if (!heartbeatHooked && window.jQuery && typeof window.jQuery === 'function') {
			heartbeatHooked = true;
			window.jQuery(document).on('heartbeat-tick.hsEditorActivity', function (_event, data) {
				if (data && data.hs_editor_activity_nonce) {
					refreshNonce(data.hs_editor_activity_nonce);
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
		editorFocused = isTinyMceIframeFocused();
	});

	document.addEventListener('visibilitychange', function () {
		if (document.visibilityState === 'hidden') {
			editorFocused = false;
			if (accumulatedSeconds >= minHideFlushSec) {
				flush(true);
			}
		} else if (isTabFocused()) {
			recordActivity();
		}
	});

	window.addEventListener('pagehide', function () {
		editorFocused = false;
		if (accumulatedSeconds >= minHideFlushSec) {
			flush(true);
		}
	});

	hookTinyMce();
	hookHeartbeatNonceRefresh();
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function () {
			hookTinyMce();
			hookHeartbeatNonceRefresh();
		});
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
