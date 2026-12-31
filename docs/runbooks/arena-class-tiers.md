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
- One list, `HS_Arena_Class_Tiers_List` (owner's choice of 31 December 2026, layout A; the look is fixed
  in the [design contract](../../config/arena-class-tiers-design-contract.json)). Tiers by win rate: S from
  52%, A 50–52%, B 48–50%, C 45–48%, D below 45% (`HS_Arena_Class_Tiers_Data::TIERS`). Tier emblems and
  colours are those of the Battlegrounds tier lists (`/battleground/timewarp/`).
- A row is one class: art of the category pages with the name, win rate with a bar from the 50% mark,
  7+ share, pick rate, runs (the word «мало» after a number under 150), the win rate line of the period
  (own scale per row, at least six points high) and its change. A narrow tablet moves the runs into the
  open row; a phone row shows one figure.
- The period is the last stored day and the 30 days before it. The column is called «За месяц» when the
  first and the last stored day of the period are at least 27 days apart, and «С 9 декабря» before that; it
  is absent while there is one day. The change counts from the first day of the period that has the class.
- An open row (native `<details>`, several may be open) shows the win rate of the class by day over the
  grey lines of the others, the patches released inside the shown days, and the pages of the class: cards,
  12-win decks, legendary groups. On a tablet and a phone it also has all six figures. The lines are
  printed once in `<defs>` and drawn in each chart by `<use>`: eleven charts would otherwise repeat them.
- `tiers.js` only orders the list by win rate, 7+ share, pick rate or change: column titles on a desktop,
  the shared switch on a phone. By win rate the classes stand in tiers; any other order is one flat list
  with the tier emblem beside each class. An open row stays open.
- Under the list, «Ещё по Арене»: links to the overview, legendary groups, card tier list, decks and
  guides. There is deliberately no method/definitions section (owner decision, 2026-12-06).
- The earlier page also had class cards, bar charts, a strength/popularity plot, a trend chart with
  pickers and two tables. They repeated the same four figures and were removed with this layout.

Without JavaScript the page is complete and rows open; the column titles are inert and the phone
switch is hidden. Every image is served by the site; the page makes no third-party request.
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
partial lists keep the data, lock, schedule), damaged stored data, the markup (tiers, rows,
figures, lines, charts, class pages, empty and one-day states),
formatting, routing, SEO and the switch. The integration suite runs the job through the real
client in WordPress with Newspaper and checks the page in Chromium: route and redirects,
tiers and aligned columns, opening a class by click and keyboard, every order and the way back to
tiers, a phone with the switch, a page without scripts, the dark theme, 320–1440 px without
horizontal scroll or cut text and no third-party requests.
