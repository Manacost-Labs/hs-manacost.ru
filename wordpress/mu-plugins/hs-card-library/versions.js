// Only the detail page needs fresh variant metadata. Keep the server image on any failure.
(function () {
	'use strict';
	const figure = document.querySelector('#hs-card-library [data-render-id]');
	if (!figure || !window.fetch) return;
	const id = figure.dataset.renderId;
	if (!/^[a-zA-Z0-9_]{2,40}$/.test(id)) return;
	const api = 'https://api.hs-manacost.ru/v1/';
	const validId = value => typeof value === 'string' && /^[a-zA-Z0-9_]{2,40}$/.test(value);
	const labels = { normal: 'Обычная', golden: 'Золотая', diamond: 'Алмазная', signature: 'Сигнатурная' };
	const link = figure.querySelector('a');
	const image = link?.querySelector('img');
	if (!image) return;
	const bg = figure.hasAttribute('data-bg-card');
	const name = image.alt;

	function media(url, kind, extension, owner = id) {
		const base = api + 'renders/' + owner + '/';
		if (typeof url !== 'string' || !url.startsWith(base + kind)) return '';
		const tail = url.slice(base.length + kind.length);
		return extension.test(tail) ? url : '';
	}

	function gallery(renders, goldenId) {
		if (!figure.isConnected || !renders) return;
		const variants = [];
		Object.keys(labels).forEach(kind => {
			const data = renders[kind];
			const owner = kind === 'golden' && validId(goldenId) && data?.[512]?.url?.startsWith(api + 'renders/' + goldenId + '/') ? goldenId : id;
			const src = media(data?.[512]?.url, kind, /^_512\.webp\?v=[a-f0-9]+$/, owner);
			if (!src) return;
			const full = media(data.full?.url, kind, /^\.webp\?v=[a-f0-9]+$/, owner);
			const animation = bg ? '' : media(data.animation?.url, kind, /^(-[a-f0-9]+)?\.webm\?v=[a-f0-9]+$/, owner);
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
		if (!bg) group.append(play);
		group.append(status);
		figure.append(group);
		select(variants[0], false);
	}

	// Resolve only published relationships. Keep existing labels and backups until a usable picture exists.
	async function token(tokenId) {
		const info = await metadata(tokenId);
		if (!figure.isConnected || info?.collectible !== false) return;
		const data = info.renders?.normal;
		const thumb = media(data?.[256]?.url, 'normal', /^_256\.webp\?v=[a-f0-9]+$/, tokenId);
		const medium = media(data?.[512]?.url, 'normal', /^_512\.webp\?v=[a-f0-9]+$/, tokenId);
		const label = info.name?.ru || info.name?.en;
		if (!thumb || !medium || typeof label !== 'string' || !label) return;
		const article = figure.closest('article');
		const existing = document.querySelector('[data-token-id="' + tokenId + '"]');
		const box = existing || document.createElement('div');
		const anchor = box.querySelector('a') || document.createElement('a');
		const img = box.querySelector('img') || new Image(256, 388);
		const caption = box.querySelector('span') || document.createElement('span');
		const legacy = anchor.dataset.zoomLegacy || anchor.getAttribute('href');
		const fallback = img.dataset.fallback || anchor.dataset.imageRaw || legacy || img.getAttribute('src');
		box.className = 'hscl-token';
		box.dataset.tokenId = tokenId;
		anchor.href = media(data.full?.url, 'normal', /^\.webp\?v=[a-f0-9]+$/, tokenId) || medium;
		anchor.dataset.hsLightbox = '';
		anchor.dataset.zoomMedium = medium;
		anchor.dataset.caption = caption.textContent = img.alt = label;
		anchor.classList.add('hs-card-tooltip');
		anchor.dataset.image = thumb;
		if (legacy) anchor.dataset.zoomLegacy = legacy;
		const retries = [...new Set([medium, fallback, img.getAttribute('src')])].filter(url => url && url !== thumb);
		anchor.dataset.imageRaw = medium;
		img.onerror = () => {
			const next = retries.shift();
			if (next) {
				anchor.dataset.image = img.src = next;
				if (retries.length) anchor.dataset.imageRaw = retries[0];
				else delete anchor.dataset.imageRaw;
				return;
			}
			const section = box.closest('.hscl-created, .hscl-media');
			box.remove();
			if (section && !section.querySelector('.hscl-gallery > *')) section.remove();
		};
		img.classList.remove('is-broken');
		img.loading = 'lazy';
		img.decoding = 'async';
		// The API retry chain owns source selection, including server-generated tokens.
		img.removeAttribute('srcset');
		img.removeAttribute('sizes');
		img.src = thumb;
		if (existing) return;
		anchor.append(img, caption);
		box.append(anchor);
		let list = document.querySelector('.hscl-created .hscl-gallery');
		if (!list) {
			const section = document.createElement('section');
			section.className = 'hscl-section hscl-created';
			const heading = document.createElement('h2');
			heading.textContent = 'Создаёт';
			list = document.createElement('div');
			list.className = 'hscl-gallery';
			section.append(heading, list);
			article.after(section);
		}
		list.append(box);
	}

	async function metadata(cardId) {
		const key = 'hscl:metadata:' + cardId;
		const ttl = 15 * 60 * 1000;
		try {
			const cached = JSON.parse(sessionStorage.getItem(key));
			if (cached?.data?.id === cardId && cached.expires > Date.now()) return cached.data;
		} catch { /* Storage can be disabled. */ }
		const response = await fetch(api + 'cards/' + cardId, { credentials: 'omit', referrerPolicy: 'no-referrer' });
		if (!response.ok) return;
		const { data } = await response.json();
		if (data?.id !== cardId) return;
		try {
			sessionStorage.setItem(key, JSON.stringify({ data, expires: Date.now() + ttl }));
		} catch { /* Quota or privacy mode. */ }
		return data;
	}

	metadata(id).then(async data => {
		gallery(data?.renders, data?.battlegrounds?.golden_card_id);
		if (!Array.isArray(data?.token_ids)) return;
		const ids = [...new Set(data.token_ids.filter(validId))].filter(key => key !== id);
		while (ids.length && figure.isConnected) await Promise.allSettled(ids.splice(0, 3).map(token));
	}).catch(() => {}); // The original, zoomable picture remains usable offline.
}());
