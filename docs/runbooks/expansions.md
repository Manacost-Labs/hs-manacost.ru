# Hearthstone expansions page

`wordpress/mu-plugins/hs-expansions.php` serves `/expansions/`: every Hearthstone expansion
and adventure, and the Wild-only set Caverns of Time, from Naxxramas (2014) to the newest set, newest first, grouped by Hearthstone
year («Год Скарабея», …, «1-й и 2-й год») with a row of year links under the heading band.

- A card is the set's splash art with its Russian logo large over it (a box of about 90% ×
  69% of the card, `object-fit: contain`) and two dark drop shadows, so the logo reads on any
  art; below it the kind («Дополнение» or «Приключение») and the release day («17 марта
  2026», `<time datetime>`).
- Pointing at a card or focusing it from the keyboard darkens the art (an overlay fades in),
  brings the logo forward (`scale(1.12)`) and lifts the card. Hover applies only on devices
  that can hover, so a tap does not leave a card stuck in that state. With
  `prefers-reduced-motion: reduce` only the darkening stays.
- Every card and every mini-card links to its own site tag (`/tag/kataklizm/`,
  `/tag/exo-beskonechnosti/` and so on) when that tag exists and has posts: one `get_terms`
  query for all 57 slugs per page build. A card whose tag is missing or empty (for example on
  staging) is plain, without the hover state. Production has a tag for every set and mini-set
  (checked 2026-12-06).
- Under an expansion with a mini-set (Madness at the Darkmoon Faire … Across the Timeways) or,
  from 2026, class sets (Cataclysm, Escape from Violet Hold) a smaller 13:5 card shows the
  announcement art with the set's own logo on the left (the official mini-set logo: the
  expansion's logo with the «Мини-набор» ribbon; «Class Set» for the class sets) and the name and
  release day as text on the right. The logo's text alternative is the kind. There is no CSS
  badge: the owner rejected a gold label, 2026-12-06.
  It has the same hover and focus states. Reign of the Black Empire has none yet.
- 3 cards in a row from 1024 px, 2 from 600 px, 1 below. No script.

## Battlegrounds seasons page

`/battleground/seasons/` («Сезоны Полей сражений», crumbs Главная › Поля сражений › Сезоны) is
the same gallery for `hs-expansions/seasons.php`: seasons 15 … 1 and «До сезонов» (the mode's
Early Access launch, 5 November 2019), grouped by the calendar year they started in. A season
starts on the day of the patch that opened it (the site's «Обновление … уже в игре» posts). A
card shows the season's art (the header of Blizzard's announcement, cut to 13:8), the Russian
«Hearthstone Поля сражений» logo (`icons/battlegrounds.webp`, from the site's media library) over
«15-й сезон», and «Начало сезона» with the day; it links to `/tag/<n>-sezon-polej-srazhenij/`
(«До сезонов» to `/tag/polya-srazhenij-do-sezonov/`). Own title, description, canonical, crumbs,
ItemList and link picture (`share-seasons.jpg`). A new season is one row at the top of `SEASONS`,
`art/season-<n>.webp` and `band/season-<n>-700.webp`/`-1400.webp`.

## Patch pages

`/patches/` is the gallery of client patches, `/patches/<version>/` compares the cards of one
patch. `patches.php` prints the page with its snapshot (`patches/<version>.json`), `patches.js`
builds the comparisons and `patches.css` lays them out. Article embeds
(`[hs_patch version="…" card="…"]`) use the same two files.

A card must keep one size between «Было» and «Стало», in the cell and in the shared viewer. The
pictures come on three canvases, so the script marks each one and the stylesheet evens them out:

| Reference in the snapshot | Picture | Canvas | Class |
|---|---|---|---|
| `<16 hex digits>` | `patches/cards/<hash>.webp` | 448 px wide, 18 px margins | none |
| `api:<id>:<hash>` | picture server, Battlegrounds | 512 px wide, no margins | `hp-api` |
| `api:<id>:<hash>#frame404` | picture server, constructed | 512 × 776, transparent gutter above the card | `hp-gutter` |

- The viewer puts every picture into the frame of its cell (`.hp-face`), enlarged to the screen.
  `patches.js` does it on `hs-lightbox:show`, so a size is set once for both places. Legendary art
  rises into the gutter, therefore pairs with `hp-gutter` keep more room below the caption. Without
  container units or `:has()` (Safari 15, Firefox 120) the size is the window height less the toolbar,
  paddings and captions of the viewer. After a change of those in `hs-manacost-lightbox` check the
  two numbers in `patches.css`.
- A server picture of a timewarp card already shows its cost. Only a local picture gets the coin
  from `hs-bg-timewarp/assets`.
- A card whose golden version alone changed opens on «Золотая». The script compares the stats and the
  text, because equal cards may still have different pictures.
- A picture that fails is asked for again after 3 and 6 seconds, then «↻» waits for a click. Its frame
  keeps the height of a card, so the page does not jump.
- Administrators see «Код» below each comparison. It copies the shortcode.
- A cell has `content-visibility: auto`, which cuts everything outside it. Nothing may stick out,
  the focus ring included. The query container is `.hp-pair`, not the cell: Firefox ignores the
  reserved height of a container, and the page jumped while scrolling.
- The dark theme repaints plain light fills of nodes added by a script. The selected «Золотая» keeps
  its gold because the fill is a gradient.
- A 512 × 512 cover is a card portrait with white side margins up to 15% wide. The header hides
  them with `img[width="512"]`, so `render.php` prints the real size of the cover.

## Header art of the pages and of tags

Both pages show their newest item's band (`band/<key>-700.webp` and, when the source was large
enough, `-1400.webp`, cut to 3:1) on the right of the heading band, preloaded with
`fetchpriority="high"`. The category pages ask for a term's own art through the
`hs_category_archive_term_art` filter (added to `hs-manacost-category-archive/archive.php`, which
validates the answer and falls back to the rubric art); `HS_Expansions_Band` answers it for the
tag of every set, mini-set (`mini-<expansion slug>`) and season (`season-<n>`, `season-0` for
«До сезонов»). Most bands are the header of Blizzard's announcement; the sets whose headers carry
English logos or «Now Live» text (2014–2020, plus Forged in the Barrens and United in Stormwind) use their card art instead, which
is smaller (no `-1400` file), so those tag headers are softer. The filter is registered even while
the galleries are switched off. On those tag pages WP Rocket's stored image preloads (the old
rubric art it measured before) are removed from its buffer at priority 18, after it adds them.

## Data and files

`hs-expansions/data.php` holds the list: file slug, official Russian name (it matches the
logo), kind, worldwide release day, year group, site tag slug, art size and logo size. The
year groups follow Blizzard's own grouping: Galakrond's Awakening (January 2020) closes the
Year of the Dragon, and 2014–2015 are one group.

- `art/<slug>.webp` — the set's card-set tile from the official Russian site, cropped to
  13:8, at most 800 px wide (most sources are about 525 px).
- `logos/<slug>.webp` — the Russian logo with alpha, trimmed to its visible pixels, at most
  600 px wide. The Lost City of Un'Goro logo comes from the site's own media library
  (`HS_33p0_TLCOU_Logo_Launch_ruRU_780.png`, the «Hearthstone» badge cut off): the official
  list shows the Emerald Dream logo for that set.
- `mini/<expansion slug>.webp` — the mini-set or class sets art: the header image of the
  official announcement, cut to 13:5, 800×308. Three 2021 headers carry an English logo on one
  side (Darkmoon Races, Wailing Caverns, Deadmines); their art is cut from the other side.
- `mini-logos/<expansion slug>.webp` — the set's own logo, at most 480 px wide:
  - official Russian mini-set logos from the site's media library (for example
    `uploads/2023/05/miniset-festival.png`, `uploads/2025/01/miniset.png` for Heroes of
    StarCraft, `uploads/2026/01/мини-набор-иконка.png` for Echoes of the Infinite);
  - Darkmoon Races, the Traveling Travel Agency and Embers of the World Tree have no Russian file
    anywhere we found. Their logo is the expansion's Russian logo with the official Russian
    «Мини-набор» ribbon (`uploads/2023/03/мини-набор-иконка.png`) put under it, the way Blizzard
    builds every mini-set logo;
  - the class sets use the official «Class Set» logos (`CATA_Logo_Adventure.png`,
    `JAIL_Logo_Adventure.png` on hearthstone.wiki.gg; the site's own Violet Hold post uses the same
    English file): no Russian version exists.
- Caverns of Time (Wild-only, 31 August 2023, owner decision 2026-12-06 to list it) has no official
  wordmark: its card shows the official set icon, `icons/caverns-of-time.svg` (the hourglass from
  hearthstone.wiki.gg, recoloured gold), and «Пещеры Времени» as text, with the kind «Вольный
  набор». Its art is the header of Blizzard's «Come Explore the Caverns of Time» announcement.
- `share.jpg` — 1200×630 link preview: the six newest cards.

To add a set: put its row at the top of `SETS` (add a `YEARS` entry for a new year), add
`art/<slug>.webp` and `logos/<slug>.webp`, and record their sizes. To add its mini-set or class
sets: an `EXTRAS` entry under the expansion's slug (name, `mini` or `class`, release day, its tag
slug, logo size), `mini/<slug>.webp` and `mini-logos/<slug>.webp`. `tests/fixtures/expansions.php` checks files,
sizes, order, year groups, that every extra set came out between its expansion and the next
one, and weight (≤ 80 KB each).

## Performance

The page is server-rendered with no script. The first row (three cards) loads its images at
once and the newest art is preloaded with `fetchpriority="high"`; the rest use the browser's
lazy loading (`rocket_use_native_lazyload_images`), and WP Rocket's stored above-the-fold
image preloads are removed for this page. Image boxes have fixed ratios, so nothing shifts.
The stylesheet is excluded from used-CSS optimizers (hover and focus selectors are absent from
the first paint).

## SEO

Title «Все дополнения Hearthstone по годам — даты выхода | Манакост», a description within
156 characters, a self canonical, own social tags and picture, and in IndexPilot's graph a
CollectionPage with a BreadcrumbList and an ItemList of the 40 sets. The page is indexable on
`hs-manacost.ru`; the mirror and staging keep their own noindex rules.

The pages and every patch page are in `/sitemap-sections.xml`. A page new in that list is also offered to IndexNow
once: `HS_Manacost_SEO_Sections_Sitemap::offer()` adds it to IndexPilot's queue on the cron event
`indexpilot_indexnow_send`, right before the send; a manual `wp indexpilot indexnow send` skips this step. Offered
addresses are kept in the option `hs_sections_indexnow`; after deleting it the next event offers the whole list again.

## Cache

These purge `/expansions/` on both hosts through `rocket_clean_files`: a change of the disable
switch; creating, editing or deleting a tag whose slug a set or mini-set names (a rename away
from the slug is noted in `edit_terms` and purged after the write); and a change of such a tag's
post count (`edited_term_taxonomy`, the only hook after `_update_post_term_count` writes), so a
card gains or loses its link at once.

The page answers `pre_handle_404` at priority 20, after Newspaper's `tagdiv_pre_handle_404`
(10), which returns false for any URL `url_to_postid()` resolves. Before launch,
`wp eval 'echo url_to_postid("https://hs-manacost.ru/expansions/");'` on production must print 0
(checked 2026-12-06).

## Switch and rollback

`wp option update hs_expansions_disabled 1` returns `/expansions/` to normal routing (404)
without a deploy; `wp option delete hs_expansions_disabled` brings the page back. The
switch also takes «Патчи» out of the header, so purge the page caches after it: cached pages keep the old menu.
Rollback is reverting the commit through the pipeline.

## Checks

```bash
python3 -m unittest tests.test_expansions -v
WP_TEST_PORT=<free port> bash ops/integration/expansions.sh
```

The integration suite runs on the disposable WordPress with the Newspaper theme: route and
redirect, title, preload, 40 cards and 18 mini-cards, tag links (an expansion tag and a
mini-set tag with a post, a tag without posts), every image file, hover on cards and
mini-cards, keyboard focus, reduced motion, year links, dark theme, mini-card text inside its card
and 320/390/600/768/1024/1440 px without horizontal scroll. On patch pages flat cards stand in for
the picture server on its real canvases, and the painted pixels show that both cards of a pair
have one size, stay below the version switch and are not cut.
