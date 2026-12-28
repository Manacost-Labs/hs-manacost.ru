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
| `hs-nav-pics` | top item | links on the left, picture tiles on the right («Поля сражений») |
| `hs-nav-pic hs-nav-art-<name>` | link of an `hs-nav-pics` dropdown | a picture tile with `tiles/<name>.webp` |
| `hs-nav-tile` | top item | a quick tile at the top of the phone sheet («Лента колод», VIP, …); unrelated to pictures |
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
two; tiles span two rows each, odd tiles in the second column and even ones in the third, in menu
order, and dense placement lifts them up beside the links. All tiles are the same size. Tile text is
white on a gradient that is dark for the bottom 46 px whatever the picture; the description is cut
to one line, so keep it to about 25 characters. Hover and keyboard focus draw a gold outline and
enlarge the picture slightly (not with reduced motion). Tablets (768–1018 px) show the same links
plainly without pictures; the phone sheet lists both headings and all links without pictures.

The four pictures weigh about 87 KB together. They are `loading="lazy"` inside a closed dropdown,
so nothing is downloaded until the dropdown first opens. On production WP Rocket's LazyLoad swaps
them for its `data-lazy-src` placeholder and loads them when the opened dropdown becomes visible,
exactly like the «Свежая статья» picture of «Арена»; until then a tile shows its navy background
under the same white text. Their addresses carry `?ver=<crc32 of the file>`, so a replaced picture
gets a new address on the edges.

Tile pictures (480×210, ≤30 KB each, listed in `TILE_ARTS`): `heroes` and `timewarp` are the banners of
`/battleground/heroes/` and `/battleground/timewarp/`; `games` is Blizzard's Battlegrounds launch
art (the crown); `seasons` is the season 15 art; `strategies` (the new header only) is cut from the banner of
`/battleground/strategies/`. A new tile is a new file in `tiles/`, one
`TILE_ARTS` row and the classes on the menu item; an unknown name renders no picture.

## Changing the menu on production

Menu items are production data, not Git source. Order: deploy the code (it changes nothing until a
menu item carries the classes), verify it on production, rehearse on staging, then change
production, clean the caches, verify. Production «Шапка» is term 4394, staging's is term 4125 (not
synced; its item IDs differ, its positions 1–6 match).

Two WP-CLI behaviours shape the commands (checked in WP-CLI 2.12 source and on staging):

- `menu item add-custom --position=<p>` shifts every item at `p` and later by one with a raw SQL
  `UPDATE`; `menu item update --position=<p>` only sets the item's own order, shifting nothing.
- The raw `UPDATE` bypasses the Redis object cache, so the shifted items keep their old order in
  cache (the menu and `menu item list` show a wrong order) until `clean_post_cache` runs for them.

So: add both headings with `--position` (each one opens its slot), then permute the four tools
among the four slots they already occupy, then clean the cache. On production (2026-12-06 state:
«Поля сражений» 322536 at position 6, its eight links at 7–14, «Арена» at 15):

```bash
WP="sudo -n -u koloda wp --path=/var/www/koloda/data/www/hs-manacost.ru"   # staging: .../test-hs-manacost-wordpress
M=4394; TOP=322536
# 1. Backup into the session scratchpad (never into Git); keep it until the change is verified.
$WP menu item list $M --fields=db_id,menu_item_parent,position,type,object,object_id,title,link,classes,description --format=json > "$SCRATCH/menu-$M-$(date +%F).json"
# 2. Headings: before the first article link (7), then before the first tool (7 + 1 + 4 links = 12).
$WP menu item add-custom $M 'Гайды и статьи' '#' --parent-id=$TOP --position=7 --classes=hs-nav-heading --porcelain
$WP menu item add-custom $M 'Статистика и инструменты' '#' --parent-id=$TOP --position=12 --classes=hs-nav-heading --porcelain
# 3. The tools now sit at 13–16 in their old order; give them the tile order, classes and one-line descriptions.
$WP menu item update 325038 --position=13 --classes='hs-ico-chart hs-nav-pic hs-nav-art-heroes'       --description='Места, сила героя, сборки'
$WP menu item update 324982 --position=14 --classes='hs-ico-hourglass hs-nav-pic hs-nav-art-timewarp' --description='Тир-лист хрономалий'
$WP menu item update 324971 --position=15 --classes='hs-ico-cards hs-nav-pic hs-nav-art-games'        --description='Свежие итоговые столы'
$WP menu item update 326687 --position=16 --classes='hs-ico-star hs-nav-pic hs-nav-art-seasons'       --description='Все сезоны с датами'
# 4. The top item switches from the newest-article panel to the picture panel.
$WP menu item update $TOP --classes='hs-ico-shield hs-nav-pics'
# 5. Clean the cached menu items, then fire the admin save hook, which purges cached pages.
$WP eval '$ids = get_objects_in_term( 4394, "nav_menu" ); foreach ( $ids as $id ) { clean_post_cache( (int) $id ); } do_action( "wp_update_nav_menu", 4394, array() );'
```

Expected children of «Поля сражений» afterwards, positions 7–16: «Гайды и статьи», «Гайды по
героям», «Гайды по стратегиям», «Прочие статьи и гайды», «Видео», «Статистика и инструменты»,
«Тир-лист героев», «Хрономальные карты», «Финальные столы», «Сезоны»; «Арена» at 17. Compare
`menu item list` with this and with the backup (nothing else changed), check that no two items share
a `menu_order`, and check the home page on `.ru` and `.com` through origin and both proxies (the
dropdown has `hs-nav-pics` and four `hs-nav-pic-art` pictures), plus a passive browser hover at
1440 px. If the positions differ from the 2026-12-06 state, recompute them from a fresh list first.

Rollback: first delete the two headings with `wp menu item delete <id>` (each delete closes its slot
the same raw way, so the backup's positions apply again), then restore from the backup the top
item's classes (`hs-ico-shield hs-nav-latest`) and the tools' classes, descriptions and positions
with `wp menu item update`, then repeat step 5. The code needs no rollback: a menu without these
classes renders as before.

## Checks

```bash
python3 -m unittest tests.test_nav_menu -v
WP_TEST_PORT=<free port> bash ops/integration/nav-menu.sh
```

The integration suite builds production's top bar and the new «Поля сражений» dropdown on the
disposable WordPress with Newspaper and checks: the grid geometry and equal tiles at 1440 and
1100 px, one-line descriptions, no picture request before the first opening, the gold ring in the
screenshot pixels on hover and keyboard focus, the grid layout on keyboard focus of the top item,
reduced motion, the plain tablet list and the phone sheet. Tab order into header dropdowns is a
known pre-existing limitation of every dropdown and is not asserted.
