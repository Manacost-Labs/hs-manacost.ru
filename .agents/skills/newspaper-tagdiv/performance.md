# Скорость темы

Документация: [Newspaper](https://forum.tagdiv.com/newspaper-theme-documentation/).

Уже работает на сайте, прежде чем добавлять новое

- `manacost-performance-optimizer.php`: шрифты главной, первый экран, отложенные сторонние скрипты;
- `hs-manacost-newspaper-trim.php`: лишние файлы темы;
- `manacost-shared-theme-styles.php`: критический CSS;
- `hs-admin-load-trim.php`, `hs-admin-ajax-guard.php`: админка;
- WP Rocket, Redis, Perfmatters и кеш прокси, порядок в [слоях кеша](../wordpress-runtime-stack/references/cache-layers.md).

Файл темы убирают после проверки, что его не ждёт ни один шорткод на странице. Счётчик просмотров, реклама и сохранение Composer входят в проверку до и после. Измерение по `docs/runbooks/public-page-speed.md`.
