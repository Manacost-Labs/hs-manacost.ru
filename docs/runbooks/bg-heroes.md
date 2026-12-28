# Battlegrounds heroes tier list (`/battleground/heroes/`)

Virtual page of the MU-plugin `hs-bg-heroes`, built like `/battleground/timewarp/`: a tier list of
Battlegrounds heroes from HSReplay statistics, read through the Koloda Data API
(`/v1/battlegrounds/heroes/stats`). The page itself does not name the provider: it speaks of the
chosen sample (player rating and period).

- the category header with hero portraits, breadcrumbs (Главная / Поля сражений / Герои),
  «Тир-лист героев», the selected sample, hero count and update time. A slice older than two days or marked stale
  says «устаревшие данные от …» in place of «обновлено …»; a separate note appears only when there is no date;
- slice links: player rating (`?mmr=all|top50|top20|top5`, default `top50`) and period
  (`?period=week|patch`, default `week`). Only the default slice is indexable; the other slices
  are `noindex, follow` with the canonical on `/battleground/heroes/`;
- a filter bar on the page background: in-game minion type icons of the hero's best build (several
  may be pressed), an armor list (до 10 / 11–14 / 15 и больше), search over Russian and English
  names, hero power names and texts, key minions and builds, and the tier list / table switch.
  The state lives in the address hash (`#tribe=ABERRATION,NAGA&armor=high&q=…`);
- the tier list S to D (F when HSReplay gives it) with the tier letter images of the timewarp page.
  On phones (up to 600 px) the letter is a strip above its tiles, three to a row from 360 px and two on 320 px.
  Each tile is the hero portrait (HearthstoneJSON WebP), cropped with `scale(1.25)`: 44 of 118
  portraits carry white side margins of up to 24 px of 256, and every frame crops past them. The
  armor is the in-game shield on the portrait corner; under the name sit the average place and
  the pick rate;
- links to the other Battlegrounds pages under the list.

`heroes.js` builds, from the tiles' data attributes:

- hover/focus details: best build, hero power, tier, rank, average place, top-1, top-4, pick rate,
  armor and the final place distribution. They open above the hero, else below, else beside it,
  inside the page column. The whole place of the site header stays free even while it is hidden: it
  slides in as soon as the page is scrolled up. With no room left on any side the details cover the
  hero. In windows up to 540 px high they go without the places chart and the hint. Only keyboard
  focus keeps them open. After a click or a tap they follow the pointer, so closing the hero window
  that way leaves nothing over the list; Escape brings them back with the focus. The script
  remembers whether a pointer or a key was used last: Safari's `:focus-visible` does not tell;
- **the hero window** (a native `<dialog>`, opened by a click or a tap on a tile or a table row) with
  the large portrait (cropped inside a rounded frame), the numbers and the distribution, the
  Russian hero power card (`/v1/bgs/latest/ruRU/256x/<power>.png`, loaded only when the window
  opens) with its text, the best build and three key minions. Arrows (and ←/→) walk through the
  heroes the filters show; Esc, the cross or a click outside closes it and focus returns to the
  hero. The site lightbox is not used: portraits with white margins would show them there;
- the sortable table, arrow-key moves between heroes (←/→, ↑/↓ by row, Home/End) and short FLIP
  moves (180 ms) when filters change. Every hero is visible as soon as the page paints;
  `prefers-reduced-motion` turns every animation off. The filter bar keeps its place (invisible)
  until the script takes over, so nothing below it moves.

Speed: the banner is the LCP image (`loading="eager"`, `fetchpriority="high"`, 820/1240/1640 px
for the category header at 78vw on desktop and 100vw on mobile).
The page turns on WP Rocket's native image lazy-load (`rocket_use_native_lazyload_images`): the
banner, the first 16 portraits, the tier letters and the filter icons carry `data-no-lazy="1"`;
the other portraits keep native `loading="lazy"`. Do not put `data-no-lazy` on lazy art: WP Rocket
strips `loading="lazy"` from images it excludes.

SEO: own title and description (the description counts the heroes), canonical on the default
slice, the banner as `og:image`, a `BreadcrumbList` matching the visible crumbs, `dateModified`
from the data time and an `ItemList` of the ten best heroes in the IndexPilot graph, and an own
sitemap `/sitemap-heroes.xml` listed in `robots.txt` on the public primary host only (the mirror
redirects `/sitemap*.xml` to `.ru` and removes `Sitemap:` lines; staging is not public). The line is
added at `robots_txt` priority 10010, after AIOSEO (10000) rebuilds the file and drops every
`Sitemap:` line but its own; `robots_txt()` itself is therefore the first guard against the mirror
(the mirror's output buffer strips `Sitemap:` lines too).

- Slice links and «Показать основную выборку» change the page in place (`docs/runbooks/soft-nav.md`);
  without the script they are plain links. The page script starts again on `hs:swap`.

## Bundled assets

- `tier-{s,a,b,c,d,f}.webp`, `tribe-*.webp` — copies of the timewarp page assets (tier letters
  supplied for the site, in-game minion type icons downloaded once from HSReplay's static images,
  game UI art © Blizzard); never hotlinked.
- `armor.webp` — the in-game armor shield (100 px, 3 KB) as HSReplay embeds it in its hero tier
  list (game UI art © Blizzard); the value is printed over it.
- `banner-{820,1240,1640}.webp` — a strip of seven hero portraits from HearthstoneJSON 512 px art
  (game art © Blizzard), cut from the centre of each portrait so no white margin reaches it.

## Data flow

1. WP-Cron `hs_bg_heroes_sync` (hourly) requests each of the eight slices once through
   `Manacost_Koloda_API::get( '/v1/battlegrounds/heroes/stats', { mmr, period } )`
   (one page per slice, 40-second budget, transient lock `hs_bg_heroes_sync_lock`). The
   provider's default page of 300 rows holds the whole pool of about 120 heroes.
2. `HS_BG_Heroes_Data::parse()` validates each response: safe card ids, Russian names as plain
   text, hero power (plain one-line text via `HS_BG_Heroes_Hero::text()`), up to three key minions,
   known minion types, places in 1–8, rates in 0–100, armor in 0–60, at least 60 rated heroes. The
   meta must carry `fetched_at`, echo the requested `mmr` and `period`, and its `count` must not
   exceed the rows received. Heroes without an average place (too few games in a narrow slice) are
   left out. A failed, stale, partial or mislabelled slice keeps serving the previous one, and so
   does an answer older than the stored slice. A best build without known types takes the main
   type of the hero's key minions.
3. The non-autoloaded option `hs_bg_heroes_snapshot` stores one hero dictionary, one key-minion
   dictionary and the statistics of every slice. Heroes and minions no slice uses are pruned.
4. A slice whose upstream time, level and rows did not change is left alone. Until the default
   slice has statistics the page is `noindex` and out of `robots.txt`. After an import that changed
   anything the page is purged from WP Rocket on the primary host and the mirror. Page views never
   call the provider.
5. The hourly event verifies the stored snapshot before purging. On a transient failure or
   an unconfirmed write it can schedule one extra `hs_bg_heroes_sync` with argument `true`.
   Recovery is limited to missing, stale or over-24-hour-old slices. A 429 stops further
   requests in the pass. Wait at least seven minutes and respect a longer Retry-After.
   Skip the extra event if it would be within five minutes of the next hourly run.
   The same lock, switch and time budget apply. Recovery never schedules another retry.
6. The `hs_bg_heroes_sync_result` action receives counts for `updated`, `unchanged` and
   `failed`, a `skipped` reason, `write_failed` and the requested delay `retry_after` in
   seconds. This is a per-run signal without response bodies. Confirm an actual retry by
   checking the scheduled event with argument `true`. A successful hourly result can be
   compared with the upstream time in the eight stored slices and the two public hosts.

The Data API collects the slices from HSReplay (`/api/v1/battlegrounds/heroes/` with the premium
session) every 6 hours and adds the ruRU hero name, hero power and key minions and the best build's
minion types; see the API repository (`Manacost-Labs/api.kolodahearthstone.com`). A slice the API
has not collected yet answers 503, which the import counts as failed.

## Operations

- Disable the page and its import without a deploy: `wp option update hs_bg_heroes_disabled 1`
  (the route stops matching at once; the cron job removes itself on its next run, or run
  `wp cron event delete hs_bg_heroes_sync`). The switch is read only on the page and when the job
  is missing, so ordinary requests and wp-admin screens pay no query for it. Re-enable with
  `wp option delete hs_bg_heroes_disabled`.
- Import now: `wp eval 'print_r( HS_BG_Heroes_Sync::run() );'` — prints
  `updated`, `unchanged`, `failed` and `skipped` (`locked`, `disabled`).
- Inspect the stored slices: `wp eval 'foreach ( HS_BG_Heroes_Data::snapshot()["slices"] as $k => $s ) { echo $k, " ", count( $s["rows"] ), " ", $s["level"], " ", gmdate( "c", $s["fetched"] ), "\n"; }'`.
- The provider switch `MANACOST_KOLODA_API_ENABLED=false` stops the import; the page keeps
  serving the stored snapshot.

## Checks

```bash
python3 -m unittest tests.test_bg_heroes tests.test_koloda_api -v
bash ops/integration/bg-heroes.sh   # disposable WordPress + Newspaper + Playwright
PLAYWRIGHT_EXECUTABLE_PATH=/usr/bin/chromium ./ops/smoke-check.sh ci
```

The integration run measures every portrait on screen for white stripes, opens the hero window at
320–1440 px and on a phone, and stores screenshots and the report in `.artifacts/bg-heroes/`.

## Rollback

Revert the commit through the [CI and production workflow](../operations/ci-release.md). The option `hs_bg_heroes_snapshot`
and the cron event are harmless leftovers; remove them with
`wp option delete hs_bg_heroes_snapshot` and `wp cron event delete hs_bg_heroes_sync`.
