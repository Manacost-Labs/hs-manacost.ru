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
art (the crown); `seasons` is the season 15 art. A new tile is a new file in `tiles/`, one
`TILE_ARTS` row and the classes on the menu item; an unknown name renders no picture.

## Changing the menu on production

Menu items are production data, not Git source. Order: deploy the code (it changes nothing until a
menu item carries the classes), verify it on production, rehearse the menu change on staging, then
change production, purge, verify. Production «Шапка» is term 4394; staging has its own (term 4125),
which is not synced, so look up its item IDs there.

```bash
WP="sudo -n -u koloda wp --path=/var/www/koloda/data/www/hs-manacost.ru"
# 1. Backup into the session scratchpad (never into Git); keep it until the change is verified.
$WP menu item list 4394 --fields=db_id,menu_item_parent,position,type,object,object_id,title,link,classes,description --format=json > "$SCRATCH/menu-4394-$(date +%F).json"
# 2. Group headings (custom links with '#', class hs-nav-heading) under «Поля сражений» (322536).
$WP menu item add-custom 4394 'Гайды и статьи' '#' --parent-id=322536 --position=7 --classes=hs-nav-heading --porcelain
$WP menu item add-custom 4394 'Статистика и инструменты' '#' --parent-id=322536 --classes=hs-nav-heading --porcelain
# 3. Tiles in this order after the second heading, with short one-line descriptions.
$WP menu item update 325038 --position=<n>   --classes='hs-ico-chart hs-nav-pic hs-nav-art-heroes'       --description='Места, сила героя, сборки'
$WP menu item update 324982 --position=<n+1> --classes='hs-ico-hourglass hs-nav-pic hs-nav-art-timewarp' --description='Тир-лист хрономалий'
$WP menu item update 324971 --position=<n+2> --classes='hs-ico-cards hs-nav-pic hs-nav-art-games'        --description='Свежие итоговые столы'
$WP menu item update 326687 --position=<n+3> --classes='hs-ico-star hs-nav-pic hs-nav-art-seasons'       --description='Все сезоны с датами'
# 4. The top item switches from the newest-article panel to the picture panel.
$WP menu item update 322536 --classes='hs-ico-shield hs-nav-pics'
# 5. WP-CLI does not fire the admin hook that purges cached pages; fire it.
$WP eval 'do_action( "wp_update_nav_menu", 4394, array() );'
```

Then list the menu again and compare with the backup, and check the home page on `.ru` and `.com`
through origin and both proxies (the dropdown markup has `hs-nav-pics` and four `hs-nav-pic-art`
pictures), plus a passive browser hover at 1440 px.

Rollback: restore the top item's classes (`hs-ico-shield hs-nav-latest`), the tools' classes,
descriptions and positions from the backup with `wp menu item update`, delete the two heading items
with `wp menu item delete <id>`, and fire `wp_update_nav_menu` again. The code needs no rollback: a
menu without these classes renders as before.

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
