/*
 * «VIP» in the Classic Editor: closes part of the article with [vip_locker].
 * - The selected paragraphs go under the lock whole and untouched (images, bold, links): the opening and
 *   closing lines are added around them, nothing is re-parsed or nested.
 * - With nothing selected an empty lock goes after the current paragraph, its placeholder line selected.
 * - With the cursor inside an existing lock the dialog edits that lock's code, look and teaser.
 * A native <dialog> (focus, Esc, phone layout) previews the lock as readers see it: the plugin renders
 * it (svl_preview_locker) and a sandboxed frame shows it without scripts.
 */
(function () {
    'use strict';
    if (typeof tinymce === 'undefined') return;

    var PLACEHOLDER = 'Закрытый текст — напишите или вставьте сюда';
    var OPEN = /^\s*\[vip_locker\b([^\]]*)\]\s*$/;
    var CLOSE = /\[\/vip_locker\]/;
    var STYLE = '#svl-vip-dialog{width:min(860px,calc(100vw - 24px));max-height:calc(100dvh - 24px);padding:0;border:1px solid #c3c4c7;border-radius:4px;box-shadow:0 8px 32px rgba(0,0,0,.25);color:#1d2327;font-size:14px}' +
        '#svl-vip-dialog::backdrop{background:rgba(0,0,0,.45)}' +
        '#svl-vip-dialog form{display:flex;flex-direction:column;max-height:calc(100dvh - 26px)}' +
        '#svl-vip-dialog header{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px 16px;border-bottom:3px solid #e9c46a;background:#1b2a41;color:#fff}' +
        '#svl-vip-dialog h2{margin:0;color:#fff;font-size:17px;line-height:1.3}' +
        '#svl-vip-dialog h2 .dashicons{color:#e9c46a;margin-right:6px;vertical-align:-3px}' +
        '#svl-vip-dialog .svl-vip-x{min-width:36px;min-height:36px;border:0;background:transparent;color:#fff;font-size:22px;line-height:1;cursor:pointer}' +
        '#svl-vip-dialog .svl-vip-main{overflow:auto;padding:14px 16px}' +
        '#svl-vip-dialog .svl-vip-scope{margin:0 0 12px;padding:8px 10px;border-left:3px solid #e9c46a;background:#fcf6e6}' +
        '#svl-vip-dialog .svl-vip-grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.15fr);gap:16px}' +
        '#svl-vip-dialog label{display:block;margin-bottom:12px;font-weight:600}' +
        '#svl-vip-dialog label small{display:block;margin-top:3px;color:#50575e;font-weight:400}' +
        '#svl-vip-dialog input,#svl-vip-dialog select,#svl-vip-dialog textarea{display:block;width:100%;max-width:none;margin-top:4px;font-weight:400}' +
        '#svl-vip-dialog .svl-vip-code{display:flex;flex-wrap:wrap;gap:6px;margin-top:4px}' +
        '#svl-vip-dialog .svl-vip-code input{flex:1 1 140px;width:auto;margin:0;font-family:Consolas,Monaco,monospace;font-size:15px;letter-spacing:.04em}' +
        '#svl-vip-dialog figure{margin:0}' +
        '#svl-vip-dialog figcaption{margin-bottom:4px;font-weight:600}' +
        '#svl-vip-dialog iframe{display:block;width:100%;height:300px;border:1px solid #dcdcde;background:#f4ecd9}' +
        '#svl-vip-dialog footer{display:flex;flex-wrap:wrap;justify-content:flex-end;gap:8px;padding:12px 16px;border-top:1px solid #dcdcde;background:#f6f7f7}' +
        '#svl-vip-dialog .svl-vip-submit{border-color:#8a6516;background:#e9c46a;color:#3b2a08;font-weight:700}' +
        '#svl-vip-dialog .svl-vip-submit:hover,#svl-vip-dialog .svl-vip-submit:focus{border-color:#5c420b;background:#dfb54e;color:#3b2a08}' +
        '@media (max-width:782px){#svl-vip-dialog .svl-vip-grid{grid-template-columns:1fr}#svl-vip-dialog iframe{height:240px}}';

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
        return String(value || '').trim().replace(/"/g, '”').replace(/\[/g, '(').replace(/\]/g, ')');
    }

    // Russian plural: 1 символ, 2 символа, 5 символов (21 символ, 22 символа, 11–14 символов).
    function plural(n, one, few, many) {
        var tens = n % 100, units = n % 10;
        var word = tens > 10 && tens < 15 ? many : units === 1 ? one : units > 1 && units < 5 ? few : many;
        return n.toLocaleString('ru-RU') + ' ' + word;
    }

    function attributes(source) {
        var out = {}, match, re = /(\w+)="([^"]*)"/g;
        while ((match = re.exec(source))) out[match[1]] = match[2];
        return out;
    }

    function element(tag, props, children) {
        var node = document.createElement(tag);
        Object.keys(props || {}).forEach(function (key) {
            if (key === 'text') node.textContent = props[key];
            else node.setAttribute(key, props[key]);
        });
        (children || []).forEach(function (child) { node.appendChild(child); });
        return node;
    }

    tinymce.PluginManager.add('svl_vip', function (editor) {
        var preview = window.svlEditorPreview || null;
        var themes = preview && preview.themes ? preview.themes : {};
        var ui = null;
        var session = null;

        function validTheme(value) {
            return Object.prototype.hasOwnProperty.call(themes, value) ? value : '';
        }

        function openingTag(data) {
            var code = cleanCode(data.code) || rnd(8);
            var theme = validTheme(data.theme);
            var teaser = cleanTeaser(data.teaser);
            return '[vip_locker code="' + code + '"' + (theme ? ' theme="' + theme + '"' : '') + (teaser ? ' teaser="' + teaser + '"' : '') + ']';
        }

        function topBlock(node) {
            var body = editor.getBody();
            return editor.dom.getParent(node, function (candidate) { return candidate.parentNode === body; });
        }

        function paragraph(text) {
            var node = editor.getDoc().createElement('p');
            node.textContent = text;
            return node;
        }

        // The whole top-level blocks the selection touches, with their size for the dialog.
        function selection() {
            var empty = { blocks: null, text: '', images: 0, count: 0 };
            if (editor.selection.isCollapsed()) return empty;
            var range = editor.selection.getRng();
            var first = topBlock(range.startContainer);
            var last = topBlock(range.endContainer);
            if (!first || !last) return empty;
            var text = '', images = 0, count = 0;
            for (var node = first; node; node = node.nextSibling) {
                text += node.textContent || '';
                images += node.nodeName === 'IMG' ? 1 : (node.querySelectorAll ? node.querySelectorAll('img').length : 0);
                count++;
                if (node === last) break;
            }
            return { blocks: { first: first, last: last }, text: text.trim(), images: images, count: count };
        }

        // The lock around the cursor: its opening line is a top-level block before (or at) the cursor,
        // with no closing tag in between.
        function currentLock() {
            var block = topBlock(editor.selection.getNode());
            for (var node = block; node; node = node.previousSibling) {
                var text = node.textContent || '';
                var open = text.match(OPEN);
                if (open) return { node: node, attrs: attributes(open[1]) };
                if (node !== block && CLOSE.test(text)) return null;
            }
            return null;
        }

        function scopeText(selected, lock) {
            if (lock) return 'Курсор внутри VIP-замка: измените код, оформление или тизер — закрытый текст останется на месте.';
            if (!selected.blocks) {
                return 'Ничего не выделено: после текущего абзаца появится пустой замок, закрытый текст впишите прямо в статью. ' +
                    'Удобнее выделить готовые абзацы — они сразу окажутся под замком.';
            }
            var parts = [plural(selected.count, 'абзац', 'абзаца', 'абзацев'), plural(selected.text.length, 'символ', 'символа', 'символов')];
            if (selected.images) parts.push(plural(selected.images, 'картинка', 'картинки', 'картинок'));
            return 'Под замок уйдут выделенные абзацы целиком: ' + parts.join(', ') + '. Оформление сохранится.';
        }

        function values() {
            return { code: ui.code.value, theme: ui.theme.value, teaser: ui.teaser.value };
        }

        // Live preview: the plugin renders the lock with the site's styles; the frame runs no scripts.
        var timer = null;
        var request = 0;
        function refresh() {
            if (!preview || !window.fetch) return;
            var data = values();
            var form = new FormData();
            form.append('action', 'svl_preview_locker');
            form.append('nonce', preview.nonce);
            form.append('code', cleanCode(data.code) || 'PREVIEW');
            form.append('teaser', cleanTeaser(data.teaser));
            form.append('theme', validTheme(data.theme));
            var id = ++request;
            fetch(preview.ajax, { method: 'POST', body: form, credentials: 'same-origin' })
                .then(function (response) { return response.ok ? response.text() : ''; })
                .then(function (html) {
                    if (id !== request || !html) return;
                    ui.frame.srcdoc = html.replace('</head>', '<style>body{padding:10px 12px!important;min-height:0!important}.preview-note{display:none!important}</style></head>');
                })
                .catch(function () {});
        }
        function schedule() {
            clearTimeout(timer);
            timer = setTimeout(refresh, 300);
        }

        function build() {
            if (!document.getElementById('svl-vip-dialog-style')) {
                document.head.appendChild(element('style', { id: 'svl-vip-dialog-style', text: STYLE }));
            }
            var themeSelect = element('select', { name: 'theme' }, [element('option', { value: '', text: 'Как на сайте (по умолчанию)' })].concat(Object.keys(themes).map(function (key) {
                return element('option', { value: key, text: themes[key] });
            })));
            var code = element('input', { name: 'code', type: 'text', autocomplete: 'off', spellcheck: 'false', 'aria-describedby': 'svl-vip-code-help' });
            var teaser = element('textarea', { name: 'teaser', rows: '3', placeholder: 'Необязательно: короткое описание закрытой части' });
            var renew = element('button', { type: 'button', class: 'button', text: 'Новый код' });
            var copy = element('button', { type: 'button', class: 'button', text: 'Скопировать' });
            var frame = element('iframe', { sandbox: '', title: 'Предпросмотр VIP-замка', class: 'svl-vip-preview' });
            var submit = element('button', { type: 'submit', class: 'button svl-vip-submit' });
            var cancel = element('button', { type: 'button', class: 'button', text: 'Отмена' });
            var close = element('button', { type: 'button', class: 'svl-vip-x', 'aria-label': 'Закрыть', text: '×' });
            var title = element('h2', { id: 'svl-vip-title' });
            var scope = element('p', { class: 'svl-vip-scope', id: 'svl-vip-scope' });
            var fields = element('div', {}, [
                element('label', {}, [document.createTextNode('Код доступа'), element('span', { class: 'svl-vip-code' }, [code, renew, copy]), element('small', { id: 'svl-vip-code-help', text: 'Этот код читатели вводят, чтобы открыть текст: буквы, цифры, «_» и «-».' })]),
                element('label', {}, [document.createTextNode('Оформление'), themeSelect]),
                element('label', {}, [document.createTextNode('Тизер для поисковиков'), teaser])
            ]);
            var grid = element('div', { class: 'svl-vip-grid' }, preview ? [fields, element('figure', {}, [element('figcaption', { text: 'Так замок увидит читатель' }), frame])] : [fields]);
            var form = element('form', { method: 'dialog' }, [
                element('header', {}, [title, close]),
                element('div', { class: 'svl-vip-main' }, [scope, grid]),
                element('footer', {}, [cancel, submit])
            ]);
            var dialog = element('dialog', { id: 'svl-vip-dialog', 'aria-labelledby': 'svl-vip-title', 'aria-describedby': 'svl-vip-scope' }, [form]);
            document.body.appendChild(dialog);

            renew.addEventListener('click', function () { code.value = rnd(8); schedule(); });
            copy.addEventListener('click', function () {
                var value = cleanCode(code.value);
                if (!value || !navigator.clipboard) return;
                navigator.clipboard.writeText(value).then(function () {
                    copy.textContent = 'Скопировано';
                    setTimeout(function () { copy.textContent = 'Скопировать'; }, 1500);
                });
            });
            [code, teaser].forEach(function (field) { field.addEventListener('input', schedule); });
            themeSelect.addEventListener('change', schedule);
            cancel.addEventListener('click', function () { dialog.close(); });
            close.addEventListener('click', function () { dialog.close(); });
            form.addEventListener('submit', function (event) {
                event.preventDefault();
                apply();
            });
            dialog.addEventListener('close', function () { session = null; editor.focus(); });
            return { dialog: dialog, title: title, scope: scope, code: code, theme: themeSelect, teaser: teaser, frame: frame, submit: submit };
        }

        function apply() {
            if (!session) return;
            var data = values();
            var current = session;
            // While the modal dialog is open the editor frame is inert: close first, then change the text.
            ui.dialog.close();
            editor.focus();
            editor.selection.moveToBookmark(current.bookmark);
            editor.undoManager.transact(function () {
                if (current.lock) {
                    current.lock.node.textContent = openingTag(data);
                    return;
                }
                var open = paragraph(openingTag(data));
                var close = paragraph('[/vip_locker]');
                if (current.selected.blocks) {
                    current.selected.blocks.first.parentNode.insertBefore(open, current.selected.blocks.first);
                    editor.dom.insertAfter(close, current.selected.blocks.last);
                    return;
                }
                var placeholder = paragraph(PLACEHOLDER);
                var block = topBlock(editor.selection.getNode());
                if (block) {
                    editor.dom.insertAfter(close, block);
                    block.parentNode.insertBefore(placeholder, close);
                    block.parentNode.insertBefore(open, placeholder);
                    // An empty line the author was on gives its place to the lock.
                    if (!(block.textContent || '').trim() && !block.querySelector('img')) editor.dom.remove(block);
                } else {
                    editor.getBody().appendChild(open);
                    editor.getBody().appendChild(placeholder);
                    editor.getBody().appendChild(close);
                }
                editor.selection.select(placeholder, true);
            });
            editor.nodeChanged();
        }

        editor.addButton('svl_vip_btn', {
            text: 'VIP',
            icon: 'dashicon dashicons-lock',
            tooltip: 'Закрыть часть статьи VIP-замком',
            classes: 'hs-vip-button',
            onclick: function () {
                ui = ui || build();
                var lock = currentLock();
                var selected = lock ? { blocks: null, text: '', images: 0, count: 0 } : selection();
                var current = lock ? lock.attrs : {};
                session = { lock: lock, selected: selected, bookmark: editor.selection.getBookmark(2, true) };
                ui.title.innerHTML = '<span class="dashicons dashicons-lock" aria-hidden="true"></span>';
                ui.title.appendChild(document.createTextNode(lock ? 'VIP-замок: изменить' : 'VIP-замок'));
                ui.scope.textContent = scopeText(selected, lock);
                ui.code.value = current.code || rnd(8);
                ui.theme.value = validTheme(current.theme);
                ui.teaser.value = current.teaser || '';
                ui.submit.textContent = lock ? 'Сохранить' : (selected.blocks ? 'Закрыть выделенное' : 'Вставить замок');
                ui.dialog.showModal();
                ui.code.focus();
                ui.code.select();
                refresh();
            }
        });
    });
}());
