# Перенос статей kolodahearthstone.com на hs-manacost.ru

Решение владельца (2026-12-03): hs-manacost.ru становится основным сайтом для
всех статей Koloda, VIP-замок переносится, колоды встраиваются в колоды
hs-manacost.

## Что входит в релиз

- `wordpress/plugins/koloda-vip-locker` — плагин «KolodaHearthstone Locker»
  (`Manacost-Labs/kolodahearthstone.com` @ 303ee00): шорткод `[vip_locker]`,
  коды доступа, REST `vip/v1/*` для `kha-vip-bot` и HearthPulse, одноразовые
  ссылки, статистика. Убраны модуль главной Koloda (`svl-home-redesign.php`)
  и папка бота. SEO-вывод модуля `svl-seo.php` (title, canonical, robots, OG,
  схема, `sitemap-vip.xml`, размеры картинок) выключен: всё это делает IndexPilot,
  который сам распознаёт `[vip_locker]` как платный блок. Включить обратно:
  `define('SVL_SEO_OUTPUT', true)`. С версии 4.1 замок нарисован в языке
  сайта (синяя шапка, плоская золотая кнопка, белая карточка) — все стили в
  `assets/css/vip-lock.css`; темы `cream`, `dark`, `minimal`, старые `gaming` и
  `sunset` показываются как `dark` и `cream`.
- `wordpress/plugins/koloda-content-shortcodes` — `[table]` и `[khs_poll]` из
  «KolodaHearthstone: Shortcodes» без изменений (баннеры и спойлеры на
  hs-manacost уже есть).
- `ops/koloda-migration/` — экспорт, импорт, откат и редиректы Koloda.

Плагины после деплоя неактивны и ничего не меняют, пока их не включить.

С версии 4.0.4 замок проверяется на сервере: страница (и REST `wp/v2/posts`)
не содержит ни закрытого текста, ни кода. Текст отдаёт `POST /wp-json/svl/v1/unlock`
после проверки кода, подписанного HMAC доступа в HttpOnly-cookie `svl_access`
(его же выдают ссылки бота и magic-ссылки) или права редактировать запись.
Неверные коды ограничены 10 за 15 минут на IP. Читаемая cookie `svl_has_access`
лишь подсказывает странице сделать запрос и доступа не даёт. Старые cookie
`vip_access_<код>` больше не принимаются.

Предпросмотр замка в редакторе (`svl_preview_locker`) — статичная страница без
скриптов со встроенным `vip-lock.css`; окно «VIP» верстает её по ширине колонки
статьи и уменьшает до своей панели, поэтому замок виден целиком.

## Порядок

Все команды — от пользователя `koloda`; рабочая папка с бандлом и отчётами
`/var/www/koloda/data/.koloda-migration` (0700: там e-mail комментаторов и
секрет бота). `R=/srv/projects/wordpress/hs-manacost.ru`.

1. Экспорт с Koloda (только чтение, ~2 мин):

   ```sh
   wp --path=/var/www/koloda/data/www/kolodahearthstone.ru --skip-themes \
     eval-file $R/ops/koloda-migration/export.php out=$DIR/bundle.json
   ```

2. Staging: активировать плагины и импортировать.

   ```sh
   S=/var/www/koloda/data/www/test-hs-manacost-wordpress
   wp --path=$S plugin activate koloda-vip-locker koloda-content-shortcodes
   wp --path=$S --skip-themes eval-file $R/ops/koloda-migration/import.php \
     bundle=$DIR/bundle.json report=$DIR/report-staging.json \
     admin=ArdasmanLL author=ArdasmanLL options=1
   ```

   Проверить в браузере: замок и разблокировку кодом, колоды, таблицы, опрос,
   картинки, мобильную и тёмную тему, отсутствие `kolodahearthstone.com/wp-content`
   в HTML.

3. Production: сначала `dry_run=1`, затем тот же импорт с
   `report=$DIR/report-prod.json`. Ожидаемо (бандл 2026-12-03): 77 обновлений
   анонсов, 11 новых статей, 276 колод найдено по коду, 279 создано (скрыты из
   ленты), ~1490 файлов, 68 правил IndexPilot отключено.
   Затем точечная очистка кеша статей (WP Rocket чистит обновлённые записи сам)
   и проверка основного домена, зеркала и прокси.

4. Переключить выдачу VIP-ссылок на hs-manacost.ru: `WP_BASE_URL` у
   `kha-vip-bot` и `KHA_VIP_WP_BASE_URL` у HearthPulse. Секрет бота перенесён
   опцией `svl_bot_secret`.

5. Редиректы на Koloda (после проверки прода):

   ```sh
   wp --path=/var/www/koloda/data/www/kolodahearthstone.ru --skip-themes \
     eval-file $R/ops/koloda-migration/koloda-redirects.php report=$DIR/report-prod.json [catch_all=1]
   ```

   `catch_all=1` отправляет остальные публичные страницы Koloda на главную
   hs-manacost, оставляя wp-admin, вход, REST и cron.

## Диск и SVG

Импорт останавливается, если на диске uploads меньше `min_free_gb` (по
умолчанию 3 ГБ): локальные копии уходят в S3 воркером offload примерно через
20 минут, после этого импорт можно просто перезапустить. SVG-схемы статей
загружаются только на время импорта и только без скриптов, обработчиков
событий и `javascript:`.

## Оформление

Каждая статья оборачивается в `[su_note note_color="#f6eddc" radius="10"]`
(пергамент, как в большинстве статей hs-manacost), если уже не начинается с
`su_note`. Категория «Vip Раздел» в tagDiv настроена без сайдбара, поэтому, как
у остальных VIP-статей, в `td_post_theme_settings` ставится
`td_sidebar_position = sidebar_right`. Повторный импорт уже перенесённых статей
с `only=` и `min_free_gb=1` меняет только оформление (картинки переиспользуются).

## Повторный запуск

Импорт идемпотентен: статьи, файлы, колоды и комментарии помечены id с Koloda
(`_koloda_source_*`). Новые статьи Koloda после первого прогона — свежий
экспорт и импорт с `only=<slug>`.

## Радар Vicious Syndicate

Плагин `hs-parses-graphs-wp` (как на Koloda, 1.1.15) рисует `[hs_vs_radar_chart]`;
данные идут через его REST-прокси `hs-parses-graphs/v1/*` с `api.kolodahearthstone.com`
и `api.decks.hs-manacost.ru`. После выкладки и активации плагина:

```sh
sudo -u koloda wp --path=/var/www/koloda/data/www/hs-manacost.ru --skip-themes \
  eval-file $R/ops/koloda-migration/vs-radar-pages.php \
  report=$DIR/report-radar.json author=ArdasmanLL menu_parent=<id пункта «Гайды» в меню «Шапка»>
sudo -u koloda wp --path=/var/www/koloda/data/www/kolodahearthstone.ru --skip-themes \
  eval-file $R/ops/koloda-migration/koloda-redirects.php report=$DIR/report-radar.json
```

Создаются `/vs-radar/` (баннеры классов со ссылками) и 11 страниц `/vs-radar/<класс>/`
с баннером и радаром, закреплённым на классе. Баннеры копируются из uploads Koloda
один раз. Повторный запуск обновляет только страницы с меткой `_koloda_radar_page`,
`undo=1` удаляет ровно их и пункты меню. `menu_parent=` добавляет в «Гайды» один пункт «VS Радар» (иконка `hs-ico-grid`, подпись) сразу после первого пункта, один раз (метка `_koloda_radar_menu`). Классы в меню не добавляются: мега-меню показывает пункт с вложенными как голый заголовок; страницы классов открываются с `/vs-radar/`. Ссылка «VS Радар» есть и в колонке «Гайды» подвала (`hs-manacost-footer.php`). Редиректы: `/vicious-syndicate-radar/` и `/vs-radar/<класс>/`
на Koloda → hs-manacost.

## Проверка

`ops/koloda-migration/verify.php` (только чтение) сравнивает каждую статью
бандла с копией: текст слово в слово, шорткоды, коды замков, коды колод по
порядку, картинки, обложку, VIP-рубрику, комментарии, рамку, сайдбар и опросы.
Итог 2026-12-03: 88/88 без замечаний, 929/929 колод, 1506 картинок отдают 200.

## Откат

```sh
wp --path=<site> --skip-themes eval-file $R/ops/koloda-migration/rollback.php report=$DIR/report-<site>.json [dry_run=1] [purge_media=1]
wp --path=/var/www/koloda/data/www/kolodahearthstone.ru --skip-themes eval-file $R/ops/koloda-migration/koloda-redirects.php undo=1
```

Откат возвращает анонсам прежний текст (из `_koloda_migration_backup`), убирает
в корзину созданные статьи и снова включает редиректы IndexPilot. Созданные
колоды остаются скрытыми из ленты.
