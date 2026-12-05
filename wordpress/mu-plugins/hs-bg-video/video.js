/*
 * /battleground/video/ — inline player and playlist.
 * Covers, playlist entries and chapters are links to YouTube; this script plays them in place.
 * YouTube (youtube-nocookie.com) is contacted only after a click on a video.
 */
(() => {
	'use strict';

	const root = document.getElementById('hs-bg-video');
	if (!root) {
		return;
	}
	const ID = /^[A-Za-z0-9_-]{11}$/;
	const EMBED = 'https://www.youtube-nocookie.com/embed/';
	const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
	const videos = new Map();
	root.querySelectorAll('.hs-bgv-video[data-video]').forEach(article => {
		if (ID.test(article.dataset.video)) {
			videos.set(article.dataset.video, article);
		}
	});
	const items = [...root.querySelectorAll('.hs-bgv-item[data-video]')];
	let current = [...videos.values()].find(article => !article.hidden) || null;

	const stop = article => {
		const player = article.querySelector('.hs-bgv-player');
		const frame = player && player.querySelector('iframe');
		if (!frame) {
			return;
		}
		frame.remove();
		player.classList.remove('is-playing');
		const poster = player.querySelector('.hs-bgv-poster');
		if (poster) {
			poster.hidden = false;
		}
	};

	const play = (article, at) => {
		const id = article.dataset.video;
		const player = article.querySelector('.hs-bgv-player');
		if (!player || !ID.test(id)) {
			return;
		}
		const src = new URL(EMBED + id);
		src.searchParams.set('autoplay', '1');
		src.searchParams.set('rel', '0');
		src.searchParams.set('playsinline', '1');
		if (at > 0) {
			src.searchParams.set('start', String(at));
		}
		let frame = player.querySelector('iframe');
		if (!frame) {
			const title = article.querySelector('.hs-bgv-video__title');
			frame = document.createElement('iframe');
			frame.className = 'hs-bgv-frame';
			frame.title = title ? title.textContent.trim() : 'Видео';
			frame.allow = 'accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share';
			frame.allowFullscreen = true;
			frame.referrerPolicy = 'strict-origin-when-cross-origin';
			player.appendChild(frame);
			player.classList.add('is-playing');
			const poster = player.querySelector('.hs-bgv-poster');
			if (poster) {
				poster.hidden = true;
			}
		}
		frame.src = src.href;
		frame.focus({ preventScroll: true });
	};

	const reveal = element => {
		const box = element.getBoundingClientRect();
		if (box.top < 0 || box.top > window.innerHeight * 0.6) {
			element.scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', block: 'start' });
		}
	};

	const show = (id, start) => {
		const article = videos.get(id);
		if (!article) {
			return;
		}
		if (current && current !== article) {
			stop(current);
			current.hidden = true;
		}
		article.hidden = false;
		current = article;
		items.forEach(item => {
			if (item.dataset.video === id) {
				item.setAttribute('aria-current', 'true');
			} else {
				item.removeAttribute('aria-current');
			}
		});
		if (window.history && window.history.replaceState) {
			window.history.replaceState(null, '', '#video-' + id);
		}
		if (start) {
			play(article, 0);
		}
		reveal(article);
	};

	root.addEventListener('click', event => {
		if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
			return;
		}
		const target = event.target instanceof Element ? event.target : null;
		if (!target) {
			return;
		}
		const poster = target.closest('.hs-bgv-poster');
		if (poster) {
			event.preventDefault();
			play(poster.closest('.hs-bgv-video'), 0);
			return;
		}
		const chapter = target.closest('.hs-bgv-chapters a[data-at]');
		if (chapter) {
			const at = Number(chapter.dataset.at);
			if (Number.isInteger(at) && at >= 0) {
				event.preventDefault();
				const article = chapter.closest('.hs-bgv-video');
				play(article, at);
				reveal(article.querySelector('.hs-bgv-player'));
			}
			return;
		}
		const item = target.closest('.hs-bgv-item[data-video]');
		if (item && videos.has(item.dataset.video)) {
			event.preventDefault();
			show(item.dataset.video, true);
		}
	});

	// A shared link to one video (#video-ID) opens it without starting playback.
	const fromHash = () => {
		const match = /^#video-([A-Za-z0-9_-]{11})$/.exec(window.location.hash);
		if (match && videos.has(match[1]) && videos.get(match[1]) !== current) {
			show(match[1], false);
		}
	};
	fromHash();
	window.addEventListener('hashchange', fromHash);
})();
