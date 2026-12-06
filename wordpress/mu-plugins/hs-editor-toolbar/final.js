/*
 * «Итог» next to «Визуально» and «Код»: the article as the site shows it, inside the editor.
 * It runs WordPress's own «Просмотр» into a frame here instead of a new tab, so shortcodes, components,
 * the theme and its fonts are exactly the published ones. Like «Просмотр», it saves an autosave of a
 * published article and saves the author's own draft first. «Визуально» or «Код» bring the editor back.
 * The tab is not a `.wp-switch-editor`: WordPress switches modes on any click on that class.
 */
(($) => {
	'use strict';
	const wrap = document.getElementById('wp-content-wrap');
	const tabs = wrap?.querySelector('.wp-editor-tabs');
	const container = document.getElementById('wp-content-editor-container');
	const preview = document.getElementById('post-preview');
	if (!$ || !wrap || !tabs || !container || !preview) return;

	const name = 'hs-editor-final-frame';
	const tab = document.createElement('button');
	tab.type = 'button';
	tab.id = 'content-final';
	tab.className = 'hs-switch-final';
	tab.textContent = 'Итог';
	tab.setAttribute('aria-pressed', 'false');
	tab.title = 'Статья в оформлении сайта';
	tabs.append(tab);

	const panel = document.createElement('div');
	panel.id = 'hs-editor-final';
	panel.className = 'hs-editor-final';
	panel.hidden = true;
	const status = document.createElement('p');
	status.className = 'hs-editor-final__status';
	status.setAttribute('role', 'status');
	const frame = document.createElement('iframe');
	frame.className = 'hs-editor-final__frame';
	frame.name = name;
	frame.title = 'Итог: статья в оформлении сайта';
	panel.append(status, frame);
	container.after(panel);

	let active = false;
	let waiting = false;

	function show() {
		if (preview.classList.contains('disabled')) return;
		active = true;
		waiting = true;
		wrap.classList.add('final-active');
		tab.setAttribute('aria-pressed', 'true');
		panel.hidden = false;
		status.hidden = false;
		status.textContent = 'Собираем страницу так, как её увидят читатели…';
		window.tinymce?.triggerSave();
		// WordPress's preview handler reads the target at click time and submits the form at once; the flag
		// asks for the page without the admin bar (hs-editor-toolbar.php) and leaves with the same click.
		const form = document.getElementById('post');
		const flag = document.createElement('input');
		flag.type = 'hidden';
		flag.name = 'hs_final_preview';
		flag.value = '1';
		form?.append(flag);
		const target = preview.getAttribute('target');
		preview.setAttribute('target', name);
		$(preview).trigger('click');
		if (target === null) preview.removeAttribute('target');
		else preview.setAttribute('target', target);
		flag.remove();
	}

	function hide() {
		if (!active) return;
		active = false;
		waiting = false;
		wrap.classList.remove('final-active');
		tab.setAttribute('aria-pressed', 'false');
		panel.hidden = true;
		// The editor measured itself while hidden; let it lay out its toolbar and height again.
		window.dispatchEvent(new Event('resize'));
	}

	tab.addEventListener('click', show);
	tabs.querySelectorAll('.wp-switch-editor').forEach(button => button.addEventListener('click', hide));

	frame.addEventListener('load', () => {
		if (!active || !waiting) return;
		let doc = null;
		try {
			doc = frame.contentDocument;
		} catch (error) {
			doc = null;
		}
		if (!doc || doc.location.href === 'about:blank') return;
		waiting = false;
		status.hidden = true;
		// Scroll the frame only: scrollIntoView would also move the editor page under it.
		const title = doc.querySelector('.tdb-title-text, .entry-title, article h1, h1');
		const view = frame.contentWindow;
		if (title && view) view.scrollTo(0, Math.max(0, title.getBoundingClientRect().top + view.scrollY - 16));
	});
})(window.jQuery);
