(() => {
	'use strict';
	let timer;
	function start() {
		const root = document.getElementById('hs-streamers');
		if (!root) return;
		clearTimeout(timer);
		const expire = () => root.querySelectorAll('[data-stream-live]').forEach(el => { el.hidden = true; });
		const remaining = Number(root.dataset.expires) * 1000 - Date.now();
		if (remaining > 0) timer = setTimeout(expire, remaining);
		else expire();
	}
	document.addEventListener('hs:swap', start);
	start();
})();
