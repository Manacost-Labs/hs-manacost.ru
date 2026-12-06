# Hearthstone expansions page

`wordpress/mu-plugins/hs-expansions.php` serves `/expansions/`: every Hearthstone expansion
and adventure from Naxxramas (2014) to the newest set, newest first, grouped by Hearthstone
year («Год Скарабея», …, «1-й и 2-й год») with a row of year links under the heading band.

- A card is the set's splash art with its Russian logo large over it (a box of about 90% ×
  69% of the card, `object-fit: contain`) and two dark drop shadows, so the logo reads on any
  art; below it the kind («Дополнение» or «Приключение») and the release day («17 марта
  2026», `<time datetime>`).
- Pointing at a card or focusing it from the keyboard darkens the art (an overlay fades in),
  brings the logo forward (`scale(1.12)`) and lifts the card. Hover applies only on devices
  that can hover, so a tap does not leave a card stuck in that state. With
  `prefers-reduced-motion: reduce` only the darkening stays.
- A card links to the site tag of its set (`/tag/kataklizm/` and so on) when that tag exists
  and has posts: one `get_terms` query per page build. A set whose tag is missing or empty is
  a plain card, without the hover state. Rise of Shadows has no tag on the site.
- 3 cards in a row from 1024 px, 2 from 600 px, 1 below. No script.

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
- `share.jpg` — 1200×630 link preview: the six newest cards.

To add a set: put its row at the top of `SETS` (add a `YEARS` entry for a new year), add
`art/<slug>.webp` and `logos/<slug>.webp`, and record their sizes; `tests/fixtures/expansions.php`
checks files, sizes, order, year groups and weight (≤ 80 KB each).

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
CollectionPage with a BreadcrumbList and an ItemList of the 39 sets. The page is indexable on
`hs-manacost.ru`; the mirror and staging keep their own noindex rules.

## Cache

A change of the disable switch, and creating, editing (before and after, so a slug rename
counts) or deleting a tag whose slug a set names, purge `/expansions/` on both hosts through
`rocket_clean_files`. Post counts are not watched: a tag that gains its first post shows as a
link after the next cache refresh.

## Switch and rollback

`wp option update hs_expansions_disabled 1` returns `/expansions/` to normal routing (404)
without a deploy; `wp option delete hs_expansions_disabled` brings the page back. The page
stores nothing; rollback is reverting the commit through the pipeline.

## Checks

```bash
python3 -m unittest tests.test_expansions -v
WP_TEST_PORT=<free port> bash ops/integration/expansions.sh
```

The integration suite runs on the disposable WordPress with the Newspaper theme: route and
redirect, title, preload, 39 cards, tag links (a tag with a post, a tag without posts),
every image file, hover, keyboard focus, reduced motion, year links, dark theme and
320/390/768/1024/1440 px without horizontal scroll.
