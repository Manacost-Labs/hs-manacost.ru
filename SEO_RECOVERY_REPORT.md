# Manacost SEO Recovery Report (`https://hs-manacost.ru/`)

**Дата отчёта:** 2026-12-14  
**Базовые ревизии:** `Manacost-Labs/hs-manacost.ru` (`main` @ `dcdf583b`), `Manacost-Labs/seo` / IndexPilot `1.0.0-rc14` (`main` @ `49b258f`)  
**Область:** Комплексный технический SEO-аудит после перехода AIOSEO → IndexPilot, миграции URL колод (`/top-kolody/*` → `/hearthstone-top-decks/*`), интеграции HearthPulse и консолидации kolodahearthstone; исправление подтверждённых дефектов, автоматизированный регрессионный контур на 118 URL и безопасный поэтапный план выкатки.

> **Принцип отчётности:** все утверждения ниже опираются на фактические данные из production БД (read-only), live HTTP/HTML/JSON-LD проверок, 8 дней логов Googlebot (`/var/www/httpd-logs/hs-manacost.ru.access.log*`), таблицы GSC `wp_ksoo_indexpilot_queries` (46 033 строки) и исходного кода обоих репозиториев. Подтверждённые технические дефекты строго отделены от гипотез, сезонности и алгоритмических факторов Google. Гарантий мгновенного возврата позиций отчёт не даёт.

---

## 0. Исполнительное резюме и разложение причин падения

### Хронология и внешние факторы (не смешивать с техническими багами)

| Период / дата | Подтверждённое событие | Влияние |
|---|---|---|
| **2026-11-10 — 2026-11-24** | **Google November 2026 Core Update** (подтверждено по Google Search Status Dashboard, длительность 13 дн. 20 ч.) | Внешний алгоритмический фактор, совпавший по датам с волной падения 19 ноября и снижением брендового/информационного спроса (`манакост`: позиция стабильно `1.00–1.12`, показы упали ~44% `93k → 52k`). |
| **2026-11-16 — 2026-11-18** | Переключение **AIOSEO → IndexPilot** + массовое применение редиректов `wave1-2026-11-18` (568 правил) + 8 production-деплоев 19 ноября | Источник подтверждённых технических регрессий: `og:title`/`og:description` рассинхрон (65%+ топ-страниц), открытие `/page/2..N/` в индекс, редиректы топ-GSC attachment URL на `.jpg`/HTTP 403, self-loop `BreadcrumbList` на главной, некорректный `WebPage.url` на 11 страницах классов. |
| **2026-12-07 — 2026-12-11** | Переток трафика `/top-kolody/*` → `/hearthstone-top-decks/*` + **Google December 2026 Spam Update** (8–9 дек.) | Позитивная консолидация основного трафика колод на `/hearthstone-top-decks/*`, но остаточные дыры в редиректах (`/top-kolody-rycarya-smerti/` 2-hop, `/top-kolody-oxotnika-na-demonov/` 404, `/top-kolody-druida/` на статью 2018 г., `/dk/` HTTP 200 attachment, `/dh/` и `/ohotnik/` → `.jpg`). |
| **Постоянный фон (июль–дек. 2026)** | Обложки статей `1176 × 597 px` (`cover.manacost.app` `FRAME_WIDTH = 1176`) + `873–1 708/день` HTTP 403 от OVH S3 для Googlebot | Обложки на **24 px ниже** минимальной ширины Google Discover (`>=1200 px`), что в сочетании с Core Update и снижением объёма публикаций (`41` сен → `30` окт → `25` ноя) объясняет просадку показов Discover (`−46.4%`, при росте CTR `5.44% → 6.0%`). Ежедневные 403 по отсутствующим картинкам ухудшают crawl health. |

---

## 1. Детальный реестр подтверждённых дефектов и исправлений

### `SEO-001` [P0] — Поломка `og:title`, `twitter:title`, `og:description`, `twitter:description` после перехода на IndexPilot
- **Затронутые URL / шаблоны:** Главная (`/`), `/hearthstone-top-decks/`, все 11 классовых страниц (`/hearthstone-top-decks/{class}/`), все 499 страниц архетипов (`/deck-archetype/*/`), страницы с шорткодами (`/volnyj/`, `/viprazdel/`, `/feedback/`), статьи с кастомным `_indexpilot_title` (**78 из топ-120 GSC URL — 65%**).
- **Наблюдаемое поведение:**
  - На `/` (`page_on_front=168224`, `post_title="Hearthstone"`): `<title>Манакост - гайды, колоды и мета Hearthstone</title>`, но `og:title="Hearthstone"` и `twitter:title="Hearthstone"`.
  - На всех 11 страницах `/hearthstone-top-decks/{class}/`: `og:title="Топ колоды Hearthstone"`, `og:description` — описание корневой ленты вместо класса.
  - На `/volnyj/`, `/viprazdel/`, `/feedback/`: `og:description` отсутствует вообще при наличии `<meta name="description">`.
  - На `/deck-archetype/*/`: `og:title` — голое имя термина, `og:description` — общий шаблон.
- **Корневая причина:** `IndexPilot\Resolver\MetaResolver::resolve()` (`indexpilot/src/Resolver/MetaResolver.php:82-95`) вычислял fallback для `og_title` из сырого `%title%` (до ручного SEO-заголовка и до `indexpilot_title`), а `og_description` — из неотфильтрованного `$description` (до `indexpilot_description`).
- **Влияние на SEO / бизнес:** искажение превью и сущностного сигнала бренда на главной (включая брендовые запросы `manacost`, `хс манакост`), потеря релевантности в соцсетях и Discover, дублирование одинаковых OG-тегов на 11 классовых лендингах.
- **Точное исправление:** PR #2 в `Manacost-Labs/seo` (`fb31a45`) — `indexpilot_title` и `indexpilot_description` применяются до расчёта OG fallback; для ручных заголовков (`custom`), главной страницы и отфильтрованных заголовков `og:title` наследует `$filtered_title`; `og:description` наследует `$filtered_description`; добавлены фильтры `indexpilot_og_title` и `indexpilot_og_description`.
- **Метод проверки:** PHPUnit `MetaResolverTest` (512/512 PASS), WPCS (312/312 PASS), автоматическая проверка `OG_TITLE_MISMATCH` / `OG_DESCRIPTION_MISMATCH` / `MISSING_OG_DESCRIPTION` в `ops/seo/seo-regression-check.py`.

### `SEO-002` [P0] — Некорректный JSON-LD на 11 страницах классов и самоссылающийся `BreadcrumbList` на главной
- **Затронутые URL / шаблоны:** Главная (`/`), все 11 страниц `/hearthstone-top-decks/{class}/`.
- **Наблюдаемое поведение:**
  - На всех 11 классовых страницах `WebPage.@id = https://hs-manacost.ru/hearthstone-top-decks/#webpage`, `WebPage.url = https://hs-manacost.ru/hearthstone-top-decks/`, `BreadcrumbList` указывает на родительский URL вместо `/hearthstone-top-decks/{class}/`.
  - На главной `/` выводится сломанный 2-элементный `BreadcrumbList` с дубликатом корня: `[{"position":1,"name":"Главная","item":"https://hs-manacost.ru/"},{"position":2,"name":"Hearthstone","item":"https://hs-manacost.ru/"}]`.
  - В `WebSite` и `Organization` отсутствуют `alternateName` и `SearchAction`.
- **Корневая причина:**
  1. `IndexPilot\Schema\PageData::for_context()` сравнивал `$own = get_permalink(77308)` (`/hearthstone-top-decks/`) с отфильтрованным `$meta->canonical` (`/hearthstone-top-decks/mag/`), ошибочно помечал страницу как `$foreign = true` и подставлял `$own` в `WebPage.url`.
  2. Статическая главная `page_on_front=168224` резолвится как `Context::POST`, и `Breadcrumbs\Trail::for_context()` добавлял саму страницу поверх `home()` с тем же URL `/`.
- **Влияние на SEO / бизнес:** противоречивый структурированный граф между `canonical` и `WebPage.@id`/`url` на 11 приоритетных классовых страницах; шумный узел `Hearthstone` в хлебных крошках главной.
- **Точное исправление:**
  - PR #2 в `Manacost-Labs/seo` (`fb31a45`): добавлен фильтр `indexpilot_own_url` в `MetaResolver::own_url()`, фильтр `indexpilot_breadcrumbs` в `PageData::for_context()`, дедупликация подряд идущих одинаковых URL в `Breadcrumbs\Trail::for_context()`.
  - PR #2 в `Manacost-Labs/hs-manacost.ru`: в `class-decks-routes.php` подключены `indexpilot_own_url`, `indexpilot_breadcrumbs` и немедленный fallback-обработчик `indexpilot_schema_graph`; в `class-content-seo.php` добавлены `alternateName` (`Манакост`, `Manacost`, `HS Manacost`, `ХС Манакост`) на `WebSite`/`Organization` и `SearchAction` на `WebSite`.
- **Метод проверки:** PHPUnit `SchemaTest` (`test_static_front_page_does_not_duplicate_home_crumb`), `tests/fixtures/seo-audit.php` (проверка `WebPage.url`, 3-уровневых крошек, `alternateName`, `SearchAction`), регрессионные проверки `SCHEMA_WRONG_WEBPAGE_URL` и `SELF_LOOP_BREADCRUMB`.

### `SEO-003` [P0] — Открытие пагинированных архивов `/page/2..N/` к индексации (расхождение с AIOSEO)
- **Затронутые URL / шаблоны:** Все пагинированные архивы категорий и меток (`/category/*/page/2/`, `/tag/*/page/2/` и глубже — тысячи URL).
- **Наблюдаемое поведение:** `https://hs-manacost.ru/category/novosti/page/2/` (и все остальные `/page/2/` в baseline) отдают `<meta name="robots" content="index, follow, max-image-preview:large, ...">`.
- **Корневая причина:** В AIOSEO было явно задано `searchAppearance.advanced.globalRobotsMeta.noindexPaginated = 1`. `IndexPilot\Import\AioseoSettings::patch()` не переносил этот флаг, а дефолт IndexPilot — `index_paged_archives = true`.
- **Влияние на SEO / бизнес:** раздувание индекса тысячами дублирующих пагинированных страниц, распыление crawl budget и внутренней релевантности категорий.
- **Точное исправление:**
  - PR #2 в `Manacost-Labs/seo` (`fb31a45`): `AioseoSettings::patch()` теперь переносит `globalRobotsMeta.noindexPaginated` → `general.index_paged_archives = false`.
  - PR #4 в `Manacost-Labs/hs-manacost.ru`: обратимая WP-CLI миграция `ops/seo/seo-recovery-20261214.php` выставляет `indexpilot_settings[general][index_paged_archives] = false` (страницы `/page/2..N/` получают `noindex, follow`, сохраняя обход ссылок).
- **Метод проверки:** PHPUnit `AioseoSettingsTest`, `tests/test_seo_recovery_20261214.py`, read-only `dry_run` на production БД, проверки `EXPECTED_NOINDEX_MISSING` и `PAGINATED_NOFOLLOW` на 5 пагинированных категориях.

### `SEO-004` [P0] — Высокотрафиковые GSC attachment URL 301-редиректятся на сырые `.jpg` и HTTP 403
- **Затронутые URL / шаблоны:** 28 подтверждённых URL с суммарным историческим трафиком **>2 200 кликов и >58 000 показов за 90 дней** (топ-примеры: `/hearthstone-meta/` `554` клика / `11 588` показов, `206→19`; `/meta-ot-tempostorm-standard/tempo-meta-2/` `456` кликов, `156→14`; `/obzor-izmenenij-kucha/1-619/` `304` клика, `84→2` → **403**; `/top-kolody-volnogo-1/volnyyreg1/` `226` кликов; `/tavern-brawl/` `101` клик → **403**; `/koloda-potasovka/` `100` кликов; `/meta-bg/` `90` кликов → **403**; `/bg/` `6 553` показов → **403**; `/priest/` `21` клик → **403**; `/hs/` `9 702` показов).
- **Наблюдаемое поведение:** После отключения AIOSEO (где `redirectAttachmentUrls = disabled` оставлял HTML-страницы вложений в индексе) штатный WordPress `redirect_canonical()` стал отправлять эти URL 301-редиректом на `/wp-content/uploads/.../*.jpg`, из которых 6 из 10 проверенных в baseline дополнительно отдавали **HTTP 403 Forbidden** от S3.
- **Корневая причина:** `HS_Manacost_SEO_Attachments::PAGES` покрывал только 10 URL; остальные высокотрафиковые вложения из GSC не попадали в allowlist.
- **Влияние на SEO / бизнес:** прямая потеря сотен органических кликов (в т.ч. по высокочастотным запросам `мета хс`, `хс мета`, `hs meta`, `потасовка`, `мета бг`) и 403-ошибки на целевых URL редиректов.
- **Точное исправление:** PR #2 в `Manacost-Labs/hs-manacost.ru` — расширение проверенного allowlist в `wordpress/mu-plugins/hs-manacost-seo-audit/class-attachments.php` с точным контролем `ID`, `post_parent`, `post_status`, `post_name` и одношаговыми 301-редиректами на родительские статьи или подтверждённые тематические HTML-хабы (например, `/hearthstone-meta/` → `/hearthstone-top-decks/`, который уже занимает поз. `2.95–3.01` по `мета хс`).
- **Метод проверки:** `tests/fixtures/seo-recovery.php` (`attachments`), проверки `REDIRECT_TO_IMAGE` / `REDIRECT_TARGET_MISMATCH` / `REDIRECT_FINAL_NOT_200` в 118-URL регрессионном наборе.

### `SEO-005` [P0] — Остаточные разрывы, 2-hop цепочка и неверные алиасы в миграции URL классовых колод
- **Затронутые URL / шаблоны:**
  - `/top-kolody/top-kolody-rycarya-smerti/` → 2-hop цепочка (`→ /top-kolody-rycarya-smerti/ → /hearthstone-top-decks/death-knight/`)
  - `/top-kolody/top-kolody-oxotnika-na-demonov/` → **HTTP 404**
  - `/top-kolody/top-kolody-druida/` → **301 на статью 2018 года** `/top-kolody-druida/`
  - `/hearthstone-top-decks/rycar-smerti/` → **301 на постороннюю статью** `/rycar-smerti/`
  - `/hearthstone-top-decks/dk/` → **HTTP 200 на вложение** `?attachment_id=292490` (`<title>дк | Манакост Hearthstone</title>`)
  - `/hearthstone-top-decks/dh/` → **301 на** `/wp-content/uploads/2020/03/dh.jpg`
  - `/hearthstone-top-decks/ohotnik/` → **301 на** `/wp-content/uploads/2017/04/ohotnik.jpg` (**HTTP 403**)
- **Корневая причина:** отсутствующие записи в `HS_Manacost_SEO_Decks_Routes::EXACT_REDIRECTS` и `CLASS_ALIASES`.
- **Влияние на SEO / бизнес:** потеря ссылочного веса при переходе на `/hearthstone-top-decks/*`, 404/403 и индексация мусорной attachment-страницы по короткому URL `/hearthstone-top-decks/dk/`.
- **Точное исправление:** PR #2 в `Manacost-Labs/hs-manacost.ru` — добавлены точные 1-hop 301-редиректы и недостающие алиасы (`dk`, `dh`, `rycar-smerti`, `rycarya-smerti`, `ohotnik`, `ohotnik-na-demonov`) в `class-decks-routes.php`.
- **Метод проверки:** `tests/fixtures/seo-audit.php`, `tests/test_seo_audit_fixes.py`, 13 URL группы `legacy_redirects` в 118-URL регрессионном наборе.

### `SEO-006` [P0] — 873–1 708 ежедневных ответов `HTTP 403 Forbidden` от OVH S3 для Googlebot и Googlebot-Image
- **Затронутые URL / шаблоны:** Все отсутствующие файлы `/wp-content/uploads/*` и `/wp-content/uploads-webpc/*`, проксируемые на OVH S3 (`@hs_manacost_media_object_storage` и `@hs_media_original_remote`).
- **Наблюдаемое поведение:** По логам `/var/www/httpd-logs/hs-manacost.ru.access.log*` за 8 дней (2026-12-07..14): **9 653 ответа HTTP 403** на верифицированные IP Googlebot (`66.249.*`), 100% на отсутствующие медиафайлы (S3 отвечает XML `AccessDenied` со статусом 403, т.к. анонимный `ListBucket` закрыт). Не-медиа 403 для Googlebot — `0`, 429 — `0`, 5xx — `4` за 8 дней.
- **Корневая причина:** `ops/nginx/resources/00-object-storage-fallback.conf` не перехватывал upstream 403 от S3, а `ops/nginx/media-negotiation/server.conf` в `@hs_media_original_remote` держал `proxy_intercept_errors off`.
- **Влияние на SEO / бизнес:** массовые 403 в отчётах Googlebot/Googlebot-Image, ухудшение crawl budget и сигналов доступности медиа для Поиска и Discover.
- **Точное исправление:** PR #563 (`fix/nginx-s3-403-to-404-20261214`, `4f0acc86`) — перехват **только** upstream `403` → чистый `HTTP 404` с сохранением `Cache-Control: no-store` (на staging `private, no-store`), `X-Robots-Tag` и security-заголовков; настоящие сбои хранилища (`429`, `500`, `502`, `503`, `504`) сохраняют реальный код ошибки.
- **Метод проверки:** `make nginx-media-test` (`nginx -t`, `check_media_negotiation.py` с проверкой pending-offload recovery, `test_deploy.py`, `test_tls.py`), CI PR #563.

### `SEO-007` [P1] — Обрезка `<title>` архетипов посреди слова (`winr…`), внутренние коды и обрывки `English aliases:`
- **Затронутые URL / шаблоны:** Индексируемые страницы `/deck-archetype/*/` (499 URL в `sitemap-deck-archetypes.xml`).
- **Наблюдаемое поведение:** Например, `/deck-archetype/kvest-mag/` отдавал `<title>Квест Маг — Стандарт (jtu quest mage): лучшие колоды Hearthstone, коды и winr…</title>` и `<meta name="description" content="... English aliases: jtu quest…">`; `/deck-archetype/fejs-ohotnik/` — дубликат `(Фейс охотник)` и `…коды и win…`; `/deck-archetype/drakon-voin/` — `(STD Dragon Warrior)`.
- **Корневая причина:** `HS_Decks_Manager::trim_seo_text()` (`hs-decks-manager.php:5012-5025`) резал строку по фиксированному индексу без границы слова, а `get_archetype_seo_data()` подставлял сырые технические алиасы и блок `English aliases:` поверх лимита 160 символов.
- **Влияние на SEO / бизнес:** снижение CTR сниппетов архетипов (181 URL архетипов уже получают 910 кликов за 90 дней и растут `10→19`).
- **Точное исправление:** PR #2 в `Manacost-Labs/hs-manacost.ru` — обрезка строго по границе UTF-8 слова, фильтр `pick_display_english_alias()` (исключает кириллические дубли и внутренние префиксы `jtu`/`STD`/`WC`/`BG`/`HSR`/`VS`), адаптивный `<title>` <= 70 знаков без обрыва, чистое `<meta description>` <= 160 знаков без `English aliases:`.
- **Метод проверки:** `tests/test_seo_audit_fixes.py::test_archetype_seo_avoids_midword_truncation_and_internal_aliases`, проверка `MIDWORD_TRUNCATION` на 9 активных архетипах.

### `SEO-008` [P1] — Пустые/сверхкороткие `<title>` на хабах `/viprazdel/` и `/volnyj/` + 17 устаревших 2-hop правил в `wp_ksoo_redirection_items`
- **Затронутые URL / шаблоны:** `/viprazdel/` (ID `112850`, `<title>VIP раздел</title>` — 10 знаков; `_aioseo_title` хранился в `wp_postmeta`, но не был перенесён в `_indexpilot_title`), `/volnyj/` (ID `298505`, `<title>Вольный</title>` — 7 знаков), 17 строк в `wp_ksoo_redirection_items`.
- **Наблюдаемое поведение:** У `/viprazdel/` и `/volnyj/` в SERP сверхкороткий неинформативный `<title>`. В таблице `wp_ksoo_redirection_items` остались 17 2-hop цепочек (сейчас их перекрывает IndexPilot, но при любом переключении/паузе IndexPilot они возродят 2-hop цепочки).
- **Точное исправление:**
  - PR #2 (`class-content-seo.php`): неразрушающий fallback `CURATED_PAGE_TITLES` для `/volnyj/` и `/viprazdel/`, срабатывающий только когда заголовок равен голому `post_title`.
  - PR #4 (`ops/seo/seo-recovery-20261214.php`): обратимая миграция БД с `dry_run` / `apply` / `rollback`, backup JSON и выборочным откатом — выставляет `index_paged_archives = false`, заполняет пустые `_indexpilot_title` у ID `112850` и `298505` и синхронизирует 17 строк `wp_ksoo_redirection_items` к 1-hop целям.
- **Метод проверки:** `tests/test_seo_recovery_20261214.py` + фактический read-only `dry_run` на production БД (подтверждены точные изменения: `index_paged_archives: null -> false`, `2` hub titles, `17` redirection rows).

---

## 2. Что уже исправлено vs что осталось (и почему)

### Исправлено в PR (готово к последовательной проверке на staging и выкатке)
1. **IndexPilot OG/Twitter parity + виртуальные маршруты `own_url`/`breadcrumbs` + self-loop breadcrumb главной + импорт `noindexPaginated`** → `Manacost-Labs/seo` PR #2.
2. **Все остаточные 1-hop 301 для `/top-kolody/*` и алиасов `/hearthstone-top-decks/*` + 28 высокотрафиковых GSC attachment URL + классовый JSON-LD + брендовый `WebSite`/`Organization` + чистые title/description архетипов + fallback-заголовки `/volnyj/` и `/viprazdel/`** → `Manacost-Labs/hs-manacost.ru` PR #2 (`fix/seo-recovery-routes-schema-20261214`).
3. **Маппинг отсутствующих S3-объектов `403 → 404` с `no-store` (устранение ~1 200/день Googlebot 403)** → `Manacost-Labs/hs-manacost.ru` PR #563 (`fix/nginx-s3-403-to-404-20261214`).
4. **Обратимая WP-CLI миграция БД (`index_paged_archives=false`, заголовки `/viprazdel/` и `/volnyj/`, синхронизация 17 цепочек Redirection) + 118-URL регрессионный контур + CI-тесты** → `Manacost-Labs/hs-manacost.ru` PR #4 (`feat/seo-recovery-migration-and-ci-20261214`).

### Осталось вне этих PR (отдельные задачи / соседние сервисы)
1. **Google Discover — ширина обложек `1176 × 597 px` (на 24 px меньше минимума Google `>=1200 px`):**
   - Подтверждённый источник в соседнем репозитории: `/srv/projects/web/cover.manacost.app/web/resources/js/features/frame/spec.ts` (`FRAME_WIDTH = 1176, FRAME_HEIGHT = 597`, при рендере из `2352 × 1194`).
   - **Рекомендация:** отдельный PR в `cover.manacost.app` для увеличения экспортной ширины до **`1200 × 609 px`** (или `1200 × 630 px` / `1280 × 720 px`) для всех новых статей + проверка в IndexPilot `SearchImages`. Не трогалось в рамках текущего задания, т.к. это отдельный сервис вне `hs-manacost.ru`.
2. **Дубликат заголовка `X-Robots-Tag: noindex, follow` (2x) на зеркале `hs-manacost.com`:** косметический (функционально корректен, оба `noindex, follow`), низкий приоритет.
3. **Множественные `<h1>` в теле 7 старых статей (например, `top-10-strategiya-v-14-sezone-polej-srazhenij`):** точечная редакционная чистка или расширение `HS_Manacost_SEO_Archives::EXTRA_HEADINGS` после визуального ревью.
4. **37 архивных статей 2017–2019 гг. со ссылками на `/top-kolody/`:** не переписывались массово, чтобы не исказить `post_modified` / `<lastmod>` у архивных материалов (все ссылки уже корректно отрабатывают 1-hop 301; 585 старых постов ранее уже получили массовый сдвиг `post_modified` 6 декабря — повторно трогать их вредно).
5. **Очистка и деактивация плагина `Redirection` после финальной сверки 100% правил с `wp_ksoo_indexpilot_redirects`:** отложено в отдельную фазу после стабилизации трафика; сейчас PR #4 гарантирует, что в Redirection нет 2-hop цепочек.
6. **Контроль `WordPress — fresh` CI в `Manacost-Labs/seo`:** на WordPress `latest` в Playground 3 несвязанных smoke-проверки (`answers-check`, `wow-check`, `wave7-check`) падают на выводе `archive_description` в новой версии блок-темы; все PHP 8.1–8.4, PHPUnit (512/512), WPCS (312/312), JS (13/13) и `upgrade-rc11` зелёные. Требует отдельного апдейта smoke-blueprint в `Manacost-Labs/seo` (например, фиксации WP 6.9 в `site-blueprint-wp69.json`).

---

## 3. Карта ключевых старых → новых URL и редиректов

| Старый URL | Было (Baseline 2026-12-14) | Стало (1-hop 301) | PR |
|---|---|---|---|
| `/top-kolody/` | `301 → /hearthstone-top-decks/` (OK) | `301 → /hearthstone-top-decks/` | Existing |
| `/top-kolody/top-kolody-rycarya-smerti/` | **2-hop** (`→ /top-kolody-rycarya-smerti/ → /death-knight/`) | `301 → /hearthstone-top-decks/death-knight/` | PR #2 |
| `/top-kolody/top-kolody-oxotnika-na-demonov/` | **HTTP 404** | `301 → /hearthstone-top-decks/oxotnik-na-demonov/` | PR #2 |
| `/top-kolody/top-kolody-druida/` | **301 → `/top-kolody-druida/` (2018)** | `301 → /hearthstone-top-decks/druid/` | PR #2 |
| `/hearthstone-top-decks/rycar-smerti/` | **301 → `/rycar-smerti/` (статья)** | `301 → /hearthstone-top-decks/death-knight/` | PR #2 |
| `/hearthstone-top-decks/dk/` | **HTTP 200 attachment `292490`** | `301 → /hearthstone-top-decks/death-knight/` | PR #2 |
| `/hearthstone-top-decks/dh/` | **301 → `.../2020/03/dh.jpg`** | `301 → /hearthstone-top-decks/oxotnik-na-demonov/` | PR #2 |
| `/hearthstone-top-decks/ohotnik/` | **301 → `.../2017/04/ohotnik.jpg` (403)** | `301 → /hearthstone-top-decks/oxotnik/` | PR #2 |
| `/hearthstone-meta/` (554 p90 clicks) | **301 → `hearthstone-meta.jpg`** | `301 → /hearthstone-top-decks/` | PR #2 |
| `/meta-ot-tempostorm-standard/tempo-meta-2/` (456 clicks) | **301 → `tempo-meta.jpg`** | `301 → /meta-ot-tempostorm-standard/` | PR #2 |
| `/obzor-izmenenij-kucha/1-619/` (304 clicks) | **301 → `11.jpg` (HTTP 403)** | `301 → /obzor-izmenenij-kucha/` | PR #2 |
| `/top-kolody-volnogo-1/volnyyreg1/` (226 clicks) | **301 → `VolnyyReg1.jpg`** | `301 → /top-kolody-volnogo-1/` | PR #2 |
| `/tavern-brawl/` (101 clicks) & `/koloda-potasovka/` (100 clicks) | **301 → `.jpg` (403 / 200)** | `301 → /category/pot/` | PR #2 |
| `/meta-bg/` (90 clicks) & `/bg/` (6 553 impr) | **301 → `.jpg` (HTTP 403)** | `301 → /battleground/strategies/` | PR #2 |
| `/priest/` (21 clicks) | **301 → `priest.jpg` (HTTP 403)** | `301 → /hearthstone-top-decks/zhrec/` | PR #2 |
| 5 вложений под `/top-kolody/top-kolody-{class}/*` | **301 → `.jpg`** | `301 → /hearthstone-top-decks/{class}/` | PR #2 |
| 17 устаревших строк в `wp_ksoo_redirection_items` | **2-hop цепочки в Redirection** | Синхронизированы в 1-hop (совпадают с IndexPilot) | PR #4 |

---

## 4. Сравнение AIOSEO vs IndexPilot (фактические расхождения и статус)

| Поверхность | AIOSEO (до 16–17 нояб.) | IndexPilot `rc14` (факт на 14 дек.) | Статус после PR #1–#4 |
|---|---|---|---|
| Посты `title` / `description` (6 431 / 7 628 записей) | Таблица `aioseo_posts` (`#post_title`) | Перенесены в `_indexpilot_*` (`%title%`), 0 битых `#tags` | **OK** (проверено; `_aioseo_title` в `postmeta` для `/viprazdel/` восстановлен в PR #2/#4) |
| Кастомные `canonical_url` (5 строк в `aioseo_posts`) | Вводились как ключевые слова, не URL | Корректно пропущены импортёром | **OK** (ложная тревога опровергнута) |
| Open Graph `og:title` / `og:description` | Использовали SEO title / description | Брали голый `%title%` и неотфильтрованный `$description` | **Исправлено** (`Manacost-Labs/seo` PR #2) |
| Пагинированные архивы `/page/2..N/` | `noindexPaginated = 1` (`noindex`) | `index_paged_archives = true` (`index, follow`) | **Исправлено** (`seo` PR #2 + `hs-manacost.ru` PR #4) |
| Архивы авторов / дат / поиска | `noindex` | `noindex, follow` | **OK** (перенесено корректно) |
| `post_tag` | `show = false` (`noindex`) | Открыты по решению владельца 2026-12-06 (`HS_Category_Archive_Seo`), `home` закрыт | **Сохранено осознанно** (см. §9) |
| `hs_deck` CPT | Индивидуальные карточки закрыты | `noindex, follow`, вне sitemap | **OK** (интенционально) |
| Attachment URLs | `redirectAttachmentUrls = disabled` (HTML 200) | WP `redirect_canonical()` → `.jpg` (часто 403) | **Исправлено** для 28 топ-GSC URL в PR #2 |
| Главная JSON-LD `BreadcrumbList` | Без самозацикливания | Дубль `Главная (/) → Hearthstone (/)` | **Исправлено** (`seo` PR #2) |
| Классовые страницы JSON-LD `WebPage` | Не было виртуальных маршрутов | `WebPage.url = /hearthstone-top-decks/` (`$foreign=true`) | **Исправлено** (`seo` PR #2 + `hs-manacost.ru` PR #2) |
| VIP Paywall (`koloda-vip-locker`, 76 постов) | Закрытый шорткод | `isAccessibleForFree: false`, `.indexpilot-locked`, **0 утечек** в HTML / JSON-LD / REST / `.md` | **OK** (подтверждено на 5 VIP-постах) |
| Исторические таблицы `wp_ksoo_aioseo_*` | 211 372 строки | Сохранены нетронутыми | **Сохранены** (не удалялись) |

---

## 5. Git-коммиты, ветки и Pull Requests

| # | Репозиторий | Ветка | PR | Содержимое |
|---|---|---|---|---|
| **PR 1** | `Manacost-Labs/seo` | `fix/seo-recovery-og-schema-pagination-20261214` (`fb31a45`) | https://github.com/Manacost-Labs/seo/pull/2 | `MetaResolver` (OG/Twitter parity + `indexpilot_own_url`), `Trail` (устранение self-loop breadcrumb главной), `PageData` (`indexpilot_breadcrumbs`), `AioseoSettings` (`noindexPaginated`), PHPUnit тесты |
| **PR 2** | `Manacost-Labs/hs-manacost.ru` | `fix/seo-recovery-routes-schema-20261214` | https://github.com/Manacost-Labs/hs-manacost.ru/pull/564 | `class-decks-routes.php`, `class-attachments.php`, `class-content-seo.php`, `hs-decks-manager.php`, `config/wordpress-contracts.json`, PHP/Python тесты |
| **PR 3** | `Manacost-Labs/hs-manacost.ru` | `fix/nginx-s3-403-to-404-20261214` (`4f0acc86`) | https://github.com/Manacost-Labs/hs-manacost.ru/pull/563 | `00-object-storage-fallback.conf`, `media-negotiation/server.conf`, `check_media_negotiation.py` (S3 `403 → 404` + `no-store`) |
| **PR 4** | `Manacost-Labs/hs-manacost.ru` | `feat/seo-recovery-migration-and-ci-20261214` | https://github.com/Manacost-Labs/hs-manacost.ru/pull/565 | Обратимая WP-CLI миграция `ops/seo/seo-recovery-20261214.php`, тесты миграции, 118-URL регрессионный контур (`ops/seo/seo-regression-check.py`, `tests/seo-recovery/urls-manifest.json`, `tests/test_seo_regression_suite.py`), `Makefile`, `SEO_RECOVERY_REPORT.md` |

---

## 6. Результаты тестирования и 118-URL Baseline Snapshot

### 6.1. Автоматические тесты (выполнено локально и в CI)
- **`Manacost-Labs/seo` PR #2:**
  - `composer test` (PHPUnit): **512 тестов, 2 687 ассертов — PASS**
  - `composer lint` (WPCS): **312/312 файлов — PASS**
  - `node --test indexpilot/tests/js/*.test.js`: **13/13 — PASS**
  - GitHub Actions: `PHP 8.1`, `8.2`, `8.3`, `8.4`, `JS`, `WordPress — upgrade-rc11` — **PASS**
- **`Manacost-Labs/hs-manacost.ru` PR #2 (Routes / Attachments / Schema / Archetypes):**
  - `make php-lint`, `make contract-check`, `make shell-check`: **PASS**
  - `tests.test_seo_audit_fixes`, `tests.test_seo_plans_20261214`: **PASS**
  - `make code-quality`: PHPUnit `35/35`, Rector `0` нового долга, Deptrac `0` нарушений, PHPStan level 7 (`25 <= 25`), WPCS + PHPCompatibilityWP + strict — **PASS**
  - `ai-security-check staged`: **PASS (no leaks found)**
- **`Manacost-Labs/hs-manacost.ru` PR #563 (Nginx S3 `403 → 404`):**
  - `make nginx-media-test` (`nginx -t`, `check_media_negotiation.py`, `test_deploy.py`, `test_tls.py`): **PASS**
  - `make shell-check`, `ai-security-check staged`: **PASS**
  - GitHub Actions: `code-quality` + интеграционные suites — **PASS**
- **`Manacost-Labs/hs-manacost.ru` PR #4 (DB Migration + 118-URL Regression Suite):**
  - `make seo-regression-test`: **5/5 PASS** (включая `dry_run` / `apply` / идемпотентность / выборочный `rollback` / защиту от неверного сайта)
  - `make code-quality`, `make contract-check`: **PASS**
  - Read-only `dry_run` миграции на production БД: подтверждено точное число целей (`index_paged_archives: null → false`, `2` hub titles, `17` строк `redirection_items`), `0` записей изменено.

### 6.2. Baseline Snapshot (до выкатки PR #1–#4) — 118 реальных URL на origin `151.80.21.140`
Артефакт: `.artifacts/seo-recovery/baseline-20261214.json`  
Покрытие: `homepage (1)`, `decks_hub (1)`, `deck_classes (11)`, `legacy_redirects (13)`, `gsc_attachments (10)`, `editorial_hubs (10)`, `articles (20)`, `vip_paywall (5 + .md check)`, `decks (10)`, `archetypes (10)`, `categories (5)`, `paginated_archives (5)`, `tags (4)`, `technical (4)`, `missing_media (2)`, `mirror .com (2)`, `crawl_endpoints (5)`.

| Код нарушения | Уровень | Кол-во в Baseline | Целевой PR / фикс | Ожидаемо после выкатки |
|---|---:|---:|---|---:|
| `OG_TITLE_MISMATCH` | CRITICAL | 22 | PR #1 (`seo`) | **0** |
| `OG_DESCRIPTION_MISMATCH` | WARNING | 20 | PR #1 (`seo`) | **0** |
| `REDIRECT_TARGET_MISMATCH` | CRITICAL | 16 | PR #2 (`hs-manacost.ru`) | **0** |
| `SCHEMA_WRONG_WEBPAGE_URL` | CRITICAL | 11 | PR #1 + PR #2 | **0** |
| `REDIRECT_TO_IMAGE` | CRITICAL | 9 | PR #2 (`class-attachments.php`) | **0** |
| `REDIRECT_FINAL_NOT_200` | CRITICAL | 7 | PR #2 (`routes` + `attachments`) | **0** |
| `EXPECTED_NOINDEX_MISSING` | CRITICAL | 5 | PR #1 + PR #4 (`index_paged_archives=false`) | **0** |
| `MIDWORD_TRUNCATION` | WARNING | 4 | PR #2 (`hs-decks-manager.php`) | **0** |
| `MISSING_OG_DESCRIPTION` | CRITICAL | 3 | PR #1 (`seo`) | **0** |
| `FORBIDDEN_STATUS` (403) | CRITICAL | 2 | PR #563 (`nginx`) | **0** |
| `SHORT_TITLE` | WARNING | 2 | PR #2 + PR #4 | **0** |
| `STATUS_MISMATCH` | CRITICAL | 2 | PR #2 (`class-decks-routes.php`) | **0** |
| `REDIRECT_CHAIN` | CRITICAL | 1 | PR #2 (`class-decks-routes.php`) | **0** |
| `SELF_LOOP_BREADCRUMB` | CRITICAL | 1 | PR #1 (`seo` `Trail.php`) | **0** |
| `404_NO_EXPLICIT_NOINDEX` | INFO | 2 | Информативно (404 бинарных медиа) | 2 (INFO) |
| **ИТОГО** | **CRITICAL / WARNING** | **79 / 26** | **PR #1–#4 + migration** | **0 / 0** |

> **Примечание по After-Snapshot:** Поскольку непротестированный на staging код и миграции БД не применяются напрямую на production (правила `AGENTS.md` и §14 задания), after-snapshot на `https://hs-manacost.ru` запускается сразу после последовательной выкатки PR #1–#4 командой:
> ```bash
> python3 ops/seo/seo-regression-check.py \
>   --origin-ip 151.80.21.140 --insecure --fail-on-critical \
>   --output .artifacts/seo-recovery/after-20261214.json \
>   --compare .artifacts/seo-recovery/baseline-20261214.json
> ```

---

## 7. Безопасный поэтапный план выкатки (Staging → Production + Rollback)

### Порядок выкатки (каждый шаг независим и откатывается за 1–2 минуты)

1. **Шаг 1 — Смержить PR #2 (`hs-manacost.ru`, routes/attachments/schema/archetypes) в `main`:**
   - Автоматический staging-деплой на `test.hs-manacost.ru` + `./ops/smoke-check.sh staging`.
   - Продвижение точного staging-проверенного SHA в production через GitHub Actions `Promote production`.
   - Точечная очистка кэша только изменённых страниц (`wp rocket` / targeted purge, без слепого Redis flush).
   - Откат: revert PR #2 + `Promote production`.
2. **Шаг 2 — Смержить PR #563 (`hs-manacost.ru`, Nginx S3 `403 → 404`) и применить конфиг Nginx:**
   - Проверка `nginx -t` → `systemctl reload nginx` сначала на staging/origin → проверка `curl -I https://hs-manacost.ru/wp-content/uploads/2016/04/11.jpg` (ожидается `404` + `Cache-Control: no-store`) и живого S3-файла (ожидается `200`).
   - Проверка origin, Москвы (`91.198.220.213`), Новосибирска (`186.246.28.244`) и зеркала `hs-manacost.com`.
   - Откат: восстановить предыдущие `00-object-storage-fallback.conf` / `server.conf` + `nginx -t && systemctl reload nginx`.
3. **Шаг 3 — Релиз IndexPilot `1.0.0-rc15` из `Manacost-Labs/seo` PR #2:**
   - Смержить PR #2 в `Manacost-Labs/seo`, собрать релизный архив (`php tools/build.php`), проверить на staging, выкатить на production (оставляя `all-in-one-seo-pack` деактивированным — никогда не включать 2 SEO-плагина одновременно).
   - Откат: вернуть архив `1.0.0-rc14` (`49b258f`).
4. **Шаг 4 — Смержить PR #4 (`hs-manacost.ru`, миграция БД + регрессионный контур) и выполнить миграцию:**
   - Сначала dry-run:
     ```bash
     sudo -u koloda wp --path=/var/www/koloda/data/www/hs-manacost.ru --skip-themes \
       eval-file ops/seo/seo-recovery-20261214.php mode=dry_run
     ```
   - Применение с обязательным backup JSON:
     ```bash
     sudo -u koloda wp --path=/var/www/koloda/data/www/hs-manacost.ru --skip-themes \
       eval-file ops/seo/seo-recovery-20261214.php mode=apply \
       backup=/var/backups/hs-manacost-seo/seo-recovery-20261214.json
     ```
   - Селективный откат (сохраняет более поздние правки редакции):
     ```bash
     sudo -u koloda wp --path=/var/www/koloda/data/www/hs-manacost.ru --skip-themes \
       eval-file ops/seo/seo-recovery-20261214.php mode=rollback \
       backup=/var/backups/hs-manacost-seo/seo-recovery-20261214.json
     ```
5. **Шаг 5 — Финальная проверка After-Snapshot и всех узлов:**
   - Запустить `ops/seo/seo-regression-check.py --compare baseline-20261214.json --fail-on-critical` (цель: `CRITICAL=0, WARNING=0`).
   - Выполнить `./ops/smoke-check.sh production` (проверка `.ru`, `.com`, origin, Москвы и Новосибирска).

---

## 8. План мониторинга в Google Search Console и логах (14 / 28 / 56 дней)

| Горизонт | Что проверять | Сигнал успеха | Порог тревоги / действие |
|---|---|---|---|
| **День 1–3** | Логи origin `/var/www/httpd-logs/hs-manacost.ru.access.log*` для `66.249.*`; `seo-regression-check.py` | **0** HTTP 403 для Googlebot (переход в чистые 404); `CRITICAL=0` по 118 URL; `0` 5xx-всплесков | Появление 403/5xx или редирект-петель → немедленный откат соответствующего PR |
| **День 7–14** | GSC → *Pages / Indexing* (`Blocked due to access forbidden (403)`, `Page with redirect`, `Excluded by noindex`); URL Inspection для `/`, `/hearthstone-top-decks/mag/`, `/hearthstone-meta/`, `/category/novosti/page/2/` | Снижение `403` в GSC, переобход `/hearthstone-top-decks/*` с верным `WebPage.url`, выход `/page/2/` из индекса в `Excluded by noindex` | Рост `Not found (404)` на валидных страницах или потеря каноникала на `/hearthstone-top-decks/*` |
| **День 14–28** | GSC → *Performance (Search)*: группы `/hearthstone-top-decks/*`, `/deck-archetype/*`, брендовые запросы (`манакост`, `manacost`, `хс манакост`), запросы `мета хс` / `потасовка` / `бг` | Рост CTR на классовых и архетипных страницах; консолидация показов с `/hearthstone-meta/` на `/hearthstone-top-decks/`; стабилизация средней позиции по `manacost` / `хс манакост` | Падение показов `/hearthstone-top-decks/*` при стабильном спросе → проверить URL Inspection и логи Googlebot |
| **День 28–56** | GSC → *Performance (Discover)* (после отдельного PR на `1200px` обложки в `cover.manacost.app`) + сравнение 28d vs 28d | Восстановление показов Discover на новых статьях с обложками `>=1200px`; снижение доли «Crawled – currently not indexed» за счёт закрытия `/page/2..N/` | Отсутствие показов Discover у статей с `>=1200px` → аудит частоты публикаций, E-E-A-T и Core Web Vitals |

---

## 9. Что осознанно НЕ менялось (высокий риск / не подтверждено как дефект)

1. **Не откатывали IndexPilot на AIOSEO и не включали два SEO-плагина одновременно:** AIOSEO → IndexPilot миграция per-post метаданных (6 431 title, 7 628 description) прошла без потери данных; все найденные баги локальны и исправлены хирургически в PR #1–#4.
2. **Не откатывали `/hearthstone-top-decks/*` обратно на `/top-kolody/*`:** новый URL-хаб уже принял основной трафик и стоит в топ-3 по `мета хс` / `хс мета`; откат вызвал бы повторную потерю позиций на 4–8 недель.
3. **Не удаляли исторические таблицы `wp_ksoo_aioseo_*`:** оставлены нетронутыми как аудиторский бэкап.
4. **Не закрывали массово `post_tag` и не меняли `hs_deck`:** открытая индексация тематических меток (кроме сервисного тега `home`) — документированное решение владельца от 2026-12-06 (`wordpress/mu-plugins/hs-manacost-category-archive/seo.php`, `docs/runbooks/tag-pages-seo.md`); `noindex` карточек `hs_deck` — штатная политика сайта.
5. **Не делали массовый `noindex` 499 архетипов и массовую перезапись заголовков статей:** 181 URL архетипов уже приносит растущий трафик (`910` p90 кликов); вместо рискованного массового `noindex` исправлено качество заголовков/описаний и OG. Вопрос дифференцированной политики для ~217 устаревших архетипов (>90 дней без колод, 0 показов в GSC) требует отдельного согласования с редакцией.
6. **Не переписывали массово старые статьи 2017–2019 гг. со ссылками на `/top-kolody/`:** чтобы не вызывать повторный массовый сдвиг `post_modified` / `<lastmod>` в sitemap.
7. **Не трогали бизнес-логику VIP-подписок (`koloda-vip-locker`) и не меняли дизайн/шаблоны Newspaper:** аудит подтвердил 0 утечек платного контента в HTML, JSON-LD, REST API и `.md`.
