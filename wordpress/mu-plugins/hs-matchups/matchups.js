/* One tab stop for the matrix. Column backgrounds are painted through translucent cells. */
(() => {
	function attach(root) {
		const table = root.querySelector('#hs-matchups table');
		if (!table) return;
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
