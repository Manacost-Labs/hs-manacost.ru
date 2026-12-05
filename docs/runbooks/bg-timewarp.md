# Battlegrounds timewarp tier list

`wordpress/mu-plugins/hs-bg-timewarp.php` serves `/battleground/timewarp/` — «Хрономальные
карты: тир-лист». It shows the HSReplay statistics of every timewarped (chronomal) card,
read through the Koloda Data API (`/v1/battlegrounds/timewarped`):

- a heading with the card count, the number of picks in the sample, the update time and a
  fan of the three best cards;
- slice links: player rating (`?mmr=all|top50|top20|top5`, default `top50`) and period
  (`?period=week|patch`, default `week`). Only the default slice is indexable; the other
  slices are `noindex, follow` with the canonical on `/battleground/timewarp/`;
- two tier lists, minor (3rd tavern tier) and major (5th tavern tier) timewarps, S to F
  with HSReplay's own tiers. Each tile is the card's square art (HearthstoneJSON WebP,
  about 12 KB, ringed in the tier colour) with its chronum price, Russian name, average final
  place and pick rate; a click or tap opens the rendered Russian card in the site lightbox.
  Rendered cards (about 150 KB PNG each) load only in the hover details and the lightbox.

`timewarp.js` adds the filters (timewarp, card type, chronum cost, minion type, search) and
keeps them in the address hash (`#warp=major&type=spell`). Hover or keyboard focus shows a
card's details (tier, average place, top-1, pick rate, popularity, games, final place
distribution); «Таблица» builds a sortable table of the same cards from the tiles' data
attributes. Without the script the page still shows every card with its key numbers.

When the provider answers only free statistics (`stats_level: free`) the tiers are ranked
by pick rate in six equal steps and the page says so; a slice older than two days or marked
stale is flagged with its date.

## Data flow

1. WP-Cron `hs_bg_timewarp_sync` (hourly) requests each of the eight slices once through
   `Manacost_Koloda_API::get( '/v1/battlegrounds/timewarped', { mmr, period } )`
   (one page per slice, 40-second budget, transient lock `hs_bg_timewarp_sync_lock`).
2. `HS_BG_Timewarp_Data::parse()` validates each response: safe card ids, Russian names as
   plain text, known minion types, places in 1–8, rates in 0–100, at least 60 cards and both
   timewarps. A failed, stale or partial slice keeps serving the previous one.
3. The non-autoloaded option `hs_bg_timewarp_snapshot` stores one card dictionary and the
   statistics of every slice (about 150 KB). Cards no slice uses are pruned.
4. A slice whose upstream time, level and rows did not change is left alone. After an import
   that changed anything the page is purged from WP Rocket on the primary host and the
   mirror. Page views never call the provider.

The Data API itself collects the slices from HSReplay
(`/api/v1/battlegrounds/timewarped/` with the premium session, free fallback after 72 hours
without premium) every 6 hours (`refresh-bg-timewarped`, timer
`hs-data-api-docker-refresh-bg-timewarped`); a slice it has not collected yet answers 503,
which the import counts as failed. See the API repository
(`Manacost-Labs/api.kolodahearthstone.com`) for its checks.

## Operations

- Disable the page and its import without a deploy: `wp option update hs_bg_timewarp_disabled 1`
  (the route stops matching and the cron job is unscheduled). Re-enable with
  `wp option delete hs_bg_timewarp_disabled`.
- Import now: `wp eval 'print_r( HS_BG_Timewarp_Sync::run() );'` — prints
  `updated`, `unchanged`, `failed` and `skipped` (`locked`, `disabled`).
- Inspect the stored slices: `wp eval 'foreach ( HS_BG_Timewarp_Data::snapshot()["slices"] as $k => $s ) { echo $k, " ", count( $s["rows"] ), " ", $s["level"], " ", gmdate( "c", $s["fetched"] ), "\n"; }'`.
- The provider switch `MANACOST_KOLODA_API_ENABLED=false` stops the import; the page keeps
  serving the stored snapshot.

## Checks

```bash
python3 -m unittest tests.test_bg_timewarp tests.test_koloda_api -v
bash ops/integration/bg-timewarp.sh   # disposable WordPress + Newspaper + Playwright
./ops/smoke-check.sh staging
```

The integration run stores screenshots at 320–1440 px and the report in
`.artifacts/bg-timewarp/`.

## Rollback

Revert the commit through the staging/production pipeline. The option
`hs_bg_timewarp_snapshot` and the cron event are harmless leftovers; remove them with
`wp option delete hs_bg_timewarp_snapshot` and `wp cron event delete hs_bg_timewarp_sync`.
