---
name: newspaper-tagdiv
description: Develop, update, debug and review the Newspaper theme and tagDiv plugins. Use for any change to Newspaper_new, Composer, blocks, modules, theme CSS, header, footer or single, category and search templates.
---

# Newspaper и tagDiv

Тема `wordpress/themes/Newspaper_new`, Composer и Standard Pack лежат в Git как код поставщика. Страницу чаще всего меняет не тема, а MU-плагин проекта поверх неё. Сначала найдите владельца.

## Кто рисует страницу

| Видимая часть | Рисует | Где менять |
|---|---|---|
| Меню и панель телефона | `hs-manacost-site-header.php` через `pre_wp_nav_menu`, настройка `hs_manacost_site_header` включена | `hs-manacost-site-header/tree.php`, поведение в `hs-manacost-nav-menu/header.js` |
| Верхняя полоса, логотип, баннер | Newspaper | настройки темы `td_011`, реклама в `hs-manacost-ad-slots` |
| Главная | обычная страница с шорткодами Composer (`td_flex_block_1`, `td_block_big_grid_flex_1`) | Composer, состав записей разбирает [newspaper-query-loop](../newspaper-query-loop/SKILL.md) |
| Рубрика, тег, хаб | `hs-manacost-category-archive`, `template_include` на 100 | там же |
| Статья | `td-standard-pack/Newspaper/single.php`, шаблон `single_template_3` | хуки и MU-плагины `hs-article-*`, `hs-related-tag-tabs`, `hs-manacost-lightbox` |
| Страницы инструментов | свой модуль, например `hs-meta` | [готовые компоненты](../wordpress-shared-tool-ui/SKILL.md) |
| Ссылки подвала | `hs-manacost-footer.php` | там же |
| Мобильные поправки, тёмная тема, боковая колонка | `manacost-mobile-layout`, `manacost-color-scheme`, `manacost-smart-sidebar` | там же |

Cloud Library и мобильная тема tagDiv на сайте не установлены, типа записи `tdb_templates` нет, дочерней темы тоже. Советы из интернета про Cloud Templates и child theme здесь не применяются. Если назначение шаблона всё же вызывает вопрос, откройте [newspaper-cloud-templates](../newspaper-cloud-templates/SKILL.md).

## Порядок

1. Посмотрите, какие защищённые файлы уже затронуты

   ```sh
   python3 .agents/skills/newspaper-tagdiv/scripts/audit_newspaper_change.py --repo . --base HEAD --include-untracked
   ```

2. Выберите самый узкий способ: существующий MU-плагин, затем хук WordPress или tagDiv, затем регистрация через `td_api_*` из своего плагина, затем настройка Composer. Правка файлов темы и `td-*` нужна, только когда хука нет и владелец согласен переносить её при каждом обновлении.
3. Перед изменением имени класса, блока, модуля, шорткода или ключа настройки найдите все его упоминания в теме, `td-*` и MU-плагинах. Сохранённые страницы ссылаются на них по имени.
4. Проверьте в одноразовом WordPress главную, статью, рубрику, поиск и, если задет Composer, сохранение без изменений. Повторите аудит с `--staged --strict`.

Справки по теме: [Composer](composer.md), [блоки](blocks.md), [модули](modules.md), [Theme API](theme-api.md), [CSS темы](css-rules.md), [скорость](performance.md), [обновление и откат](change-safety.md), [Cloud Templates](cloud-templates.md), [дочерняя тема](child-theme.md).

## Нельзя

- Менять `TD_THEME_OPTIONS_NAME`, ID блоков и модулей, сериализованное содержимое без миграции и отката.
- Править только минифицированный файл. Рядом лежит исходник, меняются оба.
- Отключать `td-composer` или `td-standard-pack` на рабочем сайте ради проверки.
- Обновлять семейство tagDiv вместе с другой задачей.
