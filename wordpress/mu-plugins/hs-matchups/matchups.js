/* One tab stop for the matrix. Column backgrounds are painted through translucent cells. */
(() => {
	// Page links carry the other axes in their query. Keep the bar and focus when only URLs change.
	function updateNav(nav, next) {
		const links = nav.querySelectorAll('a');
		const choices = next.querySelectorAll('a');
		if (links.length !== choices.length || [...links].some((link, i) =>
			link.textContent !== choices[i].textContent || link.hasAttribute('aria-current') !== choices[i].hasAttribute('aria-current'))) {
			nav.replaceWith(next);
			return;
		}
		links.forEach((link, i) => {
			const href = choices[i].getAttribute('href');
			if (link.getAttribute('href') !== href) link.setAttribute('href', href);
			const active = choices[i].getAttribute('aria-current');
			if (active && link.getAttribute('aria-current') !== active) link.setAttribute('aria-current', active);
		});
	}

	// A heading's crest and its numbers can change independently.
	function updateHeading(current, next) {
		const link = current.firstElementChild;
		const incoming = next.firstElementChild;
		const crest = link.firstElementChild;
		if (!crest.isEqualNode(incoming.firstElementChild)) crest.replaceWith(incoming.firstElementChild);
		const href = incoming.getAttribute('href');
		if (link.getAttribute('href') !== href) link.setAttribute('href', href);
		if (link.lastChild.data !== incoming.lastChild.data) link.lastChild.data = incoming.lastChild.data;
		// The column's accessible label precedes the figure and stays in place.
		const stats = link.nextElementSibling.lastChild;
		const text = incoming.nextElementSibling.lastChild.data;
		if (stats.data !== text) stats.data = text;
	}

	// A full window has at most 20 × 10 values. Retain the sticky layers, links and unchanged cells.
	function updateMatrix(table, next) {
		if (table.rows.length !== next.rows.length || table.rows[0].cells.length !== next.rows[0].cells.length) {
			table.replaceWith(next);
			return;
		}
		const values = next.querySelectorAll('th, td');
		const cells = table.querySelectorAll('th, td');
		for (let i = 0; i < cells.length; ++i) {
			const cell = cells[i];
			const value = values[i];
			if (cell.isEqualNode(value)) continue;
			if (cell.tagName === 'TD') {
				if (cell.className !== value.className) {
					if (value.className) cell.className = value.className;
					else cell.removeAttribute('class');
				}
				if (cell.firstChild.data !== value.firstChild.data) cell.firstChild.data = value.firstChild.data;
			} else if (cell.firstElementChild?.matches('a')) {
				updateHeading(cell, value);
			}
		}
	}

	function patch(next) {
		const table = this.querySelector('#hs-matchups table');
		const incoming = next.querySelector('#hs-matchups table');
		if (!table || !incoming) return false;
		for (const selector of ['.mu-filters', '.mu-ranges']) {
			const current = this.querySelector(selector);
			const fresh = next.querySelector(selector);
			if (current.childElementCount !== fresh.childElementCount) {
				current.replaceWith(fresh);
				continue;
			}
			const groups = fresh.querySelectorAll('nav');
			current.querySelectorAll('nav').forEach((nav, i) => updateNav(nav, groups[i]));
		}
		updateMatrix(table, incoming);
		// The outer wrappers carry transient fade styles. Compare the content inside them.
		updateHeading(this.querySelector('.mu-own'), next.querySelector('.mu-own'));
		for (const selector of ['.hs-arch-head > section', '.mu-mobile details', '.mu-mobile > :last-child']) {
			const current = this.querySelector(selector);
			const fresh = next.querySelector(selector);
			if (!current.isEqualNode(fresh)) current.replaceWith(fresh);
		}
		return true;
	}

	const bound = new WeakSet();
	function attach(root) {
		const region = root.querySelector('#hs-matchups')?.closest('.hs-swap');
		if (!region) return;
		region.hsSwapPatch = patch;
		const table = root.querySelector('#hs-matchups table');
		if (!table || bound.has(table)) return;
		bound.add(table);
		const columns = table.querySelectorAll('col');
		const headers = table.tHead.rows[0].cells;
		let current = table.querySelector('td[tabindex]');
		let lit = [];
		let pending = 0;
		function light(cell) {
			cancelAnimationFrame(pending);
			pending = requestAnimationFrame(() => {
				for (const node of lit) node.classList.remove('mu-lit');
				lit = cell ? [cell.parentNode, columns[cell.cellIndex], headers[cell.cellIndex]] : [];
				for (const node of lit) node.classList.add('mu-lit');
			});
		}
		table.addEventListener('pointerover', e => light(e.target.closest('td')));
		table.addEventListener('pointerleave', () => light(table.querySelector('td:focus')));
		table.addEventListener('focusin', e => light(e.target.closest('td')));
		table.addEventListener('focusout', () => light(null));
		function move(cell) {
			if (!cell || cell.tagName !== 'TD') return;
			current.removeAttribute('tabindex');
			current = cell;
			cell.tabIndex = 0;
			cell.focus();
		}
		table.addEventListener('click', e => move(e.target.closest('td')));
		table.addEventListener('keydown', e => {
			if (e.target !== current || e.altKey || e.ctrlKey || e.metaKey) return;
			const step = { ArrowLeft: [0, -1], ArrowRight: [0, 1], ArrowUp: [-1, 0], ArrowDown: [1, 0] }[e.key];
			if (!step) return;
			e.preventDefault();
			move(table.rows[current.parentNode.rowIndex + step[0]]?.cells[current.cellIndex + step[1]]);
		});
	}
	attach(document);
	document.addEventListener('hs:swap', e => {
		if (e.detail.key === 'matchups') attach(e.detail.element);
	});
})();
