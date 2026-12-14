# Koloda Hearthstone data access

`wordpress/mu-plugins/manacost-koloda-api.php` is loaded automatically by
WordPress after deployment. Future PHP features call `Manacost_Koloda_API::get()`.
The client performs no requests just by loading, adds no public proxy or admin UI,
and requires no login for the public endpoints verified on 2026-10-07.

Provider sources: [statistics OpenAPI](https://api.kolodahearthstone.com/docs),
[card-library route index](https://api.kolodahearthstone.com/api/v1).
The root homepage redirects to GitHub login; this is separate from public data.
Premium/meta-intelligence and administrative endpoints are excluded.

```php
$cards = Manacost_Koloda_API::get(
    '/api/v1/constructed-cards',
    array( 'format' => 'standard', 'page' => 1, 'per_page' => 20 )
);
$archetypes = Manacost_Koloda_API::get(
    '/v1/constructed/archetypes', array( 'limit' => 20, 'offset' => 0 )
);
$heroes = Manacost_Koloda_API::get('/v1/bg/heroes', array( 'limit' => 20 ));
$arena = Manacost_Koloda_API::get('/v1/arena/classes', array( 'limit' => 20 ));
```

On success the returned array has `data` (the original provider JSON),
`fetched_at` (Unix time), `stale` and `error` (null or a safe error code).
For lists, rows are usually in `$cards['data']['data']`. Keep provider metadata,
source timestamps and pagination: cache time is not the gameplay sample time.
Individual cards use `/api/v1/constructed-cards/{card_id}` or
`/api/v1/constructed-cards/by-dbf/{dbf}`. Battlegrounds cards use `/api/v1/cards`;
other allowed libraries include heroes, trinkets, quests, rewards, anomalies,
timewarped cards, hero skins, pets and coins. `limit`/`offset` belong to statistics;
card-library pagination uses `page`/`per_page` (the provider ignores `limit`).

Callers must check `is_wp_error()`, validate the fields they consume and escape
all remote text/URLs at rendering. On `stale=true`, show data age or a clear
fallback. Transport/schema/429/5xx failures can reuse cached data up to 24 hours;
401/403/404 and redirects return an error. No failure overwrites successful data.
The client does not import cards/media into WordPress or rewrite article content.

HS Smart Tooltip 1.1.11 uses this client during its existing manual/daily main
dictionary rebuild to supplement HearthstoneJSON with `/api/v1/constructed-cards`.
The BG rebuild also supplements missing IDs from `/api/v1/cards`; existing BG
entries stay intact. `BG36_111` (Ша Страха) is shipped in the BG dictionary.
It adds missing canonical IDs, numeric dbf aliases and normalized Russian names;
existing HSJSON/CORE entries and name choices stay intact. The four requested cards
(`BE_036`, `BE_EVENT_100`, `BE_EVENT_101`, `BE_EVENT_102`) are also shipped in the
versioned dictionary so they are available immediately after deployment.
The import requires complete fresh pagination (at most 100 pages/120 seconds).
Provider failures, stale pages, changing totals, duplicates and incomplete pages
abort before backup/write; the previous dictionary remains readable. Known
`blizzard:dbf` placeholders without a card type are excluded. Search, editor save
and article rendering make no catalog requests. Framed card images use only the
provider's HTTPS `/uploads/constructed-related/` and `/uploads/cards/` paths through the existing tooltip
image proxy, with redirects disabled. Both imports retain the old dictionary on provider failure.
Verify with `python3 -m unittest tests.test_tooltip_dictionary tests.test_koloda_api -v`.
Run `READER_TEST_CHROMIUM=/usr/bin/chromium node tests/tooltip/koloda-browser.mjs`
on a PHP/Node/Chromium host for five real shortcode labels (including Ша Страха) and image-proxy
responses at 320/390/768/1024/1440 px. Only the outbound HTTP/cache boundary is
fake; the actual importer, renderer, proxy and frontend script run unchanged.
Rollback restores the previous plugin and dictionary asset through the release
pipeline; manual rebuilds also retain `hs_dictionary.bak.json`.

Fresh responses are cached for five minutes with query keys sorted; different
pages/filters remain separate. Filters are scalar and bounded to 200 bytes,
pagination to 100 rows. Only documented public routes on the fixed HTTPS host
are allowed; redirects and administrative/authentication paths are rejected.
The client reads at most 2 MiB, waits at most five seconds, and does not sleep or
retry during a request. Failed requests back off for 30 seconds or Retry-After
(at most one hour); 429 blocks new fetches across resources. Known fresh data
remains available during that cooldown. Transients are per WordPress site, so
staging caches stay separate; the production mirror shares its WordPress cache.

The `manacost_koloda_api_result` action supplies `(path, outcome, age_seconds)`
for local monitoring, without query values or response bodies. No secrets or
personal data are collected. The provider sees the server's normal outbound
network identity. There is no scheduled synchronization: a future feature that
needs prewarming should add and test its own bounded background job, keeping cold
network access away from critical page/editor flows.

Disable access with `MANACOST_KOLODA_API_ENABLED=false` in approved runtime
configuration, before cached data and HTTP are used. Credentials are unnecessary
for the current public contract; if the provider changes authorization, update
this integration explicitly rather than reusing browser/GitHub sessions.

Verification: `python3 -m unittest tests.test_koloda_api -v`, `make code-quality`,
`make check`, `make contracts` and the staged secret scan. After staging deployment,
use WP-CLI `eval` to invoke the four examples and report only row count, freshness
and duration. A second identical read should use the cache. Roll back by reverting
the integration commit through the usual pipeline; cached public data expires on
its own and no database/content migration needs reversing.

## Battlegrounds match archives

`/v1/battlegrounds/matches` (filters `complete`, `limit`, `offset`) and
`/v1/battlegrounds/matches/{review_id}` are JSON routes of the same client.
The archived replay `/v1/battlegrounds/matches/{review_id}/replay` is a ZIP, so it
is not available through `get()`. Background jobs call
`Manacost_Koloda_API::download( $path, $max_bytes )`: it streams the archive to a
temporary file (20-second timeout, no redirects, verified TLS), checks status,
content type, size and the ZIP signature, shares the 429 cooldown with JSON
requests and returns the file path or a safe `WP_Error`. Nothing is cached; the
caller parses the file once and deletes it. Only the replay route is accepted.
The first caller is the Battlegrounds games feed (`docs/runbooks/bg-games.md`).

`get()` takes an optional third argument `$keep` (seconds, bounded to 5 minutes …
24 hours, default 24 hours): how long a successful response stays reusable as stale
data. Callers that read a large resource once, such as a match detail, pass 300.

### Battlegrounds strategies

The hourly `hs_bg_strategies_sync` event updates the non-autoloaded option
`hs_bg_strategies_stats`. Inspect the event with `wp cron event list` and
the provider timestamps in the option. The client reports transport outcomes
on `manacost_koloda_api_result`. Set `HS_BG_STRATEGIES_SYNC_DISABLED` to true
to stop the job. Clearing that switch restores scheduling on the next request.

HSReplay and Firestone rankings replace tiers and difficulties by composition ID.
Each Firestone period requires all five solo rating brackets from the same
publication. Stale, partial or older responses retain the last complete set.
Retired IDs keep their last sample. The active IDs continue to refresh.
The date on the page refers to statistics. No visitor request fetches statistics or runs generation.

### Russian strategy guides

The primary production site schedules `hs_bg_strategies_guides` hourly. While idle it scans every six hours.
It compares the HSReplay compositions and Firestone composition dataset with the localized minion pool.
A change in patch number alone costs no AI tokens. Changed card roles, mechanics, stats on the cards or
new compositions trigger a draft and separate check. Public game examples come from the local feed.
A suggested board is labelled and carries no invented rating or replay link. New art is verified and
stored by content hash under the site's uploads directory for same-origin PNG downloads.

Administrators can edit and pin a guide in **Инструменты → Стратегии Полей сражений**.
Reset requires explicit confirmation. Pins take precedence over generated and bundled text.
No reader, editor, game ID, user data or unpublished article is sent to OpenRouter.
The dedicated runtime key is a root-owned file readable by the production PHP group only,
outside the checkout. See [the outbound contract](../../config/integrations/bg-strategies-openrouter.json).
Rotate the file atomically and never put its contents into commands or diagnostics.

Inspect `wp cron event list` and `wp option get hs_bg_strategies_progress --format=json`.
The non-autoloaded progress option records attempts before billing and no prompts.
After three failures for the same input, inspect the provider and cards. A change to the input
resumes generation. On a disabled provider or outage, preserve the current catalog.
The two non-autoloaded content options are `hs_bg_strategies_generated` and `hs_bg_strategies_manual`.
They are created on demand. No existing option or article needs a migration.
Set `HS_BG_STRATEGIES_AI_DISABLED` to true to pause writing without affecting statistics or pins.
To revert the implementation, roll back through the normal tested release workflow, retaining these
options and hashed artwork. Verify the listing, detail page, sitemap and both hosts after rollback.
