# Arena class tier list page

`wordpress/mu-plugins/hs-arena-class-tiers.php` serves `/arena/class-tier-list/`: the eleven
Arena classes grouped into tiers, with three figures per class — «Процент побед», «7+ побед»
(share of runs that ended with seven or more wins) and «Частота выбора» (how often the class
is taken when it is offered) — plus the runs behind them and how they change day by day.

The figures are HSReplay `classes_stats` (Underground Arena, rolling last 24 hours) read
through the first-party Data API, source `hsreplay_arena`. The Data API refreshes that source
twice a day; the site checks it every hour. **HSReplay keeps no history and ignores time-range
filters on this endpoint**, so the daily trend is collected by the site itself: one reading
per site-local day, kept for 120 days. The first days of the live history are the first days
the page ran (or the days seeded by the step below).

- Heading band like the category pages: the Arena rubric art, crumbs «Главная › Арена ›
  Тир-лист классов», title, one line, collection time, runs of the day and the latest patch
  (linked to our patch article when the Data API knows it).
- Tier list: tiers by win rate — S from 52%, A 50–52%, B 48–50%, C 45–48%, D below 45%
  (`HS_Arena_Class_Tiers_Data::TIERS`). Tier emblems and colours are those of the
  Battlegrounds tier lists (`/battleground/timewarp/`). Each class card: class art of the
  category pages, crest and name, win rate with its change since the previous day, 7+ share,
  pick rate, runs (the word «мало» after a number under 150), and a win rate line of the stored
  days (own scale per card, at least six points high). The classes of a tier fill its width: up to
  four in a row on a desktop, five, six and nine by three, and the last row shares what is left. A
  class alone in its row (an odd tier on a phone) puts its art beside the figures. Names, win
  rates and figures of a row are level: the browser test checks tiers of 1–11 classes.
- Charts: win rate as bars left/right of 50% (validated blue/orange pair), 7+ share and pick
  rate as bars from zero, and «Сила и популярность» (pick rate across, win rate up, quadrant
  lines at 50% and the mean pick rate). Bars are HTML; fills are painted as images so the
  dark theme's repaint of light backgrounds leaves them alone.
- «Кто растёт, а кто падает», at the bottom after the table (owner decision, 2026-12-06): change
  of win rate and of popularity (pick rate) from the first to the last stored day as bars around
  zero, then the daily lines. The section and its contents link are absent until two days are
  stored — no placeholder text.
- Trend: three metrics × every class on one chart, one class in colour, the rest grey. The
  metric and class buttons, the crosshair readout of a day (pointer, ←/→, Home/End, Escape)
  and table sorting come from `tiers.js`. Patches released inside the shown days get a
  vertical mark. The last 14 days are also a table under «Процент побед по дням таблицей».
- «Все цифры»: every figure in a sortable table, then «Ещё про Арену»: links to the legendary
  groups, Arena decks and Arena guides. There is deliberately no method/definitions section
  (owner decision, 2026-12-06): tier ranges sit on the tier labels, the chart captions say what
  each figure is, and «мало» after the runs explains itself in its tooltip.

Without JavaScript the page is complete (tiers, charts, the win rate trend of the best class
and both tables). Every image is served by the site; the page makes no third-party request.
It is indexable once it has classes (self canonical on `.ru`; the mirror keeps its global
`noindex`); an empty page is `noindex, follow` with a short note.

## Data flow

1. WP-Cron `hs_arena_class_tiers_sync` (`hourly`) reads
   `/v1/arena/classes?source_id=hsreplay_arena&limit=20` through `Manacost_Koloda_API::get()`
   (route already allow-listed; 5 s timeout, 2 MB cap). The answer stays cached 5 minutes.
2. `HS_Arena_Class_Tiers_Data::normalize()` accepts only `meta.source_id = hsreplay_arena`
   with a `meta.fetched_at`. A row is matched to a class by `deck_class` (or its English name),
   and kept only with finite 0–100 percentages and at least one run. Fewer than 9 classes is
   `incomplete` and is not stored: a partial list would move classes between tiers.
3. A new reading (classes or `fetched_at` changed) replaces `classes`/`fetched_at` and is put
   into `history` under its site-local day (`wp_date('Y-m-d')`), replacing an earlier reading
   of the same day; days beyond 120 are dropped. With a new reading (or while none is stored) the job
   also reads the site's own published «Обновление 37.2 …» articles: the Data API patch catalog lags
   behind the site (on 2026-12-06 it stopped at 37.0.2 while the site had 37.0.3 and 37.2). Each
   version keeps its first article (the release), the five newest are stored.
4. Everything lives in `hs_arena_class_tiers` (not autoloaded) with `checked` and `error`.
   Stored parts are checked again on read. A change purges the WP Rocket copies of the page on
   the primary host and the mirror. Every run fires `hs_arena_class_tiers_sync_result`.

Page views only read the stored option; they never call the Data API.

## Operations

- Manual run: `wp eval 'print_r( HS_Arena_Class_Tiers_Sync::run() );'`.
- State: `wp option get hs_arena_class_tiers --format=json | jq '{fetched_at, checked, error, classes: (.classes | length), days: (.history | keys)}'`.
- Switch off the page and the job without a deploy: `wp option update hs_arena_class_tiers_disabled 1`;
  delete the option to restore.
- **Do not delete `hs_arena_class_tiers` casually:** the classes come back with the next run,
  the collected daily history does not.
- Seeding earlier days (optional, once, after the page is live): the Data API keeps its last
  five `hsreplay_arena` readings in `/srv/hs-data-api/data/backups/datasets/`. Each file can be
  put into the history with the public helpers, newest last:

  ```bash
  wp eval '
  $o = get_option( "hs_arena_class_tiers" );
  foreach ( glob( "/path/to/hsreplay_arena.*.json" ) as $f ) {
      $d = json_decode( file_get_contents( $f ), true );
      $r = HS_Arena_Class_Tiers_Data::normalize( array( "data" => $d["data"]["structured"]["classes"], "meta" => array( "source_id" => "hsreplay_arena", "fetched_at" => $d["fetched_at"] ) ) );
      if ( $r ) { $o["history"] = HS_Arena_Class_Tiers_Sync::record( $o["history"] ?? array(), $r["classes"], $r["fetched_at"] ); }
  }
  update_option( "hs_arena_class_tiers", $o, false );
  HS_Arena_Class_Tiers_Page::purge();'
  ```

  Back the option up first (`wp option get hs_arena_class_tiers --format=json`); the same
  day is never stored twice, so the seed is idempotent.

## Verification

```bash
python3 -m unittest tests.test_arena_class_tiers tests.test_koloda_api -v
bash ops/integration/arena-class-tiers.sh
```

The unit fixture runs on the real Data API answers of 5 December 2026 (`classes.json`
and five earlier readings in `earlier.json`) and stubbed «Обновление …» articles: reading and rejection rules,
patch versions and links, tiers, one point per day in the site time zone and the 120-day
limit, the hourly job (purge only on change, patches only with a new reading, failures and
partial lists keep the data, lock, schedule), damaged stored data, the markup (tiers, cards,
lazy images without `data-no-lazy`, bars, plot, trend, tables, empty and one-day states),
formatting, routing, SEO and the switch. The integration suite runs the job through the real
client in WordPress with Newspaper and checks the page in Chromium: route and redirects,
tiers, charts, trend switches and the day readout from the keyboard, table sorting, the dark
theme, 320–1440 px without horizontal scroll and no third-party requests.
