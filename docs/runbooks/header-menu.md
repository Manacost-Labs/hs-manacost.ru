# Header menu

`wordpress/mu-plugins/hs-manacost-nav-menu.php` decorates the «Шапка» menu (location `header-menu`)
without a custom walker. All layout data lives in the menu itself, in each item's «CSS-классы»
and «Описание» fields:

| Class | Where | Effect |
|---|---|---|
| `hs-ico-<name>` | any item | icon from `ICONS` (Phosphor, see `icons-LICENSE.txt`) |
| `hs-nav-heading` | link inside a dropdown | a plain label instead of a link (group title) |
| `hs-nav-mega` | top item | «Гайды»: links on the left, the class list always open on the right |
| `hs-nav-latest` | top item | links on the left, the section's newest article on the right («Арена») |
| `hs-nav-tiles` | top item | links on the left, picture tiles on the right («Поля сражений») |
| `hs-nav-tile hs-nav-art-<name>` | link of an `hs-nav-tiles` dropdown | a tile with `tiles/<name>.webp` |
| `hs-nav-sep` | link inside a dropdown | a divider above it |

## «Поля сражений» tiles

Owner's choice (2026-12-06, variant C of three): the dropdown had grown to eight links in one
column. It now has two groups:

- «Гайды и статьи» — heading item, then «Гайды по героям», «Гайды по стратегиям», «Прочие статьи
  и гайды», «Видео» as ordinary links with icons and descriptions;
- «Статистика и инструменты» — heading item, then «Тир-лист героев», «Хрономальные карты»,
  «Финальные столы», «Сезоны» as picture tiles, two per row.

The layout is a CSS grid on the desktop dropdown (≥1019 px, 760 px wide, centred under the item):
the first column holds the links and their heading; the heading followed by a tile spans the other
two; tiles span two rows each and fill in beside the links (dense placement), whatever the order.
Tablets (768–1018 px) show the same links plainly without pictures; the phone sheet lists both
headings and all links without pictures. Pictures load lazily on the first opening.

Tile pictures (480×210, ≤30 KB, listed in `TILE_ARTS`): `heroes` and `timewarp` are the banners of
`/battleground/heroes/` and `/battleground/timewarp/`; `games` is Blizzard's Battlegrounds launch
art (the crown); `seasons` is the season 15 art. A new tile is a new file in `tiles/`, one
`TILE_ARTS` row and the classes on the menu item; an unknown name renders no picture.

## Changing the menu on production

Menu items are production data, not Git source. Before a change, export the menu:

```bash
wp menu item list 4394 --fields=db_id,menu_item_parent,position,title,link,classes,description --format=json > menu-4394-<date>.json
```

After a WP-CLI change, fire the hook the admin screen fires so cached pages lose the old menu,
then check the home page on `.ru` and `.com`:

```bash
wp eval 'do_action( "wp_update_nav_menu", 4394, array() );'
```

Staging has its own «Шапка» (term 4125), which is not synced.

## Checks

```bash
python3 -m unittest tests.test_nav_menu -v
WP_TEST_PORT=<free port> bash ops/integration/nav-menu.sh
```

The integration suite builds a «Поля сражений» menu like production on the disposable WordPress with
Newspaper and checks the grid geometry at 1440 and 1100 px, picture loading, hover and keyboard
focus, reduced motion, the plain tablet list and the phone sheet.
