// Tiles of one row must read as one line: portraits, names and numbers start level whatever the length of a name.
//
// Rows are read from the layout: tiles of one parent with the same top. `parts` maps a word for the report to a
// selector inside the tile; a tile without the part is skipped, so an optional line does not fail the row.
export function unevenRows(page, tiles, parts, tolerance = 0.6) {
	return page.evaluate(([tiles, parts, tolerance]) => {
		const rows = new Map();
		for (const tile of document.querySelectorAll(tiles)) {
			if (!tile.offsetParent) continue;
			const row = rows.get(tile.parentElement) ?? rows.set(tile.parentElement, new Map()).get(tile.parentElement);
			const top = Math.round(tile.getBoundingClientRect().top + scrollY);
			row.set(top, [...row.get(top) ?? [], tile]);
		}
		const uneven = [];
		let compared = 0;
		for (const lines of rows.values()) {
			for (const [top, line] of lines) {
				for (const [name, selector] of Object.entries(parts)) {
					const tops = line.map(tile => tile.querySelector(selector)).filter(Boolean).map(node => node.getBoundingClientRect().top);
					if (tops.length < 2) continue;
					compared++;
					if (Math.max(...tops) - Math.min(...tops) > tolerance) uneven.push(`${name} at ${top}: ${tops.map(value => value.toFixed(1)).join(' ')}`);
				}
			}
		}
		return { compared, uneven };
	}, [tiles, parts, tolerance]);
}

// Gives the tiles of a list names of one, two and three lines in turn, so every row mixes them.
export function mixNames(page, names) {
	return page.evaluate(names => {
		const words = ['А', 'Повелитель кошмаров', 'Хранительница древних стихий Азерота'];
		document.querySelectorAll(names).forEach((name, index) => { name.textContent = words[index % words.length]; });
	}, names);
}

// Columns of a grid as laid out.
export const columns = (page, grid) => page.locator(grid).first().evaluate(node => getComputedStyle(node).gridTemplateColumns.split(' ').length);
