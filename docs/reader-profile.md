# Editable Manacost reader profile

> Historical pilot. The staging site and its release procedure are retired.
> For deployment, verification and rollback follow the [current release guide](operations/ci-release.md).
> Keep archived test data private and leave the old service stopped.

Scope: test.hs-manacost.ru only. Production HearthPulse remains the OIDC issuer;
its user profile, WordPress users, Cackle and the disabled comments policy are
unchanged. This extends the [reader boundary](architecture/manacost-reader.md).
Code delivery and staging activation are recorded separately in task MC148.

## Private reading history (current Reader service)

The signed-in reader can exclude recently read articles from «Вы могли пропустить».
All three methods use `/reader-api/v1/reading-history` without query parameters.
Reader verifies the local and upstream session and returns `Cache-Control: private, no-store`.
Writes require the exact site Origin and `X-Reader-CSRF` from the same session's
history GET or favorite status response.

| Method | Input | HTTP 200 response |
| --- | --- | --- |
| GET | Session cookie | `{postIds: number[], favoriteClass: string or null, csrfToken: string}`, newest first |
| PUT | `application/json` body `{"postId":17}` | `{"ok":true}` |
| DELETE | Empty body | `{"ok":true}` even when already empty |

For the private account tab, GET with `X-Reader-History-Offset` set to 0, 20, 40, 60 or 80 returns
`{items: [{postId, title, path, saved}], nextOffset}`. Each batch checks at most 20 editorial IDs.
Withdrawn posts are omitted. A null offset ends pagination. Invalid offsets return 400.
The default GET used by home remains unchanged.

GET `/reader-api/v1/favorites` also accepts `X-Reader-Favorites-Search` (encodeURIComponent,
up to 120 UTF-16 units after decoding and trimming). It filters stored titles before pagination,
ignoring case and the difference between е and ё. Reset the cursor on query changes.
Invalid encoding or excessive length returns 400. Never log the private search header.

PUT accepts one positive safe integer and checks the signed editorial decision
before recording it. A reread moves the ID to the front and refreshes its age.
Invalid input returns 400, an inactive session 401, a failed write check 403,
and an unavailable article 404. After an uncertain write, check GET before retrying.

The history table stores only the profile UUID, article ID and last read time.
The list holds up to 100 distinct articles per profile. Entries disappear from
GET at 45 days and the service timer removes expired rows in bounded batches.
DELETE clears only the current account across sessions. Profile deletion cascades.
History stays out of public profiles, request URLs, logs and analytics.
The browser opt-out is a one-year Secure SameSite=Lax cookie (hs_reading_paused=1) with no account identifier.
The additive table can remain unused if the service code is rolled back.

## Profile look (current Reader service)

The same `PATCH /reader-api/v1/profile` as the text form saves the look when the
body has exactly `version`, `cover`, `frame`, `nick`, `title`,
`phrase`, `tone`, `effect` and `cards`. The first release's body with only
`version`, `cover` and `frame` stays valid for open pages. Every field is a key
from `services/reader/profile-look.js` or null; `cards` is a list of up to three
card IDs. An unknown key is 400 `invalid_profile`, an old version 409, a new
subscriber name style without the right 400 `subscribers_only`.

SQLite stores keys only. The columns are additive, so older service code can run
on the same database. A key that later leaves its list reads as not chosen. Never
rename or delete a released key: change its drawing or name instead. The lists in
`profile-look.php` and `profile-look.js` must match; a test compares them.

`GET /wp-json/manacost-reader/v1/favorite-cards` is public and answers from the
card library: `ids=A,B,C` for chosen cards, `q=text` for the search, no parameter
for the starter set. IDs the library does not know are skipped.

File names in `frames/` and `banners/` end with the digest of the whole folder:
edges keep a picture for a year and ignore its query. Changed pictures need new
names and the new digest in `profile-look.php`, `profile-look.js` and, for
frames, `comments.js`. The test prints the value. `-small` files are for the
pickers and comments.
A changed file in `roles/` needs a new `?v=` in `comments.css` and `profile.css`.

## Administrator and site author

A mug stands beside an administrator, an inkwell beside a site author, both with
the word. An administrator who also writes gets only the mug. A subscriber has a
crown with the word «VIP» next to either of them. The administrator
comes from HearthPulse. The site author comes from WordPress: whoever manages
users opens Users, the author's card, and enters «ID профиля», the number from
the author's cabinet (`ID 12`, `12` and the profile address all work). An empty
field, or a user who may no longer write articles, has no mark.

The service reads the list from WordPress and keeps it for ten minutes, so a new
mark can take that long to show. A failed read keeps the last list. The mark
grants no rights and does not open subscriber name styles.

## User experience

The existing navy cabinet stays inside Newspaper's `td-container-wrap`, with
the same outer container as the header/footer and the existing inner measure.
An authenticated reader gets a profile preview and a labelled editing form:

- Display name: 2–40 Unicode code points, trimmed, at least one of them visible; this can be a pseudonym.
- About me: optional, at most 280 code points; plain text, line breaks allowed,
  no more than one empty line in a row. The header shows at most twenty lines.
- Favorite class: optional, one of the eleven supported Hearthstone classes.
- Photo: optional JPEG, PNG or WebP; replace or remove it. `image-fit.js` cuts the
  middle square of a large photo to 512 px before the upload, because the service
  takes 4 MiB and 16 megapixels at most and stores 256 px. Pictures in comments go
  through the same script: whole, at most 1600 px on the longer side.
- Twitch and YouTube: a pasted link without https, with a query or with a tab of the
  channel is stored as the channel address. `socialUrl` in `services/reader/profiles.js`
  and in `profile-look.js` must accept the same links. The editor released before
  2026-12-28 (before PR #918) refuses a whole profile whose YouTube handle is not Latin.
  A rollback of any later release does not reach it. After a code rollback to it, count `youtube_url LIKE '%/@%\%%' ESCAPE '\'` in `reader_profiles`
  and ask the owner before clearing these links.

Text is explicitly saved. A photo change is saved separately and updates the
shared revision without overwriting a dirty text draft. Focus/file selection
must not reset a draft. Leaving the page and logging out ask first while a draft is
unsaved. A conflicting save shows an explicit reload action;
it never silently overwrites another tab's version. Logout/pagehide clear
private DOM state and abort requests; no localStorage/analytics capture of drafts.
When the session ends under unsaved text, the page is cleared all the same, and the
text waits in sessionStorage of the tab (`hs-reader-profile-draft`) for an hour. It
returns once, after a sign-in to the same profile; another account removes it.
Safari on a phone never asks before leaving, so there the text waits as well. The
logout button removes both texts. The comment form does the same (`hs-reader-comment-draft`),
but its text stays in the open form, because a guest may write there too, and its hour
counts from the last time that article was open.
sessionStorage of the tab keeps the public number of the signed-in reader
(`mc_reader_number`) until the logout, so somebody else's profile opens without waiting for the identity check.
The current five-minute session limit remains unchanged: a fresh login can be
required, and sensitive drafts are not carried between different accounts.

## API contract

All routes are same-origin, private/no-store, no CORS, noindex and nosniff.
Authenticated calls verify the local session and the authoritative HP parent
session. Writes additionally require exact Origin and session-bound
`X-Reader-CSRF`; a request cannot choose an owner ID.

| Route | Request | Successful response |
| --- | --- | --- |
| GET /reader-api/v1/me | Session cookie | Existing fields plus `profile` |
| PATCH /reader-api/v1/profile | JSON: version, displayName, bio, favoriteClass | `{profile}` |
| PUT /reader-api/v1/profile/avatar | Raw image, Content-Type, X-Reader-Profile-Version | `{profile}` |
| DELETE /reader-api/v1/profile/avatar | X-Reader-Profile-Version | `{profile}` |
| GET /reader-api/v1/profile/avatar?v=version | Owner session | Normalized image/webp |

`profile` contains only `id` (random UUID), `displayName`, `bio`, `favoriteClass`
(slug/null), `version` (positive integer), `avatarUrl` (local path/null).
It never contains the HP subject/issuer, email, access token or session ID.
Existing `user.displayName`, `csrfToken`, `profileUrl` remain compatible.

Errors: 400 invalid_profile/invalid_avatar, 401 not_authenticated, 403 invalid
write boundary, 409 profile_conflict, 413 too_large, 429 upload rate limit,
503 identity_unavailable/avatar_busy. Do not automatically retry writes.
After an uncertain response, read current state before a user-confirmed retry.
No public avatar/author API is enabled in this phase.

## Persistence and privacy

`reader_profiles` is an additive table in the staging BFF's private SQLite DB,
not in WordPress. `(issuer, subject)` is unique; a random independent profile ID
is the future comment author key. Re-login/HP renaming do not reset local data.
Updates and avatar replacement use an atomic version compare-and-swap.
The current schema stores only one normalized image per profile as a BLOB;
there are no upload filenames, external image URL fetches, WP attachments or
S3 objects. Originals and EXIF/ICC/location metadata are not retained.

Sharp 0.35.4 is locked. Input is verified against decoded MIME, bounded to
4 MiB/16 MP and rejected if animated, SVG, GIF, corrupt or mismatched. Output
is centre-cropped and auto-oriented to 256×256 WebP, at most 128 KiB. At most
one native decoder runs at a time, with a native three-second processing
timeout and no waiting queue. Uploads are limited to ten per subject/minute.
The native adapter caps two in-flight image bodies and 4 KiB other bodies,
with a six-second request deadline. Origin Nginx adds a 4 MiB route cap and
ten-second client timeout; regional staging proxies already stream bodies.

Profile fields are private in this stage. Before public comments, explain which
fields become public and supply the moderation/export/erasure lifecycle in
the [comments design](architecture/reader-comments.md). For this pilot, removal
of a photo and clearing optional fields are available in the cabinet; complete
profile erasure/export requests require an ownership-verified operator flow.
Do not present this pilot as a complete self-service account deletion feature.
Retain pilot profiles until user deletion or pilot closure; delete abandoned
pilot data before any production migration. Restrict backup access and apply
the pilot's 30-day backup retention; do not copy staging profiles to production.

## Migration and release contract

Migration: one `CREATE TABLE IF NOT EXISTS reader_profiles`, no backfill, no
changes to login_attempts/reader_sessions/reader_revocations. Initial expected
profile count is zero. Repeat initialization must preserve all profile rows.
No WordPress tables, media, keys or provider users are touched. Before first
activation, take an online SQLite backup and validate a separate restored copy
with integrity check and the new initializer; compare counts without printing
rows. Never use the live DB as a restore-test target.

Quality tests the Reader package for the exact revision in CI. The
production workflow verifies and installs that package with WordPress.
Preserve the database, keys and sessions across a code rollback.

### Historical regional TLS investigation (obsolete setup instructions)

The staging reader must not use the ordinary `hs_manacost_origin` keepalive
pool: ordinary pages disable upstream certificate verification while reader
routes require it. A reused connection is not a fresh verified TLS handshake.
Use the separate `hs_manacost_reader_origin` upstream without keepalive, with
`Connection close` and `proxy_ssl_session_reuse off`. Keep the staging SNI,
certificate verification/system CA bundle, BasicAuth forwarding and no-cache
boundary. Isolation alone does not fix the separately reproduced chain error.

Explicitly set `proxy_ssl_verify_depth 4`. The current staging certificate
chain has two untrusted intermediates (YE2 and Root YE) before the trusted ISRG
anchor; Nginx's default depth of one rejects this otherwise valid chain. A
separate loopback-only Nginx probe with no credentials reproduced five 502s
and `unable to get local issuer certificate`; adding depth four, with all
other settings unchanged, produced five expected 401s. Independent explicit
CA-only OpenSSL checks on both edges also reject depth one and accept four.
Four is a bounded allowance for chain length, not disabled verification or
trust of a leaf certificate. Keep SNI/hostname and root-CA checks enabled.
This proves the reproduced reader-edge failure, not every historical 502.

On each RU edge, install `ops/reader/proxy-staging-upstream.conf` as
`/etc/nginx/conf.d/manacost-reader-staging-upstream.conf` (HTTP context), and
`ops/reader/proxy-staging-reader.conf` as
`/etc/nginx/snippets/manacost-reader-staging.conf` (already included by the
active staging vhost). Resolve active paths with `nginx -T`; on Novosibirsk,
`sites-available` is a stale shadow, not the active staging configuration.
Never edit the production/shared upstream or other vhost settings in this slice.

Before mutation, verify exact current/candidate hashes and root-controlled
paths, seal candidates and save the original snippet in a private backup.
Fail if the new upstream name/path already exists. Install both candidates,
verify installed hashes, then `nginx -t` and reload; on any failure restore
the old snippet and move the newly owned upstream out of the include directory
before syntax-check/reload. Canary Novosibirsk before Moscow. Verify fresh TLS
requests for unauthenticated `/me` and avatar (401), oversized upload (413),
and guest login reaching the production HearthPulse form. Preserve credential
and auth-URL privacy. Remove temporary staging QA credentials after verification.

## Acceptance

Run `make check`, `make code-quality`, contracts, dependency/secret scans and
`make reader-browser-test`, then hosted WordPress integration/visual gates.
Backend tests cover persistent ownership, CAS, bad inputs, upstream failures,
CSRF, logout races, real image bytes and native HTTP body forwarding.
Browser checks cover six widths, 200% zoom, Cyrillic, drafts/focus, upload,
save/error/conflict/logout states and account-only assets. Validate the exact
staging UI files and guest→production-HP login independently. Synthetic users
and isolated test stores prove integration, not a real user's production login;
never copy real credentials/sessions into fixtures or fabricate provider users.

Profile: wordpress; skills: mandatory baseline plus API/security/privacy,
existing-design UI/typography/responsive/accessibility and release contracts.
The expanded skill count is required by project policy, not a redesign scope.

## Интересы читателя

Во вкладке «История» кабинета есть уведомление и кнопка управления закрытым отчётом.
Отчёт включён по умолчанию для всех аккаунтов, в том числе если читатель отключал его до
смены правила. Прежняя версия удаляла выбор при отключении. Отличить такой отказ от
отсутствия выбора невозможно. Гостевой режим не меняется.

Сохранённые ранее отчёты продолжают работать. Для остальных аккаунтов сбор начинается
с новой записи в историю. Предыдущие просмотры и старые закладки не импортируются.
Пауза истории на устройстве останавливает новые сигналы с него. Очистка истории удаляет
сигналы на всех устройствах, сохраняя выбор. Отключение удаляет сводку и сохраняет отказ
на весь аккаунт до повторного включения или удаления профиля. Обычная история, закладки
и базовые рекомендации сохраняются. После повторного включения отчёт собирается заново.

Reader хранит новый выбор в `reader_report_preferences`. Значение `started_at IS NULL`
означает отказ. Новые наблюдения хранятся в `reader_report_signals` до удаления записи
истории или отключения отчёта. Автоматический режим не создаёт записей о согласии.
Для прежних активных отчётов сохраняются исходные таблицы до первого отключения.
При возврате на старый код новые таблицы остаются в базе, но старая версия их не читает.

### Закрытый отчёт для команды

В WordPress на hs-manacost.ru откройте «Пользователи → Аналитика читателей».
Нужны роль администратора и право `manage_options`. Экран открывается списком по 20 читателей
с разрешённым отчётом и подтверждённым чтением. Над таблицей показаны итоги по всем найденным
читателям. Сортировка включается нажатием на заголовок столбца и всегда идёт по убыванию,
на узком экране её заменяет список «Сортировка».
Поиск находит часть ника без учёта регистра или номер профиля целиком. Номер можно ввести
как `123`, `№123`, `#123`, `id123` или вставить адрес профиля `/account/id123/` либо прежний
`/user/123/`. Если ник похож на номер, в списке остаются оба читателя. Фильтр класса учитывает
выбор в анкете. Период за сутки, 7, 30 или 45 дней относится к последнему чтению, показатели
всегда охватывают до 45 дней.

Нажмите на строку, чтобы открыть карточку. Номер открытого профиля, страница, фильтры и
сортировка хранятся во фрагменте адреса после `#`. Браузер не передаёт его серверу, при этом
работают «Назад», обновление страницы и открытие карточки в новой вкладке. Номер остаётся
в истории браузера администратора. Ник и текст поиска в адрес не попадают.
При отключённом отчёте или отсутствии чтений карточка недоступна.
График начинается с первого дня с данными и показывает не меньше 14 дней. Те же значения есть в таблице под ним.
По дням UTC показаны разные статьи по последнему открытию, чтения от минуты и текущие
закладки среди них. Показатель «На сайте» отражает приблизительное активное время за текущую дату
UTC и 44 предыдущие. Прочерк означает отсутствие замеров. До выпуска счётчика время не
восстанавливается. Дни без чтений с измеренным временем отражаются в карточке отдельно.
Для появления карточки по-прежнему нужно хотя бы одно подтверждённое чтение.

Счётчик загружается на страницах сайта с шапкой Reader после подтверждения входа
и разрешённого отчёта. Учитывается видимая вкладка в фокусе до минуты без действий.
Нажатия, прокрутка колёсиком и касания продлевают отсчёт. Содержимое действий не передаётся.
Пауза истории на устройстве останавливает измерение. Отключение отчёта или очистка истории
удаляет накопленное время. После включения сбор возобновляется со следующей загрузки страницы.
Раз в 30 активных секунд, при потере фокуса или уходе передаётся число секунд от 1 до 30
через PUT истории с `X-Reader-Interests: time`, CSRF и проверкой владельца. Адрес страницы
не передаётся. Потерянные запросы не повторяются, поэтому возможен недоучёт.
Для предпросмотра WordPress ранжирует 48 свежих публикаций по сумме баллов рубрик,
добавляет 4 балла за любимый класс и оставляет до четырёх открытых материалов
без совпадений с учтённой историей. Главная учитывает также локальные предпочтения.

В карточке видны названия до 100 прочитанных статей, дата UTC, порог чтения
(15 или 60 секунд) и наличие закладки. Закрытые и удалённые материалы показаны без ссылок и названий.

Экран отправляет POST в admin-ajax.php с nonce. WordPress передаёт номер профиля или страницу,
фильтры и текст поиска в подписанном запросе на локальный `POST /reader-internal/interest-report`.
Подпись действует с допуском 30 секунд. Повторные запросы с тем же одноразовым кодом
отклоняются в пределах процесса. Номера открытых статей используются только на сервере
для проверки публикаций и исключения из подборки. Не записывайте тела запросов и ответов в журналы.

#### Проверка через терминал

Команду выполняет только оператор с уже выданным доступом к сервису Reader.
На origin из учётной записи сервиса запустите в закрытом терминале следующий блок.
Введите один номер из адреса `/account/id123/`. Он не попадёт в аргументы процесса и историю команд.

```bash
read -r -s -p 'Номер профиля: ' reader_number
printf '\n'
printf '%s\n' "$reader_number" | /usr/bin/node /srv/manacost-reader/current/interest-report.js
unset reader_number
```

Команда открывает SQLite только для чтения. До начала сбора, при отключённом отчёте или отсутствии профиля ответ одинаковый.
Не пересылайте результат в чаты или журналы. У отчёта нет публичного адреса и массовой выгрузки.

- `favoriteClass` — выбор в анкете. `classes` и `topics` — оценки поведения, по убыванию баллов.
- `articles` — количество разных статей с распознанной темой или классом. Для каждой рубрики `tag`
  показаны разные статьи `reads`, дни чтения по UTC `days`, чтения от минуты `longReads`,
  действующие закладки с начала сбора `saved` и балл `score`. Долгие чтения входят в общее число.
  Статья может попасть в обе группы. Числа групп нельзя суммировать.
- Статья даёт 2 балла после прохождения половины текста и 15 активных секунд, ещё 2 после минуты
  и 4 за закладку. Каждые 14 полных дней вес уменьшается вдвое. Повторный просмотр с записью в
  историю заменяет предыдущее наблюдение. Максимум 100 статей за последние 45 дней. Разные дни
  помогают отличить устойчивый интерес от одного визита. Оценки не являются вероятностями.
- Пример для одной темы. Две статьи сегодня, одна из них прочитана за минуту или дольше и сохранена,
  дают 10 баллов. Если больше ничего не читать, через 14 дней останется 5 баллов.
- Клиент передаёт первый распознанный класс и рубрику из разрешённого списка. Порог времени и тема
  зависят от браузера. Эти оценки подходят только для рекомендаций. Они не подтверждают действия
  человека и не применяются к правам, оплате и модерации.

### Контракт Reader

На `/reader-api/v1/reading-history` действуют прежние проверки сессии, Origin и CSRF.
Заголовок `X-Reader-Interests` несовместим с `X-Reader-History-Offset`.

| Заголовок | Метод и тело | Ответ |
| --- | --- | --- |
| `v1` | GET или PUT `{"enabled":true}` либо `{"enabled":false}` | `{enabled,weights}` |
| `home` | GET | история с дополнительным `weights`, веса 1–10 по рубрикам или пустой объект |
| `signal` | PUT `{"signal":{"key":"…","seconds":15,"hero":"zhrec","topic":null}}` | `{"ok":true}` |

Для включивших сводку обычный PUT истории возвращает ещё `interestKey` для этой записи.
Порог 15 или 60, хотя бы одно из полей hero и topic заполнено. Повторный сигнал не снижает порог.
Ключ не пишется в журналы или URL и не передаётся счётчикам. Неверный формат даёт 400, чужая
или устаревшая запись 404, несовпадение профиля в настройке 409.
Сервис создаёт две дополнительные таблицы при старте без изменения старых строк.
Сигналы удаляются каскадно при удалении разрешения, записи истории или профиля.
Истёкшие записи исключаются при чтении до фоновой очистки. Резервные копии живут по прежнему
расписанию. Старый код не читает новые таблицы, при возврате версии их не удаляют вручную.
