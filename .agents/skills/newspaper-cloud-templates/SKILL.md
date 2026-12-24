---
name: newspaper-cloud-templates
description: Почему hs-manacost.ru показал не тот шаблон статьи, шапку, подвал или вид рубрики, и почему Composer расходится с публичной страницей.
---

# Какой шаблон увидел читатель

Начните с двух страниц одного типа, проблемной и контрольной. Запишите тип запроса, ID объекта, тему, режим Composer или frontend и ожидаемую область назначения. Для поиска из корня проекта достаточно

```bash
jq -r '.plugins[] | select(.slug | startswith("td-")) | [.slug,.status,.version] | @tsv' config/wordpress-plugins.json
rg -n 'tdc_template_include|TDSP_THEME_PATH|tdc_header|tdc_footer' wordpress/plugins/td-composer/td-composer.php
rg -n 'tdb_template_type|td_default_site_post_template|tdb_(header|footer)_template' wordpress/plugins/td-composer/includes/tdc_main.php
```

1. **Свой код раньше темы.** Шапку выводит `hs-manacost-site-header`, пока опция `hs_manacost_site_header` включена, подвал — `hs-manacost-footer`, рубрики и метки — `hs-manacost-category-archive`, поиск — `hs-manacost-search`. Статьи рисует `single_template_3`, главную — сохранённые шорткоды Composer на странице 168224. Плагина Cloud Library на сайте нет, тип `tdb_templates` не зарегистрирован: упоминания `tdb_*` в PHP и в `td_011` на страницу не влияют.
2. **Кто выбрал PHP.** В CI зафиксируйте basename и владельца итогового пути через наблюдатель `template_include` после остальных фильтров, возвращающий вход без изменений. На 99 Composer при наличии legacy ищет одноимённый файл дочерней темы, Standard Pack при его наличии, legacy и затем оставляет входной путь. Для category/tag проверьте ещё `HS_Category_Archive::template` на 100. Шапка и подвал имеют отдельные действия `tdc_header` и `tdc_footer`. Для single проследите `td-standard-pack/Newspaper/single.php` до `td_single_template_vars.php` и `loop-single.php`. Отдельно проверьте sidebar из категории и `td_post_theme_settings`.
3. **Кто выбрал данные.** Сверьте конкретные ключи `td_011` из поиска, настройки записи `td_post_theme_settings` и настройки рубрики. Читайте нужное вложенное поле, а не всю опцию.
4. **Что сохранилось.** На паре синтетических страниц смените один признак у копии шаблона в CI. После повторного открытия сравните назначение, хеш сохранённой разметки, видимость блока на телефоне, контрольную страницу и свежий HTML без Composer. Для восстановления нужны и предыдущая revision, и прежняя привязка. При изменении глобального значения проверьте обе страницы после отката.

Для различения сбоя загрузки админки и устаревшего HTML выполните локально

```bash
python3 -B -m unittest tests.test_admin_newspaper_filesystem tests.test_cache_purge_opcache.CachePurgeOpcacheTest.test_newspaper_theme_option_changes_invalidate_every_public_cache_layer
```

Эти фикстуры проверяют контекст файловой системы и реакцию на изменение `td_011`. Сохранение в Composer требует отдельной проверки. См. [Cloud Templates](../newspaper-tagdiv/cloud-templates.md) и [слои кеширования](../wordpress-runtime-stack/references/cache-layers.md).
