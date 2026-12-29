# Battlegrounds games feed

`wordpress/mu-plugins/hs-bg-games.php` serves two kinds of pages:

- `/battleground/games/` — a heading band like the site's category pages (breadcrumbs, title,
  one line, number of games and last update over Battlegrounds art), filters by hero (a
  dropdown with portraits), minion type and rating (plain links `?hero=…&type=…&rating=…`
  with counts), game cards (hero with rating and clickable minion-type badges, final board on a
  transparent background, chronomal picks, «Скачать картинку» and the way to the game page) and
  a visible builds summary (`#meta`). Ten games per page (`/page/N/`, `noindex, follow`).
- Landing pages (indexable, self-canonical, listed in `/sitemap-bg-games.xml` and advertised in
  public `robots.txt`): `/battleground/games/`, minion-type build pages (`?type=…` with at
  least 3 games) and named hero pages (`?hero=…` with at least 3 games). Combined filters,
  rating filters, deeper pages and game pages stay `noindex, follow`.
- `/battleground/games/{first 8 characters of the review id}/` — the game page: heading band
  with links to the hero and build landing pages when they qualify, jump links,
  the picture download, the final board, chronomal picks as rendered cards, «Статистика
  партии» (rating change, final strength, purchases, rerolls, best streak, triples, enemy
  minions killed, tavern freezes, the heroes offered at the start and up to five charts with
  table views: board strength on a log axis with tavern upgrades, health and armor of all
  eight heroes, hero power uses per turn with the hero power card, purchases/sales/rerolls
  per turn, minions that dealt the most damage) and the path by tavern tier. Game pages are
  `noindex, follow`; a game leaves the stored window (newest 3000, roughly a month) and its
  URL then answers 404, unless the hero archive or an article retains it.
- `/battleground/games/{id}/share/` — the share picture (1200×630 JPEG): hero, rating,
  minion type, the final board drawn from the same sprites, chronomal picks and the page
  address. It is the `og:image` of the game page.
- `/sitemap-bg-games.xml` — XML sitemap of the feed, qualifying build pages and qualifying
  named hero pages (`parse_request` priority 2; `Manacost_Domain_Mirror` 301-redirects mirror
  requests to `.ru` and strips `Sitemap:` from mirror `robots.txt`). When new games are
  imported, `HS_BG_Games_Sitemap::notify()` queues newly qualified landing URLs (or a daily
  refresh of all landings) into IndexPilot's IndexNow queue (`hs_bg_games_indexnow`, non-autoloaded).

Hover or keyboard focus on a minion, chronomal card or purchase shows its rendered card;
a click or tap opens it in the site lightbox (`hs_manacost_lightbox_should_enqueue`
enables the viewer on these virtual pages) with the board, picks or purchases as a gallery.

The route answers 404 or the canonical 301 on `template_redirect` (priority 1) and prints the
page from `hs-bg-games/template.php` through `template_include`. It must not print and exit on
`template_redirect`: IndexPilot hooks its title, description, canonical and social tags there
at the default priority, and our `indexpilot_*` filters only take effect once it has.
IndexPilot resolves these virtual pages as the home page and has no filter for social tags, so
`HS_BG_Games_Seo` replaces the `og:`/`twitter:` title and description in the printed head of
these pages only, and points the JSON-LD page node at the canonical (`indexpilot_schema_graph`).

Editors (users who can `edit_posts`) see «Скопировать шорткод» on every card and game page;
it copies `[hs_bg_game id="ba83a873"]`, which shows the game card inside an article. The
buttons ship hidden in the cached HTML; `editor.js` asks `admin-ajax.php?action=hs_bg_games_editor`
(signed-in users only, no `nopriv` handler) before showing them. An embedded game is copied
into the non-autoloaded option `hs_bg_games_pinned` (at most 500) when the article is saved
or first shown, so the card and its game page keep working after the game leaves the feed.
Styles are scoped with `:is(#hs-bg-games, .hs-bgg-embed)`, which keeps ID specificity over
the theme's article styles; assets load only on articles that contain the shortcode.

Only games with a real final board are shown: the last board snapshot must be from the
last or second-to-last turn and the board must total at least 500 attack plus health.
Archives that stopped recording boards early are skipped for good before their replay is
downloaded; already stored ones are hidden when the feed is read.

## Data flow

1. WP-Cron `hs_bg_games_sync` (every 15 minutes; on production the system cron runner calls
   due events every minute) reads `/v1/battlegrounds/matches?complete=true&limit=100`
   through `Manacost_Koloda_API`, plus the next two pages (`offset`) while the feed has
   fewer than 300 games. Older history accumulates as new games arrive. The source publishes about 80–100 complete
   games a day; one run imports up to six (40-second budget), 24 an hour.
2. For each new match it reads the match JSON (hero, final board,
   `post_match.boardHistory`, `post_match.tavernTimings`) and downloads the replay ZIP.
3. `HS_BG_Games_Replay` streams `replay.xml` once: a purchase is a drag-to-buy play
   (`TB_BaconShop_DragBuy`, `TB_BaconShop_DragBuy_Spell`) at the player's tavern tier
   (tag 1377); a chronomal pick is a main-player choice whose source is the Black Market
   (`BG34_BlackMarket`). Counts were checked against `minionsBoughtOverTurn` on six real games.
   The hero power is the main player's most used `HERO_POWER` entity (CARDTYPE 10,
   CONTROLLER = the player); per-turn uses match `mainPlayerHeroPowersOverTurn` on a real game.
4. `HS_BG_Games_Summary` stores a compact record (about 7.5 KB) in the non-autoloaded
   option `hs_bg_games_feed` (newest 3000 games, 300 pages). The newest 100 stay in the
   original format. For older games the next normal save packs the tavern path and charts
   together as zlib-compressed JSON in a checksummed Base64 string. The feed keeps final boards,
   card IDs and chart versions readable without expanding the history. Detail views expand
   only the requested game, including games pinned in articles and the hero archive.
   Older records without a final turn stay readable in their original format.
   To reduce retention keep the decoder in place and lower MAX_GAMES. Reverting the decoder
   would hide packed charts and paths. The temporary replay archive is always
   deleted. Series version 2 adds hero power uses, freezes, triples, offered heroes and kills;
   battle results, face-offs and lobby positions from Firestone are not used (turns out of
   order and missing results on real games).
5. `HS_BG_Games_Catalog` keeps Russian names and base stats (golden variants included)
   in `hs_bg_games_catalog`, refreshed from `/api/v1/cards`, `/api/v1/timewarped-cards`
   and `/api/v1/heroes` at most 8 pages per run, once a day after a full cycle.
6. Games stored before the charts or with an older series version get their per-turn series
   from the match JSON (`backfill`, eight per run, no replay download). Hero power names come
   from the hero records of `/api/v1/heroes` (`hero_power.card`). Cards the library pages do not list
   (new timewarped cards) are looked up one by one, ten per run; misses are remembered for
   a week. Unknown timewarped hero powers are labelled «Хрономальная сила героя».
7. After new games or series are stored, WP Rocket copies of the feed are purged on the
   primary host and the mirror. Page views never call the provider.

The board on a tier is the last board snapshot inside that tier's turns. Minion tokens
follow `Zulut30/buildbgframe`: HearthSim Joust sprites (frame, golden frame, taunt,
divine shield, legendary dragon, deathrattle/venom/trigger icons) over an oval portrait
from `art.hearthstonejson.com/v1/256x/`, numbers in a digits-only subset of the Belwe
font already shipped with `koloda-content-shortcodes`. Art is cropped past the white margins
some HearthstoneJSON art has.

Hover, keyboard focus or a tap on a minion, chronomal card or purchase shows its rendered
card (`games.js`, `art.hearthstonejson.com/v1/bgs/latest/ruRU/256x/{id}.png`); golden
minions show their normal card through the catalog's golden variants. Other game assets:
tavern tier shields are copies of `wordpress/plugins/hs-tooltip/bg_icon/tier{N}.png`, the
rating crown is the Battlegrounds emblem from Hearthstone Wiki used as a mask, and a minion
type badge shows the reference minion Firestone uses for that type.

## Share picture

`HS_BG_Games_Share` serves `/battleground/games/{id}/share/` on `template_redirect`
(priority 1, before page caches buffer). A missing picture is drawn with GD
(`HS_BG_Games_Share_Image`, about 0.1–0.3 s with cached art) from the plugin's sprites,
bundled fonts (`assets/fonts`: Roboto subsets under the OFL, Belwe digits) and card art
fetched from `https://art.hearthstonejson.com/v1/256x/{id}.webp` (5-second timeout, 1 MB
cap, no redirects, a 15-second budget per picture, one drawing per picture at a time).
Pictures and art are kept in `wp-content/cache/hs-bg-games/`; a picture with missing art is
served but not kept. The import job removes files unused for 30 days. `HS_BG_GAMES_SHARE_ENABLED`
set to `false` in `wp-config.php` removes the download button, the `og:image` and the route.

## Operations

- First fill or a manual run (matches, catalog pages): `wp eval 'print_r( HS_BG_Games_Sync::run( 10, 25 ) );'`.
  Repeat to fill history faster than the cron does; each run stops after 40 seconds.
- Daily flow check: `wp eval '$f = HS_BG_Games_Sync::feed(); echo count( $f["games"] ), " games, newest ", wp_date( "j F H:i", $f["games"][0]["played_at"] ), "\n";'`.
- Switch off the page and the import without a deploy: `wp option update hs_bg_games_disabled 1`
  (the route falls back to WordPress and the cron event is cleared); delete the option to restore.
- Reset the stored feed: `wp option delete hs_bg_games_feed` (the next run refills it).
- The provider kill switch `MANACOST_KOLODA_API_ENABLED=false` stops all imports;
  the stored feed keeps rendering.

## Verification

```bash
python3 -m unittest tests.test_bg_games tests.test_koloda_api -v
bash ops/integration/bg-games.sh
```

The integration run seeds twelve games built from a real match and its parsed replay and an
article that embeds one, then checks both routes, titles, robots, minion layers, the hero
dropdown, the share picture and its download, the click and keyboard path from the feed to a
game page, the article embed, the editor shortcode button for a signed-in administrator,
320–1440 px layouts, pagination and 404 answers in the Newspaper theme.
