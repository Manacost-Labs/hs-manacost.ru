# Роли и права: «Пользователи → Роли» и роль «Автор»

MU-плагин `wordpress/mu-plugins/hs-roles.php` заменяет плагин Members.

## Что делает

- **«Пользователи → Роли»** (`users.php?page=hs-roles`, право `manage_options`): список ролей с числом пользователей; создание, клонирование, переименование; права по разделам (Основное, Записи, Страницы, Медиафайлы, Колоды, Комментарии, Пользователи, Плагины/темы/настройки, SEO, Другие плагины, Конструктор tagDiv) с русским названием и техническим именем, поиск по правам и «Только включённые»; удаление только своих ролей без пользователей. Старые адреса Members (`admin.php?page=roles`, `…&action=edit&role=…`, `page=members`, `page=role-new`, `page=members-settings`) после отключения Members открывают этот экран.
- **Защита от потери доступа**: у `administrator` нельзя снять `manage_options`, `promote_users`, `edit_users`, `list_users` и `hs_deck_publish_to_feed` (обычное сохранение роли возвращает их, если их нет); изменение, после которого текущий пользователь теряет `manage_options` (с учётом всех его ролей и личных прав), не сохраняется. Встроенные роли и роль по умолчанию для новых пользователей не удаляются.
- **Хранение**: роли и права лежат в опции `wp_ksoo_user_roles` (через `WP_Roles`) — там же, где их хранил Members, поэтому после удаления Members роли и права не меняются. Одно сохранение роли — одна запись опции.
- **Явные запреты** Members (право со значением `false`) сохраняются и показываются как «явно запрещено». Как и в Members, у пользователя с несколькими ролями запрет любой роли сильнее разрешения (фильтр `user_has_cap`).

## Роль «Автор» (`author`)

Встроенная роль `author` (на production у неё 0 пользователей) получает название «Автор» и ровно эти права:
`read`, `level_0..2`, `edit_posts`, `edit_published_posts`, `publish_posts`, `upload_files`,
`edit_hs_decks`, `edit_published_hs_decks`, `publish_hs_decks`, `create_hs_decks`, `assign_hs_deck_terms`,
`hs_author_workspace`. Все `delete_*`, `*_others_*` и права плагинов (AIOSEO, конструктор tagDiv, Rank Math, Wordfence) у роли сняты.

Правила, привязанные к праву `hs_author_workspace` (не к названию роли, поэтому клон «Автора» ведёт себя так же; у пользователя с `manage_options` правило не действует):

- в меню только **Записи, Колоды, Медиафайлы, Шорткоды** (по slug: `edit.php`, `unified-hs-plugins`, `upload.php`, `shortcodes-ultimate`); внутри «Колод» — только список и «Добавить колоду»; «Профиль» открыт из верхней панели, свои пароли приложений в нём можно отозвать;
- «Шорткоды» (`admin.php?page=shortcodes-ultimate`) открываются «Автору» по `edit_posts`. Плагин шорткодов закрывает верхнюю страницу фильтруемым правом `su/admin/capability` (по умолчанию `manage_options`); hs-roles подставляет `edit_posts` только пользователям рабочего места и только пока плагин регистрирует верхнюю страницу (`admin_menu`, приоритет 0). Настройки плагина (`shortcodes-ultimate-settings`, приоритет 20) остаются `manage_options` и для «Автора» отвечают 403. Галерея шорткодов (PR #459) сама открывает страницу для `edit_posts` — тогда фильтр просто не участвует. Кнопку «Вставить шорткод» в редакторе по-прежнему регулирует настройка плагина `su_option_generator_access`; hs-roles её не меняет;
- консоль `wp-admin/index.php` ведёт в список записей; любой другой экран (комментарии, инструменты, настройки, страницы плагинов, `admin.php?page=…` кроме `shortcodes-ultimate`) отвечает 403, а не только скрыт из меню;
- списки записей, колод и медиатеки (включая сетку, окно выбора файла AJAX `query-attachments` и REST `/wp/v2/media`) показывают только свои материалы; счётчики «Все (N)» — тоже свои;
- удалить или отправить в корзину нельзя ничего (записи, колоды, файлы, рубрики, пользователи), редактировать и модерировать комментарии нельзя — даже если потом добавить роли `delete_*` право (фильтр `map_meta_cap`).

Допущение: «Автор» публикует свои записи сам, как стандартный автор WordPress (`publish_posts`). Чтобы записи шли только на проверку, снимите «Публиковать записи» на экране ролей.

## Скрытый пул колод

Право `hs_deck_publish_to_feed` («Публиковать колоды в ленту»). Пользователь **без** него может публиковать колоды, но колода всегда сохраняется с `_hide_from_feed = '1'` — в скрытый пул, не в ленту `[hs_decks]`:

- защита на уровне метаданных: фильтры `add_post_metadata`, `update_post_metadata`, `delete_post_metadata` для `_hide_from_feed` у `hs_deck` — любой путь (форма редактора, массовые действия списка, быстрое редактирование, REST meta, AJAX плагина) записывает `'1'`;
- страховка `save_post_hs_deck` (приоритет 99) ставит `'1'` и тем колодам, где путь сохранения не трогал метаполе;
- в интерфейсе: галочка «Не публиковать в ленту колод» включена и заблокирована с пояснением, массового действия «Показать в ленте» нет.

Если редактор показал колоду автора в ленте, а автор потом её сохранит, колода снова уйдёт в скрытый пул. Запросы без пользователя (cron, WP-CLI без `--user`) правило не трогает. Пользователей с `manage_options` (администраторы) правило не ограничивает никогда — даже если у их роли нет `hs_deck_publish_to_feed`, например после отката ролей к копии до выпуска. Остальные публикаторы колод (`editor`, `hearthstone_author`, учётная запись публикатора Deckview через REST, если у неё нет `manage_options`) зависят от этого права, поэтому откат ролей сразу возвращает его (см. «Откат»).

## Версия значений по умолчанию

Права «Автора» и выдача `hs_deck_publish_to_feed` записываются **один раз** на версию: маркер `hs_roles_version` (сейчас `1`, `HS_Roles_Migration::VERSION`). Миграция идёт на `init` первого запроса после выкладки. Правки на экране ролей после этого не перезаписываются. Повышение версии в коде заново применяет права «Автора» — такой выпуск должен это явно описывать.

При миграции `hs_deck_publish_to_feed` получают `administrator`, `editor` и каждая роль, у которой уже есть `publish_hs_decks` или `import_hs_decks` (кроме ролей с `hs_author_workspace`), — поведение существующих публикаторов колод и импорта не меняется. Новая роль получает это право только галочкой.

## Выпуск и удаление Members

Merge в `main` выкладывает staging и затем автоматически продвигает production, а миграция ролей выполняется на первом запросе. Поэтому **резервные копии снимаются до merge**. Команды выполняет координатор; агенты не меняют runtime.

```bash
STAGE=/var/www/koloda/data/www/test-hs-manacost-wordpress
PROD=/var/www/koloda/data/www/hs-manacost.ru
WP='sudo -n -u koloda wp --skip-themes --skip-plugins'
BK=/srv/backups/hs-manacost-roles-$(date +%Y%m%d-%H%M%S)
sudo install -d -m 0700 -o "$USER" "$BK"
```

### 1. До merge: стоп-проверки (только чтение) обеих сред

Members, кроме ролей, даёт шорткоды ограничения доступа, ограничение записей по ролям и несколько ролей у одного пользователя. После его отключения шорткоды выводятся как текст, ограничения записей снимаются, а сохранение такого пользователя на стандартном экране оставит ему одну роль. Поэтому до отключения:

```bash
for env in STAGE PROD; do
  echo "== $env"
  $WP --path="${!env}" eval '
    global $wpdb;
    foreach ( array( "members_access", "access", "members_logged_in", "members_not_logged_in", "members_feed", "is_user_logged_in", "feed" ) as $tag ) {
      $like = "%" . $wpdb->esc_like( "[" . $tag ) . "%";
      printf( "[%s]: %d\n", $tag, $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type <> %s AND post_content LIKE %s", "revision", $like ) ) );
    }
    foreach ( array( "_members_access_role", "_role", "_members_only", "_members_access_error" ) as $key ) {
      printf( "%s: %d\n", $key, $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", $key ) ) );
    }
    printf( "members_active_addons: %s\n", wp_json_encode( get_option( "members_active_addons", null ) ) );
    $settings = (array) get_option( "members_settings", array() );
    foreach ( array( "private_blog", "private_feed", "private_rest_api" ) as $key ) {
      printf( "members_settings.%s: %s\n", $key, empty( $settings[ $key ] ) ? "off" : "ON" );
    }
    $ids = $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value NOT LIKE %s AND meta_value NOT LIKE %s", $wpdb->get_blog_prefix() . "capabilities", "a:0:%", "a:1:%" ) );
    printf( "Несколько ролей: %d\n", count( array_filter( $ids, static fn( $id ) => ( $u = get_userdata( (int) $id ) ) && count( $u->roles ) > 1 ) ) );
    foreach ( wp_roles()->roles as $slug => $role ) {
      foreach ( array( "publish_hs_decks", "import_hs_decks", "hs_deck_publish_to_feed" ) as $cap ) {
        if ( ! empty( $role["capabilities"][ $cap ] ) ) { echo "$cap: $slug\n"; }
      }
    }'
done
```

Выводятся только числа и идентификаторы ролей, без пользователей. **Стоп**, если хоть одна запись содержит шорткод Members (`[members_access]`, `[access]`, `[members_logged_in]`, `[members_not_logged_in]`, `[members_feed]` и старые псевдонимы `[is_user_logged_in]`, `[feed]`; совпадение по началу тега — открыть найденные записи; `[members_login_form]`, `[login-form]`, `[get_avatar]`, `[avatar]` после отключения станут просто текстом), есть мета `_members_access_role` или старое `_role`, любая из настроек `members_settings.private_blog` / `private_feed` / `private_rest_api` = `ON` (после отключения сайт, лента или REST API станут открытыми), опция `members_active_addons` не `null` или «Несколько ролей» больше 0: сначала перенести эти записи/пользователей, затем отключать Members.

**Базовая линия production (2026-12-06, проверил координатор):** записей с шорткодами Members, включая `[is_user_logged_in]` и `[feed]`, — 0; `_members_access_role` и `_role` — 0; `members_settings.private_blog`, `private_feed`, `private_rest_api` — off (на staging тоже off); `_members_only` — 1 и `_members_access_error` — 1 (инертны: без `_members_access_role` доступ не ограничен); опции `members_active_addons` нет; пользователей с несколькими ролями — 0; колоды публикуют роли `administrator` и `hearthstone_author`. Отличие от этой линии перед шагом 5 — стоп.

### 2. До merge: резервные копии обеих сред

```bash
for env in STAGE PROD; do
  root=${!env}
  $WP --path="$root" option get wp_ksoo_user_roles --format=json > "$BK/$env-user_roles.json"
  $WP --path="$root" option get members_settings --format=json > "$BK/$env-members_settings.json" || true
  $WP --path="$root" option get members_activated > "$BK/$env-members_activated.txt" || true
  sudo tar -C "$root/wp-content/plugins" -czf "$BK/$env-members-plugin.tgz" members
  sha256sum "$BK/$env-user_roles.json"
done
sudo tar -tzf "$BK/PROD-members-plugin.tgz" members/members.php
```

Файлы не содержат персональных данных (только роли, права и настройки плагина).

### 3. После выкладки на staging: миграция

```bash
$WP --path="$STAGE" option get hs_roles_version            # 1
$WP --path="$STAGE" eval 'echo wp_json_encode(array(get_role("author")->capabilities, wp_roles()->roles["author"]["name"]));'
$WP --path="$STAGE" eval 'foreach (wp_roles()->roles as $s=>$r) if (!empty($r["capabilities"]["hs_deck_publish_to_feed"])) echo $s, "\n";'
```

Ожидается: название «Автор», ровно 14 прав из списка выше, `hs_deck_publish_to_feed` у `administrator`, `editor`, `hearthstone_author`. Открыть `test.hs-manacost.ru/wp-admin/users.php?page=hs-roles`: список ролей и числа пользователей совпадают с экраном Members.

### 4. Staging: отключить Members и сравнить роли

Сначала повторить стоп-проверки шага 1 для `STAGE`.

```bash
$WP --path="$STAGE" option get wp_ksoo_user_roles --format=json | sha256sum   # H1
sudo -n -u koloda wp --path="$STAGE" --skip-themes plugin deactivate members
$WP --path="$STAGE" option get wp_ksoo_user_roles --format=json | sha256sum   # H2 = H1
$WP --path="$STAGE" plugin list --name=members --fields=name,status         # inactive
```

`H1` и `H2` обязаны совпасть: у Members нет хука деактивации, он не трогает роли. Проверить в браузере: `admin.php?page=roles` перенаправляет на `users.php?page=hs-roles`; администратор видит все разделы; тестовый пользователь «Автор» на staging видит только Записи, Колоды, Медиафайлы, Шорткоды.

### 5. Production: то же после автоматического продвижения

Убедиться, что `Promote production` выложил этот commit (`hs_roles_version` = `1` на `$PROD`), повторить стоп-проверки шага 1 для `PROD`, затем повторить шаг 4 с `$PROD`, сравнив `H1`/`H2`. Кэш публичных страниц сбрасывать не нужно: роли на них не влияют.

С базовой линией сравниваются строки Members (шорткоды, мета, `members_settings`, `members_active_addons`, «Несколько ролей»). Строки прав после миграции другие, и это ожидаемо: `publish_hs_decks` — `administrator`, `author`, `hearthstone_author`; `import_hs_decks` — `administrator`; `hs_deck_publish_to_feed` — `administrator`, `editor`, `hearthstone_author`.

**Выполнено 2026-12-06** (merge `9e9ed000`): миграция на staging и production — «Автор» с 14 правами, право ленты у трёх ролей выше; стоп-проверки совпали с базовой линией; Members отключён (`H1` = `H2` на обеих средах) и удалён (`wp plugin delete`); резервные копии — `/srv/backups/hs-manacost-roles-20261206-111422` (`SHA256SUMS` рядом); smoke staging и production — PASS.

### 6. Удалить файлы Members (после проверки шагов 4–5)

`ops/deploy.sh` только копирует каталоги плагинов из репозитория и никогда не удаляет и не отключает плагины в runtime, поэтому каталог удаляется вручную:

```bash
sudo -n -u koloda wp --path="$STAGE" --skip-themes plugin delete members
sudo -n -u koloda wp --path="$PROD" --skip-themes plugin delete members
```

`wp plugin delete` удаляет только файлы и **не запускает uninstall** (в отличие от `wp plugin uninstall`). У Members 3.2.21 нет `uninstall.php` и нет `register_uninstall_hook` — проверено по исходникам перед удалением из репозитория, — так что и удаление из «Плагинов» не тронуло бы роли или опции. Остаются инертные данные: опции `members_settings`, `members_activated`, права `restrict_content`, `list_roles`, `create_roles`, `edit_roles`, `delete_roles` у администратора (на экране ролей подписаны «право удалённого плагина Members»; снять их можно позже вручную), два мета-поля `_members_only`/`_members_access_error` без ограничения доступа.

## Откат

- **Вернуть Members** (роли не трогаются):
  ```bash
  sudo tar -C "$PROD/wp-content/plugins" -xzf "$BK/PROD-members-plugin.tgz"
  sudo -n -u koloda wp --path="$PROD" --skip-themes plugin activate members
  ```
  Активация Members только добавляет администратору свои права, которые уже есть.
- **Вернуть роли к состоянию до выпуска** (например, если права «Автора» нужно отменить):
  ```bash
  # Запомнить, у каких ролей сейчас есть право публиковать в ленту (их могли добавить на экране ролей).
  FEED_ROLES=$($WP --path="$PROD" eval 'foreach (wp_roles()->roles as $s=>$r) if (!empty($r["capabilities"]["hs_deck_publish_to_feed"])) echo $s, " ";')
  $WP --path="$PROD" option update wp_ksoo_user_roles --format=json < "$BK/PROD-user_roles.json"
  $WP --path="$PROD" option get wp_ksoo_user_roles --format=json | sha256sum   # = сумме из шага 2
  # В копии до выпуска hs_deck_publish_to_feed нет ни у кого: вернуть его публикаторам колод сразу,
  # иначе каждая их новая колода уйдёт в скрытый пул (администраторов защита не ограничивает и так).
  for role in $(echo "$FEED_ROLES administrator editor hearthstone_author" | tr ' ' '\n' | sort -u); do
    $WP --path="$PROD" role exists "$role" >/dev/null 2>&1 || continue
    $WP --path="$PROD" cap add "$role" hs_deck_publish_to_feed
  done
  $WP --path="$PROD" eval 'foreach (wp_roles()->roles as $s=>$r) if (!empty($r["capabilities"]["hs_deck_publish_to_feed"])) echo $s, "\n";'   # administrator, editor, hearthstone_author
  ```
  Пока код `hs-roles` выложен, маркер `hs_roles_version` оставить — иначе миграция снова применит права «Автора». После отката кода (revert PR через обычный pipeline) маркер удалить: `$WP --path="$PROD" option delete hs_roles_version`.
- **Откат кода**: revert PR в новом PR → staging → production. Перед этим вернуть Members (первый пункт), иначе до его активации не будет экрана ролей.
