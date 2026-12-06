/*
 * «Значки Hearthstone»: a toolbar panel with class, stat, rarity and Battlegrounds icons in place of the
 * emoticons. A click puts the icon into the text as an inline image (.hs-inline-image), the same markup
 * «Картинка в строке» inserts, so the site shows it at the height of the text.
 * The catalogue comes from the editor settings (hs_game_icons), built in hs-editor-toolbar.php.
 */
(function (tinymce) {
	'use strict';
	if (!tinymce) return;

	tinymce.PluginManager.add('hs_game_icons', function (editor) {
		var groups = editor.getParam('hs_game_icons') || [];
		if (!groups.length) return;
		var escape = tinymce.DOM.encode;

		function panelHtml() {
			return '<div class="hs-game-icons" role="group" aria-label="Значки Hearthstone">' + groups.map(function (group) {
				return '<div class="hs-game-icons__group"><div class="hs-game-icons__title">' + escape(group.title) + '</div>' +
					'<div class="hs-game-icons__grid">' + group.icons.map(function (icon) {
						return '<button type="button" class="hs-game-icons__item" data-hs-icon="' + escape(icon.id) + '" title="' + escape(icon.label) + '" aria-label="' + escape(icon.label) + '">' +
							'<img src="' + escape(icon.src) + '" alt="" width="' + icon.width + '" height="' + icon.height + '"></button>';
					}).join('') + '</div></div>';
			}).join('') + '</div>';
		}

		function find(id) {
			for (var g = 0; g < groups.length; g++) {
				for (var i = 0; i < groups[g].icons.length; i++) {
					if (groups[g].icons[i].id === id) return groups[g].icons[i];
				}
			}
			return null;
		}

		editor.addButton('hs_game_icons', {
			type: 'panelbutton',
			text: 'Значки',
			image: (find('stat-mana') || groups[0].icons[0]).src,
			tooltip: 'Значки Hearthstone: классы, мана, атака, броня…',
			classes: 'hs-game-icons-button',
			panel: {
				role: 'application',
				autohide: true,
				classes: 'hs-game-icons-panel',
				html: panelHtml,
				onclick: function (event) {
					var button = event.target.closest && event.target.closest('.hs-game-icons__item');
					var icon = button && find(button.getAttribute('data-hs-icon'));
					if (!icon) return;
					editor.undoManager.transact(function () {
						editor.insertContent(editor.dom.createHTML('img', {
							'class': 'hs-inline-image hs-game-icon',
							src: icon.src,
							alt: icon.label,
							width: icon.width,
							height: icon.height
						}) + '&nbsp;');
					});
					this.hide();
					editor.focus();
				}
			}
		});
	});
}(window.tinymce));
