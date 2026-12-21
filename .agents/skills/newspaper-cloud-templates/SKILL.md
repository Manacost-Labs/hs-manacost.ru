---
name: newspaper-cloud-templates
description: Разобрать неверный single, header или footer Newspaper, назначение tdb_templates и расхождение Composer с публичной страницей hs-manacost.ru.
---

# Какой шаблон увидел читатель

Начните с двух страниц одного типа, проблемной и контрольной. Запишите тип запроса, ID объекта, тему, режим Composer или frontend и ожидаемую область назначения. Для поиска из корня проекта достаточно

```bash
jq -r '.plugins[] | select(.slug | startswith("td-")) | [.slug,.status,.version] | @tsv' config/wordpress-plugins.json
rg -n 'tdc_template_include|TDSP_THEME_PATH|tdc_header|tdc_footer' wordpress/plugins/td-composer/td-composer.php
rg -n 'tdb_template_type|td_default_site_post_template|tdb_(header|footer)_template' wordpress/plugins/td-composer/includes/tdc_main.php
```

1. **Есть ли обработчик.** В инвентаре есть Composer и Standard Pack. Отдельный Cloud Library не заявлен. Упоминание `tdb_templates` в PHP доказывает лишь поддержку формата. На изолированном сайте проверьте `post_type_exists('tdb_templates')`, регистрацию нужного шорткода и доступность редактора для этой роли. Если компонент отсутствует, зафиксируйте ограничение и проверьте обычную ветку. Не устанавливайте пакет ради проверки.
2. **Кто выбрал PHP.** В CI зафиксируйте basename и владельца итогового пути через наблюдатель `template_include` после остальных фильтров, возвращающий вход без изменений. На 99 Composer при наличии legacy ищет одноимённый файл дочерней темы, Standard Pack при его наличии, legacy и затем оставляет входной путь. Для category/tag проверьте ещё `HS_Category_Archive::template` на 100. Шапка и подвал имеют отдельные действия `tdc_header` и `tdc_footer`. Для single проследите `td-standard-pack/Newspaper/single.php` до `td_single_template_vars.php` и `loop-single.php`. Отдельно проверьте sidebar из категории и `td_post_theme_settings`.
3. **Кто выбрал данные.** При активном builder сопоставьте только конкретные ключи из поиска, включая мобильный вариант и язык, с индивидуальным назначением, значением `tdb_template_<ID>`, её типом `tdb_template_type`, статусом и revision. Префикс обозначает значение настройки. Числовой ID указывает на запись типа `tdb_templates`. Проверьте удалённую запись и неверный тип. Не выгружайте весь `td_011`.
4. **Что сохранилось.** На паре синтетических страниц смените один признак у копии шаблона в CI. После повторного открытия сравните назначение, хеш сохранённой разметки, видимость блока на телефоне, контрольную страницу и свежий HTML без Composer. Для восстановления нужны и предыдущая revision, и прежняя привязка. При изменении глобального значения проверьте обе страницы после отката.

Для различения сбоя загрузки админки и устаревшего HTML выполните локально

```bash
python3 -B -m unittest tests.test_admin_newspaper_filesystem tests.test_cache_purge_opcache.CachePurgeOpcacheTest.test_newspaper_theme_option_changes_invalidate_every_public_cache_layer
```

Эти фикстуры проверяют контекст файловой системы и реакцию на изменение `td_011`. Сохранение в Composer требует отдельной проверки. См. [Cloud Templates](../newspaper-tagdiv/cloud-templates.md) и [слои кеширования](../wordpress-runtime-stack/references/cache-layers.md).
