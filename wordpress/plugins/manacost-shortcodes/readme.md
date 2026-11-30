# Manacost Shortcodes

Собственная копия Shortcodes Ultimate для hs-manacost.ru: ядро 7.9.3 + Extra Shortcodes 1.8.2 + Additional Skins 1.6.1
в одном плагине, плюс компоненты, которые есть только в SU Pro (`su_countdown`, `su_posts_grid`).
Те же шорткоды `[su_*]`, та же разметка, те же стили и скрипты. Только для собственного сайта, не распространять.

## Что внутри

| Часть | Откуда | Изменения |
|---|---|---|
| `includes/`, `inc/`, `vendor/`, `admin/` | Shortcodes Ultimate 7.9.3 (GPLv3) | Freemius удалён (`includes/compat-freemius.php` — заглушка `su_fs()`), реклама Pro, оценка плагина и маркетинговая страница «О плагине» убраны. CSS — из 7.5.3 (как на проде; в 7.9.3 у `su-dropcap` добавлен `!important`). |
| `addons/extra/` | Extra Shortcodes 1.8.2 | Загрузка на `su/ready` (в оригинале шорткоды не регистрировались под ядром 7.x). Экранирование всех атрибутов (в оригинале XSS через атрибуты). У `su_testimonial` добавлены цвета из документации Pro: `text_color`, `background_color`, `cite_color`, `border_color`, `radius`. Лицензия, обновления и уведомления убраны. |
| `addons/skins/` | Additional Skins 1.6.1 | 65 стилей для heading, spoiler, tabs, quote; код регистрации без изменений. Лицензия и обновления убраны. |
| `modules/countdown/` | своя реализация по документации | `[su_countdown]`, 40 атрибутов, классы `sue-countdown-*`. |
| `modules/posts-grid/` | своя реализация по документации | `[su_posts_grid]`, 40 атрибутов, AJAX-пагинация с подписью атрибутов, классы `sue-posts-grid-*`. |
| `languages/` | wordpress.org (ядро 7.9.3), Extra, Skins | ru_RU. |

Шорткоды: 58 тегов ядра (из них 5 устаревших: carousel, document, frame, screenr, slider), 17 Extra, 2 модуля —
всего 77. Это все компоненты документации getshortcodes.com (69 статей-тегов) плюс служебные теги ядра.
Настройки хранятся в тех же опциях `su_option_*`: префикс, свой CSS, «небезопасные функции», шорткоды в описаниях рубрик —
всё подхватывается без переноса.

## Установка вместо оригинала

1. Резервная копия базы и `wp-content/plugins`.
2. Загрузить папку `manacost-shortcodes` в `wp-content/plugins/` (не активировать).
3. Отключить Shortcodes Ultimate, Shortcodes Ultimate: Extra Shortcodes, Shortcodes Ultimate: Additional Skins.
   Пока они включены, Manacost Shortcodes не запускается и показывает уведомление.
4. Активировать Manacost Shortcodes. Удалить `wp-content/mu-plugins/su-extra-init-fix.php`, если ставили временное исправление.
5. Сбросить кэш WP Rocket (и оптимизацию CSS/JS Perfmatters).

Откат: отключить Manacost Shortcodes, включить три оригинальных плагина, сбросить кэш. Тексты записей не меняются.

## Проверки (папка проекта `D:\Shortcode Ultimate`)

- `tools/schema_diff.py` — атрибуты и значения по умолчанию против оригинала.
- `tools/render_diff.py` — HTML каждого тестового примера против оригинала (`tests/allowed-diffs.json` — разобранные отличия).
- `tools/page_assets.py` — подключаемые CSS/JS и доступность всех файлов и картинок.
- `npx playwright test` — пиксельное сравнение до и после кликов (1280 и 375 px), поведение `su_countdown` и `su_posts_grid`.
