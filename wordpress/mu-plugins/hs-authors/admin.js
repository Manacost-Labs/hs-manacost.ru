// Photo of the author card on the tag screen: the WordPress media library fills a hidden id.
(() => {
	const cell = document.querySelector('[data-hs-author-photo]');
	if (!cell) return;
	const image = cell.querySelector('img');
	const input = cell.querySelector('input');
	const pick = cell.querySelector('[data-pick]');
	const clear = cell.querySelector('[data-clear]');
	const show = (id, url) => {
		input.value = id;
		if (url) image.src = url;
		else image.removeAttribute('src');
		image.hidden = !url;
		clear.hidden = !url;
	};
	let frame;
	pick.addEventListener('click', () => {
		if (!window.wp?.media) return;
		if (!frame) {
			frame = window.wp.media({ title: 'Фото автора', library: { type: 'image' }, multiple: false, button: { text: 'Выбрать' } });
			frame.on('select', () => {
				const file = frame.state().get('selection').first().toJSON();
				show(file.id, file.sizes?.thumbnail?.url || file.url);
			});
		}
		frame.open();
	});
	clear.addEventListener('click', () => show(0, ''));
})();
