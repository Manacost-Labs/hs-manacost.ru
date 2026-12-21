/* Each disclosure loads only its own immutable local snapshot. */
(() => {
	'use strict';
	const archive = document.getElementById('hs-patches');
	const embeds = document.querySelectorAll('.hp-embed[data-change]');
	const root = archive || embeds[0];
	if (!root) return;
	const rows = Array.from(root.querySelectorAll('details'));
	const zoom = document.createElement('dialog');
	zoom.setAttribute('aria-label','Карта крупным планом');
	const host = archive || document.createElement('div');
	if (!archive) {
		host.className = 'hp-article';
		document.body.append(host);
	}
	host.append(zoom);

	zoom.onclick = event => { if (event.target === zoom) zoom.close(); };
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
	const close = button('Закрыть',()=>zoom.close());
	// Only complete, version-matched images may appear in a comparison.
	function source(data) {
		const api = /^api:([a-zA-Z0-9_]+):(g?)([a-f0-9]{12})(?:#frame404)?$/.exec(data.render);
		const local = /^[a-f0-9]{16}$/.test(data.render);
		if (!api && !local) throw Error('Invalid render ID');
		return api
			? 'https://api.hs-manacost.ru/v1/renders/' + api[1] + '/' + (api[2] ? 'golden' : 'normal') + '_512.webp?v=' + api[3]
			: base + 'cards/' + data.render + '.webp';
	}
	function face(data, caption, other, otherCaption, link, timewarp, priority) {
		const card = node('button','hp-face');
		card.type = 'button';
		const title = caption + ' · ' + data.name;
		function describe(side, heading) {
			const description = Object.entries(fields).filter(([key]) => key !== 'name' && side[key] != null)
				.map(([key,label]) => label + ' ' + side[key]).join('. ');
			return heading + ' · ' + side.name + '. ' + description;
		}
		const alt = describe(data, caption);
		card.setAttribute('aria-label','Увеличить. ' + alt);
		const image = node('img','');
		image.alt = '';
		image.loading = priority ? 'eager' : 'lazy';
		if (priority) image.fetchPriority = 'high';
		image.decoding = 'async';
		image.referrerPolicy = 'no-referrer';
		image.onerror = () => {
			const retry = button('↻', () => retry.replaceWith(face(data,caption,other,otherCaption,link,timewarp)));
			retry.className = 'hp-retry';
			retry.title = 'Загрузить ещё раз. ' + title;
			retry.setAttribute('aria-label',retry.title);
			card.replaceWith(retry);
		};
		image.src = source(data);
		function picture(img, side, heading) {
			if (!timewarp || ![1,2,3].includes(side.cost)) return img;
			const wrap = node('span','hp-timewarp');
			const coin = node('img','hp-coin');
			coin.alt = '';
			coin.src = base + '../../hs-bg-timewarp/assets/chronum-' + side.cost + '.webp';
			if (heading === 'Стало' && data.cost !== other.cost) {
				coin.classList.add(side.cost < Math.max(other.cost,data.cost) ? 'hp-cheaper' : 'hp-pricier');
			}
			wrap.append(img,coin);
			return wrap;
		}
		card.append(picture(image,data,caption));
		card.onclick = () => {
			const large = image.cloneNode();
			large.loading = 'eager';
			const label = node('p','',title);
			large.alt = alt;
			label.setAttribute('aria-live','polite');
			const actions = node('div','hp-actions');
			if (other) {
				let original = true;
				const swap = button(otherCaption, () => {
					original = !original;
					large.src = original ? image.src : source(other);
					zoom.firstElementChild.replaceWith(picture(large,original ? data : other,original ? caption : otherCaption));
					large.alt = original ? alt : describe(other, otherCaption);
					label.textContent = original ? title : otherCaption + ' · ' + other.name;
					swap.textContent = original ? otherCaption : caption;
				});
				actions.append(swap);
			}
			if (link) actions.append(clipboard('Ссылка','Скопировать ссылку на сравнение',link));
			actions.append(close);
			zoom.replaceChildren(picture(large,data,caption),label,legend(),actions);
			zoom.showModal();
		};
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
	function comparison(item, version, priority = false) {
		const box = node('article','hp-change');
		const name = (item.after || item.before).name;
		box.setAttribute('aria-label',name);
		box.dataset.game = item.mode;
		if (!item.before || !item.after) box.classList.add('hp-single');
		const pair = node('div','hp-pair');
		const versions = node('div','hp-versions');
		versions.setAttribute('role','group');
		versions.setAttribute('aria-label','Версия карты «' + name + '»');
		if (version && archive?.dataset.copy) {
			const code = '[hs_patch version="' + version + '" card="' + item.id + '"]';
			const copy = clipboard('Код','Скопировать шорткод · ' + name,code);
			copy.className = 'hp-copy';
			box.append(copy);
		}
		const regular = button('Обычная', () => render(false));
		const golden = button('Золотая', () => render(true));
		if ([item.before,item.after].filter(Boolean).every(side => side.gold)) {
			versions.append(regular,golden);
			box.append(versions);
		}
		function render(gold) {
			if (golden.getAttribute('aria-pressed') === String(gold)) return;
			regular.setAttribute('aria-pressed',String(!gold));
			golden.setAttribute('aria-pressed',String(gold));
			const old = gold ? item.before?.gold : item.before;
			const now = gold ? item.after?.gold : item.after;
			const next = document.createDocumentFragment();
			const link = version && location.protocol !== 'file:' ?
				location.origin + location.pathname + '#patch-' + version + '/' + item.id + (gold ? '/gold' : '') : '';
			if (old && now) {
				const before = face(old,'Было',now,'Стало',link,item.timewarp,priority);
				const after = face(now,'Стало',old,'Было',link,item.timewarp,priority);
				next.append(before,node('span','hp-arrow','➜'),after);
			} else {
				next.append(face(now || old,now ? 'Добавлено' : 'Убрано',null,null,link,item.timewarp,priority));
			}
			if (!old || !now) {
				const status = node('span',now ? 'hp-added' : 'hp-removed',now ? '+' : '−');
				status.title = now ? 'Добавлено' : 'Убрано';
				next.append(status);
			}
			pair.replaceChildren(next);
		}
		render(false);
		box.append(pair);
		return box;
	}
	function legend() {
		const note = node('div','hp-note');
		note.append(node('span','','Было → Стало'), node('span','hp-up','Усиление'),
			node('span','hp-down','Ослабление или новый текст'),node('span','hp-title','Новое название'));
		note.title = 'Нажмите на карту, чтобы увеличить.';
		return note;
	}
	// Classic Editor can separate consecutive shortcodes with whitespace or a line break.
	for (const entry of embeds) {
		let sibling = entry.previousSibling;
		while (sibling?.nodeType === Node.TEXT_NODE && !sibling.textContent.trim()) sibling = sibling.previousSibling;
		if (sibling?.nodeName === 'BR' && sibling.previousElementSibling?.classList.contains('hp-article')
			&& (sibling.previousSibling.nodeType === Node.ELEMENT_NODE || !sibling.previousSibling.textContent.trim())) {
			const br = sibling;
			sibling = br.previousElementSibling;
			br.remove();
		}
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
	const options = archive.querySelector('.hp-options').content;
	let observer;
	function show(block, cards, focus) {
		const version = block.closest('details').dataset.version;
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
		const normalize = value => value.toLowerCase().trim().replaceAll('ё','е');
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
		let results;
		function append() {
			const start = grid.childElementCount;
			const batch = document.createDocumentFragment();
			for (const item of results.slice(start,start + (observer ? 6 : results.length))) {
				if (!boxes.has(item)) boxes.set(item,comparison(item,version,item === results[0]));
				batch.append(boxes.get(item));
			}
			grid.append(batch);
			observer?.disconnect();
			if (grid.childElementCount < results.length) observer.observe(grid.lastElementChild);
		}
		if ('IntersectionObserver' in window) {
			observer = new IntersectionObserver(entries => {
				if (grid.isConnected && entries.some(e => e.isIntersecting && e.target === grid.lastElementChild)) append();
			},{rootMargin:'800px'});
		}
		function search() {
			const term = normalize(input.value);
			const hero = active.get('classes');
			const tribe = active.get('tribes');
			results = cards.filter((item,i) => (!hero || item.classes.includes(hero))
				&& (!tribe || item.tribes.includes(tribe) || (tribe !== 'none' && item.tribes.includes('all')))
				&& (!term || names[i].some(name => name.includes(term))));
			count.textContent = results.length ? '' : 'Карт не найдено';
			grid.replaceChildren();
			append();
		}
		input.oninput = search;
		const target = cards.find(card => card.id === focus?.id);
		if (target) input.value = (target.after || target.before).name;
		search();
		if (target) {
			while (!boxes.has(target) && grid.childElementCount < results.length) append();
			const box = boxes.get(target);
			if (focus.gold) box?.querySelector('.hp-versions button:last-child')?.click();
			box?.scrollIntoView({block:'center'});
		}
	}
	const find = archive.querySelector('.hp-find');
	const sourceLink = document.getElementById('hp-source');
	const controls = archive.querySelector('.hp-controls');
	const back = controls.querySelector('.hp-back');
	const heading = document.querySelector('.hp-banner h1');
	const title = heading.textContent;
	let selected;
	const cache = new Map();
	const pending = new WeakMap();
	let focus;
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
	async function load(row) {
		observer?.disconnect();
		find.onclick = null;
		const block = row.querySelector('.hp-cards');
		const version = row.dataset.version;
		pending.get(row)?.abort();
		pending.delete(row);
		block.replaceChildren();
		find.hidden = true;
		sourceLink.href = row.querySelector('.hp-original').href;
		sourceLink.textContent = 'О патче ↗';
		sourceLink.title = 'Открыть описание патча ' + version;
		sourceLink.hidden = false;
		const controller = new AbortController();
		pending.set(row,controller);
		const timer = setTimeout(() => controller.abort(),12000);
		block.textContent = 'Загрузка карт…';
		try {
			if (!cache.has(version)) {
				const response = await fetch(base + version + '.json?v=' + archive.dataset.revision, {signal: controller.signal, credentials: 'omit'});
				if (!response.ok) throw Error();
				const cards = await response.json();
				if (!Array.isArray(cards) || cards.length !== Number(row.dataset.count)) throw Error();
				cache.set(version,cards);
			}
			if (!row.open || pending.get(row) !== controller) return;
			const all = cache.get(version);
			const available = new Set(all.map(cardMode));
			for (const btn of modes) btn.hidden = !available.has(btn.dataset.hsMode);
			// The first releases predate the split into Standard and Wild.
			controls.querySelector('[data-hs-modes]').hidden = available.size < 2;
			const target = all.find(c => c.id === focus?.id);
			if (target) selectMode(cardMode(target));
			else if (!available.has(mode)) selectMode(available.has('standard') ? 'standard' : cardMode(all[0]));
			show(block,all.filter(c => cardMode(c) === mode),focus);
			focus = null;

		} catch {
			if (row.open && pending.get(row) === controller) block.replaceChildren(button('Не удалось загрузить карты. Повторить', () => load(row)));
		} finally {
			clearTimeout(timer);
		}
	}
	function fromHash() {
		const [hash,id,variant] = location.hash.split('/');
		const row = rows.find(item => '#' + item.id === hash);
		const previous = selected;
		if (previous) {
			observer?.disconnect();
			find.onclick = null;
			pending.get(previous)?.abort();
			pending.delete(previous);
			previous.querySelector('.hp-cards').replaceChildren();
			previous.open = false;
			previous.hidden = true;
		}
		selected = row;
		gallery.hidden = Boolean(row);
		controls.hidden = !row;
		sourceLink.hidden = !row;
		if (!row) {
			heading.textContent = title;
			const years = Array.from(gallery.querySelectorAll('.hs-exp-grid'));
			const origin = previous && gallery.querySelector('a[href="#' + previous.id + '"]');
			const year = years.find(group => '#' + group.id === hash) || origin?.closest('.hs-exp-grid') || years[0];
			for (const group of years) group.hidden = group !== year;
			for (const link of gallery.querySelectorAll('.hs-exp-years a')) {
				if (link.hash === '#' + year.id) link.setAttribute('aria-current','true');
				else link.removeAttribute('aria-current');
			}
			if (origin && year.contains(origin)) origin.focus();
			return;
		}
		heading.textContent = 'Патч ' + row.dataset.version;
		row.hidden = false;
		row.open = true;
		focus = id ? {row,id,gold:variant === 'gold'} : null;
		const supported = row.dataset.modes.split(' ');
		controls.querySelector('[data-hs-modes]').hidden = true;
		selectMode(supported.includes('bg') ? 'bg' : 'standard');
		load(row);
		back.focus({preventScroll:true});
		if (!id) heading.scrollIntoView({block:'start'});
	}
	for (const btn of modes) btn.onclick = () => {
		if (btn.dataset.hsMode === mode) return;
		focus = null;
		selectMode(btn.dataset.hsMode);
		load(selected);
	};
	back.onclick = () => {
		if (history.state?.patchTile) history.back();
		else {
			history.replaceState(null,'',location.pathname + location.search);
			fromHash();
		}
	};
	gallery.addEventListener('click', event => {
		const link = event.target.closest('a[href^="#patch-"],a[href^="#year-"]');
		if (!link || event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
		event.preventDefault();
		history.pushState({patchTile:link.hash.startsWith('#patch-')},'',link.hash);
		fromHash();
	});
	window.addEventListener('hashchange',fromHash);
	root.classList.add('hp-ready');
	for (const row of rows) row.hidden = true;
	fromHash();
})();
