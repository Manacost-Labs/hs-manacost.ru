/*
 * «VIP» in the Classic Editor: closes part of the article with [vip_locker].
 * Selected text goes under the lock as it is (images, bold, links); with nothing selected an empty
 * lock is inserted and its placeholder line is selected, so the editor types the closed text in place.
 */
(function () {
    'use strict';
    if (typeof tinymce === 'undefined') return;

    var PLACEHOLDER = 'Закрытый текст — напишите или вставьте сюда';

    function rnd(n) {
        var s = '', c = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        for (var i = 0; i < n; i++) s += c[Math.floor(Math.random() * c.length)];
        return s;
    }

    // The code readers type: letters, digits, «_» and «-» only, so it survives HTML and the shortcode parser.
    function cleanCode(value) {
        return String(value || '').replace(/[^\p{L}\p{N}_-]/gu, '');
    }

    // TinyMCE decodes entities, so the teaser must not contain the characters that end an attribute or
    // the tag (a "/]" would even make the lock self-closing and publish the closed text): replace them.
    function cleanTeaser(value) {
        return String(value || '').trim().replace(/"/g, '\u201d').replace(/\[/g, '(').replace(/\]/g, ')');
    }

    tinymce.PluginManager.add('svl_vip', function (editor) {
        function selection() {
            var html = editor.selection.isCollapsed() ? '' : editor.selection.getContent({ format: 'html' });
            var text = editor.selection.isCollapsed() ? '' : editor.selection.getContent({ format: 'text' });
            return { html: html, text: text.trim(), images: (html.match(/<img\b/gi) || []).length };
        }

        function scopeText(selected) {
            if (!selected.html.trim()) {
                return 'Ничего не выделено: появится пустой замок, закрытый текст впишите прямо в статью. ' +
                    'Удобнее выделить готовый фрагмент — он сразу окажется под замком.';
            }
            var parts = [selected.text.length.toLocaleString('ru-RU') + ' символов'];
            if (selected.images) parts.push(selected.images + ' ' + (selected.images === 1 ? 'картинка' : selected.images < 5 ? 'картинки' : 'картинок'));
            return 'Под замок уйдёт выделенный фрагмент: ' + parts.join(', ') + '. Оформление сохранится.';
        }

        function insert(selected, data) {
            var code = cleanCode(data.code) || rnd(8);
            var teaser = editor.dom.encode(cleanTeaser(data.teaser));
            var open = '<p>[vip_locker code="' + code + '"' + (teaser ? ' teaser="' + teaser + '"' : '') + ']</p>';
            var close = '<p>[/vip_locker]</p>';
            editor.undoManager.transact(function () {
                if (selected.html.trim()) {
                    editor.selection.setContent(open + selected.html + close);
                } else {
                    editor.insertContent(open + '<p id="svl-vip-placeholder">' + PLACEHOLDER + '</p>' + close);
                    var placeholder = editor.dom.get('svl-vip-placeholder');
                    if (placeholder) {
                        editor.dom.setAttrib(placeholder, 'id', null);
                        editor.selection.select(placeholder, true);
                    }
                }
            });
            editor.nodeChanged();
            editor.focus();
        }

        editor.addButton('svl_vip_btn', {
            text: 'VIP',
            icon: 'dashicon dashicons-lock',
            tooltip: 'Закрыть часть статьи VIP-замком',
            classes: 'hs-vip-button',
            onclick: function () {
                var selected = selection();
                var bookmark = editor.selection.getBookmark(2, true);
                var win = editor.windowManager.open({
                    title: 'VIP-замок',
                    width: 520,
                    classes: 'hs-vip-dialog',
                    body: [
                        { type: 'container', html: '<p class="svl-vip-scope" style="margin:0 0 4px;max-width:480px;white-space:normal;line-height:1.5"></p>' },
                        { type: 'textbox', name: 'code', label: 'Код доступа', value: rnd(8), tooltip: 'Этот код читатели вводят, чтобы открыть текст: буквы, цифры, «_» и «-»' },
                        { type: 'textbox', name: 'teaser', label: 'Тизер для поисковиков', multiline: true, minHeight: 56, placeholder: 'Необязательно: короткое описание закрытой части' }
                    ],
                    buttons: [
                        {
                            text: 'Новый код',
                            onclick: function () { win.find('#code')[0].value(rnd(8)); }
                        },
                        {
                            text: 'Скопировать код',
                            onclick: function () {
                                var button = this;
                                var code = cleanCode(win.find('#code')[0].value());
                                if (!code || !navigator.clipboard) return;
                                navigator.clipboard.writeText(code).then(function () {
                                    button.text('Скопировано');
                                    setTimeout(function () { button.text('Скопировать код'); }, 1500);
                                });
                            }
                        },
                        { text: selected.html.trim() ? 'Закрыть выделенное' : 'Вставить замок', subtype: 'primary', onclick: 'submit' },
                        { text: 'Отмена', onclick: 'close' }
                    ],
                    onsubmit: function (event) {
                        editor.selection.moveToBookmark(bookmark);
                        insert(selected, event.data);
                    }
                });
                var scope = win.getEl().querySelector('.svl-vip-scope');
                if (scope) scope.textContent = scopeText(selected);
            }
        });
    });
}());
