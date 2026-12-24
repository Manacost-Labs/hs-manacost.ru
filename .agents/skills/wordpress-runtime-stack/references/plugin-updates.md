# Обновление плагина, темы или drop-in

За одно изменение обновляется один плагин. Автообновление на production запрещено.

1. `make plugin-audit` показывает доступные версии. Платные плагины и tagDiv/Newspaper берутся вручную из кабинета автора.
2. Прочитайте список изменений новой версии и требования к PHP и WordPress на сайте автора.
3. Подготовьте код через `ops/plugins/prepare-update.py`. `ops/plugins/rocket-dropin.py` привязан к WP Rocket 3.24.3: для новой версии его контрольные суммы пересматриваются. Его команда `install` пишет `advanced-cache.php` прямо на production и нужна отдельным поручением. Содержимое чужого плагина руками не правится: наши отличия живут в MU-плагинах.
4. Обновите `config/plugins.json` и `config/wordpress-plugins.json`, затем `make contracts`, если изменились хуки, опции или endpoints.
5. Прогоните проверку владельца из таблицы и полный CI. Выпуск идёт по `wordpress-release-manager`.

| Плагин | Что должно остаться прежним |
|---|---|
| WP Rocket | статья и рубрика: промах, затем попадание; ленивая загрузка; меню и реклама работают с отложенным JS |
| Redis Cache | `wp redis status`, вход, сохранение записи, работа при недоступном Redis |
| Perfmatters | консоль без ошибок, меню, реклама, шорткоды, CLS |
| Wordfence | вход, сохранение, загрузка картинки, AJAX редактора |
| IndexPilot | `make seo-regression-test`, canonical и robots на обоих доменах |
| td-composer, td-standard-pack | главная, статья, рубрика и поиск по скиллу `newspaper-tagdiv` |
| Classic Editor, TinyMCE Advanced | сценарии `wordpress-article-editor` |

Откат — предыдущая версия плагина тем же путём выпуска. Если новая версия меняла базу, откат данных описывается до обновления по `wordpress-database-migrations`.
