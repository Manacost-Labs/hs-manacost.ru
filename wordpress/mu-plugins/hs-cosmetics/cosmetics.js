(() => {
	'use strict';
	const reduced = matchMedia('(prefers-reduced-motion: reduce)');
	let audio, active;
	function stop() {
		audio?.pause();
		active?.setAttribute('aria-pressed', 'false');
		active = null;
	}
	function failed() {
		stop();
		const status = document.querySelector('[data-hsc-status]');
		if (status) status.textContent = 'Не удалось воспроизвести реплику.';
	}
	document.addEventListener('click', event => {
		const button = event.target.closest('[data-hsc-sound]');
		if (!button) return;
		const playing = active === button;
		stop();
		if (playing) return;
		document.querySelector('[data-hsc-status]').textContent = '';
		audio ??= new Audio();
		active = button;
		audio.onended = stop;
		audio.src = button.dataset.hscSound;
		button.setAttribute('aria-pressed', 'true');
		audio.play().catch(error => {
			if (active === button && error.name !== 'AbortError') failed();
		});
	});
	document.addEventListener('hs:swap', stop);
	window.addEventListener('pagehide', stop);
	function preview(event) {
		const link = event.target.closest('[data-hsc-video]');
		if (!link || link.contains(event.relatedTarget) || event.pointerType === 'touch') return;
		if (event.type === 'pointerout' || event.type === 'focusout') {
			link.querySelector('video')?.remove();
			return;
		}
		if (reduced.matches || link.querySelector('video')) return;
		const video = document.createElement('video');
		video.muted = video.loop = video.playsInline = true;
		video.src = link.dataset.hscVideo;
		video.setAttribute('aria-hidden', 'true');
		link.append(video);
		video.play().catch(() => video.remove());
	}
	for (const type of ['pointerover', 'pointerout', 'focusin', 'focusout']) {
		document.addEventListener(type, preview);
	}
	document.addEventListener('submit', event => {
		const form = event.target.closest('#hs-cosmetics form');
		if (!form) return;
		const url = new URL(form.action);
		for (const [key, value] of new FormData(form)) if (value) url.searchParams.set(key, value);
		event.preventDefault();
		const link = document.createElement('a');
		link.href = url.href;
		link.dataset.hsSoft = '';
		form.append(link);
		link.click();
		link.remove();
	});
})();
