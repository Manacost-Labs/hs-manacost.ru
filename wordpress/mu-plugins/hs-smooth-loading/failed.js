/*
 * A failed answer is said where the reader looks, and nothing stays half transparent.
 * hsLoadFailed(element, href) writes one line under the element that did not change; href is the address that
 * shows the same choice as an ordinary page. hsLoadFailed.clear(element) removes the line.
 */
(function (d, w) {
	function clear(element) {
		var line = element && element.nextElementSibling;
		if (line && line.classList.contains('hs-load-failed')) {
			line.remove();
		}
	}
	w.hsLoadFailed = function (element, href) {
		var line = d.createElement('p');
		var link = d.createElement('a');
		clear(element);
		line.className = 'hs-load-failed';
		line.setAttribute('role', 'alert');
		line.textContent = href ? 'Не удалось загрузить. ' : 'Не удалось загрузить. Попробуйте ещё раз.';
		if (href) {
			link.href = href;
			link.textContent = 'Повторить';
			line.append(link);
		}
		element.after(line);
	};
	w.hsLoadFailed.clear = clear;

	/* Article blocks of the theme: on an error it leaves the old articles at 0.1 opacity and ignores further clicks. */
	function theme() {
		var $ = w.jQuery;
		var blocks = w.tdBlocks;
		var request = blocks && blocks.tdAjaxDoBlockRequest;
		var steps = {};
		if (!$ || !request) {
			return;
		}
		blocks.tdAjaxDoBlockRequest = function (block, step) {
			steps[block.id] = step;
			clear(d.getElementById(block.id));
			return request.apply(this, arguments);
		};
		$(d).on('ajaxError', function (event, answer, options) {
			var sent = new URLSearchParams('string' === typeof options.data ? options.data : '');
			var id = 'td_ajax_block' === sent.get('action') ? sent.get('td_block_id') : '';
			var list = id && d.getElementById(id);
			var block = list && blocks.tdGetBlockObjById(id);
			if (!block) {
				return;
			}
			block.is_ajax_running = false;
			/* The page was counted before asking for it. */
			block.td_current_page += { next: -1, load_more: -1, infinite_load: -1, back: 1, prev: 1 }[steps[id]] || 0;
			/* Only the «load more» step has something to undo: it hides its button. */
			blocks.tdBlockAjaxLoadingEnd({}, block, 'load_more' === steps[id] ? steps[id] : '');
			/* On the last page that button is switched off at the click. */
			$('.' + id + ' .td_ajax_load_more_js').removeClass('ajax-page-disabled');
			if ('infinite_load' === steps[id] && w.tdInfiniteLoader) {
				/* The next scroll asks again, but not at once: a silent server must not get a request per scroll. */
				setTimeout(w.tdInfiniteLoader.enable_is_visible_callback, 5000, id);
			}
			w.hsLoadFailed(list);
		});
	}
	if ('loading' === d.readyState) {
		d.addEventListener('DOMContentLoaded', theme);
	} else {
		theme();
	}
})(document, window);
