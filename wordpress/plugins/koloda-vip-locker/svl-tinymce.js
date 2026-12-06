/*
 * «VIP» in the Classic Editor: closes part of the article with [vip_locker].
 * - The selected paragraphs go under the lock whole and untouched (images, bold, links): the opening and
 *   closing lines are added around them, nothing is re-parsed or nested. A selection that touches
 *   another lock is refused, so no closed text can become public.
 * - With nothing selected an empty lock goes after the current paragraph, its placeholder line selected.
 * - With the cursor inside an existing lock the dialog edits that lock: only the fields the author
 *   changed are rewritten, every other attribute stays as it was.
 * One native <dialog> per page (focus, Esc, phone layout) previews the lock as readers see it: the
 * plugin renders it (svl_preview_locker) as a static page, and a sandboxed frame without scripts lays it
 * out at the reader's column width and is scaled down to the pane, so the whole lock shows.
 */
(function () {
    'use strict';
    if (typeof tinymce === 'undefined') return;

    var PLACEHOLDER = 'Закрытый текст — напишите или вставьте сюда';
    var OPEN = /^\s*\[vip_locker\b([^\]]*)\]\s*$/;
    var CODE_OK = /^[\p{L}\p{N}_-]+$/u;
    var STYLE = '#svl-vip-dialog{width:min(860px,calc(100vw - 24px));max-height:calc(100dvh - 24px);padding:0;border:1px solid #c3c4c7;border-radius:4px;box-shadow:0 8px 32px rgba(0,0,0,.25);color:#1d2327;font-size:14px}' +
        '#svl-vip-dialog::backdrop{background:rgba(0,0,0,.45)}' +
        '#svl-vip-dialog form{display:flex;flex-direction:column;max-height:calc(100dvh - 26px)}' +
        '#svl-vip-dialog header{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px 16px;border-bottom:3px solid #e9c46a;background:#1b2a41;color:#fff}' +
        '#svl-vip-dialog h2{margin:0;color:#fff;font-size:17px;line-height:1.3}' +
        '#svl-vip-dialog h2 .dashicons{color:#e9c46a;margin-right:6px;vertical-align:-3px}' +
        '#svl-vip-dialog .svl-vip-x{min-width:36px;min-height:36px;border:0;background:transparent;color:#fff;font-size:22px;line-height:1;cursor:pointer}' +
        '#svl-vip-dialog .svl-vip-main{overflow:auto;padding:14px 16px}' +
        '#svl-vip-dialog .svl-vip-scope{margin:0 0 12px;padding:8px 10px;border-left:3px solid #e9c46a;background:#fcf6e6}' +
        '#svl-vip-dialog .svl-vip-scope.is-refused{border-left-color:#d63638;background:#fcf0f1}' +
        '#svl-vip-dialog .svl-vip-grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.15fr);gap:16px}' +
        '#svl-vip-dialog label{display:block;margin-bottom:12px;font-weight:600}' +
        '#svl-vip-dialog label small{display:block;margin-top:3px;color:#50575e;font-weight:400}' +
        '#svl-vip-dialog label small.is-error{color:#b32d2e}' +
        '#svl-vip-dialog input,#svl-vip-dialog select,#svl-vip-dialog textarea{display:block;width:100%;max-width:none;margin-top:4px;font-weight:400}' +
        '#svl-vip-dialog .svl-vip-code{display:flex;flex-wrap:wrap;gap:6px;margin-top:4px}' +
        '#svl-vip-dialog .svl-vip-code input{flex:1 1 140px;width:auto;margin:0;font-family:Consolas,Monaco,monospace;font-size:15px;letter-spacing:.04em}' +
        '#svl-vip-dialog figure{margin:0}' +
        '#svl-vip-dialog figcaption{margin-bottom:4px;font-weight:600}' +
        '#svl-vip-dialog .svl-vip-preview-note{margin:4px 0 0;color:#50575e}' +
        '#svl-vip-dialog .svl-vip-stage{position:relative;min-height:120px;overflow:hidden;border:1px solid #dcdcde;background:#fff}' +
        // The frame keeps the reader's column width; absolute, so it never widens the dialog.
        '#svl-vip-dialog .svl-vip-stage iframe{position:absolute;top:0;left:0;display:block;width:100%;height:120px;border:0;background:#fff;transform-origin:0 0}' +
        '#svl-vip-dialog footer{display:flex;flex-wrap:wrap;justify-content:flex-end;gap:8px;padding:12px 16px;border-top:1px solid #dcdcde;background:#f6f7f7}' +
        '#svl-vip-dialog .svl-vip-submit{border-color:#8a6516;background:#e9c46a;color:#3b2a08;font-weight:700}' +
        '#svl-vip-dialog .svl-vip-submit:hover,#svl-vip-dialog .svl-vip-submit:focus{border-color:#5c420b;background:#dfb54e;color:#3b2a08}' +
        '#svl-vip-dialog .svl-vip-submit:disabled{opacity:.55;cursor:not-allowed}' +
        '@media (max-width:782px){#svl-vip-dialog .svl-vip-grid{grid-template-columns:minmax(0,1fr)}}';
    // Width of the article column readers see the lock in: a computer, and a phone for a phone-narrow pane.
    var READER_WIDTH = 662;
    var PHONE_WIDTH = 358;
    var FRAME_PADDING = 24; // the preview page's padding, both sides

    var preview = window.svlEditorPreview || null;
    var themes = preview && preview.themes ? preview.themes : {};
    var ui = null;
    var session = null;
    var timer = null;
    var request = 0;

    function rnd(n) {
        var s = '', c = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        for (var i = 0; i < n; i++) s += c[Math.floor(Math.random() * c.length)];
        return s;
    }

    // TinyMCE decodes entities, so a value must not contain the characters that end an attribute or the
    // tag (a "/]" would even make the lock self-closing and publish the closed text): replace them.
    function safeValue(value) {
        return String(value || '').trim().replace(/"/g, '”').replace(/\[/g, '(').replace(/\]/g, ')');
    }

    // Russian plural: 1 символ, 2 символа, 5 символов (21 символ, 22 символа, 11–14 символов).
    function plural(n, one, few, many) {
        var tens = n % 100, units = n % 10;
        var word = tens > 10 && tens < 15 ? many : units === 1 ? one : units > 1 && units < 5 ? few : many;
        return n.toLocaleString('ru-RU') + ' ' + word;
    }

    // Shortcode attributes in every form WordPress accepts: name="v", name='v', name=v and bare values.
    function attributes(source) {
        var list = [], match, re = /([\w-]+)\s*=\s*"([^"]*)"|([\w-]+)\s*=\s*'([^']*)'|([\w-]+)\s*=\s*([^\s'"]+)|"([^"]*)"|'([^']*)'|(\S+)/g;
        while ((match = re.exec(source))) {
            if (match[1]) list.push({ name: match[1].toLowerCase(), value: match[2] });
            else if (match[3]) list.push({ name: match[3].toLowerCase(), value: match[4] });
            else if (match[5]) list.push({ name: match[5].toLowerCase(), value: match[6] });
            else list.push({ name: '', value: match[7] !== undefined ? match[7] : match[8] !== undefined ? match[8] : match[9] });
        }
        return list;
    }

    function attribute(list, name) {
        for (var i = 0; i < list.length; i++) if (list[i].name === name) return list[i].value;
        return undefined;
    }

    function serialize(list) {
        return '[vip_locker' + list.map(function (item) {
            return ' ' + (item.name ? item.name + '="' + safeValue(item.value) + '"' : '"' + safeValue(item.value) + '"');
        }).join('') + ']';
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

    function topBlock(editor, node) {
        var body = editor.getBody();
        return editor.dom.getParent(node, function (candidate) { return candidate.parentNode === body; });
    }

    // The top-level block at a selection boundary. A boundary on the body itself (a selected gallery or
    // embed view, the caret between blocks) is the block after it (start) or before it (end).
    function blockAt(editor, container, offset, end) {
        var body = editor.getBody();
        if (container !== body) return topBlock(editor, container);
        var children = body.childNodes;
        return (end ? children[offset - 1] : children[offset] || children[children.length - 1]) || null;
    }

    // Lock tags in a text. An escaped opening [[vip_locker …]] (documentation) is plain text, but WordPress
    // still ends an open lock at the [/vip_locker] inside [[/vip_locker]]: closing tags always count.
    function lockTags(text) {
        var tags = [], match, re = /(\[?)\[(\/?)vip_locker\b([^\]]*)\](\]?)/g;
        while ((match = re.exec(text))) {
            if (!(match[1] && match[4]) || match[2]) tags.push({ closing: Boolean(match[2]), attrs: match[3] });
        }
        return tags;
    }

    function paragraph(editor, text) {
        var node = editor.getDoc().createElement('p');
        node.textContent = text;
        return node;
    }

    // An opening line: a paragraph whose whole text is [vip_locker …], not a self-closing [vip_locker … /].
    function openingOf(node) {
        if (!node || node.nodeName !== 'P') return null;
        var open = (node.textContent || '').match(OPEN);
        return open && !/\/\s*$/.test(open[1]) ? open[1] : null;
    }

    // The lock the cursor is in, read from the article text before it: the last [vip_locker …] (not a
    // self-closing one) with no [/vip_locker] after it. A lock whose opening tag shares its paragraph with
    // other content («[vip_locker]<br>текст», migrated articles) is reported as inline: the dialog must not
    // insert into it or wrap inside it, or WordPress would close it early and publish the rest.
    function lockAt(editor, container, offset) {
        var start = blockAt(editor, container, offset, false);
        if (!start) return null;
        // The cursor on a lock's own opening line belongs to that lock, wherever it stands on the line;
        // a block that mixes a lock tag with text (other than a lone closing line) is never written into.
        var own = openingOf(start);
        if (own !== null) return { node: start, attrs: attributes(own) };
        var whole = start.textContent || '';
        if (lockTags(whole).length && !/^\s*\[\/vip_locker\]\s*$/.test(whole)) return { inline: true };
        var text = '';
        if (container !== editor.getBody()) {
            var head = editor.getDoc().createRange();
            head.setStart(start, 0);
            head.setEnd(container, offset);
            text = head.toString();
        }
        var node = start;
        while (node) {
            var tags = lockTags(text);
            for (var i = tags.length - 1; i >= 0; i--) {
                if (tags[i].closing) return null;
                if (/\/\s*$/.test(tags[i].attrs)) continue;
                var own = openingOf(node);
                return own !== null ? { node: node, attrs: attributes(own) } : { inline: true };
            }
            node = node.previousSibling;
            text = node ? node.textContent || '' : '';
        }
        return null;
    }

    // The whole top-level blocks the selection touches. A selection that ends at the very start of the
    // next block (Shift+Down, triple click) does not take that block.
    function selectedBlocks(editor) {
        var range = editor.selection.getRng();
        var first = blockAt(editor, range.startContainer, range.startOffset, false);
        var last = blockAt(editor, range.endContainer, range.endOffset, true);
        if (!first || !last) return null;
        var empty = function (piece) { return !piece.toString() && !piece.cloneContents().querySelector('img'); };
        if (last !== first) {
            var lead = editor.getDoc().createRange();
            lead.setStart(last, 0);
            lead.setEnd(range.endContainer, range.endOffset);
            if (empty(lead)) last = last.previousSibling;
        }
        // Shift+Up: a selection that starts at the very end of the previous block does not take it either.
        if (last !== first) {
            var tail = editor.getDoc().createRange();
            tail.setStart(range.startContainer, range.startOffset);
            tail.setEnd(first, first.childNodes.length);
            if (empty(tail)) first = first.nextSibling;
        }
        var text = '', images = 0, count = 0, touchesLock = false;
        for (var node = first; node; node = node.nextSibling) {
            text += node.textContent || '';
            images += node.nodeName === 'IMG' ? 1 : (node.querySelectorAll ? node.querySelectorAll('img').length : 0);
            touchesLock = touchesLock || lockTags(node.textContent || '').length > 0;
            count++;
            if (node === last) break;
        }
        return { first: first, last: last, text: text.trim(), images: images, count: count, touchesLock: touchesLock };
    }

    function scopeText(current) {
        if (current.lock) return 'Курсор внутри VIP-замка: измените код, оформление или тизер — закрытый текст и остальные настройки замка останутся как есть.';
        if (current.inline) return 'Курсор внутри VIP-замка, который начинается в одном абзаце с текстом. Измените такой замок во вкладке «Код» — новый замок внутри него открыл бы часть закрытого текста.';
        if (current.refused) return 'Выделение задевает другой VIP-замок. Выделите абзацы вне замков — или поставьте курсор внутрь замка, чтобы изменить его.';
        var selected = current.blocks;
        if (!selected) {
            return 'Ничего не выделено: после текущего абзаца появится пустой замок, закрытый текст впишите прямо в статью. ' +
                'Удобнее выделить готовые абзацы — они сразу окажутся под замком.';
        }
        var parts = [plural(selected.count, 'абзац', 'абзаца', 'абзацев'), plural(selected.text.length, 'символ', 'символа', 'символов')];
        if (selected.images) parts.push(plural(selected.images, 'картинка', 'картинки', 'картинок'));
        return 'Под замок уйдут выделенные абзацы целиком: ' + parts.join(', ') + '. Оформление сохранится.';
    }

    function validTheme(value) {
        return Object.prototype.hasOwnProperty.call(themes, value) ? value : '';
    }

    // The opening line: a new lock gets code, theme and teaser; an edited lock keeps every attribute and
    // takes only the fields the author changed.
    function openingTag(current, data) {
        var list = current.lock ? current.lock.attrs.slice() : [];
        // A changed field keeps its place in the tag; an emptied one is removed; a new one goes last.
        function set(name, value, initial) {
            if (current.lock && value === initial) return;
            var index = -1;
            list.forEach(function (item, i) { if (item.name === name && index < 0) index = i; });
            if (index < 0) {
                if (value) list.push({ name: name, value: value });
            } else if (value) {
                list[index] = { name: name, value: value };
            } else {
                list.splice(index, 1);
            }
        }
        set('code', data.code.trim() || (current.lock ? '' : rnd(8)), current.initial.code);
        set('theme', data.theme, current.initial.theme);
        set('teaser', data.teaser.trim(), current.initial.teaser);
        if (!current.lock) {
            var order = { code: 0, theme: 1, teaser: 2 };
            list.sort(function (a, b) { return order[a.name] - order[b.name]; });
        }
        return serialize(list);
    }

    function values() {
        return { code: ui.code.value, theme: ui.theme.value, teaser: ui.teaser.value };
    }

    function validate() {
        if (!session) return;
        var code = ui.code.value.trim();
        var unchanged = session.lock && ui.code.value === session.initial.code;
        // An empty code would switch the lock to the site's default code: a code is required.
        var missing = code === '' && !unchanged;
        var bad = missing || (code !== '' && !unchanged && !CODE_OK.test(code));
        ui.codeHelp.textContent = missing ? 'Укажите код — без него замок откроется кодом сайта по умолчанию.' : bad ? 'В коде можно использовать только буквы, цифры, «_» и «-».' : 'Этот код читатели вводят, чтобы открыть текст: буквы, цифры, «_» и «-».';
        ui.codeHelp.className = bad ? 'is-error' : '';
        ui.submit.disabled = bad || session.refused;
    }

    // Live preview: the plugin renders the lock with the site's styles; the frame runs no scripts.
    function refresh() {
        if (!preview || !window.fetch || !session) return;
        var data = values();
        var form = new FormData();
        form.append('action', 'svl_preview_locker');
        form.append('nonce', preview.nonce);
        form.append('code', CODE_OK.test(data.code.trim()) ? data.code.trim() : 'PREVIEW');
        form.append('teaser', safeValue(data.teaser));
        form.append('theme', validTheme(data.theme));
        var id = ++request;
        fetch(preview.ajax, { method: 'POST', body: form, credentials: 'same-origin' })
            .then(function (response) { return response.ok ? response.text() : ''; })
            .then(function (html) {
                if (id !== request) return;
                // An expired nonce answers «-1»: only a page with the lock goes into the frame.
                var ok = html.indexOf('class="svl-wrapper') !== -1;
                ui.previewNote.hidden = ok;
                if (ok) ui.frame.srcdoc = html;
            })
            .catch(function () {
                if (id === request) ui.previewNote.hidden = false;
            });
    }

    // The frame is laid out at the reader's column width, measured, and scaled down to the pane: the
    // whole lock shows without a scrollbar, at the proportions a reader sees.
    function fit() {
        if (!ui) return;
        var doc = ui.frame.contentDocument;
        var pane = ui.stage.clientWidth;
        if (!pane || !doc || !doc.querySelector('.svl-wrapper')) return;
        var width = (pane >= 400 ? READER_WIDTH : PHONE_WIDTH) + FRAME_PADDING;
        var scale = Math.min(1, pane / width);
        ui.frame.style.width = width + 'px';
        var height = Math.ceil(doc.documentElement.getBoundingClientRect().height);
        ui.frame.style.height = height + 'px';
        ui.frame.style.transform = scale < 1 ? 'scale(' + scale + ')' : '';
        ui.stage.style.height = Math.ceil(height * scale) + 'px';
        ui.stage.setAttribute('data-scale', scale.toFixed(3));
    }

    function schedule() {
        validate();
        clearTimeout(timer);
        timer = setTimeout(refresh, 300);
    }

    function build() {
        if (!document.getElementById('svl-vip-dialog-style')) {
            document.head.appendChild(element('style', { id: 'svl-vip-dialog-style', text: STYLE }));
        }
        var theme = element('select', { name: 'theme' });
        var code = element('input', { name: 'code', type: 'text', autocomplete: 'off', spellcheck: 'false', 'aria-describedby': 'svl-vip-code-help' });
        var codeHelp = element('small', { id: 'svl-vip-code-help' });
        var teaser = element('textarea', { name: 'teaser', rows: '3', placeholder: 'Необязательно: короткое описание закрытой части' });
        var renew = element('button', { type: 'button', class: 'button', text: 'Новый код' });
        var copy = element('button', { type: 'button', class: 'button', text: 'Скопировать' });
        // Same origin, but no permission to run scripts: the dialog can measure the page, the page runs nothing.
        var frame = element('iframe', { sandbox: 'allow-same-origin', title: 'Предпросмотр VIP-замка', class: 'svl-vip-preview' });
        var stage = element('div', { class: 'svl-vip-stage' }, [frame]);
        var previewNote = element('p', { class: 'svl-vip-preview-note', text: 'Предпросмотр сейчас недоступен — замок всё равно можно вставить.' });
        previewNote.hidden = true;
        var submit = element('button', { type: 'submit', class: 'button svl-vip-submit' });
        var cancel = element('button', { type: 'button', class: 'button', text: 'Отмена' });
        var close = element('button', { type: 'button', class: 'svl-vip-x', 'aria-label': 'Закрыть', text: '×' });
        var title = element('h2', { id: 'svl-vip-title' });
        var scope = element('p', { class: 'svl-vip-scope', id: 'svl-vip-scope' });
        var fields = element('div', {}, [
            element('label', {}, [document.createTextNode('Код доступа'), element('span', { class: 'svl-vip-code' }, [code, renew, copy]), codeHelp]),
            element('label', {}, [document.createTextNode('Оформление'), theme]),
            element('label', {}, [document.createTextNode('Тизер для поисковиков'), teaser])
        ]);
        var grid = element('div', { class: 'svl-vip-grid' }, preview ? [fields, element('figure', {}, [element('figcaption', { text: 'Так замок увидит читатель' }), stage, previewNote])] : [fields]);
        var form = element('form', { method: 'dialog' }, [
            element('header', {}, [title, close]),
            element('div', { class: 'svl-vip-main' }, [scope, grid]),
            element('footer', {}, [cancel, submit])
        ]);
        var dialog = element('dialog', { id: 'svl-vip-dialog', 'aria-labelledby': 'svl-vip-title', 'aria-describedby': 'svl-vip-scope' }, [form]);
        document.body.appendChild(dialog);

        renew.addEventListener('click', function () { code.value = rnd(8); schedule(); });
        copy.addEventListener('click', function () {
            var value = code.value.trim();
            if (!value || !navigator.clipboard) return;
            navigator.clipboard.writeText(value).then(function () {
                copy.textContent = 'Скопировано';
                setTimeout(function () { copy.textContent = 'Скопировать'; }, 1500);
            }).catch(function () {});
        });
        [code, teaser].forEach(function (field) { field.addEventListener('input', schedule); });
        theme.addEventListener('change', schedule);
        frame.addEventListener('load', fit);
        if (window.ResizeObserver) {
            var paneWidth = 0;
            new ResizeObserver(function () {
                if (stage.clientWidth === paneWidth) return;
                paneWidth = stage.clientWidth;
                fit();
            }).observe(stage);
        }
        cancel.addEventListener('click', function () { dialog.close(); });
        close.addEventListener('click', function () { dialog.close(); });
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            apply();
        });
        dialog.addEventListener('close', function () {
            clearTimeout(timer);
            request++;
            var editor = session && session.editor;
            session = null;
            if (editor) editor.focus();
        });
        return { dialog: dialog, title: title, scope: scope, code: code, codeHelp: codeHelp, theme: theme, teaser: teaser, frame: frame, stage: stage, previewNote: previewNote, submit: submit };
    }

    function apply() {
        if (!session || ui.submit.disabled) return;
        var data = values();
        var current = session;
        var editor = current.editor;
        // While the modal dialog is open the editor frame is inert: close first, then change the text.
        ui.dialog.close();
        editor.focus();
        editor.selection.moveToBookmark(current.bookmark);
        editor.undoManager.transact(function () {
            var tag = openingTag(current, data);
            if (current.lock) {
                current.lock.node.textContent = tag;
                return;
            }
            var open = paragraph(editor, tag);
            var close = paragraph(editor, '[/vip_locker]');
            if (current.blocks) {
                current.blocks.first.parentNode.insertBefore(open, current.blocks.first);
                editor.dom.insertAfter(close, current.blocks.last);
                return;
            }
            var placeholder = paragraph(editor, PLACEHOLDER);
            // The block found when the dialog opened: detection and insertion use the same place.
            var block = current.anchor && current.anchor.parentNode === editor.getBody() ? current.anchor : null;
            if (block) {
                editor.dom.insertAfter(close, block);
                block.parentNode.insertBefore(placeholder, close);
                block.parentNode.insertBefore(open, placeholder);
                // An empty paragraph the author was on gives its place to the lock.
                if (block.nodeName === 'P' && editor.dom.isEmpty(block)) editor.dom.remove(block);
            } else {
                editor.getBody().appendChild(open);
                editor.getBody().appendChild(placeholder);
                editor.getBody().appendChild(close);
            }
            editor.selection.select(placeholder, true);
        });
        editor.nodeChanged();
    }

    function open(editor) {
        // The post screen prints the preview endpoint and themes in its footer: read them when needed.
        preview = window.svlEditorPreview || preview;
        themes = preview && preview.themes ? preview.themes : {};
        ui = ui || build();
        var range = editor.selection.getRng();
        var state = lockAt(editor, range.startContainer, range.startOffset);
        var inline = Boolean(state && state.inline);
        var lock = state && !inline ? state : null;
        var blocks = state || editor.selection.isCollapsed() ? null : selectedBlocks(editor);
        // Shift+Up from below a lock: the selection starts on its closing line, the wrap starts after it.
        if (!state && blocks && blocks.first !== blockAt(editor, range.startContainer, range.startOffset, false)) {
            state = lockAt(editor, blocks.first, 0);
            inline = Boolean(state && state.inline);
            lock = null;
        }
        var attrs = lock ? lock.attrs : [];
        var initial = {
            code: lock ? attribute(attrs, 'code') || '' : '',
            theme: lock ? attribute(attrs, 'theme') || '' : '',
            teaser: lock ? attribute(attrs, 'teaser') || '' : ''
        };
        session = { editor: editor, anchor: blockAt(editor, range.startContainer, range.startOffset, false), lock: lock, inline: inline, blocks: blocks, refused: inline || Boolean(state && !lock) || Boolean(blocks && blocks.touchesLock), initial: initial, bookmark: editor.selection.getBookmark(2, true) };

        // Themes: the plugin's list, plus a theme an existing lock uses that the list no longer has.
        ui.theme.textContent = '';
        ui.theme.appendChild(element('option', { value: '', text: 'Как на сайте (по умолчанию)' }));
        Object.keys(themes).forEach(function (key) { ui.theme.appendChild(element('option', { value: key, text: themes[key] })); });
        if (initial.theme && !Object.prototype.hasOwnProperty.call(themes, initial.theme)) {
            ui.theme.appendChild(element('option', { value: initial.theme, text: initial.theme + ' (текущее)' }));
        }

        ui.title.textContent = '';
        ui.title.appendChild(element('span', { class: 'dashicons dashicons-lock', 'aria-hidden': 'true' }));
        ui.title.appendChild(document.createTextNode(lock ? 'VIP-замок: изменить' : 'VIP-замок'));
        ui.scope.textContent = scopeText(session);
        ui.scope.className = 'svl-vip-scope' + (session.refused || inline ? ' is-refused' : '');
        ui.code.value = lock ? initial.code : rnd(8);
        ui.theme.value = initial.theme;
        ui.teaser.value = initial.teaser;
        ui.submit.textContent = lock ? 'Сохранить' : (blocks ? 'Закрыть выделенное' : 'Вставить замок');
        ui.frame.removeAttribute('srcdoc');
        ui.previewNote.hidden = true;
        validate();
        ui.dialog.showModal();
        ui.code.focus();
        ui.code.select();
        refresh();
    }

    tinymce.PluginManager.add('svl_vip', function (editor) {
        editor.addButton('svl_vip_btn', {
            text: 'VIP',
            icon: 'dashicon dashicons-lock',
            tooltip: 'Закрыть часть статьи VIP-замком',
            classes: 'hs-vip-button',
            onclick: function () { open(editor); }
        });
    });
}());
