# Manacost Shortcodes

Собственная копия Shortcodes Ultimate для hs-manacost.ru: ядро 7.9.3 + Extra Shortcodes 1.8.2 + Additional Skins 1.6.1
в одном плагине, плюс компоненты, которые есть только в SU Pro (`su_countdown`, `su_posts_grid`).
Те же шорткоды `[su_*]`, та же разметка, те же стили и скрипты. Только для собственного сайта, не распространять.

## Что внутри

| Часть | Откуда | Изменения |
|---|---|---|
| `includes/`, `inc/`, `vendor/`, `admin/` | Shortcodes Ultimate 7.9.3 (GPLv3) | Freemius удалён (`includes/compat-freemius.php` — заглушка `su_fs()`), реклама Pro, оценка плагина и маркетинговая страница «О плагине» убраны. CSS — из 7.5.3 (как на проде; в 7.9.3 у `su-dropcap` добавлен `!important`). |
| Генератор «Вставить шорткод» | Shortcodes Ultimate 7.5.3 | Тот же, что на сайте: `inc/core/generator.php`, `generator-views.php`, `admin/css/generator.css`, `includes/js/generator/index.js`, `inc/core/assets.php` — файлы 7.5.3 без изменений, кроме полей даты и времени (нужны только `su_countdown` и `su_conditional`). Порядок и группы шорткодов в списке как в 7.5.3; `su_conditional`, `su_countdown`, `su_posts_grid` — в конце списка. Кнопки «Улучшить до PRO» нет. |
| `addons/extra/` | Extra Shortcodes 1.8.2 | Загрузка на `init:30` после шорткодов ядра (в оригинале шорткоды не регистрировались под ядром 7.x). Экранирование всех атрибутов (в оригинале XSS через атрибуты). У `su_testimonial` добавлены цвета из документации Pro: `text_color`, `background_color`, `cite_color`, `border_color`, `radius`. Лицензия, обновления и уведомления убраны. |
| `addons/skins/` | Additional Skins 1.6.1 | 65 стилей для heading, spoiler, tabs, quote; код регистрации без изменений. Лицензия и обновления убраны. |
| `modules/countdown/` | своя реализация по документации | `[su_countdown]`, 40 атрибутов, классы `sue-countdown-*`. |
| `modules/posts-grid/` | своя реализация по документации | `[su_posts_grid]`, 40 атрибутов, AJAX-пагинация с подписью атрибутов, классы `sue-posts-grid-*`. |
| `gallery/`, `admin/class-shortcodes-ultimate-admin-gallery.php` | своё (1.2.0) | «Шорткоды → Все шорткоды» вместо страницы-обзора: все шорткоды сайта из `$shortcode_tags` с живым предпросмотром. См. раздел ниже. |
| `languages/` | wordpress.org, Extra, Skins | ru_RU. Ядро — переводы 7.5.3, которые стоят на сайте (те же тексты в админке и на страницах), плюс строки 7.9.3 и наши переводы новых строк (`tools/merge_mo.py`). |

Шорткоды: 58 тегов ядра (из них 5 устаревших: carousel, document, frame, screenr, slider), 17 Extra, 2 модуля —
всего 77. Это все компоненты документации getshortcodes.com (69 статей-тегов) плюс служебные теги ядра.
Настройки хранятся в тех же опциях `su_option_*`: префикс, свой CSS, «небезопасные функции», шорткоды в описаниях рубрик —
всё подхватывается без переноса.

## Галерея «Шорткоды → Все шорткоды»

`admin.php?page=shortcodes-ultimate` — все шорткоды, зарегистрированные на сайте (не только `[su_*]`: Hearthstone, Колода, VIP,
tagDiv, Members, WordPress, любые новые плагины). Доступна всем, кто пишет статьи (`edit_posts`); настройки плагина по-прежнему
только `manage_options`.

- Данные карточек: `[su_*]` — из определений генератора; остальные — `gallery/catalog.json` (описание, атрибуты, пример,
  `mode`: `live` или `static` с причиной). Шорткод без описания появляется сам: общая карточка и предпросмотр «как есть».
- Примеры берут настоящие данные сайта (последняя колода, картинки, ссылка на YouTube) или настоящее использование из
  опубликованных статей (`"real": true`). Всё после `[vip_locker` и тексты с ограничением доступа в примеры не попадают.
- Предпросмотр: `/?mcs_sc_preview=<тег>&mcs_nonce=…` (`MCS_Gallery_Preview`). Только `edit_posts` + nonce, `no-store, private`,
  `noindex`, `DONOTCACHEPAGE`/`DONOTROCKETOPTIMIZE`, без панели администратора, аналитики, рекламы и service worker.
  Страница — виртуальная (ID 0) со стилями и скриптами темы; внутри запросы, кроме GET, и переходы по ссылкам блокируются.
  Каждый предпросмотр — отдельный запрос в iframe (sandbox без форм и всплывающих окон), грузится при прокрутке, по три сразу.
- `static`: реклама (показ засчитывается), события и счётчики, внешние запросы с сервера (RSS, CSV, oEmbed, API tagDiv),
  подключение файлов, шорткоды, которые работают только в контексте своей страницы.
- Проверки: `tests/test_shortcodes_gallery.py`, `WP_TEST_PORT=<порт> bash ops/integration/shortcodes-gallery.sh`.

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
- `tests/visual/admin-parity.spec.mjs` — генератор против оригинала: список, фильтры, поля каждого шорткода, вставленный текст, скриншоты.
- `tools/showcase.py` — каталог всех компонентов на локальном сайте.
