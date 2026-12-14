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
rate-limited image proxy. Lists read one option of card rows; texts sit in 16 chunks read only on a
card page, and the search index is read only when a query is present. CSS and JS load only on library
pages (`library.css`, deferred `library.js`, excluded from RUCSS/delay JS by path).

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
  `ImageObject`, an `ItemList` of the first ten cards (lists) or a `Thing` (card pages, image from the
  public art host), web page url/name/description/`dateModified`.
- `/sitemap-library.xml` lists every indexable address (no query strings) and is added to
  `robots.txt` at priority 10010 on the public primary host only; the `.com` mirror and staging do
  not advertise it.

## Data flow

1. WP-Cron `hs_card_library_sync` (hourly; transient lock `hs_card_library_sync_lock`, 40-second
   budget):
   - every 3 hours the statistics: `/datasets/hsreplay_cards_{,wild_}{legend,diamond}_7d` (1–5 MB
     each; the shared client allows 6 MB for exactly these keys), `/v1/bg/minions`,
     `/api/bg/trinkets`. A failed, mislabelled, implausible or older answer keeps the stored slice;
   - once a day the catalog, paged at 100 rows: constructed collectible cards (`format=wild`, about
     66 pages), Battlegrounds minions and spells (pool and archive) and the five libraries. The job
     state lives in `hs_card_library_build`; while it is unfinished the single event
     `hs_card_library_sync_continue` runs the next step 2 minutes later. A failed page stops the
     step and is retried on the next one; a job older than two days starts over.
2. A finished catalog replaces the stored one only with ≥ 1000 cards, ≥ 300 Standard cards and
   ≥ 90 % of the previous count; each Battlegrounds kind only when non-empty and ≥ 80 % of its
   previous count.
3. Non-autoloaded options: `hs_card_library_cards` (list rows), `hs_card_library_text_0…15` (texts),
   `hs_card_library_search` (folded texts), `hs_card_library_stats`, `hs_card_library_bg`,
   `hs_card_library_build`.
4. A change purges `/library/` (the whole cached folder) from WP Rocket on the primary host and the
   mirror.

## Operations

- Disable without a deploy: `wp option update hs_card_library_disabled 1` — the routes stop matching
  (404), the menu entries disappear, the cache is purged and the jobs remove themselves on their next
  run. Re-enable with `wp option delete hs_card_library_disabled`.
- Import now (repeat until `completed` is true):
  `wp eval 'delete_transient( "hs_card_library_sync_lock" ); print_r( HS_Card_Library_Sync::run() );'`
  prints `stats`, `pages`, `failed`, `completed`, `skipped`.
- Force a catalog rebuild: `wp eval '$b = get_option( "hs_card_library_build" ); $b["catalog_done"] = 0; update_option( "hs_card_library_build", $b, false );'`.
- Inspect: `wp eval 'echo count( HS_Card_Library_Data::cards() ), " cards, ", gmdate( "c", HS_Card_Library_Data::cards_fetched() ), "\n";'`.
- `MANACOST_KOLODA_API_ENABLED=false` stops the import; the pages keep serving the stored data.

## Checks

```bash
python3 -m unittest tests.test_card_library tests.test_koloda_api -v
bash ops/integration/card-library.sh   # disposable WordPress + Newspaper + Playwright + port audit
./ops/smoke-check.sh staging
```

The integration run imports the whole sample catalog through the real job and the WordPress HTTP API
(`tests/card-library/provider.php`), checks modes, redirects, the attachment trap, filters, search,
keyboard, card pages, 320–1440 px and the dark theme, stores screenshots and the report in
`.artifacts/card-library/`, and runs `audit_port_page.py` on six saved pages with the test origin
mapped to `https://hs-manacost.ru`.

## Rollback

Revert the commit through the staging/production pipeline. The options and cron events listed
above are harmless leftovers; remove them with `wp option delete …` and
`wp cron event delete hs_card_library_sync hs_card_library_sync_continue`.
