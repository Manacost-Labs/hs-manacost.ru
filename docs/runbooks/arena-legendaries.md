# Arena legendary groups page

`wordpress/mu-plugins/hs-arena-legendaries.php` serves `/arena/legendary-groups/`: every
legendary group of the current Arena with the cards that come with it and two figures —
«Побед» (win rate) and «Частота выбора» (pick rate when offered). The statistics come from
the first-party Data API: the site checks the dataset every hour, and the Data API itself
refreshes it twice a day (07:00 and 18:00 Europe/Warsaw). The band shows when the figures
were collected, so the page promises no cadence. The dataset also carries the offer rate
and a score; they are stored but deliberately not shown (owner decision,
2026-12-05) — `HS_Arena_Legendaries_Render::FIGURES` decides what the page prints.

- Heading band like the category pages and «Игры на Полях сражений»: the Arena rubric art
  (`hs-manacost-category-archive/art/gurubashi-*.webp`), crumbs «Главная › Арена ›
  Легендарные группы», title, one line, the group count and the collection time.
- Filters: «Все» and eleven class icons (the pressed class again returns to every class),
  a search over the legendary and its included cards («ё» = «е», any case), sorting by pick
  rate or win rate in either direction and the group count. The choice lives in the
  address hash (`#class=mage&sort=winrate&order=asc&q=…`), so a link opens the same view.
- A group: the Russian card render on its faded art, its cards as deck-list tiles (a list named «Карты в группе»)
  (cost in a rarity gem, name, copies), and the two figures. A win rate from 50% is green,
  below 45% red (`HS_Arena_Legendaries_Render` constants, shared with the script through
  `data-marks`). Both sides round half up to one decimal (50.15 → 50,2%).
- With a class chosen, only that class's legendaries and the neutral ones offered to it are
  shown, with that class's figures.
- Mouse hover or keyboard focus on a tile shows the rendered card; a click opens the card in
  the site lightbox (enabled for this page through `hs_manacost_lightbox_should_enqueue`).
- Search conveniences: «/» jumps to the search, Escape or the clear button empties it, and
  «Ничего не нашлось» offers «Сбросить фильтры». After the list, «Ещё по Арене» links the
  Arena decks and the Arena guides.
- Motion (transform and opacity only, 0.2–0.3 s): on a filter, sort or search change the groups
  on screen glide to their new places and newcomers rise and fade in (FLIP with the Web
  Animations API, only for the groups on screen); images fade in as they arrive; the card under
  the mouse lifts 3px; the preview scales in; «Что значат цифры» unfolds where the browser can
  animate `::details-content`. With `prefers-reduced-motion: reduce` nothing moves or fades.

Without JavaScript the page is the full list, most picked first, and every card is a plain
link to its full render; a `<noscript>` style in the head hides the filter controls. With
JavaScript the controls are in place from the first paint, so the list never shifts (CLS 0).

## Performance

- Card images load from `art.hearthstonejson.com` in the reader's browser (preconnected), like
  the Battlegrounds pages. The first row (two groups) and the class icons load at once
  (`loading="eager" data-no-lazy="1"`); everything else is native `loading="lazy"`. The page
  asks WP Rocket for native lazy loading (`rocket_use_native_lazyload_images`), so images keep
  real addresses: no `data-lazy-src` placeholders or `<noscript>` copies (about 185 KB less HTML
  on 133 groups), and no image waits for WP Rocket's lazy-load script (which the site may still
  print for its background images).
- WP Rocket's measured above-the-fold pass is off on the page: it had picked a faded group
  backdrop as the main image and preloaded it first. `rocket_above_the_fold_optimization` keeps
  its lazy-load exclusions and beacon away, but WP Rocket decides whether to apply stored
  preloads when it boots, before the request is known, so `drop_rocket_preloads()` removes its
  `data-rocket-preload` image preloads from the page buffer right after it adds them
  (`rocket_buffer` 18). The page preloads its real main image itself: the heading art, with the
  same `imagesrcset`/`imagesizes` as the image. After a deploy, check that the page head has no
  `data-rocket-preload as="image"` link. The backdrops are 256px WebP with `fetchpriority="low"`.
- Every group from the fifth on has `content-visibility: auto` with its measured height as the
  placeholder (`contain-intrinsic-size: auto` 420px from 768px, 370px below, 290px below 480px):
  groups off screen are not styled or laid out. The first two rows are on screen at load and
  render with the page.
- Image boxes keep their shapes whatever arrives (card renders `aspect-ratio: 256 / 388`, tiles
  `256 / 59`), so a late or odd-sized image never moves the list. The browser check serves its
  stub art late on purpose, so this stays tested on any machine. Measured on 133 groups, mobile profile, 4× CPU slowdown:
  filter clicks 34–122 ms instead of 73–210 ms, a full scroll 5.6 s instead of 7.6–8.0 s.
  Because a group paints only inside its own box, the 20px between cards is the groups' 10px
  padding (the grid has a −10px margin), and card shadows stay within it.
- `data-stats` carries whole hundredths (`6075` = 60.75%): with the server's
  `serialize_precision` floats printed as `94.700000000000003`. The script rounds half up like
  the server (5015 → 50,2%).
- The script moves group elements only when their order changes and rewrites a figure only when
  its text changes.
- The 256px card renders are PNG only on the art host (~170 KB each); lazy loading keeps them
  to what the reader scrolls to.

The art host letterboxes art crops and starts tiles with a white strip: the CSS crops the
background art (`scale(1.5)`) and fades tiles in with a mask.

## SEO

The page is indexable once it lists groups (self canonical on `.ru`; the mirror keeps its
global `noindex`). An empty list is `noindex, follow` with a short note.

- Description of 144 characters (IndexPilot clips at 156).
- Open Graph and Twitter picture: `share.jpg`, the heading art cropped to 1.91:1 (838×439 JPEG,
  readable by every network) with `og:image:alt` and a large X/Twitter card, instead of the site
  logo.
- Schema (IndexPilot graph): the `CollectionPage` node gets the page URL, `dateModified` (the
  collection time shown in the band), `breadcrumb` (BreadcrumbList of the visible crumbs) and
  `mainEntity` (ItemList of the groups as listed, most picked first) and `primaryImageOfPage`
  (the heading art as the page's own `…/arena/legendary-groups/#primaryimage` node). IndexPilot
  keys the page node as `…/#webpage` of the home page; the plugin cannot rename it.
- IndexNow: after the statistics change, `HS_Arena_Legendaries_Seo::notify()` queues the page in
  IndexPilot's IndexNow queue (`indexpilot_indexnow_send`), at most once a day (23 hours
  between offers, so the hourly job's jitter never skips a day; `hs_arena_legendaries_indexnow`,
  not autoloaded), only on the open primary host (never
  staging, a closed site or the mirror) and only when IndexNow is on in IndexPilot.

## Data flow

1. WP-Cron `hs_arena_legendaries_sync` (`hourly`) reads
   `https://api.kolodahearthstone.com/datasets/hsreplay_arena_legendaries` through
   `Manacost_Koloda_API::get()` (5 s timeout, 2 MB cap, verified TLS, no redirects). Only this
   dataset path is allow-listed in the client. The raw response stays cached 5 minutes.
2. `HS_Arena_Legendaries_Data::normalize()` accepts only `data.structured.type =
   arena_legendary_groups`. Per group it keeps the legendary's id, name and class, the
   included cards (id, name, cost, rarity, copies; cheapest first; at most six) and the
   figures of «all» and of each class bucket the group has. Ids must match
   `[A-Za-z0-9_]{1,64}`, percentages 0–100, the score 0–1000; anything else is dropped or
   left empty. Groups without any figure are skipped; duplicates keep the first.
3. The list, most picked first, is stored in `hs_arena_legendaries` (not autoloaded) with the
   dataset's `fetched_at` and the last `checked`/`error`. Stored records are checked again on
   read; damaged entries are skipped instead of breaking the page.
4. When the groups or the collection time change, WP Rocket copies of the page are purged on
   the primary host and the mirror (`MANACOST_PRIMARY_HOST`, `MANACOST_MIRROR_HOST`; staging
   purges only itself). A failed (`koloda_*`), malformed (`malformed`) or empty (`empty`)
   reading keeps the stored list and records the code. Every run fires
   `hs_arena_legendaries_sync_result`.

Page views only read the stored option; they never call the Data API.

## Operations

- Manual run: `wp eval 'print_r( HS_Arena_Legendaries_Sync::run() );'`.
- State: `wp option get hs_arena_legendaries --format=json | jq '{fetched_at, checked, error, groups: (.groups | length)}'`.
- Switch off the page and the job without a deploy: `wp option update hs_arena_legendaries_disabled 1`
  (cached copies are purged, the route falls back to WordPress and the cron event is cleared);
  delete the option to restore.
- Reset: `wp option delete hs_arena_legendaries` (the next run refills it).
- IndexNow state: `wp option get hs_arena_legendaries_indexnow` (last queueing time); delete it
  to let the next change queue the page again.
- Source freshness: `https://api.kolodahearthstone.com/datasets/hsreplay_arena_legendaries`
  → `fetched_at` and `data.structured.upstream_freshness`.

## Verification

```bash
python3 -m unittest tests.test_arena_legendaries tests.test_koloda_api -v
bash ops/integration/arena-legendaries.sh
```

The unit fixture runs on a trimmed copy of the real dataset (a class legendary, a neutral one
with all eleven class buckets, a dual-class one, copies, a token without rarity, a 0% win
rate, and broken rows): reading and rejection rules, the hourly job (purge only on change,
failures keep the list, lock, schedule, switch), markup escaping, figure format and marks,
routing, redirects and SEO (social picture, schema graph, IndexNow rules) and runs WP
Rocket's real lazy-load pass over the page. The integration suite runs the real job through
the real Data API client inside WordPress with Newspaper, then checks in a browser: title,
canonical, robots, preconnect, heading art preload, social picture, no layout shift while
loading, `content-visibility`, class filter with class figures and the glide animation,
search with clear/Escape/«/» and reset, sorting, shared links, hover lift, card preview and
lightbox, keyboard focus, the dark theme, reduced motion, the page without JavaScript,
320–1440 px without horizontal scroll, redirects, and that the browser never calls the Data API.
