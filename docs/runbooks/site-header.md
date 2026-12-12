# Site header (new top menu)

`wordpress/mu-plugins/hs-manacost-site-header.php` draws the new header from one navigation tree
(`hs-manacost-site-header/tree.php`): on desktop the logo button, five sections with dropdowns, VIP, theme, search
and cabinet plus a second row; on phones and tablets «Меню», logo, VIP, search, four quick links and a panel with
one level per section. The brief is Trello card T0Xc6682; the tracker button is left out until its release.

## How it is wired

- Off by default. It is on when the option `hs_manacost_site_header` is truthy (or the constant
  `HS_MANACOST_SITE_HEADER` forces it either way). Off means the old «Шапка» menu renders exactly as before; the
  menu itself is never edited, so turning the option off is the rollback.
- The theme keeps its top strip, logo row and banner. Only the menu inside its bar is replaced (`pre_wp_nav_menu`
  for the `header-menu` location with the `sf-menu` class); the old phone sheet menu is dropped. The footer keeps
  the old menu, so «Реклама» and every other old address stay reachable there.
- Icons are the shared set of `hs-manacost-nav-menu` (`hs-nav-ico--*`), tile pictures are its `tiles/`.
- Search, the theme switch and the cabinet reuse `hs-manacost-search`, `manacost-color-scheme` and
  `hs-manacost-reader`: the header buttons press the existing controls, which stay in the page unseen.
- On phones the theme still pins the bar; `hs-manacost-nav-menu/header.js` tucks it away on scroll down and
  shows it on scroll up, never while the panel is open or a control has keyboard focus.
- Dropdown cards: the newest article of the section's categories from the last 30 days; BG falls back to its
  «Тир-лист героев» tile. «Мета БГ · VIP» leads to the newest post in both «Мета-отчёт недели» and «Поля сражений».

## Changing the tree

A new link or tool is one entry in `tree.php` (label, site path, icon from `HS_Manacost_Nav_Menu::ICONS`).
`tests/fixtures/site_header.php` lists every address of the old menu that must stay reachable; run
`python3 -m unittest tests.test_site_header` and `WP_TEST_PORT=<free port> bash ops/integration/site-header.sh`.

## Switching it on (staging first)

```bash
WP="sudo -n -u koloda wp --path=/var/www/koloda/data/www/test-hs-manacost-wordpress"   # production: .../hs-manacost.ru
$WP option update hs_manacost_site_header 1 --autoload=yes
```

Cached pages keep the old header until purged: purge the page caches through `manacost-cache-purge` and check the
home page, an article, a category and a tool page on the origin, both proxies and `.com`. Rollback:
`$WP option update hs_manacost_site_header 0` and the same purge.

## Open questions from the brief

- «Сборки БГ» points to `/battleground/games/` (finished boards); confirm or name the page.
- «Патчи» in «Новости» has no category yet; it is left out.
- NEW badges, analytics events and the phone third-link test are the next slices.
