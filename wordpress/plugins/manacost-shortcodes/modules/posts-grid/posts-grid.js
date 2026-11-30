/* [su_posts_grid] AJAX pagination — Manacost Shortcodes. Links keep working without JS (deep links). */
(function () {
	'use strict';

	function load(grid, page, link) {
		var body = new URLSearchParams();
		body.set('action', 'mcs_posts_grid');
		body.set('atts', grid.getAttribute('data-atts') || '{}');
		body.set('sig', grid.getAttribute('data-sig') || '');
		body.set('key', grid.getAttribute('data-page-key') || '');
		body.set('page', String(page));
		body.set('base', window.location.href.split('#')[0]);
		grid.classList.add('sue-posts-grid-loading');
		grid.setAttribute('aria-busy', 'true');
		return fetch(grid.getAttribute('data-ajax-url'), {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		})
			.then(function (r) { return r.json(); })
			.then(function (res) {
				if (!res || !res.success) throw new Error('posts grid');
				grid.innerHTML = res.data.html;
				var top = grid.getBoundingClientRect().top;
				if (top < 0) grid.scrollIntoView({ behavior: 'smooth', block: 'start' });
				var first = grid.querySelector('.sue-posts-grid-title a, .sue-posts-grid-page-current');
				if (first) first.focus({ preventScroll: true });
			})
			.catch(function () { window.location.href = link.href; })
			.then(function () {
				grid.classList.remove('sue-posts-grid-loading');
				grid.removeAttribute('aria-busy');
			});
	}

	document.addEventListener('click', function (e) {
		var link = e.target.closest && e.target.closest('.sue-posts-grid-ajax .sue-posts-grid-pagination a[data-page]');
		if (!link || e.ctrlKey || e.metaKey || e.shiftKey || e.button > 0) return;
		var grid = link.closest('.sue-posts-grid');
		if (!grid || !window.fetch) return;
		e.preventDefault();
		load(grid, parseInt(link.getAttribute('data-page'), 10) || 1, link);
	});
})();
