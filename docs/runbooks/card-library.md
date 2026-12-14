# Card library (`/library/`)

Virtual pages of the MU-plugin `hs-card-library`, built like `/battleground/heroes/`: one card library
with three modes switched by a tab row under the category header — «Стандарт», «Вольный», «Поля
сражений». Data comes from the Koloda Data API through `Manacost_Koloda_API`; page views never call
the provider. The pages name no data source and carry no explanatory prose: the header (H1 and a
line of facts), controls, column headers, data and real empty states only. SEO text lives in the
title, description and schema.

## Addresses

| Address | Page |
| --- | --- |
| `/library/` | Standard cards: grid or table, 48 per page |
| `/library/wild/` | Wild cards |
| `/library/<en-name>-<dbf>/` | Card page, one per constructed card (e.g. `/library/ebyssian-122871/`) |
| `/library/battlegrounds/` | Battlegrounds overview |
| `/library/battlegrounds/<kind>/` | `minions`, `spells`, `trinkets`, `anomalies`, `quests`, `rewards`, `darkmoon-prizes` |
| `/library/battlegrounds/<kind>/<en-name>-<dbf>/` | Battlegrounds card page |
| `/sitemap-library.xml` | Own sitemap |

301 redirects (query string kept): `/library/standard/` → `/library/`; `/library/{standard,wild}/<slug>/`,
`/library/<CARD_ID>/` (e.g. `CATA_553`), a bare or renamed `…-<dbf>/` → the card page; a Battlegrounds
card under a stale slug → its page; missing trailing slash → with slash. Unknown cards and kinds are
not claimed, so WordPress answers 404.

A constructed card has one page whatever its format: the address survives rotation from Standard to
Wild and the Standard and Wild lists link to the same page. Card slugs always end in `-<digits>`, so
they never collide with the reserved segments `wild`, `standard` and `battlegrounds`.

On production `url_to_postid()` resolves `/library/standard/`, `/library/wild/` and
`/library/battlegrounds/` to old attachments. The `request` filter claims `/library*` before the main
query, `posts_pre_query` returns no posts and `pre_handle_404` runs at priority 20, after Newspaper's
handler, which would force a 404 on an attachment hit. The integration setup recreates the trap
(a `library` page with attachments `standard`, `wild`, `battlegrounds`).

## Page contents

- Constructed lists: search over Russian and English names and the card text, class, type, rarity,
  set and sort selects (popularity, winrate, games, mana, name), statistics rank (legend, diamond),
  a mana link row, grid/table switch, pagination with `rel=prev/next`. Selects submit the form by
  themselves (`library.js`); fields at their default stay out of the address. Without JavaScript the
  «Показать» button submits.
- Card page: art, text with bold/italic marks, facts, flavor, deck statistics (Standard and Wild
  columns, legend or diamond), similar cards of the same class and type, links to class decks,
  class cards, set cards, the set tag and the library. Win rates show only from 100 plays; rows
  empty in every column are left out.
- Battlegrounds: kind tabs, tier-grouped grids («Таверна N»), tribe and trinket-group selects, tier
  and pool/archive link rows. Minions show average place and impact (place with minus place without,
  negative is better), trinkets show pick rate. A sort is offered only when its statistic has values.
- Empty states: before the first import a short «обновляется» line and no filters or grid; a filter
  that finds nothing shows «Таких карт нет» with a reset link. The «Найдено N» line appears only on a
  filtered list (the header already counts the whole list).

Speed: the first four images are eager with `fetchpriority="high"` and `data-no-lazy`; the rest use
native `loading="lazy"` (`rocket_use_native_lazyload_images`). Art comes straight from the public art
hosts (`api.kolodahearthstone.com/uploads/`, `art.hearthstonejson.com/v1/`), never through the
rate-limited image proxy. Constructed art is the provider's 404×558 PNG (about 90 KB; the public
256 px render is heavier, about 160 KB, and the provider has no smaller or WebP variant); its `?v=` is
a hash of the visible card fields, so the address changes only when a patch changes the card. CSS and
JS load only on library pages (`library.css`, deferred `library.js`, excluded from RUCSS/delay JS by
path). The filter form submits only with «Показать»: changing a select with the keyboard never reloads
the page (WCAG 3.2.2).

Reads per page (real catalog of 6,502 cards, measured on the integration stack): Standard list about
0.9 MB of options, Wild list 3.9 MB (every card), a card page about 0.5 MB (index, its chunk and
texts, its class chunks for related cards, one statistics part per format), a Wild neutral card
1.7 MB, an unknown `-<dbf>` address only the manifest and index (85 KB), a junk slug nothing.

Dark theme: own tokens under `html[data-hs-theme="dark"] #hs-card-library` with translucent fills.
The button gold is `#d6a03a` there: the site's dark script repaints opaque fills lighter than
luminance .45 and `#e2ac40` sits just above it.

## SEO and indexing

- Indexable: the clean landings (`/library/`, `/library/wild/`, `/library/battlegrounds/`, each kind)
  once they have data, and card pages with text or games played.
- `noindex, follow` (meta robots and `X-Robots-Tag`) with the canonical on the clean path: any filter,
  search, sort, page, view, rank or archive state; vanilla cards without statistics; every page
  before the first import.
- Own title (≤ 65 characters with « | Манакост») and description (≤ 165) per page; social tags
  rewritten in the buffered head; `og:url` added when the SEO plugin leaves it out.
- IndexPilot graph (`indexpilot_schema_graph`): `BreadcrumbList` matching the visible crumbs,
  `ImageObject`, an `ItemList` of the first ten cards (lists) or a `Thing` (card pages; Battlegrounds
  cards carry the art the page shows, constructed cards no image because their art host is never named
  in metadata), web page url/name/description/`dateModified`.
- `/sitemap-library.xml` lists every indexable address (no query strings) and is added to
  `robots.txt` at priority 10010 on the public primary host only; the `.com` mirror and staging do
  not advertise it.

## Data flow

1. WP-Cron `hs_card_library_sync` (hourly; transient lock `hs_card_library_sync_lock`, 40-second
   budget):
   - every 3 hours the statistics, one dataset at a time:
     `/datasets/hsreplay_cards_{,wild_}{legend,diamond}_7d` (1–5 MB each; the shared client allows
     12 MB for exactly these keys, with a 20-second timeout, never caches them as a transient and
     reports `koloda_too_large` above the cap), `/v1/bg/minions`, `/api/bg/trinkets`. A failed,
     mislabelled, implausible or older answer keeps the stored slice;
   - once a day the catalog, paged at 100 rows: constructed collectible cards (`format=wild`, about
     66 pages), Battlegrounds minions and spells (pool and archive) and the five libraries. The job
     state (position, chunk list, indexes) lives in `hs_card_library_build`; while it is unfinished
     the single event `hs_card_library_sync_continue` runs the next step 2 minutes later. Each page
     is written straight into new chunk options, so no step holds the whole catalog. A failed page
     stops the step and is retried on the next one; a job older than two days, or one whose chunk
     write fails, is dropped together with its chunks.
   - Between pages and datasets the request's in-memory cache copies are released. Measured on the
     real catalog: a pass peaks about 35 MB above the WordPress baseline (the Wild diamond dataset
     decode), 95 MB in total under WP-CLI with the theme loaded.
2. A finished catalog replaces the stored one only with ≥ 1000 cards, ≥ 300 Standard cards and
   ≥ 90 % of the previous count; each Battlegrounds kind only when non-empty and ≥ 80 % of its
   previous count. Before the commit every chunk is trimmed to the rows the job state lists (a step
   that died before saving its state may have written more). The commit switches the manifest in one
   write; the previous chunks and indexes are recorded in `hs_card_library_build` as `retired` and
   removed by the first pass at least five minutes later (`RETIRE_DELAY`), so a request that read
   the old manifest still finds its chunks, and the pages are purged again after the removal. A
   completed rebuild also sweeps generation options (`hs_card_library_[cb]<hex>_<n>`, `…ci/cd/bi<hex>`,
   statistics parts) that neither a manifest nor the retired list references.
3. Non-autoloaded options, each at most 768 KB (`HS_Card_Library_Store::MAX_BYTES`; the largest real
   one is about 200 KB):
   - `hs_card_library_cards`: manifest of the constructed catalog (counts, chunk list, index names);
     chunks `hs_card_library_c<build>_<n>` of at most 250 cards, one partition per format group and
     class, with texts in `…_t` and folded search texts in `…_s`; `hs_card_library_ci<build>`
     (dbf → chunk) and `hs_card_library_cd<build>` (card id → dbf).
   - `hs_card_library_bg`: the same for Battlegrounds, partitioned by kind (`hs_card_library_b…`,
     index `hs_card_library_bi<build>`); `hs_card_library_bg_stats`.
   - `hs_card_library_stats`: manifest of the statistics slices; each slice in four parts
     `hs_card_library_stats_<format>_<rank>_<gen>_<0…3>` split by dbf. A refresh writes a new `gen`
     beside the published one and points the manifest at it; when any part or the manifest is
     refused, the new parts are removed and the old generation stays. Replaced parts are retired
     like chunks.
   - `hs_card_library_build`: the import state.
4. Every write is confirmed (`update_option` result, then a read-back); an oversized or refused write
   is reported. The result of each pass (`stats`, `pages`, `failed`, `completed`, `skipped`,
   `errors`, `memory` = peak bytes) goes to the action `hs_card_library_sync_result`, and any errors
   also to the PHP error log as `hs-card-library import: …`.
5. A change purges `/library/` (the whole cached folder) from WP Rocket on the primary host and the
   mirror.

## Operations

- Disable without a deploy: `wp option update hs_card_library_disabled 1` — the routes stop matching
  (404), the menu entries disappear, the cache is purged and the jobs remove themselves on their next
  run. Re-enable with `wp option delete hs_card_library_disabled`.
- Import now (repeat until `completed` is true):
  `wp eval 'delete_transient( "hs_card_library_sync_lock" ); print_r( HS_Card_Library_Sync::run() );'`
  prints `stats`, `pages`, `failed`, `completed`, `skipped`, `errors` and `memory`.
- Force a catalog rebuild: `wp eval '$b = get_option( "hs_card_library_build" ); $b["catalog_done"] = 0; update_option( "hs_card_library_build", $b, false );'`.
- Inspect: `wp eval 'echo HS_Card_Library_Snapshot::card_count(), " cards, ", gmdate( "c", HS_Card_Library_Snapshot::cards_fetched() ), "\n";'`.
- Sizes: `wp db query "SELECT option_name, LENGTH(option_value) FROM wp_options WHERE option_name LIKE 'hs\_card\_library\_%' ORDER BY 2 DESC LIMIT 10"`.
- `MANACOST_KOLODA_API_ENABLED=false` stops the import; the pages keep serving the stored data.

## Checks

```bash
python3 -m unittest tests.test_card_library tests.test_koloda_api -v
bash ops/integration/card-library.sh   # disposable WordPress + Newspaper + Playwright + port audit
./ops/smoke-check.sh staging
```

The integration run imports the whole sample catalog through the real job and the WordPress HTTP API
(`tests/card-library/provider.php`), checks modes, redirects, the attachment trap, filters, search,
keyboard, card pages, 320–1440 px and the dark theme, measures the options and peak memory a list, a
card page and junk addresses read (`card-library measure:` line), stores screenshots and the report in
`.artifacts/card-library/`, and runs `audit_port_page.py` on six saved pages with the test origin
mapped to `https://hs-manacost.ru`.

## Rollback

Revert the commit through the staging/production pipeline. The options and cron events listed
above are harmless leftovers; remove them with
`wp db query "DELETE FROM wp_options WHERE option_name LIKE 'hs\_card\_library\_%'"` and
`wp cron event delete hs_card_library_sync hs_card_library_sync_continue`.
