/*
 * Card tooltips from the floating toolbar over selected text: «Карта», «Карта БГ», «Герой»,
 * «Хрономальная карта» and «Доп. карты БГ» (аксессуары, аномалии, тёмные дары, компаньоны…).
 * A button opens a small search under the selection, already filled with the selected words; the card
 * picked wraps the selection: [hs_card id="…"]текст[/hs_card] or [hs_bg id="…"]текст[/hs_bg]. HS Smart
 * Tooltip draws the hover card and the marker before the name (hero frame, crown, bloodstone, hourglass,
 * chronum price), so the author keeps their own wording («Сточной крысой») and only picks the card.
 *
 * Search: HS Smart Tooltip's own client catalogue for Battlegrounds (window.HSTooltipSearch, the file
 * HSTooltipAdmin.bgsCatalogUrl) and its AJAX search for constructed cards (hs_tooltip_search). The
 * timewarp list and the marker images come from the editor settings (hs_card_tips, hs-editor-toolbar.php).
 */
(function (tinymce) {
	'use strict';
	if (!tinymce) return;

	// Square card art (~10 KB) for the result thumbnails, the same for constructed and Battlegrounds ids.
	var ART = 'https://art.hearthstonejson.com/v1/256x/';
	var CARD_ID = /^[A-Za-z0-9_]{1,64}$/;
	var TYPE_LABELS = {
		MINION: 'Существо',
		SPELL: 'Заклинание',
		BATTLEGROUND_SPELL: 'Заклинание таверны',
		HERO: 'Герой',
		BATTLEGROUND_TRINKET: 'Аксессуар',
		BATTLEGROUND_ANOMALY: 'Аномалия',
		BATTLEGROUND_QUEST_REWARD: 'Награда за задание'
	};
	var BG_CARDS = ['MINION', 'SPELL', 'BATTLEGROUND_SPELL'];
	var ALL_BG = null; // any type

	tinymce.PluginManager.add('hs_card_tips', function (editor) {
		var config = editor.getParam('hs_card_tips') || {};
		var markers = config.markers || {};
		var chronum = config.chronum || {};
		var timewarp = config.timewarp || {};
		var KINDS = {
			card: { button: 'hs_tip_card', short: 'Карта', title: 'Карта', tooltip: 'Подсказка: карта', icon: config.cardIcon, tag: 'hs_card' },
			bg: { button: 'hs_tip_bg', short: 'Карта БГ', title: 'Карта Полей сражений', tooltip: 'Подсказка: карта Полей сражений', icon: config.bgIcon, tag: 'hs_bg', types: BG_CARDS },
			hero: { button: 'hs_tip_hero', short: 'Герой', title: 'Герой Полей сражений', tooltip: 'Подсказка: герой Полей сражений', icon: markers.hero, tag: 'hs_bg', types: ['HERO'] },
			timewarp: { button: 'hs_tip_timewarp', short: 'Хрономальная', title: 'Хрономальная карта', tooltip: 'Подсказка: хрономальная карта', icon: chronum[1], tag: 'hs_bg', timewarp: true },
			extra: {
				button: 'hs_tip_extra', short: 'Доп. карта', title: 'Доп. карта Полей сражений', tooltip: 'Подсказка: аксессуар, аномалия, тёмный дар, компаньон', icon: markers.trinket, tag: 'hs_bg',
				subs: [
					{ key: 'trinket', label: 'Аксессуар', types: ['BATTLEGROUND_TRINKET'] },
					{ key: 'anomaly', label: 'Аномалия', types: ['BATTLEGROUND_ANOMALY'] },
					{ key: 'dark_gift', label: 'Тёмный дар', types: ALL_BG, attr: true },
					{ key: 'companion', label: 'Компаньон', types: ALL_BG, attr: true },
					{ key: 'other', label: 'Другое', types: ['BATTLEGROUND_QUEST_REWARD', 'BATTLEGROUND_SPELL', 'SPELL'] }
				]
			}
		};
		var picker = null;

		function admin() {
			return window.HSTooltipAdmin && window.HSTooltipAdmin.ajaxUrl ? window.HSTooltipAdmin : null;
		}

		// Every button needs HS Smart Tooltip on the screen; the Battlegrounds ones also its local search.
		function available(kind) {
			var settings = admin();
			if (!settings || !KINDS[kind].icon) return false;
			if (kind === 'card') return Boolean(settings.nonce);
			if (kind === 'timewarp' && !Object.keys(timewarp).length) return false;
			return Boolean(window.HSTooltipSearch && settings.bgsCatalogUrl);
		}

		var offered = Object.keys(KINDS).filter(available);
		offered.forEach(function (kind) {
			editor.addButton(KINDS[kind].button, {
				image: KINDS[kind].icon,
				tooltip: KINDS[kind].tooltip,
				classes: 'hs-tip-button',
				onclick: function () {
					open(kind);
				}
			});
		});
		// On a phone the five buttons would wrap the floating toolbar onto a second row, which WordPress
		// positions as if it were one row, over the selected words: there one «Подсказка» button opens the
		// search with the kind chooser on top. (A TinyMCE menu would take the focus and hide the toolbar.)
		if (offered.length) {
			editor.addButton('hs_tip_menu', {
				image: KINDS[offered[0]].icon,
				tooltip: 'Подсказка к карте',
				classes: 'hs-tip-button hs-tip-menu',
				onclick: function () {
					open(offered[0], true);
				}
			});
		}

		// ---------- Battlegrounds catalogue (loaded once, on the first search) ----------
		var bgIndex = {};
		function bgRender(id) {
			var key = /^\d+$/.test(id) ? bgIndex[id] : id;
			var hash = bgIndex[key];
			if (!/^[\w]{2,40}$/.test(key) || !/^g?[a-f0-9]{12}$/.test(hash)) return '';
			return 'https://api.hs-manacost.ru/v1/renders/' + key + '/' +
				(hash.length === 13 ? 'golden' : 'normal') + '_256.webp?v=' + hash.slice(-12);
		}
		var catalog = null;
		var catalogPromise = null;
		function bgCatalog() {
			if (catalog) return Promise.resolve(catalog);
			if (!catalogPromise) {
				if (config.bgIndex) {
					window.fetch(config.bgIndex, { credentials: 'same-origin' })
						.then(function (response) { return response.ok ? response.json() : {}; })
						.then(function (data) { bgIndex = data || {}; })
						.catch(function () {});
				}
				catalogPromise = window.fetch(admin().bgsCatalogUrl, { credentials: 'same-origin', cache: 'force-cache' })
					.then(function (response) {
						if (!response.ok) throw new Error('catalog ' + response.status);
						return response.json();
					})
					.then(function (source) {
						catalog = window.HSTooltipSearch.buildBgCatalog(source);
						return catalog;
					})
					.catch(function (error) {
						catalogPromise = null;
						throw error;
					});
			}
			return catalogPromise;
		}

		// Russian endings: «Сточной крысой» finds «Сточная крыса» by the stems «сточн крыс».
		function stems(term) {
			return term.split(/\s+/).map(function (word) {
				var letters = Array.from(word);
				return letters.length > 5 ? letters.slice(0, -2).join('') : letters.length > 3 ? letters.slice(0, -1).join('') : word;
			}).join(' ');
		}

		function searchBg(term, filter) {
			return bgCatalog().then(function (all) {
				var scope = all.filter(filter);
				var found = window.HSTooltipSearch.search(scope, term, 8);
				if (!found.length && term.trim()) found = window.HSTooltipSearch.search(scope, stems(term), 8);
				return found.map(function (card) {
					return { id: String(card.id), name: card.name, type: card.type, tech: card.tech, render: bgRender(card.id), img: card.img || '' };
				});
			});
		}

		function searchCards(term) {
			var settings = admin();
			function ask(query) {
				var url = settings.ajaxUrl + '?' + new URLSearchParams({ action: 'hs_tooltip_search', nonce: settings.nonce, term: query }).toString();
				return window.fetch(url, { credentials: 'same-origin' })
					.then(function (response) {
						// An expired nonce answers -1 / 403: that is «поиск недоступен», not «ничего не нашлось».
						if (!response.ok) throw new Error('search ' + response.status);
						return response.json();
					})
					.then(function (body) {
						if (!body || !body.success || !Array.isArray(body.data)) throw new Error('search');
						return body.data;
					});
			}
			return ask(term).then(function (found) {
				return found.length || !term.trim() ? found : ask(stems(term));
			});
		}

		function search(state) {
			var term = state.input.value.trim();
			var kind = KINDS[state.kind];
			if (Array.from(term).length < 2) return Promise.resolve([]);
			if (state.kind === 'card') return searchCards(term);
			var sub = kind.subs ? kind.subs[state.sub] : null;
			var types = sub ? sub.types : kind.types;
			return searchBg(term, function (card) {
				if (kind.timewarp) return Object.prototype.hasOwnProperty.call(timewarp, String(card.id));
				return !types || types.indexOf(card.type) !== -1;
			});
		}

		// ---------- the picker ----------
		function element(tag, className, text) {
			var node = document.createElement(tag);
			if (className) node.className = className;
			if (text) node.textContent = text;
			return node;
		}

		function build() {
			var root = element('div', 'hs-card-tip');
			root.id = 'hs-card-tip';
			root.setAttribute('role', 'dialog');
			root.hidden = true;
			var head = element('div', 'hs-card-tip__head');
			var icon = element('img', 'hs-card-tip__icon');
			icon.alt = '';
			var title = element('strong', 'hs-card-tip__title');
			title.id = 'hs-card-tip-title';
			root.setAttribute('aria-labelledby', title.id);
			var close = element('button', 'hs-card-tip__close');
			close.type = 'button';
			close.setAttribute('aria-label', 'Закрыть');
			close.innerHTML = '<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>';
			head.append(icon, title, close);
			var kinds = element('div', 'hs-card-tip__subs hs-card-tip__kinds');
			kinds.setAttribute('role', 'group');
			kinds.setAttribute('aria-label', 'Что за карта');
			var subs = element('div', 'hs-card-tip__subs');
			subs.setAttribute('role', 'group');
			subs.setAttribute('aria-label', 'Вид карты');
			var input = element('input', 'hs-card-tip__search');
			input.type = 'search';
			input.autocomplete = 'off';
			input.spellcheck = false;
			input.placeholder = 'Название карты';
			input.setAttribute('role', 'combobox');
			input.setAttribute('aria-autocomplete', 'list');
			input.setAttribute('aria-expanded', 'false');
			input.setAttribute('aria-controls', 'hs-card-tip-list');
			input.setAttribute('aria-label', 'Найти карту');
			var list = element('ul', 'hs-card-tip__list');
			list.id = 'hs-card-tip-list';
			list.setAttribute('role', 'listbox');
			list.setAttribute('aria-label', 'Найденные карты');
			var status = element('p', 'hs-card-tip__status');
			status.setAttribute('role', 'status');
			var hint = element('p', 'hs-card-tip__hint', '↑ ↓ — выбор · Enter — вставить · Esc — закрыть');
			root.append(head, kinds, subs, input, list, status, hint);
			document.body.append(root);

			var state = { root: root, icon: icon, title: title, kinds: kinds, subs: subs, input: input, list: list, status: status, kind: 'card', sub: 0, items: [], active: -1, sequence: 0, timer: 0, range: null, html: '' };

			close.addEventListener('click', function () { hide(true); });
			input.addEventListener('input', function () { schedule(state); });
			input.addEventListener('keydown', function (event) {
				if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
					event.preventDefault();
					if (!state.items.length) return;
					var step = event.key === 'ArrowDown' ? 1 : -1;
					activate(state, (state.active + step + state.items.length) % state.items.length);
				} else if (event.key === 'Enter') {
					event.preventDefault();
					if (state.active >= 0) insert(state.items[state.active]);
				}
			});
			root.addEventListener('keydown', function (event) {
				if (event.key === 'Escape') {
					event.preventDefault();
					event.stopPropagation();
					hide(true);
				}
			});
			list.addEventListener('mousedown', function (event) {
				// Keep the focus in the search field while a card is clicked.
				event.preventDefault();
			});
			list.addEventListener('click', function (event) {
				var option = event.target.closest('.hs-card-tip__option');
				if (option) insert(state.items[Number(option.getAttribute('data-index'))]);
			});
			kinds.addEventListener('click', function (event) {
				var button = event.target.closest('.hs-card-tip__sub');
				if (button) show(state, button.getAttribute('data-kind'));
			});
			subs.addEventListener('click', function (event) {
				var button = event.target.closest('.hs-card-tip__sub');
				// A refused selection stays refused: a sub-kind must not start a search.
				if (!button || input.disabled) return;
				state.sub = Number(button.getAttribute('data-sub'));
				Array.prototype.forEach.call(subs.children, function (node) {
					node.setAttribute('aria-pressed', String(node === button));
				});
				input.focus();
				schedule(state, true);
			});
			document.addEventListener('mousedown', function (event) {
				if (!root.hidden && !root.contains(event.target)) hide(false);
			}, true);
			['resize', 'scroll'].forEach(function (type) {
				window.addEventListener(type, function () { if (!root.hidden) place(state); }, true);
			});
			return state;
		}

		function schedule(state, now) {
			window.clearTimeout(state.timer);
			state.timer = window.setTimeout(function () { run(state); }, now ? 0 : (state.kind === 'card' ? 250 : 120));
		}

		function run(state) {
			var sequence = ++state.sequence;
			state.status.textContent = 'Ищем…';
			search(state).then(function (items) {
				if (sequence !== state.sequence) return;
				render(state, items);
			}).catch(function () {
				if (sequence !== state.sequence) return;
				render(state, []);
				state.status.textContent = 'Поиск сейчас недоступен. Подсказку можно вставить во вкладке «Код».';
			});
		}

		function meta(state, item) {
			if (state.kind === 'card') return '';
			var parts = [TYPE_LABELS[item.type] || ''];
			if (item.tech && BG_CARDS.indexOf(item.type) !== -1 && !timewarp[item.id]) parts.push(item.tech + '-й уровень таверны');
			return parts.filter(Boolean).join(' · ');
		}

		function marker(state, item) {
			if (state.kind === 'card') return '';
			var sub = KINDS[state.kind].subs ? KINDS[state.kind].subs[state.sub] : null;
			if (sub && sub.attr) return markers[sub.key] || '';
			if (timewarp[item.id]) return chronum[timewarp[item.id]] || '';
			if (item.type === 'HERO') return markers.hero || '';
			if (item.type === 'BATTLEGROUND_TRINKET') return markers.trinket || '';
			if (item.type === 'BATTLEGROUND_ANOMALY') return markers.anomaly || '';
			return '';
		}

		function render(state, items) {
			state.items = items.filter(function (item) { return CARD_ID.test(String(item.id)); });
			state.list.textContent = '';
			state.items.forEach(function (item, index) {
				var option = element('li', 'hs-card-tip__option');
				option.id = 'hs-card-tip-option-' + index;
				option.setAttribute('role', 'option');
				option.setAttribute('data-index', String(index));
				var art = element('img', 'hs-card-tip__art');
				art.alt = '';
				art.loading = 'lazy';
				art.addEventListener('error', function () {
					if (art.dataset.backup) {
						art.src = art.dataset.backup;
						delete art.dataset.backup;
						return;
					}
					art.removeAttribute('src');
					art.classList.add('is-missing');
				});
				var legacy = ART + encodeURIComponent(String(item.id)) + '.jpg';
				if (/^\d+$/.test(String(item.id)) && item.img) {
					if (/^https:\/\/api\.kolodahearthstone\.com\//.test(item.img)) {
						legacy = '/?hs_tooltip_img=' + encodeURIComponent(item.img);
					} else if (/^(?:https:\/\/(?:(?:test\.)?hs-manacost\.ru|hs-manacost\.com))?\/wp-content\/uploads\//.test(item.img)) {
						legacy = item.img;
					}
				}
				if (/^https:\/\/api\.hs-manacost\.ru\/v1\/renders\/[\w]+\/(?:normal_256\.webp\?v=[a-f0-9]{12}(?:#frame404)?|golden_256\.webp\?v=[a-f0-9]{12})$/.test(item.render)) {
					art.dataset.backup = legacy;
					art.src = item.render;
				} else {
					art.src = legacy;
				}
				var text = element('span', 'hs-card-tip__text');
				var name = element('span', 'hs-card-tip__name');
				var mark = marker(state, item);
				if (mark) {
					var markImage = element('img', 'hs-card-tip__mark');
					markImage.alt = '';
					markImage.src = mark;
					name.append(markImage);
				}
				name.append(document.createTextNode(item.name));
				text.append(name);
				var info = meta(state, item);
				if (info) text.append(element('span', 'hs-card-tip__meta', info));
				option.append(art, text);
				state.list.append(option);
			});
			state.input.setAttribute('aria-expanded', String(state.items.length > 0));
			state.status.textContent = state.items.length ? '' : (Array.from(state.input.value.trim()).length < 2 ? 'Введите название карты.' : 'Ничего не нашлось — попробуйте начало названия.');
			activate(state, state.items.length ? 0 : -1);
			place(state);
		}

		function activate(state, index) {
			state.active = index;
			Array.prototype.forEach.call(state.list.children, function (option, position) {
				option.setAttribute('aria-selected', String(position === index));
			});
			if (index >= 0) {
				state.input.setAttribute('aria-activedescendant', 'hs-card-tip-option-' + index);
				state.list.children[index].scrollIntoView({ block: 'nearest' });
			} else {
				state.input.removeAttribute('aria-activedescendant');
			}
		}

		// Under the selection (over it when there is no room below), inside the window.
		function place(state) {
			var root = state.root;
			var frame = editor.iframeElement ? editor.iframeElement.getBoundingClientRect() : { left: 0, top: 0 };
			var rect = state.range && state.range.getBoundingClientRect ? state.range.getBoundingClientRect() : null;
			var anchor = rect ? { left: frame.left + rect.left, top: frame.top + rect.top, bottom: frame.top + rect.bottom } : { left: frame.left + 16, top: frame.top + 16, bottom: frame.top + 16 };
			var width = root.offsetWidth;
			var height = root.offsetHeight;
			var left = Math.min(Math.max(8, anchor.left), window.innerWidth - width - 8);
			var top = anchor.bottom + 10;
			if (top + height > window.innerHeight - 8 && anchor.top - height - 10 > 8) top = anchor.top - height - 10;
			root.style.left = Math.max(8, left) + 'px';
			root.style.top = Math.max(8, Math.min(top, window.innerHeight - height - 8)) + 'px';
		}

		// Markup a tooltip label keeps on the site (hs_smart_tooltip_allowed_label_tags()); anything else —
		// a link, an inline icon — would vanish from the published article, so such a selection is refused.
		var LABEL_TAGS = ['STRONG', 'B', 'EM', 'I', 'U', 'S', 'MARK', 'SMALL', 'SUB', 'SUP', 'SPAN', 'BR'];
		// A paired tooltip; a self-closing [hs_card … /] is not the start of one.
		var TOOLTIP = /\[(hs_card|hs_bg)\b(?:[^\]\/]|\/(?!\]))*\][\s\S]*?\[\/\1\]/g;

		// A selection dragged past the end of a line ends just after its <br> (or starts just before one):
		// the line break stays out, or replacing the selection would glue the two lines together.
		function trimBreaks(range) {
			var end = range.endContainer;
			var before = end.nodeType === 3 ? (range.endOffset === 0 ? end.previousSibling : null) : end.childNodes[range.endOffset - 1];
			if (before && before.nodeName === 'BR') range.setEndBefore(before);
			var start = range.startContainer;
			var after = start.nodeType === 3 ? (range.startOffset === start.length ? start.nextSibling : null) : start.childNodes[range.startOffset];
			if (after && after.nodeName === 'BR' && !range.collapsed) range.setStartAfter(after);
			return range;
		}

		// WordPress pairs an opening [hs_card …] without its own closing tag with the next [/hs_card] anywhere
		// later in the post: after such a tag, a new [hs_card]…[/hs_card] would close the old one instead.
		function unclosedBefore(range, tag) {
			var head = editor.getDoc().createRange();
			head.setStart(editor.getBody(), 0);
			head.setEnd(range.startContainer, range.startOffset);
			// An escaped [[hs_card …]] still pairs with a later [/hs_card] in WordPress, so it counts too.
			var pattern = new RegExp('\\[' + tag + '(?![\\w-])[^\\]]*?(\\/)?\\]|\\[\\/' + tag + '\\]', 'g');
			var open = false;
			var match;
			var text = head.toString();
			while ((match = pattern.exec(text))) {
				// A closing tag ends the open one; a self-closing tag leaves it open (WordPress folds it into
				// the label and still pairs the opener with the next closing tag).
				if (match[0].charAt(1) === '/') open = false;
				else if (!match[1]) open = true;
			}
			return open;
		}

		// The selection must be words of one paragraph, outside other card tooltips and shortcode tags.
		function refusal(range, tag) {
			var dom = editor.dom;
			var start = dom.getParent(range.startContainer, dom.isBlock, editor.getBody());
			var end = dom.getParent(range.endContainer, dom.isBlock, editor.getBody());
			if (!start || start !== end) return 'Выделите слова внутри одного абзаца.';
			var selected = range.toString();
			if (/[[\]]/.test(selected)) return 'В выделении есть шорткод. Выделите только слова или поправьте его во вкладке «Код».';
			var foreign = Array.prototype.some.call(range.cloneContents().querySelectorAll('*'), function (node) {
				return LABEL_TAGS.indexOf(node.nodeName) === -1;
			});
			// Words wholly inside a link are fine: the link stays around the shortcode.
			if (foreign) return 'В выделении есть ссылка, картинка или другое оформление — на сайте они пропали бы из подсказки. Выделите только слова.';
			var before = editor.getDoc().createRange();
			before.setStart(start, 0);
			before.setEnd(range.startContainer, range.startOffset);
			var offset = before.toString().length;
			var text = start.textContent;
			// Inside a shortcode tag («id="BG19_010"]Сточ»): an unclosed «[» before the selection.
			var head = text.slice(0, offset);
			if (head.lastIndexOf('[') > head.lastIndexOf(']')) return 'Выделение задевает шорткод. Выделите только слова.';
			// Inside the label of a paired [hs_card]…[/hs_card] or [hs_bg]…[/hs_bg]; self-closing tags don't count.
			var stop = offset + selected.length;
			var match;
			TOOLTIP.lastIndex = 0;
			while ((match = TOOLTIP.exec(text))) {
				if (offset < match.index + match[0].length && stop > match.index) return 'Этот текст уже внутри подсказки. Поправьте её во вкладке «Код».';
			}
			if (unclosedBefore(range, tag)) return 'Выше в статье есть [' + tag + ' …] без закрывающего [/' + tag + ']: новая подсказка закрыла бы его. Во вкладке «Код» добавьте [/' + tag + '] после его подписи или замените «]» на « /]».';
			return '';
		}

		function open(kind, choose) {
			var current = editor.selection.getRng();
			if (!current || current.collapsed || !current.toString().trim()) return;
			var range = trimBreaks(current.cloneRange());
			editor.selection.setRng(range);
			if (!picker) picker = build();
			var state = picker;
			state.range = range.cloneRange();
			state.html = editor.selection.getContent();
			state.words = range.toString().replace(/\s+/g, ' ').trim();
			state.kinds.textContent = '';
			state.kinds.hidden = !choose;
			if (choose) {
				offered.forEach(function (item) {
					var button = element('button', 'button hs-card-tip__sub', KINDS[item].short);
					button.type = 'button';
					button.setAttribute('data-kind', item);
					var image = element('img', 'hs-card-tip__mark');
					image.alt = '';
					image.src = KINDS[item].icon;
					button.prepend(image);
					state.kinds.append(button);
				});
			}
			state.root.hidden = false;
			show(state, kind);
		}

		// One kind of card in the open search: title, sub-kinds, refusal for its tag, results.
		function show(state, kind) {
			var config = KINDS[kind];
			if (!config) return;
			// A search still running for the previous kind must not fill this one (it could be refused).
			state.sequence++;
			window.clearTimeout(state.timer);
			state.kind = kind;
			state.sub = 0;
			Array.prototype.forEach.call(state.kinds.children, function (node) {
				node.setAttribute('aria-pressed', String(node.getAttribute('data-kind') === kind));
			});
			state.root.setAttribute('data-kind', kind);
			state.icon.src = config.icon;
			state.title.textContent = config.title;
			state.subs.textContent = '';
			state.subs.hidden = !config.subs;
			(config.subs || []).forEach(function (sub, index) {
				var button = element('button', 'button hs-card-tip__sub', sub.label);
				button.type = 'button';
				button.setAttribute('data-sub', String(index));
				button.setAttribute('aria-pressed', String(index === 0));
				if (markers[sub.key]) {
					var image = element('img', 'hs-card-tip__mark');
					image.alt = '';
					image.src = markers[sub.key];
					button.prepend(image);
				}
				state.subs.append(button);
			});
			var problem = refusal(state.range, config.tag);
			state.input.disabled = Boolean(problem);
			// Switching the kind starts again from the selected words.
			state.input.value = problem ? '' : state.words;
			render(state, []);
			place(state);
			if (problem) {
				state.status.textContent = problem;
				state.root.querySelector('.hs-card-tip__close').focus();
				return;
			}
			state.input.focus();
			state.input.select();
			schedule(state, true);
		}

		function hide(refocus) {
			if (!picker || picker.root.hidden) return;
			picker.sequence++;
			window.clearTimeout(picker.timer);
			picker.root.hidden = true;
			if (refocus) {
				editor.focus();
				if (picker.range) editor.selection.setRng(picker.range);
			}
		}

		function insert(item) {
			var state = picker;
			if (!state || state.input.disabled || !item || !CARD_ID.test(String(item.id))) return;
			var config = KINDS[state.kind];
			var sub = config.subs ? config.subs[state.sub] : null;
			var attrs = ' id="' + item.id + '"' + (sub && sub.attr ? ' kind="' + sub.key + '"' : '');
			var range = state.range;
			hide(false);
			editor.focus();
			editor.selection.setRng(range);
			// Spaces at the edges of the selection (a double-click takes the next one) stay outside: the site
			// trims the label, and «Лирой [/hs_card]и» would read «Лиройи».
			var parts = /^((?:\s|&nbsp;)*)([\s\S]*?)((?:\s|&nbsp;)*)$/.exec(state.html);
			editor.undoManager.transact(function () {
				editor.selection.setContent(parts[1] + '[' + config.tag + attrs + ']' + parts[2] + '[/' + config.tag + ']' + parts[3]);
			});
			editor.nodeChanged();
		}

		// A click back into the article closes the search; the author's new selection stays.
		editor.on('mousedown', function () {
			hide(false);
		});

		editor.on('remove', function () {
			if (picker) picker.root.remove();
		});
	});
})(window.tinymce);
