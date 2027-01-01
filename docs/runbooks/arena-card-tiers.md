# Arena card tier list

`wordpress/mu-plugins/hs-arena-card-tiers.php` serves the Arena card tier list:

| Path | Content |
| --- | --- |
| `/arena/card-tier-list/` | «Лучшие»: every S and A card of all classes (low-sample cards left out) and a class overview (tier spread and three best cards of each class) |
| `/arena/card-tier-list/<class>/` | every card a draft of that class can offer: its class cards (multi-class cards included, with every class crest) and the neutral ones |
| `/arena/card-tier-list/neutral/` | cards the view marks `NEUTRAL`, nothing else |

Class slugs: `death-knight`, `demon-hunter`, `druid`, `hunter`, `mage`, `paladin`, `priest`,
`rogue`, `shaman`, `warlock`, `warrior`, `neutral`. Anything else under the prefix is a 404;
`/arena/card-tier-list` without the slash and upper-case variants get a 301 that keeps the
query string.

## The page

- Heading band like the other Arena pages (own hero per class from `heads/arena-*.webp`, gold+navy rule), crumbs «Главная ›
  Арена › Тир-лист карт [› класс]», one H1 (with the class crest), a lead line, the card count,
  the statistics window («статистика за N дня») and the collection time.
- Class switcher: «Лучшие», eleven classes and «Нейтральные» as links (the current one has
  `aria-current="page"`); on phones the names collapse to crests (names stay for screen readers).
- Filters in a GET form, so they work without JavaScript and links can be shared: search by
  name (`q`, «ё» = «е»), tier with counts (`tier`), mana 0–7+ (`cost`), rarity, type, class or
  neutral cards on class pages (`cards`), sorting (`sort`: deck win rate, pick, played, drawn,
  offer, in decks, copies, games, cost, name; `order`). Column headers sort the table too
  (`aria-sort`), «/» focuses the search, «Сбросить» clears everything. With JavaScript, filters
  apply instantly (search debounced 120 ms) and the address is updated with `replaceState`.
- Table: tier letter (the tier art of the class tier list for S–D, drawn letters for E/F), the
  card as a deck-list tile (cost, name, art), then the eight figures. Deck win rate from 55% is
  green, below 49% red (`HS_Arena_Card_Tiers_Render::WINRATE_GOOD/WEAK`, also used for the
  «when played» and «when drawn» columns). Cards played fewer than 100 times
  (`HS_Arena_Card_Tiers_Data::FEW_GAMES`) are dimmed and named so for screen readers. The tier
  and card columns stay in place when the table scrolls sideways on narrow screens.
  The table uses `table-layout: fixed` (columns sized from the header row; a class page of ~350 rows does not make the
  browser measure every row): tier and card keep 44/270 px (34/170 px on phones), the figures share the rest in
  proportion to their content through container units (`card-tiers.css`, `@supports (width: 1cqw)`); the widths are
  those of the automatic layout at 1280, 768 and 375 px, within a pixel (the phone tier column is 34 px, matching the
  sticky offset of the card column). Browsers without container units keep the automatic layout.
- Hover or keyboard focus on a card shows its render; a click opens it in the site lightbox.
- After the table: «Как читать тир-лист» (tier floors taken from the current data, not
  hard-coded) and «Ещё по Арене» (the Arena hub, class tier list, legendary groups, Arena decks
  and guides).
- No snapshot yet: a short note with links instead of an empty table (`noindex, follow`).

The figures are the all-class figures of each card; the tier follows the deck win rate bands
of the dataset (S from 58%, then every 3 points down to F below 43%).

Linked from the site menu (Арена → «Тир-лист карт», hidden while the page is disabled), from
the Arena hub section links and from every class profile on `/arena/` (to that class's page).

## Performance

- The page never calls the Data API: it reads the stored option only.
- The card on hover and in the lightbox comes from `api.hs-manacost.ru`.
- Tiles are 256×59 WebP from `art.hearthstonejson.com` (preconnected); the first eight rows load
  at once, the rest with native `loading="lazy"` (`rocket_use_native_lazyload_images`, so WP
  Rocket keeps real addresses). WP Rocket's above-the-fold pass is off and its stored image
  preloads are removed (`rocket_buffer` 18); the page preloads its own band art.
- Rows are compact (~640 B each): no per-cell classes or data attributes; the script reads the
  figures back from the cell text. A class page has about 330–360 rows on production.
- CSS and JS load only on these pages; the script is deferred and excluded from WP Rocket's
  delay, the CSS from RUCSS.
- The class switcher and «Тир-лист карт» in the crumbs change the page in place
  (`docs/runbooks/soft-nav.md`): the new class page is fetched (ahead on hover or focus), only its
  marked part goes in, a screen of rows first and the rest a frame at a time; `card-tiers.js`
  starts again on `hs:swap`.

## SEO

- Each page with cards is indexable with its own title and description (main page, neutral, and
  «Тир-лист карт {класса} на Арене») and a self canonical without the query string.
- Any filter or sort in the query string, and the empty state, are `noindex, follow` with the
  canonical of the plain page; header sort links carry `rel="nofollow"`.
- Schema (IndexPilot graph, AIOSEO on staging): CollectionPage with `dateModified`,
  BreadcrumbList of the crumbs and an ItemList of the first 20 cards. Open Graph/Twitter use
  `share.jpg` (838×439).
- IndexPilot prints every head tag on production. AIOSEO (staging) treats a virtual page as
  unknown and prints only the canonical, so `HS_Arena_Card_Tiers_Seo::complete_head()` adds the
  description, social text and the `noindex, follow` rule of a filtered state when no plugin
  printed them.
- `/sitemap-arena-card-tiers.xml` lists the 13 pages that have cards; `robots.txt` names it on
  the open primary host only.

## Data flow

1. WP-Cron `hs_arena_card_tiers_sync` (`hourly`) reads
   `https://api.kolodahearthstone.com/demo/view/hsreplay_arena_cards_advanced` through
   `Manacost_Koloda_API::get()` (5 s timeout, 2 MB cap; only this view path is allow-listed).
   The raw response stays cached 5 minutes.
2. `HS_Arena_Card_Tiers_Data::normalize()` accepts only `view.type = arena_card_tiers`. Per card
   it keeps id, name, cost, type, rarity, tier, its class and class list, and the figures bounded
   to their ranges; broken rows are dropped. The statistics window comes from
   `upstream_freshness.selected_params`.
   - Only an explicit `NEUTRAL` is neutral. The view gives one class per card and `null` for
     dual-class cards (the END_* Time Travel ones), so classes of every multi-class card come from
     `multi-class.json` (card id → class slugs, built from HearthstoneJSON `classes`); such a card
     is listed on each of its class pages, counts as a class card in the «Карты» filter and is
     never on the neutral page.
   - A card without a known class (no class in the view, not in the map) stays only on the
     overview, without a class label. The sync result and the option carry their number as
     `unknown`; when it is above 0, rebuild the map:
     `python3 ops/arena-card-tiers/multi-class-map.py` (`--check` only compares) and release it.
3. The cards are stored, best first, in `hs_arena_card_tiers` (not autoloaded) with
   `fetched_at`, `unknown` and the last `checked`/`error`. Stored cards are checked again on read.
4. A reading is refused and the stored list kept when it fails (`koloda_*`), is malformed
   (`malformed`), empty (`empty`), has fewer than 200 cards (`too_few`) or is older than the
   stored one (`older`). On a change, WP Rocket copies of the 13 pages and `/arena/` are purged on
   the primary host and the mirror (staging purges only itself). Every run fires
   `hs_arena_card_tiers_sync_result`.

## Operations

- Manual run: `wp eval 'print_r( HS_Arena_Card_Tiers_Sync::run() );'`.
- State: `wp option get hs_arena_card_tiers --format=json | jq '{fetched_at, days, unknown, checked, error, cards: (.cards | length)}'`.
- Switch off the pages, the menu item, the hub links and the job without a deploy:
  `wp option update hs_arena_card_tiers_disabled 1`; delete the option to restore. The switch is
  read from the autoloaded options only (no query on any request); switching keeps it autoloaded,
  drops the booked job and purges the 13 pages and `/arena/`. Other cached pages keep the menu link
  until their cache expires (a full purge on a rare manual switch is not worth the load spike);
  run `wp rocket clean --confirm` when the link must go at once.
- Reset: `wp option delete hs_arena_card_tiers` (the next run refills it).
- Route check after a release: every path must resolve to no post,
  `wp eval 'echo url_to_postid( "https://hs-manacost.ru/arena/card-tier-list/mage/" );'` → `0`
  (the page also clears `is_404` at `pre_handle_404` priority 20, after Newspaper).

## Verification

```bash
python3 -m unittest tests.test_arena_card_tiers tests.test_koloda_api -v
WP_TEST_PORT=<free port> bash ops/integration/arena-card-tiers.sh
```

The unit fixture runs on a trimmed copy of the real view (264 cards: every class, neutral and
classless cards): reading and rejection rules, the hourly job, purge list, routing for every
slug, redirects, markup, filters and sorting on the server, the empty state and SEO. The
integration suite runs the real job through the Data API client inside WordPress with
Newspaper, then checks in a browser the overview, class switching, every filter, search, sorting,
shared filtered links (noindex), the keyboard, preview and lightbox, 320–1440 px without
horizontal scroll, the dark theme, the page without JavaScript, redirects and 404s; then it
switches AIOSEO on and runs `audit_port_page.py` on the main page, a class page and a filtered
state.
