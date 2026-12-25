// Reads an optional tag of the page head at once. A locator would first wait
// 30 seconds for a tag that the test site does not print at all. A tag printed
// twice is an error: robots or canonical would contradict each other.
export function headValue(page, selector, attribute = 'content') {
	return page.evaluate(([css, name]) => {
		const tags = document.querySelectorAll(css);
		if (tags.length > 1) throw new Error(`${css} is printed ${tags.length} times`);
		return tags[0]?.getAttribute(name) ?? '';
	}, [selector, attribute]);
}
