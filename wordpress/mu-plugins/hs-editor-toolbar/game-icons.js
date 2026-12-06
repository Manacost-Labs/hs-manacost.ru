/*
 * «Значки Hearthstone»: a toolbar panel with ornaments (screws, rivets, flame, arrow), class, hero and
 * hero-power, stat, rarity, Battlegrounds, game-interface icons and Battlegrounds emotes, one tab per
 * group. Icons of hidden tabs load only when their tab opens (loading="lazy" in a hidden panel).
 * «В строку» inserts the icon at the height of the text (.hs-inline-image, the markup «Картинка в
 * строке» inserts); «Крупно слева» inserts it at its own size floated left, as the VIP articles set
 * hero portraits and list markers. The catalogue comes from the editor settings (hs_game_icons),
 * built in hs-editor-toolbar.php.
 */
(function (tinymce) {
	'use strict';
	if (!tinymce) return;

	tinymce.PluginManager.add('hs_game_icons', function (editor) {
		var groups = editor.getParam('hs_game_icons') || [];
		if (!groups.length) return;
		var escape = tinymce.DOM.encode;
		var state = { tab: 0, size: 'inline' };
		var sizes = [['inline', 'В строку'], ['large', 'Крупно слева']];

		function panelHtml() {
			var tabs = groups.map(function (group, index) {
				return '<button type="button" class="hs-game-icons__tab" role="tab" data-hs-tab="' + index + '" aria-selected="' + (index === state.tab) + '">' + escape(group.title) + '</button>';
			}).join('');
			var size = sizes.map(function (item) {
				return '<button type="button" class="hs-game-icons__size-option" data-hs-size="' + item[0] + '" aria-pressed="' + (item[0] === state.size) + '">' + item[1] + '</button>';
			}).join('');
			var panels = groups.map(function (group, index) {
				return '<div class="hs-game-icons__group" role="tabpanel" data-hs-group="' + index + '"' + (index === state.tab ? '' : ' hidden') + '><div class="hs-game-icons__grid">' +
					group.icons.map(function (icon) {
						return '<button type="button" class="hs-game-icons__item" data-hs-icon="' + escape(icon.id) + '" title="' + escape(icon.label) + '" aria-label="' + escape(icon.label) + '">' +
							'<img src="' + escape(icon.src) + '" alt="" width="' + icon.width + '" height="' + icon.height + '" loading="lazy" decoding="async"></button>';
					}).join('') + '</div></div>';
			}).join('');
			return '<div class="hs-game-icons" aria-label="Значки Hearthstone">' +
				'<div class="hs-game-icons__tabs" role="tablist" aria-label="Группы значков">' + tabs + '</div>' +
				'<div class="hs-game-icons__size" role="group" aria-label="Размер значка">' + size + '</div>' +
				panels + '</div>';
		}

		function find(id) {
			for (var g = 0; g < groups.length; g++) {
				for (var i = 0; i < groups[g].icons.length; i++) {
					if (groups[g].icons[i].id === id) return groups[g].icons[i];
				}
			}
			return null;
		}

		function select(root, selector, attribute, value) {
			Array.prototype.forEach.call(root.querySelectorAll(selector), function (node) {
				node.setAttribute(attribute, String(node === value));
			});
		}

		editor.addButton('hs_game_icons', {
			type: 'panelbutton',
			text: 'Значки',
			image: (find('deco-star') || groups[0].icons[0]).src,
			tooltip: 'Значки и украшения: винтики, классы, герои, мана, атака…',
			classes: 'hs-game-icons-button',
			panel: {
				role: 'application',
				autohide: true,
				classes: 'hs-game-icons-panel',
				html: panelHtml,
				onclick: function (event) {
					var target = event.target.closest ? event.target : null;
					var root = target && target.closest('.hs-game-icons');
					if (!root) return;
					var tab = target.closest('.hs-game-icons__tab');
					if (tab) {
						state.tab = Number(tab.getAttribute('data-hs-tab'));
						select(root, '.hs-game-icons__tab', 'aria-selected', tab);
						Array.prototype.forEach.call(root.querySelectorAll('.hs-game-icons__group'), function (group) {
							group.hidden = Number(group.getAttribute('data-hs-group')) !== state.tab;
						});
						return;
					}
					var size = target.closest('.hs-game-icons__size-option');
					if (size) {
						state.size = size.getAttribute('data-hs-size');
						select(root, '.hs-game-icons__size-option', 'aria-pressed', size);
						return;
					}
					var button = target.closest('.hs-game-icons__item');
					var icon = button && find(button.getAttribute('data-hs-icon'));
					if (!icon) return;
					var large = state.size === 'large';
					editor.undoManager.transact(function () {
						editor.insertContent(editor.dom.createHTML('img', {
							'class': (large ? 'alignleft' : 'hs-inline-image') + ' hs-game-icon',
							src: icon.src,
							alt: icon.label,
							width: icon.width,
							height: icon.height
						}) + (large ? '' : '&nbsp;'));
					});
					this.hide();
					editor.focus();
				}
			}
		});
	});
}(window.tinymce));
