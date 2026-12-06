/*
 * «Итог» next to «Визуально» and «Код»: the article as the site shows it, inside the editor.
 * It runs WordPress's own «Просмотр» into a frame here instead of a new tab, so shortcodes, components,
 * the theme and its fonts are exactly the published ones. Like «Просмотр», it saves an autosave of a
 * published article and saves the author's own draft first. «Визуально» or «Код» bring the editor back.
 * The tab is not a `.wp-switch-editor`: WordPress switches modes on any click on that class.
 *
 * Switching is smooth: an article that has not changed since the last «Итог» shows the page already
 * built (no new autosave, no wait); a changed one keeps the previous page, dimmed under a thin progress
 * line, until the new one is ready and opens it at the same place. Back in the editor the page returns
 * to where the author was. The area that appears fades in, unless the system asks for less motion.
 *
 * «Компьютер» and «Телефон» set the frame's width; at 390 px the site's own phone layout applies, so
 * pictures, tables and blocks can be checked as a phone shows them. The choice is remembered here.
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
	panel.className = 'hs-editor-final is-empty';
	panel.hidden = true;
	const bar = document.createElement('div');
	bar.className = 'hs-editor-final__bar';
	const status = document.createElement('p');
	status.className = 'hs-editor-final__status';
	status.setAttribute('role', 'status');
	const refresh = document.createElement('button');
	refresh.type = 'button';
	refresh.className = 'button-link hs-editor-final__refresh';
	refresh.textContent = 'Обновить';
	bar.append(status, refresh);
	const progress = document.createElement('div');
	progress.className = 'hs-editor-final__progress';
	progress.setAttribute('aria-hidden', 'true');
	const frame = document.createElement('iframe');
	frame.className = 'hs-editor-final__frame';
	frame.name = name;
	frame.title = 'Итог: статья в оформлении сайта';

	// Width of the frame: the editor's own, or a common phone.
	const WIDTH_KEY = 'hs-editor-final-width';
	const PHONE = 390;
	const widths = document.createElement('div');
	widths.className = 'hs-editor-final__widths';
	widths.setAttribute('role', 'group');
	widths.setAttribute('aria-label', 'Ширина просмотра');
	const widthButtons = [['', 'desktop', 'Компьютер'], [String(PHONE), 'smartphone', `Телефон · ${PHONE} px`]].map(([value, icon, label]) => {
		const button = document.createElement('button');
		button.type = 'button';
		button.className = 'button button-small hs-editor-final__width';
		button.dataset.width = value;
		const glyph = document.createElement('span');
		glyph.className = `dashicons dashicons-${icon}`;
		glyph.setAttribute('aria-hidden', 'true');
		button.append(glyph, label);
		widths.append(button);
		return button;
	});
	function setWidth(value) {
		const phone = value === String(PHONE);
		panel.classList.toggle('is-phone', phone);
		frame.style.width = phone ? `${PHONE}px` : '';
		widthButtons.forEach(button => button.setAttribute('aria-pressed', String(button.dataset.width === (phone ? String(PHONE) : ''))));
		try {
			window.localStorage.setItem(WIDTH_KEY, phone ? String(PHONE) : '');
		} catch (error) {
			// Private mode: the choice lasts until the page closes.
		}
	}
	widthButtons.forEach(button => button.addEventListener('click', () => setWidth(button.dataset.width)));
	let savedWidth = '';
	try {
		savedWidth = window.localStorage.getItem(WIDTH_KEY) || '';
	} catch (error) {
		savedWidth = '';
	}
	setWidth(savedWidth);
	bar.prepend(widths);

	panel.append(bar, progress, frame);
	container.after(panel);

	const motion = window.matchMedia('(prefers-reduced-motion: no-preference)');
	let active = false;
	let waiting = false;
	let built = null; // the article (title, text, excerpt) the frame shows
	let pending = null; // the article the frame is loading
	let pageY = 0; // where the author was in the editor
	let frameY = null; // where the reader was in the previous result
	let shown = null; // the page the frame showed before the current build

	// A newly shown area fades in once; opacity only, so the editor's pinned toolbars keep their place.
	function enter(node) {
		if (!motion.matches) return;
		node.classList.remove('hs-editor-enter');
		void node.offsetWidth;
		node.classList.add('hs-editor-enter');
	}
	[panel, container].forEach(node => node.addEventListener('animationend', event => {
		if (event.target === node) node.classList.remove('hs-editor-enter');
	}));

	function article() {
		window.tinymce?.triggerSave();
		return ['title', 'content', 'excerpt'].map(id => document.getElementById(id)?.value ?? '').join('\u0000');
	}

	function build(key) {
		if (preview.classList.contains('disabled')) return;
		try {
			frameY = built === null ? null : frame.contentWindow.scrollY;
		} catch (error) {
			frameY = null;
		}
		try {
			shown = frame.contentDocument;
		} catch (error) {
			shown = null;
		}
		waiting = true;
		pending = key;
		panel.classList.add('is-loading');
		status.textContent = built === null ? 'Собираем страницу так, как её увидят читатели…' : 'Обновляем итог…';
		// WordPress's preview handler reads the target at click time and submits the form at once; the flag
		// asks for the page without the admin bar (hs-editor-toolbar.php) and leaves with the same click.
		const form = document.getElementById('post');
		const flag = document.createElement('input');
		flag.type = 'hidden';
		flag.name = 'hs_final_preview';
		flag.value = '1';
		form?.append(flag);
		claim();
		const target = preview.getAttribute('target');
		preview.setAttribute('target', name);
		$(preview).trigger('click');
		if (target === null) preview.removeAttribute('target');
		else preview.setAttribute('target', target);
		flag.remove();
		watch();
	}

	// A preview page names its window `wp-preview-<id>` (wp_post_preview_js()), the target of WordPress's own
	// «Просмотр» button: the frame takes its name back, so «Просмотр» opens its tab again and the next
	// «Итог» still lands here instead of in a new tab.
	function claim() {
		try {
			if (frame.contentWindow && frame.contentWindow.name !== name) frame.contentWindow.name = name;
		} catch (error) {
			// A page from another origin cannot be renamed; the next «Итог» opens a new frame load anyway.
		}
	}

	// The new page is shown once its markup is parsed, not after its last image (the `load` event).
	function watch() {
		if (!waiting) return;
		let doc = null;
		try {
			doc = frame.contentDocument;
		} catch (error) {
			doc = null;
		}
		if (doc && doc !== shown && doc.location.href !== 'about:blank' && doc.readyState !== 'loading') {
			ready(doc);
			return;
		}
		window.setTimeout(watch, 100);
	}

	function show(force) {
		const key = article();
		if (!active) {
			if (built === null && preview.classList.contains('disabled')) return;
			active = true;
			pageY = window.scrollY;
			wrap.classList.add('final-active');
			tab.setAttribute('aria-pressed', 'true');
			panel.hidden = false;
			enter(panel);
			// Deep in a long article the tabs sit under the pinned toolbar: bring the result's top into view.
			const top = wrap.getBoundingClientRect().top - (document.getElementById('wpadminbar')?.offsetHeight || 0) - 8;
			if (top < 0) window.scrollTo(0, window.scrollY + top);
		}
		if (force === true || (key !== built && !(waiting && key === pending))) build(key);
	}

	function hide() {
		if (!active) return false;
		active = false;
		wrap.classList.remove('final-active');
		tab.setAttribute('aria-pressed', 'false');
		panel.hidden = true;
		// The editor measured itself while hidden; let it lay out its toolbar and height again.
		window.dispatchEvent(new Event('resize'));
		const y = pageY;
		window.requestAnimationFrame(() => window.scrollTo(0, y));
		return true;
	}

	tab.addEventListener('click', () => show(false));
	refresh.addEventListener('click', () => show(true));
	// These run before WordPress's own handler (it listens on the document): the mode switch, if any,
	// happens right after, and the editor fades in once it has.
	tabs.querySelectorAll('.wp-switch-editor').forEach(button => button.addEventListener('click', () => {
		const mode = button.classList.contains('switch-html') ? 'html-active' : 'tmce-active';
		const back = hide();
		if (back || !wrap.classList.contains(mode)) window.requestAnimationFrame(() => enter(container));
	}));

	function ready(doc) {
		waiting = false;
		built = pending;
		claim();
		panel.classList.remove('is-loading', 'is-empty');
		status.textContent = 'Так статью увидят читатели · ' + new Date().toLocaleTimeString('ru-RU', { hour: '2-digit', minute: '2-digit' });
		// Scroll the frame only: scrollIntoView would also move the editor page under it.
		const view = frame.contentWindow;
		if (!doc || !view) return;
		if (frameY !== null) {
			view.scrollTo(0, frameY);
			return;
		}
		const title = doc.querySelector('.tdb-title-text, .entry-title, article h1, h1');
		if (title) view.scrollTo(0, Math.max(0, title.getBoundingClientRect().top + view.scrollY - 16));
	}

	// A fallback for the watcher: a page from another origin cannot be read, only shown.
	frame.addEventListener('load', () => {
		if (!waiting) return;
		let doc = null;
		try {
			doc = frame.contentDocument;
		} catch (error) {
			doc = null;
		}
		if (doc && (doc === shown || doc.location.href === 'about:blank')) return;
		ready(doc);
	});
})(window.jQuery);
