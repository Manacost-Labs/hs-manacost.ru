/* Newspaper writes the live total once after loading the cached article. */
(() => {
	const label = document.querySelector('.td-post-title .td-post-views [class^="td-nr-views-"]');
	if (!label) return;
	const format = () => {
		const value = label.textContent.trim();
		if (/^\d{4,}$/.test(value)) {
			label.textContent = value.replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0');
		}
	};
	format();
	const refresh = new MutationObserver(() => {
		refresh.disconnect();
		format();
	});
	refresh.observe(label, {childList: true});
})();
