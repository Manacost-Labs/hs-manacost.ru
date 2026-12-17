// Only the detail page needs fresh variant metadata. Keep the server image on any failure.
(function () {
	'use strict';
	const figure = document.querySelector('#hs-card-library [data-render-id]');
	if (!figure || !window.fetch) return;
	const id = figure.dataset.renderId;
	if (!/^[a-zA-Z0-9_]{2,40}$/.test(id)) return;
	const api = 'https://api.hs-manacost.ru/v1/';
	const base = api + 'renders/' + id + '/';
	const labels = { normal: 'Обычная', golden: 'Золотая', diamond: 'Алмазная', signature: 'Сигнатурная' };
	const link = figure.querySelector('a');
	const image = link.querySelector('img');
	const name = image.alt;

	function media(url, kind, extension) {
		if (typeof url !== 'string' || !url.startsWith(base + kind)) return '';
		const tail = url.slice(base.length + kind.length);
		return extension.test(tail) ? url : '';
	}

	function gallery(renders) {
		if (!figure.isConnected || !renders) return;
		const variants = [];
		Object.keys(labels).forEach(kind => {
			const data = renders[kind];
			const src = media(data?.[512]?.url, kind, /^_512\.webp\?v=[a-f0-9]+$/);
			if (!src) return;
			const full = media(data.full?.url, kind, /^\.webp\?v=[a-f0-9]+$/);
			const animation = media(data.animation?.url, kind, /^(-[a-f0-9]+)?\.webm\?v=[a-f0-9]+$/);
			variants.push({ kind, src, full, animation });
		});
		if (!variants.length) return;
		const group = document.createElement('div');
		group.className = 'hscl-versions';
		group.setAttribute('role', 'group');
		group.setAttribute('aria-label', 'Версия карты');
		const play = document.createElement('button');
		play.type = 'button';
		const status = document.createElement('span');
		status.setAttribute('role', 'status');
		let video;
		let current;
		let pending;

		function stop() {
			if (video) {
				video.pause();
				video.remove();
				video = null;
			}
			play.textContent = '▶ Анимация';
		}

		function animate() {
			const clip = document.createElement('video');
			clip.muted = true;
			clip.playsInline = true;
			clip.loop = true;
			clip.setAttribute('aria-hidden', 'true');
			clip.src = current.animation;
			video = clip;
			link.append(clip);
			play.textContent = 'Ⅱ Остановить';
			clip.play().catch(() => {
				if (video !== clip) return;
				stop();
				status.textContent = 'Анимация недоступна';
			});
		}

		play.onclick = () => {
			status.textContent = '';
			if (video) stop();
			else animate();
		};

		function select(item, action) {
			pending = item;
			status.textContent = '';
			if (item === current) return;
			const apply = () => {
				if (pending !== item || !figure.isConnected) return;
				stop();
				current = item;
				status.textContent = '';
				for (const entry of variants) entry.button.setAttribute('aria-pressed', String(entry === item));
				play.hidden = !item.animation;
				link.href = item.full || item.src;
				link.dataset.zoomMedium = item.src;
				if (!link.dataset.zoomLegacy) link.dataset.zoomLegacy = image.dataset.fallback || image.src;
				link.dataset.caption = image.alt = name + ' · ' + labels[item.kind];
				if (!action && image.srcset.includes(item.src)) return;
				image.removeAttribute('srcset');
				image.classList.remove('is-broken');
				image.src = item.src;
				if (action && item.animation && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) animate();
			};
			if (!action && image.srcset.includes(item.src)) return apply();
			const probe = new Image();
			status.textContent = 'Загрузка…';
			probe.onload = apply;
			probe.onerror = () => {
				if (pending === item) status.textContent = 'Не удалось загрузить версию';
			};
			probe.src = item.src;
		}

		for (const item of variants) {
			const button = document.createElement('button');
			button.type = 'button';
			button.textContent = labels[item.kind];
			button.dataset.kind = item.kind;
			button.onclick = () => select(item, true);
			item.button = button;
			if (variants.length > 1) group.append(button);
		}
		play.hidden = true;
		group.append(play, status);
		figure.append(group);
		select(variants[0], false);
	}

	const key = 'hscl:versions:' + id;
	const ttl = 15 * 60 * 1000;
	try {
		const cached = JSON.parse(sessionStorage.getItem(key));
		if (cached?.renders && cached.expires > Date.now()) return gallery(cached.renders);
	} catch { /* Storage can be disabled. */ }

	fetch(api + 'cards/' + id, { credentials: 'omit', referrerPolicy: 'no-referrer' })
		.then(response => response.ok ? response.json() : null)
		.then(body => {
			if (body?.data?.id !== id || !body.data.renders) return;
			const renders = body.data.renders;
			try {
				sessionStorage.setItem(key, JSON.stringify({ renders, expires: Date.now() + ttl }));
			} catch { /* Quota or privacy mode. */ }
			gallery(renders);
		})
		.catch(() => {}); // The original, zoomable picture remains usable offline.
}());
