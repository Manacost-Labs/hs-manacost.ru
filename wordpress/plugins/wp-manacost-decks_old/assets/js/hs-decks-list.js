/**
 * «Список колод»: the «Ещё» row-action disclosure and «Копировать» for the deck shortcode.
 * Delegated from the document so rows re-rendered by Quick Edit keep working.
 */
(function () {
    'use strict';

    var OPEN_ROW = 'hs-deck-more-open';
    var live = null;

    function announce(text) {
        if (!live) {
            live = document.createElement('div');
            live.className = 'screen-reader-text';
            live.setAttribute('aria-live', 'polite');
            document.body.appendChild(live);
        }
        live.textContent = '';
        window.setTimeout(function () { live.textContent = text; }, 50);
    }

    function menuOf(toggle) {
        return document.getElementById(toggle.getAttribute('aria-controls'));
    }

    function setOpen(toggle, open) {
        var menu = menuOf(toggle);
        var row = toggle.closest('tr');
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (menu) {
            menu.classList.toggle('is-open', open);
        }
        if (row) {
            row.classList.toggle(OPEN_ROW, open);
        }
    }

    function closeAll(except) {
        document.querySelectorAll('.hs-deck-more__toggle[aria-expanded="true"]').forEach(function (toggle) {
            if (toggle !== except) {
                setOpen(toggle, false);
            }
        });
    }

    function copyText(text) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text);
        }
        return new Promise(function (resolve, reject) {
            var field = document.createElement('textarea');
            field.value = text;
            field.setAttribute('readonly', '');
            field.style.position = 'fixed';
            field.style.opacity = '0';
            document.body.appendChild(field);
            field.select();
            var copied = false;
            try {
                copied = document.execCommand('copy');
            } catch (error) {
                copied = false;
            }
            document.body.removeChild(field);
            if (copied) {
                resolve();
            } else {
                reject(new Error('copy failed'));
            }
        });
    }

    function copyShortcode(button) {
        var label = button.firstChild;
        var original = 'Копировать';
        copyText(button.getAttribute('data-copy')).then(function () {
            label.nodeValue = 'Скопировано';
            announce('Шорткод скопирован');
        }, function () {
            label.nodeValue = 'Выделите и скопируйте';
            var code = button.previousElementSibling;
            if (code && window.getSelection) {
                var range = document.createRange();
                range.selectNodeContents(code);
                window.getSelection().removeAllRanges();
                window.getSelection().addRange(range);
            }
        }).then(function () {
            window.setTimeout(function () { label.nodeValue = original; }, 2000);
        });
    }

    document.addEventListener('click', function (event) {
        var toggle = event.target.closest('.hs-deck-more__toggle');
        if (toggle) {
            var open = toggle.getAttribute('aria-expanded') !== 'true';
            closeAll(toggle);
            setOpen(toggle, open);
            return;
        }

        var copy = event.target.closest('.hs-deck-copy');
        if (copy) {
            copyShortcode(copy);
            return;
        }

        if (!event.target.closest('.hs-deck-more__menu')) {
            closeAll(null);
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') {
            return;
        }
        var holder = event.target.closest && event.target.closest('.hs-deck-more');
        if (!holder) {
            return;
        }
        var toggle = holder.querySelector('.hs-deck-more__toggle');
        if (toggle && toggle.getAttribute('aria-expanded') === 'true') {
            event.preventDefault();
            setOpen(toggle, false);
            toggle.focus();
        }
    });

    // Tabbing out of an open menu closes it, as a click elsewhere does.
    document.addEventListener('focusout', function (event) {
        var holder = event.target.closest && event.target.closest('.hs-deck-more');
        if (!holder) {
            return;
        }
        window.setTimeout(function () {
            if (!holder.contains(document.activeElement)) {
                var toggle = holder.querySelector('.hs-deck-more__toggle');
                if (toggle && toggle.getAttribute('aria-expanded') === 'true') {
                    setOpen(toggle, false);
                }
            }
        }, 0);
    });
}());
