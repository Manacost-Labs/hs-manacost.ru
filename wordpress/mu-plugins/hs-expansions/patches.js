/* One server-provided snapshot per patch. */
(() => {
	'use strict';
	const archive = document.getElementById('hs-patches');
	const embeds = document.querySelectorAll('.hp-embed[data-change]');
	const root = archive || embeds[0];
	if (!root) return;
	const gallery = root.querySelector('.hp-gallery');
	const base = location.protocol === 'file:' ? root.dataset.base : new URL(root.dataset.base,location.href).pathname;
	const modes = root.querySelectorAll('[data-hs-mode]');
	const fields = {techLevel: 'Уровень', cost: 'Стоимость', attack: 'Атака', health: 'Здоровье', durability: 'Прочность', name: 'Название', text: 'Описание'};
	let mode;
	const node = (tag, cls, text) => {
		const el = document.createElement(tag);
		el.className = cls;
		if (text !== undefined) el.textContent = text;
		return el;
	};
	function button(label, action) {
		const el = node('button', '', label);
		el.type = 'button';
		el.onclick = action;
		return el;
	}
	// Only complete, version-matched images may appear in a comparison.
	function source(data) {
		const api = /^api:([a-zA-Z0-9_]+):(g?)([a-f0-9]{12})(?:#frame404)?$/.exec(data.render);
		const local = /^[a-f0-9]{16}$/.test(data.render);
		if (!api && !local) throw Error('Invalid render ID');
		return api
			? 'https://api.hs-manacost.ru/v1/renders/' + api[1] + '/' + (api[2] ? 'golden' : 'normal') + '_512.webp?v=' + api[3]
			: base + 'cards/' + data.render + '.webp';
	}
	function face(data, caption, other, timewarp, priority) {
		const card = node('span','hp-face');
		const title = caption + ' · ' + data.name;
		function describe(side, heading) {
			const description = Object.entries(fields).filter(([key]) => key !== 'name' && side[key] != null)
				.map(([key,label]) => label + ' ' + side[key]).join('. ');
			return heading + ' · ' + side.name + '. ' + description;
		}
		const alt = describe(data, caption);
		card.setAttribute('aria-label','Увеличить. ' + alt);
		const image = node('img','');
		image.alt = alt;
		image.dataset.hsLabel = caption;
		const remote = data.render.startsWith('api:');
		if (remote) image.className = data.render.endsWith('#frame404') ? 'hp-gutter' : 'hp-api';
		image.loading = priority ? 'eager' : 'lazy';
		if (priority) image.fetchPriority = 'high';
		image.decoding = 'async';
		image.referrerPolicy = 'no-referrer';
		function reload() {
			card.classList.remove('hp-retry');
			card.onclick = null;
			card.replaceChildren(picture(image,data,caption));
			image.src = source(data);
		}
		let attempts = 0;
		image.onerror = () => {
			card.classList.add('hp-retry');
			card.replaceChildren(node('span','','↻ ' + title));
			card.onclick = event => {
				event.stopPropagation();
				reload();
			};
			// The image server may time out on a cold file and send it on the next request.
			if (attempts < 2) setTimeout(() => { if (card.classList.contains('hp-retry')) reload(); }, 3000 * ++attempts);
		};
		image.src = source(data);
		function picture(img, side, heading) {
			// Images from the API already carry their Chronum.
			if (!timewarp || remote || ![1,2,3].includes(side.cost)) return img;
			const wrap = node('span','hp-timewarp');
			const coin = node('span','hp-coin');
			coin.setAttribute('aria-hidden','true');
			coin.style.backgroundImage = 'url("' + base + '../../hs-bg-timewarp/assets/chronum-' + side.cost + '.webp")';
			if (heading === 'Стало' && other && data.cost !== other.cost) {
				coin.classList.add(side.cost < Math.max(other.cost,data.cost) ? 'hp-cheaper' : 'hp-pricier');
			}
			wrap.append(img,coin);
			return wrap;
		}
		card.append(picture(image,data,caption));
		return card;
	}
	function clipboard(label, title, value) {
		const copy = button(label, async () => {
			try {
				await navigator.clipboard.writeText(value);
				copy.textContent = 'Готово';
				setTimeout(() => { copy.textContent = label; }, 1800);
			} catch {
				window.prompt(title,value);
			}
		});
		copy.title = title;
		copy.setAttribute('aria-label',title);
		copy.setAttribute('aria-live','polite');
		return copy;
	}
	const warmups = new WeakMap();
	const preload = 'IntersectionObserver' in window && new IntersectionObserver(entries => {
		for (const entry of entries) {
			if (!entry.isIntersecting) continue;
			preload.unobserve(entry.target);
			warmups.get(entry.target)?.();
			warmups.delete(entry.target);
		}
	});
	// Capture the trigger before the shared lightbox handles the click.
	let opener;
	window.addEventListener('click',event => {
		opener = event.target.closest('.hp-pair');
		const retry = event.target.closest('.hp-retry') || opener?.querySelector('.hp-retry');
		if (retry) {
			event.stopImmediatePropagation();
			retry.onclick(event);
		}
	},true);
	document.addEventListener('hs-lightbox:show',event => {
		if (!opener || event.detail.image) return;
		const dialog = event.target;
		const figures = dialog.querySelectorAll('.hs-lightbox__pair-item');
		// The viewer shows the same frame as the cell, only larger.
		opener.querySelectorAll('.hp-face').forEach((face,i) => {
			const image = figures[i]?.querySelector('img');
			if (!image) return;
			const frame = node('span','hp-face');
			image.replaceWith(frame);
			image.classList.add(...face.querySelector('img').classList);
			const coin = face.querySelector('.hp-coin');
			if (coin) {
				const wrap = node('span','hp-timewarp');
				wrap.append(image,coin.cloneNode());
				frame.append(wrap);
			} else frame.append(image);
		});
		const tools = node('div','hp-actions');
		if (opener.dataset.link) tools.append(clipboard('Ссылка','Скопировать ссылку на сравнение',opener.dataset.link));
		if (figures.length === 2) tools.append(legend());
		event.detail.tools.append(tools);
	});
	document.addEventListener('hs-lightbox:close',event => {
		event.detail.tools.querySelector('.hp-actions')?.remove();
		opener = null;
	});
	function comparison(item, version, priority = false) {
		const box = node('article','hp-change');
		const name = (item.after || item.before).name;
		box.setAttribute('aria-label',name);
		box.dataset.game = item.mode;
		if (!item.before || !item.after) box.classList.add('hp-single');
		const pair = node('button','hp-pair');
		pair.type = 'button';
		pair.dataset.hsLightboxPair = '';
		pair.dataset.hsLightboxTitle = name;
		pair.setAttribute('aria-label','Увеличить · ' + name);
		if (version) box.id = 'card-' + item.id;
		const variants = new Map();
		const versions = node('div','hp-versions');
		versions.setAttribute('role','group');
		versions.setAttribute('aria-label','Версия карты «' + name + '»');
		const regular = button('Обычная', () => render(false));
		const golden = button('Золотая', () => render(true));
		const sides = [item.before,item.after].filter(Boolean);
		const hasGold = sides.every(side => side.gold);
		if (hasGold) {
			versions.append(regular,golden);
			box.append(versions);
			const warm = () => {
				if (!box.isConnected || variants.has(true)) return;
				build(true,true);
			};
			versions.addEventListener('pointerenter',warm);
			versions.addEventListener('focusin',warm);
			if (preload && !navigator.connection?.saveData) {
				warmups.set(box,warm);
				if (!version) preload.observe(box);
			}
		}
		function build(gold,eager) {
			const old = gold ? item.before?.gold : item.before;
			const now = gold ? item.after?.gold : item.after;
			const next = document.createDocumentFragment();
			if (old && now) {
				const before = face(old,'Было',now,item.timewarp,eager);
				const after = face(now,'Стало',old,item.timewarp,eager);
				next.append(before,node('span','hp-arrow','➜'),after);
			} else {
				next.append(face(now || old,now ? 'Добавлено' : 'Убрано',null,item.timewarp,eager));
			}
			if (!old || !now) {
				const status = node('span',now ? 'hp-added' : 'hp-removed',now ? '+' : '−');
				status.title = now ? 'Добавлено' : 'Убрано';
				next.append(status);
			}
			variants.set(gold,Array.from(next.childNodes));
		}
		function render(gold) {
			if (golden.getAttribute('aria-pressed') === String(gold)) return;
			regular.setAttribute('aria-pressed',String(!gold));
			golden.setAttribute('aria-pressed',String(gold));
			if (!variants.has(gold)) build(gold,priority || gold);
			const faces = variants.get(gold);
			pair.setAttribute('aria-label',faces.filter(el => el.classList.contains('hp-face')).map(el => el.getAttribute('aria-label')).join(' '));
			pair.replaceChildren(...faces);
			if (version) pair.dataset.link = location.origin + location.pathname + '#card-' + item.id + (gold ? '/gold' : '');

		}
		// Some patches change only the golden version. Open on the change, not on two equal cards.
		render(hasGold && sides.length === 2 && Object.keys(fields).every(key => sides[0][key] === sides[1][key]));
		box.append(pair);
		if (version && archive?.dataset.copy) {
			const code = '[hs_patch version="' + version + '" card="' + item.id + '"]';
			const copy = clipboard('Код','Скопировать шорткод · ' + name,code);
			copy.className = 'hp-copy';
			box.append(copy);
		}
		return box;
	}
	function legend() {
		const note = node('div','hp-note');
		note.append(node('span','','Было → Стало'), node('span','hp-up','Усиление'),
			node('span','hp-down','Ослабление или новый текст'),node('span','hp-title','Новое название'));
		note.title = 'Нажмите на карту, чтобы увеличить.';
		return note;
	}
	// Only siblings in the same paragraph belong together. WordPress may strip
	// the surrounding p tags while keeping their separating newline.
	for (const entry of embeds) {
		let sibling = entry.previousSibling;
		while (sibling?.nodeType === Node.TEXT_NODE && /^[ \t\u00a0]*$/.test(sibling.textContent)) sibling = sibling.previousSibling;
		let grid = sibling?.classList?.contains('hp-article') ? sibling : null;
		if (!grid) {
			grid = node('div','hp-article');
			entry.before(grid);
			grid.append(node('div','hp-grid'));
		}
		grid.lastElementChild.append(comparison(JSON.parse(entry.dataset.change)));
		entry.remove();
	}
	if (!archive) return;
	if (gallery) {
		function navigate() {
			const legacy = /^#patch-([0-9.]+)(?:\/(\w+)(\/gold)?)?$/.exec(location.hash);
			if (legacy) {
				const tile = gallery.querySelector('a[href$="/patches/' + legacy[1] + '/"]');
				if (tile) return location.replace(tile.href + (legacy[2] ? '#card-' + legacy[2] + (legacy[3] || '') : ''));
			}
			const years = Array.from(gallery.querySelectorAll('.hs-exp-grid'));
			const year = years.find(group => '#' + group.id === location.hash) || years[0];
			for (const group of years) group.hidden = group !== year;
			for (const link of gallery.querySelectorAll('.hs-exp-years a')) {
				if (link.hash === '#' + year.id) link.setAttribute('aria-current','true');
				else link.removeAttribute('aria-current');
			}
		}
		gallery.addEventListener('click',event => {
			const link = event.target.closest('.hs-exp-years a');
			if (!link || event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
			event.preventDefault();
			history.pushState(null,'',link.hash);
			navigate();
		});
		window.addEventListener('hashchange',navigate);
		navigate();
		return;
	}
	const options = archive.querySelector('.hp-options').content;

	function show(block, cards, focus) {
		if (preload) preload.disconnect();
		const version = block.dataset.version;
		const toolbar = node('div','hp-search');
		const input = node('input','');
		input.type = 'search';
		input.placeholder = 'Название карты';
		input.setAttribute('aria-label','Название карты в патче');
		const count = node('span','');
		count.setAttribute('role','status');
		const grid = node('div','hp-grid');
		const filters = node('div','hp-filters');
		const active = new Map();
		const boxes = new Map();
		// Some archived Russian names use a Latin C, including VAC_413. Fold it only for search.
		const normalize = value => value.toLowerCase().trim().replaceAll('ё','е').replaceAll('c','с');
		const names = cards.map(c => [c.before,c.after].filter(Boolean).map(side => normalize(side.name)));
		function group(field, label) {
			const choices = new Set(cards.flatMap(c => c[field] || []));
			if (choices.size < 2) return;
			const bar = node('div','hp-icons');
			bar.setAttribute('role','group');
			bar.setAttribute('aria-label',label);
			const all = button('Все', () => select(all));
			all.value = '';
			all.setAttribute('aria-pressed','true');
			bar.append(all);
			function select(btn) {
				const next = btn.value === active.get(field) ? all : btn;
				for (const item of bar.children) item.setAttribute('aria-pressed',String(item === next));
				active.set(field,next.value);
				search();
			}
			for (const option of options.querySelectorAll('[data-field="' + field + '"]')) {
				if (!choices.has(option.value)) continue;
				const btn = option.cloneNode(true);
				btn.setAttribute('aria-pressed','false');
				btn.onclick = () => select(btn);
				bar.append(btn);
			}
			filters.append(bar);
		}
		group('classes','Класс');
		group('tribes','Тип существа');
		toolbar.append(input);
		toolbar.hidden = !focus;
		find.hidden = false;
		find.setAttribute('aria-expanded',String(!toolbar.hidden));
		find.onclick = () => {
			toolbar.hidden = !toolbar.hidden;
			find.setAttribute('aria-expanded',String(!toolbar.hidden));
			if (toolbar.hidden) {
				input.value = '';
				search();
			} else input.focus();
		};
		block.replaceChildren(filters,toolbar,count,grid);
		function search() {
			const term = normalize(input.value);
			const hero = active.get('classes');
			const tribe = active.get('tribes');
			const results = cards.filter((item,i) => (!hero || item.classes.includes(hero))
				&& (!tribe || item.tribes.includes(tribe) || (tribe !== 'none' && item.tribes.includes('all')))
				&& (!term || names[i].some(name => name.includes(term))));
			count.textContent = results.length ? '' : 'Карт не найдено';
			const batch = document.createDocumentFragment();
			for (const item of results) {
				if (!boxes.has(item)) boxes.set(item,comparison(item,version,item === results[0]));
				batch.append(boxes.get(item));
			}
			grid.replaceChildren(batch);
			if (preload) {
				for (const box of grid.children) if (warmups.has(box)) preload.observe(box);
			}
		}
		input.oninput = search;
		const target = cards.find(card => card.id === focus?.id);
		if (target) input.value = (target.after || target.before).name;
		search();
		if (target) {
			const box = boxes.get(target);
			if (focus.gold) box?.querySelector('.hp-versions button:last-child')?.click();
			box?.scrollIntoView({block:'center'});
		}
	}
	const find = archive.querySelector('.hp-find');
	function cardMode(card) {
		if (card.mode !== 'hs') return card.mode;
		return card.standard ? 'standard' : 'wild';
	}
	function selectMode(key) {
		mode = key;
		for (const btn of modes) {
			const active = btn.dataset.hsMode === key;
			btn.setAttribute('aria-pressed',String(active));
			if (active) btn.setAttribute('aria-current','true');
			else btn.removeAttribute('aria-current');
		}
	}
	const block = archive.querySelector('.hp-cards');
	const cards = JSON.parse(document.getElementById('hp-snapshot').textContent);
	const available = new Set(cards.map(cardMode));
	for (const btn of modes) {
		btn.hidden = !available.has(btn.dataset.hsMode);
		btn.onclick = () => {
			if (btn.dataset.hsMode === mode) return;
			history.replaceState(null,'',location.pathname + location.search);
			selectMode(btn.dataset.hsMode);
			show(block,cards.filter(c => cardMode(c) === mode));
		};
	}
	archive.querySelector('[data-hs-modes]').hidden = available.size < 2;
	function openCard() {
		const [hash,variant] = location.hash.split('/');
		const target = cards.find(c => '#card-' + c.id === hash);
		selectMode(target ? cardMode(target) : available.has('bg') ? 'bg' : cardMode(cards[0]));
		show(block,cards.filter(c => cardMode(c) === mode),target && {id:target.id,gold:variant === 'gold'});
	}
	window.addEventListener('hashchange',openCard);
	openCard();
})();
