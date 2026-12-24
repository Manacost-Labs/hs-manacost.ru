# Чертёж модуля перенесённой страницы

Эталоны в `wordpress/mu-plugins`: `hs-matchups` и `hs-meta` (самые новые, собраны из общих компонентов, начинать с них), `hs-bg-heroes` (список, детальные страницы, свой sitemap), `hs-assemble` (REST для выбора), `hs-arena-class-tiers` (графики). Перед написанием модуля открыть ближайший эталон целиком и повторить его решения; отличия обосновать в PR. Шапку из `hs-arena-*`, `hs-expansions` и `hs-bg-games` не копировать, там старые отдельные версии.

## Файлы

```
wordpress/mu-plugins/hs-<module>.php        загрузчик: require файлов, cron, REST, Page::register()
wordpress/mu-plugins/hs-<module>/
  page.php      маршрут, 404, редирект на канонический путь, шаблон, ассеты, body_class, purge
  sync.php      WP-Cron импорт через Manacost_Koloda_API в неавтозагружаемую опцию
  data.php      валидация и проекция ответа API в данные для показа (чистые функции)
  render.php    серверная разметка (всё экранируется при сборке)
  seo.php       title, description, canonical, robots, OG/Twitter, schema graph
  template.php  get_header(); echo Page::body(); get_footer();
  rest.php      только если нужен выбор без перезагрузки; публичные GET с ограниченными параметрами
  <module>.css / <module>.js
tests/<module>/   setup.php, verify.php, provider.php (стаб API), browser.mjs
ops/integration/<module>.sh
docs/runbooks/<module>.md
```

Класс-префикс `HS_<Module>_`, опции `hs_<module>_*`, хук cron `hs_<module>_sync`, корневой элемент контента `<main id="hs-<module>">` внутри `td-main-content-wrap td-container-wrap > td-container > td-pb-row > td-pb-span12 td-main-content` — так страница встаёт в сетку Newspaper между шапкой и подвалом.

## Маршрут (page.php)

- `request` фильтр: строгий regex пути → `array( QUERY_VAR => 1 )`; на других путях опцию-выключатель не читать (лишний запрос на каждой странице).
- `parse_query`: сбросить `is_home/is_archive/is_404/is_singular/is_page`.
- `posts_pre_query`: пустой массив для главного запроса страницы — без SQL.
- `pre_handle_404` **на приоритете 20**: Newspaper `tagdiv_pre_handle_404` (10) превращает виртуальную страницу в 404, если `url_to_postid()` находит старое вложение с таким slug (так сломалось `/battleground/heroes/` на production). Проверка приоритета — в PHP-фикстуре.
- `template_redirect` (1): 301 вариантов пути на канонический с сохранением query string; собрать тело один раз; `status_header( 200 )`.
- `template_include` (100, после `tdc_template_include` 99) → `template.php`.
- Выключатель `hs_<module>_disabled`: страница отдаёт обычный 404, cron снимает расписание, пункт меню скрывается; при `add_option_/update_option_/delete_option_` — purge.
- `purge()`: `rocket_clean_files()` только для своего пути на основном домене и зеркале. Не чистить весь кэш.

## Данные (sync.php, data.php)

- Только `Manacost_Koloda_API::get( $path, $query )`; новый путь добавить в `valid_path`, параметры — в `valid_query`, с тестом отказа для неизвестного пути и параметра.
- Импорт по cron; рендер читает только локальный снимок. Блокировка от параллельного импорта через transient.
- Валидировать каждую строку: числа в диапазоне, известные классы/форматы, id карт `[A-Za-z0-9_]`. Отбрасывать ответ целиком, если он пустой, старше текущего снимка или не согласован по счётчикам — показывать прошлый снимок с датой («Данные на …» / «Архив за …»).
- Опция с `autoload = false` (проверка `! isset( wp_load_alloptions()['<option>'] )` в фикстуре).
- Событие результата импорта (`do_action( 'hs_<module>_sync_result', $stats )`) для наблюдаемости.

## Разметка

- Первый экран, фильтры-ссылки и таблицы рендерит сервер; JS улучшает (сортировка, раскрытие), но без него страница полезна.
- Фильтры — обычные ссылки с параметрами (`?format=wild`) или `<form method="get">`; состояние выбора видно в URL.
- Таблицы — настоящие `<table>` с `<caption>`/`<th scope>`; на узком экране прокрутка внутри обёртки, без горизонтального скролла страницы.
- Картинки карт: `width`/`height`, `alt` с названием карты, `loading="lazy" decoding="async"` кроме первого экрана; домен изображений тот же, что у соседних модулей (`api.kolodahearthstone.com/uploads/...` или `art.hearthstonejson.com`), без `referrer` страницы (`referrerpolicy="no-referrer"`).
- Шапка, фильтры, плитки, колоды и ссылки на архетип — из [готовых компонентов](clean-port-rules.md#дизайн-манакоста).
- Тексты по-русски, названия карт и архетипов — из русского словаря API (`archetype-translation-sources`), не английские.

## Производительность

- Бюджет для новой страницы (мобильный профиль): LCP ≤ 2,5 с, CLS ≤ 0,05, TBT без длинных задач от своего JS > 200 мс, собственные CSS+JS ≤ 60 КБ gzip, HTML ≤ 250 КБ.
- CSS/JS подключаются только на своей странице, версия по `filemtime`.
- `rocket_rucss_external_exclusions`/`perfmatters_rucss_excluded_stylesheets` — только для своего CSS, если состояния появляются после взаимодействия; `rocket_delay_js_exclusions` — только для скрипта, который должен ответить на первый тап.
- `rocket_use_native_lazyload_images` → `true` на своей странице (WP Rocket `data-no-lazy` иначе снимает нативный lazy).
- Не подгружать шрифты, библиотеки графиков и аналитику HearthPulse. Графики — inline SVG, как в `hs-arena-class-tiers/charts.php`.

## Меню, хлебные крошки, sitemap

- Пункт в `wordpress/mu-plugins/hs-manacost-site-header/tree.php` в своём разделе (Колоды / Поля сражений / Арена), скрывается при выключателе.
- Детальные страницы (карта, герой, архетип) — свой sitemap (`/sitemap-<module>.xml`) по образцу `hs-bg-heroes` (`SITEMAP_PATH`), только записи с данными.

## Тесты

- `tests/<module>/verify.php` (WP-CLI eval-file на integration): импорт из стаба через настоящий WP HTTP, маршрут, 301 варианта пути, выключатель (404 + меню), отказ неизвестных параметров REST, отсутствие автозагрузки.
- `tests/<module>/browser.mjs` (Playwright из закреплённого образа): 320/390/768/1024/1440, без горизонтального скролла, фильтры, работа без внешних картинок, тёмная тема через `localStorage['hs-color-scheme']='dark'`.
- Ворота `scripts/audit_port_page.py` на сохранённом HTML integration-страницы.
- Зарегистрировать набор в четырёх местах по образцу `matchups`: строка в цели `integration` файла `Makefile`, `SUITE_STEPS` в `ops/ci/quality_plan.py`, шаг в `.github/workflows/quality.yml`, правило с путями в `config/change-impact-map.json`. Без второго и третьего CI страницу не проверит.
- Новый раздел выходит с `noindex` до первого импорта данных. Импорт на production пишет в базу, поэтому поручение на него нужно до выпуска. После выпуска запустить импорт и сменить версию HTML на прокси, иначе они отдадут пустую страницу из кеша.
