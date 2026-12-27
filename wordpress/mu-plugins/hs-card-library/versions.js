// Card pages and on-demand downloads share the same verified render metadata.
(function () {
	'use strict';
	const api = 'https://api.hs-manacost.ru/v1/';
	const validId = value => typeof value === 'string' && /^[a-zA-Z0-9_]{2,40}$/.test(value);
	const labels = { normal: 'Обычная', golden: 'Золотая', diamond: 'Алмазная', signature: 'Сигнатурная' };
	function media(url, kind, extension, owner) {
		const base = api + 'renders/' + owner + '/';
		if (typeof url !== 'string' || !url.startsWith(base + kind)) return '';
		const tail = url.slice(base.length + kind.length);
		// The frame marker is valid only on static normal thumbnails.
		const candidate = kind === 'normal' && /^_(256|512)\.webp/.test(tail) ? tail.replace(/#frame404$/, '') : tail;
		return extension.test(candidate) ? url : '';
	}

	async function metadata(cardId) {
		const key = 'hscl:metadata:' + cardId;
		const ttl = 15 * 60 * 1000;
		try {
			const cached = JSON.parse(sessionStorage.getItem(key));
			if (cached?.data?.id === cardId && cached.expires > Date.now()) return cached.data;
		} catch { /* Storage can be disabled. */ }
		const response = await fetch(api + 'cards/' + cardId, { credentials: 'omit', referrerPolicy: 'no-referrer', signal: AbortSignal.timeout(10000) });
		if (!response.ok) throw new Error();
		const { data } = await response.json();
		if (data?.id !== cardId) return;
		try {
			sessionStorage.setItem(key, JSON.stringify({ data, expires: Date.now() + ttl }));
		} catch { /* Quota or privacy mode. */ }
		return data;
	}

	// Keep the cached page identical for everyone. Only the private Reader response enables controls.
	function downloads() {
		if (window.hsCardDownloads !== true || !('popover' in HTMLElement.prototype)) return;
		document.querySelectorAll('#hs-card-library :is([data-download-id], .hscl-detail__card[data-render-id])').forEach(card => {
			const id = card.dataset.downloadId || card.dataset.renderId;
			if (!validId(id) || card.querySelector('.hscl-download')?.popoverTargetElement) return;
			// A restored HTML snapshot can contain inert copies without their handlers.
			card.querySelectorAll('.hscl-download, .hscl-files').forEach(node => node.remove());
			const name = card.querySelector('img')?.alt || id;
			const trigger = document.createElement('button');
			trigger.type = 'button';
			trigger.className = 'hscl-download';
			trigger.setAttribute('aria-label', 'Скачать карту «' + name + '»');
			const panel = document.createElement('div');
			panel.className = 'hscl-files';
			panel.popover = 'auto';
			panel.setAttribute('role', 'group');
			panel.setAttribute('aria-label', 'Версия карты для скачивания');
			trigger.popoverTargetElement = panel;
			const status = document.createElement('span');
			status.setAttribute('role', 'status');
			panel.append(status);
			card.append(trigger, panel);

			let request;
			function prepare() {
				if (request) return;
				status.textContent = 'Загрузка…';
				request = metadata(id).then(info => {
					if (!info?.renders) throw new Error();
					for (const kind of ['normal', 'golden', 'signature']) {
						const data = info.renders[kind];
						const golden = info.battlegrounds?.golden_card_id;
						const owners = kind === 'golden' && validId(golden) ? [id, golden] : [id];
						const url = owners.map(owner => media(data?.full?.url, kind, /^\.webp\?v=[a-f0-9]+$/, owner)).find(Boolean);
						if (!url) continue;
						const button = document.createElement('button');
						button.type = 'button';
						button.textContent = labels[kind];
						let pending;
						panel.addEventListener('toggle', () => {
							if (!panel.matches(':popover-open')) pending = null;
						});
						const load = () => pending ||= downloadPng(url).catch(() => { pending = null; });
						button.addEventListener('pointerenter', load);
						button.onclick = () => save(panel, status, load, id + '-' + kind + '.png');
						panel.append(button);
					}
					status.textContent = panel.querySelector('button') ? '' : 'Нет доступных версий';
				}).catch(() => {
					request = null;
					status.textContent = 'Не удалось загрузить версии. Откройте ещё раз.';
				});
			}
			trigger.addEventListener('pointerenter', prepare);
			trigger.addEventListener('focus', prepare);
			panel.addEventListener('beforetoggle', event => {
				if (event.newState !== 'open') return;
				prepare();
				const rect = trigger.getBoundingClientRect();
				panel.style.left = Math.max(8, Math.min(innerWidth - 176, rect.right - 168)) + 'px';
				panel.style.top = Math.max(8, Math.min(innerHeight - 184, rect.bottom + 4)) + 'px';
			});
		});
	}

	async function downloadPng(url) {
		const response = await fetch(url, { credentials: 'omit', referrerPolicy: 'no-referrer', redirect: 'error', signal: AbortSignal.timeout(15000) });
		if (!response.ok || response.headers.get('content-type')?.split(';')[0] !== 'image/webp') throw new Error();
		const blob = await response.blob();
		if (!blob.size || blob.size > 16000000) throw new Error();
		const image = await createImageBitmap(blob);
		try {
			const canvas = document.createElement('canvas');
			canvas.width = image.width;
			canvas.height = image.height;
			canvas.getContext('2d').drawImage(image, 0, 0);
			return new Promise((resolve, reject) => {
				canvas.toBlob(png => png ? resolve(png) : reject(new Error()), 'image/png');
			});
		} finally {
			image.close();
		}
	}

	async function save(panel, status, load, filename) {
		if (panel.hasAttribute('aria-busy')) return;
		panel.setAttribute('aria-busy', 'true');
		status.textContent = 'Скачивание…';
		try {
			const blob = await load();
			if (!blob) throw new Error();
			if (!panel.isConnected) return;
			const link = document.createElement('a');
			link.download = filename;
			link.href = URL.createObjectURL(blob);
			link.click();
			setTimeout(() => URL.revokeObjectURL(link.href), 30000);
			status.textContent = '';
			panel.hidePopover();
		} catch {
			status.textContent = 'Не удалось скачать. Попробуйте ещё раз.';
		} finally {
			panel.removeAttribute('aria-busy');
		}
	}

	window.addEventListener('pagehide', () => {
		window.hsCardDownloads = false;
		document.querySelectorAll('#hs-card-library :is(.hscl-download, .hscl-files)').forEach(node => node.remove());
	});
	document.addEventListener('hscl:downloads', downloads);
	document.addEventListener('hscl:navigated', downloads);
	downloads();

	const started = new WeakSet();
	function start() {
		const figure = document.querySelector('#hs-card-library [data-render-id]');
		if (!figure || !window.fetch || started.has(figure)) return;
		started.add(figure);
		versions(figure);
	}

	// The script outlives a page: the library opens the next card in place.
	function versions(figure) {
		const id = figure.dataset.renderId;
		if (!/^[a-zA-Z0-9_]{2,40}$/.test(id)) return;
		const link = figure.querySelector('a');
		let image = link?.querySelector('img');
		if (!image) return;
		const name = image.alt;

		function retireGoldFallback() {
			const fallback = figure.closest('#hs-card-library')?.querySelector('.hscl-gold-fallback');
			if (!fallback) return;
			function removeIfIdle() {
				if (!fallback.open && !fallback.matches(':focus-within')) fallback.remove();
			}
			fallback.addEventListener('toggle', removeIfIdle);
			fallback.addEventListener('focusout', event => {
				if (!fallback.contains(event.relatedTarget)) requestAnimationFrame(removeIfIdle);
			});
			removeIfIdle();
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
				const video = (kind === 'diamond' || kind === 'signature')
					? media(data.animation?.url, kind, /^-[a-f0-9]+\.(webm|mp4)\?v=[a-f0-9]+$/, owner)
					: '';
				variants.push({ kind, src, full, video });
			});
			if (!variants.length) return;
			const group = document.createElement('div');
			group.className = 'hscl-versions';
			group.setAttribute('role', 'group');
			group.setAttribute('aria-label', 'Версия карты');
			const status = document.createElement('span');
			status.setAttribute('role', 'status');
			let current;
			let pending;

			// Keep decoded bitmaps alive for this figure only. Reuse an in-flight load on a fast tap.
			function warm(item) {
				if (item.probe) return;
				const probe = new Image();
				item.probe = probe;
				probe.referrerPolicy = 'no-referrer';
				function fail() {
					item.probe = null;
					if (pending !== item) return;
					pending = null;
					status.textContent = 'Не удалось загрузить версию';
				}
				probe.onerror = fail;
				probe.onload = async () => {
					probe.onerror = probe.onload = null;
					try {
						if (probe.decode) await probe.decode();
					} catch {
						fail();
						return;
					}
					item.ready = true;
					// Prefer the same decoded Russian finish in the gallery. Keep the provider image on failure.
					const preview = figure.closest('#hs-card-library')?.querySelector('[data-hscl-variant="' + item.kind + '"] img');
					if (preview && figure.isConnected && preview.src !== item.src) {
						const original = preview.src;
						preview.addEventListener('error', () => {
							preview.classList.remove('is-broken');
							preview.src = original;
						}, { once: true });
						preview.classList.remove('is-broken');
						preview.src = item.src;
					}
					if (item.kind === 'golden' && item.button.isConnected) {
						retireGoldFallback();
					}
					if (pending === item) apply(item);
				};
				probe.src = item.src;
			}

			function apply(item) {
				if (!figure.isConnected) return;
				current = item;
				pending = null;
				for (const entry of variants) entry.button.setAttribute('aria-pressed', String(entry === item));
				link.href = item.full || item.src;
				link.dataset.zoomMedium = item.src;
				if (!link.dataset.zoomLegacy) link.dataset.zoomLegacy = image.dataset.fallback || image.src;
				const reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
				const activeMedia = link.querySelector('video, img') || image;
				if (item.video && !reducedMotion) {
					const video = document.createElement('video');
					video.src = item.video;
					video.poster = item.src;
					video.autoplay = true;
					video.loop = true;
					video.muted = true;
					video.playsInline = true;
					video.setAttribute('autoplay', '');
					video.setAttribute('loop', '');
					video.setAttribute('muted', '');
					video.setAttribute('playsinline', '');
					video.setAttribute('aria-label', name + ' · ' + labels[item.kind]);
					activeMedia.replaceWith(video);
					link.dataset.caption = name + ' · ' + labels[item.kind];
					return;
				}
				// Mount the decoded node itself. Assigning src can start another slow request.
				if (activeMedia.tagName !== 'IMG' || !image.srcset.includes(item.src)) {
					const next = item.probe;
					for (const attr of image.attributes) {
						if (!['src', 'srcset', 'sizes'].includes(attr.name)) next.setAttribute(attr.name, attr.value);
					}
					next.classList.remove('is-broken');
					activeMedia.replaceWith(next);
					image = next;
				}
				link.dataset.caption = image.alt = name + ' · ' + labels[item.kind];
			}

			function select(item) {
				status.textContent = '';
				pending = null;
				if (item === current) return;
				if (item.ready) return apply(item);
				pending = item;
				warm(item);
			}

			for (const item of variants) {
				const button = document.createElement('button');
				button.type = 'button';
				button.textContent = labels[item.kind];
				button.dataset.kind = item.kind;
				// The server shows normal until a successful apply, even if its 512 probe fails.
				button.setAttribute('aria-pressed', String(item.kind === 'normal'));
				button.onclick = () => select(item);
				item.button = button;
				if (variants.length > 1) group.append(button);
			}
			variants.forEach(warm);
			group.append(status);
			figure.append(group);
			select(variants[0]);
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
			caption.hidden = false;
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

		metadata(id).then(async data => {
			gallery(data?.renders, data?.battlegrounds?.golden_card_id);
			if (!Array.isArray(data?.token_ids)) return;
			const ids = [...new Set(data.token_ids.filter(validId))].filter(key => key !== id);
			while (ids.length && figure.isConnected) await Promise.allSettled(ids.splice(0, 3).map(token));
		}).catch(() => {}); // The original, zoomable picture remains usable offline.
	}

	start();
	document.addEventListener('hscl:navigated', start);
}());
