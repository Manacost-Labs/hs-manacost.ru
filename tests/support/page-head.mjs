// Reads an optional tag of the page head at once. A locator would first wait
// 30 seconds for a tag that the test site does not print at all.
export function headValue(page, selector, attribute = 'content') {
	return page.evaluate(([css, name]) => document.querySelector(css)?.getAttribute(name) ?? '', [selector, attribute]);
}
