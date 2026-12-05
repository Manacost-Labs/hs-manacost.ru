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
- A group: the Russian card render on its faded art, «Карты в группе» as deck-list tiles
  (cost in a rarity gem, name, copies), and the two figures. A win rate from 50% is green,
  below 45% red (`HS_Arena_Legendaries_Render` constants, shared with the script through
  `data-marks`). Both sides round half up to one decimal (50.15 → 50,2%).
- With a class chosen, only that class's legendaries and the neutral ones offered to it are
  shown, with that class's figures.
- Mouse hover or keyboard focus on a tile shows the rendered card; a click opens the card in
  the site lightbox (enabled for this page through `hs_manacost_lightbox_should_enqueue`).

Without JavaScript the page is the full list, most picked first, and every card is a plain
link to its full render. Card images load from `art.hearthstonejson.com` in the reader's
browser (preconnected), like the Battlegrounds pages; the first four groups load at once,
the rest lazily. That host letterboxes art crops and starts tiles with a white strip: the
CSS crops the background art (`scale(1.5)`) and fades tiles in with a mask.

The page is indexable once it lists groups (self canonical on `.ru`; the mirror keeps its
global `noindex`). An empty list is `noindex, follow` with a short note.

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
routing, redirects and SEO. The integration suite runs the real job through the real Data
API client inside WordPress with Newspaper, then checks in a browser: title, canonical,
robots, preconnect, class filter with class figures, search, sorting, shared links, card
preview and lightbox, keyboard focus, the dark theme, 320–1440 px without horizontal
scroll, redirects, and that the browser never calls the Data API.
