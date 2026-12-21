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
	const gallery = root.querySelector('.hs-exp-grid');
	const base = location.protocol === 'file:' ? root.dataset.base : new URL(root.dataset.base,location.href).pathname;
	const modes = root.querySelectorAll('[data-mode]');
	const fields = {techLevel: 'Уровень', cost: 'Стоимость', attack: 'Атака', health: 'Здоровье', durability: 'Прочность', name: 'Название', text: 'Описание'};
	let mode = 'all';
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
	function face(data, caption, other, otherCaption, link) {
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
		image.loading = 'lazy';
		image.referrerPolicy = 'no-referrer';
		image.onerror = () => {
			const retry = button('↻', () => retry.replaceWith(face(data,caption,other,otherCaption,link)));
			retry.className = 'hp-retry';
			retry.title = 'Загрузить ещё раз. ' + title;
			retry.setAttribute('aria-label',retry.title);
			card.replaceWith(retry);
		};
		image.src = source(data);
		card.append(image);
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
					large.alt = original ? alt : describe(other, otherCaption);
					label.textContent = original ? title : otherCaption + ' · ' + other.name;
					swap.textContent = original ? otherCaption : caption;
				});
				actions.append(swap);
			}
			if (link) actions.append(clipboard('Ссылка','Скопировать ссылку на сравнение',link));
			actions.append(close);
			zoom.replaceChildren(large,label,legend(),actions);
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
	function comparison(item, version) {
		const box = node('article','hp-change');
		const name = (item.after || item.before).name;
		box.setAttribute('aria-label',name);
		box.dataset.game = item.mode;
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
				const before = face(old,'Было',now,'Стало',link);
				const after = face(now,'Стало',old,'Было',link);
				next.append(before,node('span','hp-arrow','➜'),after);
			} else {
				next.append(face(now || old,now ? 'Добавлено' : 'Убрано',null,null,link));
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
		note.title = 'Сравнение русских сборок, включая изменения перевода. Нажмите на карту, чтобы увеличить.';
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
		const more = button('Ещё карты',append);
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
		block.replaceChildren(toolbar,count,grid,more);
		let results, offset;
		function append() {
			for (const item of results.slice(offset,offset+12)) grid.append(comparison(item,version));
			offset += 12;
			more.hidden = offset >= results.length;
		}
		function search() {
			const term = input.value.toLowerCase().trim().replaceAll('ё','е');
			results = cards.filter(item => [item.before,item.after].some(side => side && side.name.toLowerCase().replaceAll('ё','е').includes(term)));
			count.textContent = results.length ? '' : 'Карт не найдено';
			grid.replaceChildren();
			offset = 0;
			append();
		}
		input.oninput = search;
		const target = cards.find(card => card.id === focus?.id);
		if (target) input.value = (target.after || target.before).name;
		search();
		if (target) {
			const box = grid.children[results.indexOf(target)];
			if (focus.gold) box?.querySelector('.hp-versions button:last-child')?.click();
			box?.scrollIntoView({block:'center'});
		}
	}
	const find = archive.querySelector('.hp-find');
	const sourceLink = document.getElementById('hp-source');
	const mobileMode = node('select','hp-mode');
	mobileMode.setAttribute('aria-label','Режим');
	for (const btn of modes) mobileMode.add(new Option(btn.textContent,btn.dataset.mode));
	mobileMode.onchange = () => filter(mobileMode.value);
	find.before(mobileMode);
	const controls = archive.querySelector('.hp-controls');
	const back = controls.querySelector('.hp-back');
	const heading = document.querySelector('.hp-banner h1');
	const title = heading.textContent;
	let selected;
	const cache = new Map();
	const pending = new WeakMap();
	let focus;
	async function load(row) {
		const block = row.querySelector('.hp-cards');
		const version = row.dataset.version;
		pending.get(row)?.abort();
		pending.delete(row);
		block.replaceChildren();
		find.hidden = true;
		sourceLink.href = row.querySelector('.hp-original').href;
		sourceLink.textContent = 'О патче ↗';
		sourceLink.title = 'Открыть описание патча ' + version + ' на сайте Blizzard';
		sourceLink.hidden = false;
		if (mode === 'arena' || !Number(row.dataset.count)) {
			const link = row.querySelector('.hp-original').cloneNode(true);
			link.className = 'hp-release';
			link.textContent = (mode === 'arena' ? 'Арена' : 'Исправления') + ' · ' + version + ' ↗';
			sourceLink.hidden = true;
			block.append(link);
			return;
		}
		const controller = new AbortController();
		pending.set(row,controller);
		const timer = setTimeout(() => controller.abort(),12000);
		block.textContent = 'Загрузка карт…';
		try {
			if (!cache.has(version)) {
				const response = await fetch(base + version + '.json', {signal: controller.signal, credentials: 'omit'});
				if (!response.ok) throw Error();
				const cards = await response.json();
				if (!Array.isArray(cards) || cards.length !== Number(row.dataset.count)) throw Error();
				cache.set(version,cards);
			}
			if (!row.open || pending.get(row) !== controller) return;
			const cards = cache.get(version).filter(c => mode === 'all' || c.mode === mode);
			if (cards.length) {
				show(block,cards,focus?.row === row ? focus : null);
				focus = null;
			}

		} catch {
			if (row.open && pending.get(row) === controller) block.replaceChildren(button('Не удалось загрузить карты. Повторить', () => load(row)));
		} finally {
			clearTimeout(timer);
		}
	}
	function filter(next) {
		mode = next;
		mobileMode.value = mode;
		for (const btn of modes) btn.setAttribute('aria-pressed',String(btn.dataset.mode === mode));
		load(selected);
	}
	function fromHash() {
		const [hash,id,variant] = location.hash.split('/');
		const row = rows.find(item => '#' + item.id === hash);
		const previous = selected;
		if (previous) {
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
			if (previous) gallery.querySelector('a[href="#' + previous.id + '"]')?.focus();
			return;
		}
		heading.textContent = 'Патч ' + row.dataset.version;
		row.hidden = false;
		row.open = true;
		focus = id ? {row,id,gold:variant === 'gold'} : null;
		const supported = row.dataset.modes.split(' ');
		for (const [index,btn] of modes.entries()) {
			btn.hidden = btn.dataset.mode === 'all' ? supported.length === 1 : !supported.includes(btn.dataset.mode);
			mobileMode.options[index].disabled = btn.hidden;
			mobileMode.options[index].hidden = btn.hidden;
		}
		mobileMode.hidden = supported.length < 2;
		filter(supported.length === 1 ? supported[0] : 'all');
		back.focus({preventScroll:true});
		if (!id) heading.scrollIntoView({block:'start'});
	}
	for (const btn of modes) btn.onclick = () => filter(btn.dataset.mode);
	back.onclick = () => {
		if (history.state?.patchTile) history.back();
		else {
			history.replaceState(null,'',location.pathname + location.search);
			fromHash();
		}
	};
	gallery.addEventListener('click', event => {
		const link = event.target.closest('a[href^="#patch-"]');
		if (!link || event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
		event.preventDefault();
		history.pushState({patchTile:true},'',link.hash);
		fromHash();
	});
	window.addEventListener('hashchange',fromHash);
	root.classList.add('hp-ready');
	for (const row of rows) row.hidden = true;
	fromHash();
})();
