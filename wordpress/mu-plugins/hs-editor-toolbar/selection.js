/*
 * Floating toolbar over selected text in the article editor: text and background colour, an icon (any
 * media-library image) before the text, clear formatting, card tooltips (card-tips.js: «Карта»,
 * «Карта БГ», «Герой», «Хрономальная карта», «Доп. карты БГ») and the two AI actions that work on a
 * selection («Заполнить карты», «Пунктуация и опечатки»). Bold, italic, strikethrough and link stay on
 * the main toolbar and their shortcuts (Ctrl+B, Ctrl+I, Ctrl+K).
 * Built with WordPress's own inline-toolbar helper, the one the image toolbar uses: same look,
 * positioning, Esc and Alt+F8.
 */
(function (tinymce) {
	'use strict';
	if (!tinymce) return;

	tinymce.PluginManager.add('hs_selection_toolbar', function (editor) {
		var toolbar = null;
		// «Картинка в строке» owns the media frame and the inline-image markup; the icon button reuses it.
		var iconOpener = function () {
			return document.querySelector('#wp-content-media-buttons .hs-inline-image-open');
		};

		editor.addButton('hs_icon_before', {
			icon: 'dashicon dashicons-format-image',
			tooltip: 'Значок перед текстом',
			onclick: function () {
				var opener = iconOpener();
				if (!opener) return;
				// The inline image goes where the selection starts.
				editor.selection.collapse(true);
				editor.nodeChanged();
				opener.click();
			}
		});

		// The AI buttons live in the «ИИ-помощник ▾» menu (hs-editor-ai); these only press them.
		var aiOpener = function (mode) {
			return document.querySelector('#wp-content-media-buttons .hs-editor-ai-open[data-mode="' + mode + '"]');
		};
		[['hs_ai_cards', 'cards', 'dashicons-index-card', 'ИИ: заполнить карты'], ['hs_ai_proofread', 'proofread', 'dashicons-editor-spellcheck', 'ИИ: пунктуация и опечатки']].forEach(function (item) {
			editor.addButton(item[0], {
				icon: 'dashicon ' + item[2],
				tooltip: item[3],
				onclick: function () {
					var opener = aiOpener(item[1]);
					if (opener) opener.click();
				}
			});
		});

		editor.once('preinit', function () {
			if (!editor.wp || !editor.wp._createToolbar) return;
			var buttons = ['forecolor', 'backcolor', '|'];
			if (iconOpener()) buttons.push('hs_icon_before');
			buttons.push('removeformat');
			// Phones get one «Подсказка» button (the search with a kind chooser): the toolbar stays one row.
			// Checked once when the editor starts; rotating the phone keeps the layout.
			var narrow = window.matchMedia && window.matchMedia('(max-width: 600px)').matches;
			var tips = (narrow ? ['hs_tip_menu'] : ['hs_tip_card', 'hs_tip_bg', 'hs_tip_hero', 'hs_tip_timewarp', 'hs_tip_extra']).filter(function (name) {
				return Boolean(editor.buttons && editor.buttons[name]);
			});
			if (tips.length) buttons.push.apply(buttons, ['|'].concat(tips));
			if (aiOpener('cards')) buttons.push('|', 'hs_ai_cards', 'hs_ai_proofread');
			toolbar = editor.wp._createToolbar(buttons);
			toolbar.$el.addClass('hs-selection-toolbar').attr('aria-label', 'Оформление выделенного текста');
		});

		editor.on('wptoolbar', function (event) {
			// Images, links and shortcode previews keep their own toolbars.
			if (!toolbar || event.toolbar || event.collapsed || editor.readonly || (window.wpLink && window.wpLink.modalOpen)) return;
			var node = event.element;
			if (!node || node.nodeName === 'IMG' || editor.dom.getParent(node, '.wpview, [contenteditable="false"]')) return;
			var range = editor.selection.getRng();
			if (!range || !range.toString().trim()) return;
			event.toolbar = toolbar;
			event.selection = range;
		});
	});
})(window.tinymce);
