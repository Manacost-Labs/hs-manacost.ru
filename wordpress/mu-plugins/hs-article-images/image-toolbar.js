/*
 * «Картинка в тексте»: the panel over a picture in the article editor. It replaces WordPress's four
 * alignment buttons with what an article needs: where the picture stands (beside the text, centred,
 * in a row), how wide it is as a share of the text column, and how a phone shows it. Everything is
 * stored as classes (images.css reads them on the site and here), so the markup stays an ordinary
 * <img> that revisions, the «Код» tab and older articles understand.
 *
 * «В ряд» on a paragraph that holds only pictures on one line lines them all up and gives each the
 * share that fits (two → ½, three → ⅓, more → ¼; shares already set stay when they fit); the paragraph
 * gets hs-img-row, so the row starts below pictures beside the text, and loses it as soon as it holds
 * text or fewer than two row pictures. Size and phone choices then apply to the whole row. «Alt» edits
 * the picture's description in place and is marked while the description is empty.
 *
 * Built with WordPress's own inline-toolbar helper, like the core image toolbar: same look,
 * positioning, Esc and Alt+F8. «Изменить» and «Удалить» are the core buttons.
 */
(function (tinymce) {
	'use strict';
	if (!tinymce) return;

	var SIZE_RE = /(^|\s)hs-img-w(25|33|50|75|100)(?=\s|$)/g;
	var PHONE_RE = /(^|\s)hs-img-m-(keep|stack)(?=\s|$)/g;
	var ALIGN_RE = /(^|\s)align(left|center|right|none)(?=\s|$)/g;
	// Shares that leave room beside a picture: for text wrapping around it, and for the next picture of a row.
	var FLOAT_SIZES = { 25: true, 33: true, 50: true };
	// A picture made to stand beside the text without a size gets this one when it is wider than half the column.
	var FLOAT_DEFAULT = '33';
	// The share a new row gets by its number of pictures (four and more: a quarter), and each share in %.
	var ROW_DEFAULT = { 2: '50', 3: '33' };
	var SHARE = { 25: 25, 33: 100 / 3, 50: 50 };
	var ROW_CLASS = /(^|\s)hs-img-row(?=\s|$)/g;
	var ALT_LABEL = 'Alt — описание картинки для поиска и незрячих читателей';
	var ALT_MISSING = 'Alt — описания нет: добавьте, что на картинке';

	function classes(node) {
		return ' ' + (node.className || '') + ' ';
	}

	function setClass(node, pattern, name) {
		var next = (node.className || '').replace(pattern, ' ').replace(/\s+/g, ' ').trim();
		if (name) next = (next ? next + ' ' : '') + name;
		if (next) node.className = next;
		else node.removeAttribute('class');
	}

	tinymce.PluginManager.add('hs_image_toolbar', function (editor) {
		var toolbar = null;
		var buttons = [];

		function isOwnImage(node) {
			if (!node || node.nodeName !== 'IMG') return false;
			if (editor.dom.getAttrib(node, 'data-mce-placeholder') || editor.dom.getAttrib(node, 'data-mce-object')) return false;
			// Text-height icons («Картинка в строке», game icons) and shortcode previews are not article pictures.
			if (/(^|\s)hs-inline-image(\s|$)/.test(node.className)) return false;
			return !editor.dom.getParent(node, '.wpview, [contenteditable="false"]');
		}

		function current() {
			var node = editor.selection.getNode();
			return isOwnImage(node) ? node : null;
		}

		// WordPress keeps the alignment on the caption box when the picture has a caption.
		function box(img) {
			return editor.dom.getParent(img, '.wp-caption') || img;
		}

		function place(img) {
			var match = /(^|\s)align(left|center|right)(\s|$)/.exec(box(img).className || '');
			return match ? match[2] : 'row';
		}

		function size(img) {
			var match = /(^|\s)hs-img-w(25|33|50|75|100)(\s|$)/.exec(img.className || '');
			return match ? match[2] : '';
		}

		function floats(where) {
			return where === 'left' || where === 'right';
		}

		/*
		 * Whether the phone choice changes anything, and what a phone shows without one: ¼ and ⅓ beside the
		 * text keep wrapping, everything else gets its own larger row (images.css). A pixel-sized picture
		 * that is centred or in a row looks the same on a phone either way.
		 */
		function phoneState(img) {
			var where = place(img);
			var width = size(img);
			if (width === '100' || (!width && !floats(where))) return null;
			var keepByDefault = floats(where) && (width === '25' || width === '33');
			var own = classes(img);
			if (own.indexOf(' hs-img-m-keep ') >= 0) return { keep: true, byDefault: keepByDefault };
			if (own.indexOf(' hs-img-m-stack ') >= 0) return { keep: false, byDefault: keepByDefault };
			return { keep: keepByDefault, byDefault: keepByDefault };
		}

		function isRowBlock(block) {
			return / hs-img-row /.test(classes(block));
		}

		/*
		 * The pictures of a paragraph that can be a row: it holds nothing but pictures, on one line. Text or a
		 * real line break (older articles stack pictures with <br>) means it is not a row.
		 */
		function picturesOf(block) {
			if ((block.textContent || '').replace(/[\s\u00a0\ufeff]/g, '')) return [];
			var breaks = Array.prototype.filter.call(block.getElementsByTagName('br'), function (node) {
				return !editor.dom.getAttrib(node, 'data-mce-bogus');
			});
			if (breaks.length) return [];
			return Array.prototype.filter.call(block.getElementsByTagName('img'), isOwnImage);
		}

		function rowOf(img) {
			var block = editor.dom.getParent(img, 'p');
			if (!block || editor.dom.getParent(img, '.wp-caption')) return [img];
			var all = picturesOf(block);
			return all.length > 1 && all.indexOf(img) >= 0 ? all : [img];
		}

		// Whether a paragraph marked as a row still is one: two or more pictures in a row, no text.
		function stillRow(block) {
			return picturesOf(block).filter(function (picture) {
				return place(picture) === 'row';
			}).length > 1;
		}

		/*
		 * A paragraph that is a row starts below pictures beside the text (hs-img-row in images.css). Only
		 * «В ряд» marks one; every other change can only unmark it.
		 */
		function syncRow(img, mark) {
			var block = editor.dom.getParent(img, 'p');
			if (!block) return;
			if (mark && stillRow(block)) setClass(block, ROW_CLASS, 'hs-img-row');
			else if (isRowBlock(block) && !stillRow(block)) setClass(block, ROW_CLASS, '');
		}

		// What a size or phone choice applies to: the whole row in a paragraph «В ряд» made, else the picture.
		function targets(img) {
			var block = editor.dom.getParent(img, 'p');
			if (place(img) !== 'row' || !block || !isRowBlock(block)) return [img];
			return rowOf(img).filter(function (picture) {
				return place(picture) === 'row';
			});
		}

		// Existing shares of a row are kept when they fit on one line together with the default for the rest.
		function rowShares(row) {
			var fallback = ROW_DEFAULT[row.length] || '25';
			var total = row.reduce(function (sum, picture) {
				return sum + SHARE[FLOAT_SIZES[size(picture)] ? size(picture) : fallback];
			}, 0);
			return row.map(function (picture) {
				return total <= 100.5 && FLOAT_SIZES[size(picture)] ? size(picture) : fallback;
			});
		}

		function columnWidth(img) {
			var block = editor.dom.getParent(img, 'p,li,td,div,blockquote') || editor.getBody();
			return block.clientWidth || editor.getBody().clientWidth || 0;
		}

		function change(fn) {
			var img = current();
			if (!img) return;
			editor.undoManager.transact(function () {
				fn(img);
			});
			editor.nodeChanged();
			if (toolbar) toolbar.reposition();
		}

		function setPlace(where) {
			change(function (img) {
				if (where === 'row') {
					var row = rowOf(img);
					var shares = row.length > 1 ? rowShares(row) : null;
					row.forEach(function (picture, index) {
						setClass(box(picture), ALIGN_RE, 'alignnone');
						if (shares) setClass(picture, SIZE_RE, 'hs-img-w' + shares[index]);
					});
					syncRow(img, true);
					return;
				}
				setClass(box(img), ALIGN_RE, 'align' + where);
				syncRow(img, false);
				if (!floats(where)) return;
				var width = size(img);
				// Text cannot wrap beside a picture that fills most of the column.
				if (width && !FLOAT_SIZES[width]) {
					setClass(img, SIZE_RE, 'hs-img-w' + FLOAT_DEFAULT);
				} else if (!width) {
					var shown = img.getBoundingClientRect().width;
					var column = columnWidth(img);
					if (column && shown > column / 2) setClass(img, SIZE_RE, 'hs-img-w' + FLOAT_DEFAULT);
				}
			});
		}

		function setSize(width) {
			change(function (img) {
				targets(img).forEach(function (picture) {
					setClass(picture, SIZE_RE, width ? 'hs-img-w' + width : '');
					// ¾ and the full width do not leave room for text beside the picture.
					if (width && !FLOAT_SIZES[width] && floats(place(picture))) setClass(box(picture), ALIGN_RE, 'aligncenter');
				});
			});
		}

		function setPhone(keep) {
			change(function (img) {
				targets(img).forEach(function (picture) {
					var state = phoneState(picture);
					if (!state) return;
					setClass(picture, PHONE_RE, keep === state.byDefault ? '' : 'hs-img-m-' + (keep ? 'keep' : 'stack'));
				});
			});
		}

		function hasAlt(img) {
			return !!(img.getAttribute('alt') || '').trim();
		}

		// The description in place: one field, Enter saves, one undo step.
		function editAlt() {
			var img = current();
			if (!img || !editor.windowManager) return;
			editor.windowManager.open({
				title: 'Описание картинки (alt)',
				body: [{
					type: 'textbox',
					name: 'alt',
					label: 'Что на картинке',
					value: img.getAttribute('alt') || '',
					size: 48
				}],
				onsubmit: function (event) {
					var text = String(event.data.alt || '').replace(/\s+/g, ' ').trim();
					editor.undoManager.transact(function () {
						img.setAttribute('alt', text);
					});
					editor.selection.select(img);
					editor.nodeChanged();
				}
			});
		}

		function track(update) {
			return function () {
				var self = this;
				buttons.push(function (img) {
					update(self, img);
				});
			};
		}

		[
			['left', 'dashicons-align-left', 'Слева — текст обтекает справа'],
			['center', 'dashicons-align-center', 'По центру — отдельной строкой'],
			['right', 'dashicons-align-right', 'Справа — текст обтекает слева'],
			['row', 'dashicons-align-none', 'В ряд — все картинки абзаца в одну строку']
		].forEach(function (item) {
			editor.addButton('hs_img_' + item[0], {
				icon: 'dashicon ' + item[1],
				tooltip: item[2],
				onclick: function () {
					setPlace(item[0]);
				},
				onPostRender: track(function (button, img) {
					button.active(place(img) === item[0]);
				})
			});
		});

		[
			['25', '¼', '¼ — четверть ширины текста'],
			['33', '⅓', '⅓ — треть ширины текста'],
			['50', '½', '½ — половина ширины текста'],
			['75', '¾', '¾ — три четверти ширины текста, отдельной строкой'],
			['100', '100%', '100% — во всю ширину текста, отдельной строкой'],
			['', 'px', 'px — исходный размер в пикселях, как при вставке']
		].forEach(function (item) {
			editor.addButton('hs_img_w' + (item[0] || 'px'), {
				text: item[1],
				tooltip: item[2],
				classes: 'hs-img-size',
				onclick: function () {
					setSize(item[0]);
				},
				onPostRender: track(function (button, img) {
					button.active(size(img) === item[0]);
				})
			});
		});

		[
			// The visible text starts each tooltip: TinyMCE makes the tooltip the button's accessible name.
			[true, 'dashicons-smartphone', 'как на ПК', 'Телефон: как на ПК — рядом с текстом или в ряд, как на компьютере'],
			[false, 'dashicons-smartphone', 'крупнее', 'Телефон: крупнее — отдельной строкой или по две в ряд']
		].forEach(function (item) {
			editor.addButton('hs_img_phone_' + (item[0] ? 'keep' : 'stack'), {
				icon: 'dashicon ' + item[1],
				text: item[2],
				tooltip: item[3],
				classes: 'hs-img-phone',
				onclick: function () {
					setPhone(item[0]);
				},
				onPostRender: track(function (button, img) {
					var state = phoneState(img);
					button.disabled(!state);
					button.active(!!state && state.keep === item[0]);
				})
			});
		});

		editor.addButton('hs_img_alt', {
			text: 'Alt',
			tooltip: ALT_LABEL,
			classes: 'hs-img-alt',
			onclick: editAlt,
			onPostRender: track(function (button, img) {
				var missing = !hasAlt(img);
				button.classes.toggle('hs-img-alt-missing', missing);
				// The tooltip is read from the settings when it opens; the name is set once at render.
				button.settings.tooltip = missing ? ALT_MISSING : ALT_LABEL;
				var node = button.getEl();
				if (node) node.setAttribute('aria-label', missing ? ALT_MISSING : ALT_LABEL);
			})
		});

		editor.once('preinit', function () {
			if (!editor.wp || !editor.wp._createToolbar) return;
			toolbar = editor.wp._createToolbar([
				'hs_img_left', 'hs_img_center', 'hs_img_right', 'hs_img_row', '|',
				'hs_img_w25', 'hs_img_w33', 'hs_img_w50', 'hs_img_w75', 'hs_img_w100', 'hs_img_wpx', '|',
				'hs_img_phone_keep', 'hs_img_phone_stack', '|',
				'hs_img_alt', 'wp_img_edit', 'wp_img_remove'
			]);
			toolbar.$el.addClass('hs-image-toolbar').attr('aria-label', 'Картинка в тексте');
		});

		editor.on('NodeChange', function (event) {
			var img = isOwnImage(event.element) ? event.element : null;
			if (!img) return;
			buttons.forEach(function (update) {
				update(img);
			});
		});

		/*
		 * A row paragraph that got text, lost pictures or got a line break is a row no more: the mark goes
		 * from the paragraph being edited, and from every paragraph when the article is saved.
		 */
		// `input` too: phone keyboards, autocorrect and pasted text change the paragraph without a keyup.
		editor.on('NodeChange keyup input', function (event) {
			var node = event.element || editor.selection.getNode();
			var block = node && editor.dom.getParent(node, 'p');
			if (block && isRowBlock(block) && !stillRow(block)) setClass(block, ROW_CLASS, '');
		});
		editor.on('PreProcess', function (event) {
			if (!event.node || !event.node.querySelectorAll) return;
			Array.prototype.forEach.call(event.node.querySelectorAll('p.hs-img-row'), function (block) {
				if (!stillRow(block)) setClass(block, ROW_CLASS, '');
			});
		});

		// Runs after the core image plugin, so this panel replaces its toolbar for article pictures.
		editor.on('wptoolbar', function (event) {
			if (toolbar && isOwnImage(event.element)) event.toolbar = toolbar;
		});

		/*
		 * Dragging a corner sets pixels; a share of the column would silently win over them. The share goes
		 * when the drag starts: the picture keeps its shown size in pixels, the outline follows the mouse, and
		 * the change belongs to the resize's own undo step (TinyMCE records it on ObjectResized).
		 */
		editor.on('ObjectResizeStart', function (event) {
			var img = event.target;
			if (!img || img.nodeName !== 'IMG' || !size(img)) return;
			var shown = img.getBoundingClientRect();
			var width = Math.round(event.width || shown.width);
			var height = Math.round(event.height || shown.height);
			if (width && height) {
				img.setAttribute('width', width);
				img.setAttribute('height', height);
			}
			// A caption box keeps its shown width until WordPress sets the new one when the drag ends.
			var caption = editor.dom.getParent(img, '.wp-caption');
			if (caption) caption.style.width = Math.round(caption.getBoundingClientRect().width) + 'px';
			setClass(img, SIZE_RE, '');
			Array.prototype.forEach.call(editor.getBody().querySelectorAll('.mce-clonedresizable'), function (ghost) {
				setClass(ghost, SIZE_RE, '');
			});
		});
	});
})(window.tinymce);
