/*
 * «Картинка в тексте»: the panel over a picture in the article editor. It replaces WordPress's four
 * alignment buttons with what an article needs: where the picture stands (beside the text, centred,
 * in a row), how wide it is as a share of the text column, and how a phone shows it. Everything is
 * stored as classes (images.css reads them on the site and here), so the markup stays an ordinary
 * <img> that revisions, the «Код» tab and older articles understand.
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
	var FLOAT_SIZES = { 25: true, 33: true, 50: true };
	// A picture made to stand beside the text without a size gets this one when it is wider than half the column.
	var FLOAT_DEFAULT = '33';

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
				setClass(box(img), ALIGN_RE, 'align' + (where === 'row' ? 'none' : where));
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
				setClass(img, SIZE_RE, width ? 'hs-img-w' + width : '');
				// ¾ and the full width do not leave room for text beside the picture.
				if (width && !FLOAT_SIZES[width] && floats(place(img))) setClass(box(img), ALIGN_RE, 'aligncenter');
			});
		}

		function setPhone(keep) {
			change(function (img) {
				var state = phoneState(img);
				if (!state) return;
				setClass(img, PHONE_RE, keep === state.byDefault ? '' : 'hs-img-m-' + (keep ? 'keep' : 'stack'));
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
			['row', 'dashicons-align-none', 'В ряд — с соседними картинками в одной строке']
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

		editor.once('preinit', function () {
			if (!editor.wp || !editor.wp._createToolbar) return;
			toolbar = editor.wp._createToolbar([
				'hs_img_left', 'hs_img_center', 'hs_img_right', 'hs_img_row', '|',
				'hs_img_w25', 'hs_img_w33', 'hs_img_w50', 'hs_img_w75', 'hs_img_w100', 'hs_img_wpx', '|',
				'hs_img_phone_keep', 'hs_img_phone_stack', '|',
				'wp_img_edit', 'wp_img_remove'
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
			if (event.width && event.height) {
				img.setAttribute('width', Math.round(event.width));
				img.setAttribute('height', Math.round(event.height));
			}
			setClass(img, SIZE_RE, '');
			Array.prototype.forEach.call(editor.getBody().querySelectorAll('.mce-clonedresizable'), function (ghost) {
				setClass(ghost, SIZE_RE, '');
			});
		});
	});
})(window.tinymce);
