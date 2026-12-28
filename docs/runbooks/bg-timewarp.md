# Battlegrounds timewarp tier list

`wordpress/mu-plugins/hs-bg-timewarp.php` serves `/battleground/timewarp/` — «Хрономальные
карты», a tier list of every timewarped (chronomal) card from HSReplay statistics read through
the Koloda Data API (`/v1/battlegrounds/timewarped`). The page itself does not name the
provider: it speaks of «статистика рейтинговых партий» and the chosen sample.

- the category header with Battlegrounds art, breadcrumbs (Главная / Поля сражений / Хрономальные карты),
  the title, selected sample, card count, picks and update time;
- slice links: player rating (`?mmr=all|top50|top20|top5`, default `top50`) and period
  (`?period=week|patch`, default `week`). Only the default slice is indexable; the other
  slices are `noindex, follow` with the canonical on `/battleground/timewarp/`;
- SEO metadata and discovery: untruncated meta description with live card count, `banner-1640.webp`
  (1640×630) as Open Graph/Twitter share image and `primaryImageOfPage`, IndexPilot schema graph
  with `BreadcrumbList`, `ImageObject`, `dateModified` and S-tier `ItemList`, a compact bottom
  navigation strip to neighbouring Battlegrounds sections, and `/sitemap-timewarp.xml` advertised
  in `robots.txt` on the canonical public host (redirected from `.com` to `.ru` and stripped from
  `.com`/`test.` `robots.txt`). The line is added at `robots_txt` priority 10010, after AIOSEO
  (10000) rebuilds the file and drops every `Sitemap:` line but its own;
- a filter bar on the page background with in-game icons: minor/major switch, chronum price
  gems 1–3 and minion type icons (several may be pressed; a minion of every type matches each
  type), card type and mechanic lists, search over Russian and English names and card text,
  tier list / table switch. The state lives in the address hash (`#warp=major&cost=1,2`);
- two tier lists, minor (3rd tavern tier) and major (5th tavern tier) timewarps, S to F with
  the provider's tiers. The tier column shows only the tier letter image (S–D supplied for
  the site, F drawn to match). Each tile is the card's square art (HearthstoneJSON WebP, about
  12 KB, cropped with `scale(1.5)` past the white side margins up to ~40 px of 256 that 182 of
  203 arts carry, ringed in the tier colour), the chronum gem, the Russian name, the average
  place and the pick rate. Names wrap inside their column (Russian hyphenation, up to three
  lines) and the statistics sit level at the bottom of each row. Cards with fewer than 1000
  games get a dashed ring. There is no separate «how to read» block.

`timewarp.js` builds, from the tiles' data attributes: hover/focus details, the sortable table, arrow-key moves between
cards (←/→, ↑/↓ by row, Home/End) and short FLIP moves (180 ms) when filters change. Cards are
visible as soon as the page paints: no scroll-in reveal and no endless animations;
`prefers-reduced-motion` turns every animation off. The filter bar keeps its place (invisible)
until the script takes over, so nothing below it moves. Without the script the page still
shows every card with its key numbers.

Hover/focus details hold the rendered card and only what is not printed on it: average place,
top-1, pick rate, games and the final place distribution (tier, popularity and the rest are in the
table). The name, type and text of the card stay in the markup for screen readers and are shown
until the picture loads or when it cannot. The details open above the card, else below it, else
beside it, inside the page column. The whole place of the sticky header stays free even while it is
hidden: it slides in as soon as the page is scrolled up. Only keyboard focus keeps the details open.
After a click or a tap they follow the pointer, so closing the lightbox that way leaves nothing over
the list; Escape brings them back with the focus. The script remembers whether a pointer or a key was
used last: Safari's `:focus-visible` does not tell. A tap opens the lightbox without them; on a touch
screen only keyboard focus shows them.

Speed: the banner art is the LCP image (`loading="eager"`, `fetchpriority="high"`, `sizes` matching
the category header at 78vw on desktop and 100vw on mobile). Group headings use the common section title, no extra font. Unused third-party
assets (Download Monitor, polls, smart sidebar) are dequeued on this full-width page. Before
`timewarp.js` takes over, `content-visibility: auto` skips layout, paint and off-screen lazy image
requests for the initially hidden major group and lower minor tiers (removed once `.is-enhanced` is
added so tooltips are never clipped, while keeping full no-JS rendering on scroll). `timewarp.js`
indexes search text lazily on first search, skips redundant DOM passes on default startup and skips
FLIP reflows during text input. `HS_BG_Timewarp_Data::snapshot()` memoizes the 150 KB option per
request. The page turns on WP Rocket's native image lazy-load (`rocket_use_native_lazyload_images`),
so no image waits for its script: the banner, the first 16 card arts, the tier letters and the filter
icons carry `data-no-lazy="1"` and load at once; the other card arts keep native
`loading="lazy"`, which starts well before a tile scrolls into view. Do not put
`data-no-lazy` on lazy art: WP Rocket strips `loading="lazy"` from images it excludes.

Lightbox: each timewarp's tier list is one site-lightbox gallery; hidden cards carry
`data-no-lightbox`, so arrows walk only through what the filters show. Table rows declare
256 px art (the site lightbox skips images declared 96 px or smaller) and form their own
gallery. The banner has no link; rendered cards (about 150 KB PNG) load only on demand.

When the provider answers only free statistics (`stats_level: free`) the tiers are ranked
by pick rate in six equal steps and the page says so; a slice older than two days or marked
stale says «устаревшие данные от …» in place of «обновлено …» in the page header. That is the only
mark of old data: a separate note appears only when the slice has no date.

On phones (up to 600 px) the tier letter is a strip above its tiles, which stand three to a row
from 360 px and two to a row on 320 px.

### Bundled assets

- `chronum-{1,2,3}.webp`, `tribe-*.webp` — in-game chronum price gems and minion type icons,
  downloaded once from HSReplay's static images (game UI art © Blizzard) and re-encoded as
  small WebP; never hotlinked.
- `tier-{s,a,b,c,d}.webp` — tier letters supplied for the site (HearthPulse style);
  `tier-f.webp` is drawn in the same style from Belwe.
- `banner-{820,1640}.webp` — copies of the games feed masthead art.

- Slice links and «Показать основную выборку» change the page in place (`docs/runbooks/soft-nav.md`);
  without the script they are plain links. The page script starts again on `hs:swap`.

## Data flow

1. WP-Cron `hs_bg_timewarp_sync` (hourly) requests each of the eight slices once through
   `Manacost_Koloda_API::get( '/v1/battlegrounds/timewarped', { mmr, period } )`
   (one page per slice, 40-second budget, transient lock `hs_bg_timewarp_sync_lock`). The
   provider's default page of 300 rows holds the whole pool; the client caps `limit` at 100.
2. `HS_BG_Timewarp_Data::parse()` validates each response: safe card ids, Russian names as
   plain text, known minion types, places in 1–8, rates in 0–100, at least 60 cards and both
   timewarps. The meta must carry `fetched_at`, echo the requested `mmr` and `period`, and its
   `count` must not exceed the rows received (no list cut by the page limit). A failed, stale,
   partial or mislabelled slice keeps serving the previous one, and so does an answer older
   than the stored slice (a provider fallback copy).
3. The non-autoloaded option `hs_bg_timewarp_snapshot` stores one card dictionary and the
   statistics of every slice (about 150 KB). Cards no slice uses are pruned.
4. Card data, including chronum prices, can change independently of the statistics. The newest
   sample containing a card takes precedence, with the current patch winning ties. A failed
   request leaves its newer saved sample in place. A missing or invalid cost keeps the previous
   valid price. For a new card, try the next newest valid price from this import.
   Price corrections refresh the shared dictionary and tooltip prices without
   changing the time of the statistics. Replaying the same data causes no write or purge.
5. Until the default
   slice has statistics the page is `noindex`. After an import
   that changed anything the page is purged from WP Rocket on the primary host and the
   mirror. Page views never call the provider.

The Data API itself collects the slices from HSReplay
(`/api/v1/battlegrounds/timewarped/` with the premium session, free fallback after 72 hours
without premium) every 6 hours (`refresh-bg-timewarped`, timer
`hs-data-api-docker-refresh-bg-timewarped`) and adds HearthstoneJSON `mechanics` and raw
ruRU `text_ru` to each row; `HS_BG_Timewarp_Card` keeps known mechanics and reduces the text
to one plain line (markup, entities, `[x]`, `$`/`#` markers and `|4(…)` plural forms
resolved). A slice the API has not collected yet answers 503, which the import counts as
failed. See the API repository (`Manacost-Labs/api.kolodahearthstone.com`) for its checks.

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
PLAYWRIGHT_EXECUTABLE_PATH=/usr/bin/chromium ./ops/smoke-check.sh ci
```

The integration run stores screenshots at 320–1440 px and the report in
`.artifacts/bg-timewarp/`.

## Rollback

Revert the commit through the [CI and production workflow](../operations/ci-release.md). The option
`hs_bg_timewarp_snapshot` and the cron event are harmless leftovers; remove them with
`wp option delete hs_bg_timewarp_snapshot` and `wp cron event delete hs_bg_timewarp_sync`.
