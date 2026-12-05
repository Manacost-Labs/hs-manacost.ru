# Battlegrounds games feed

`wordpress/mu-plugins/hs-bg-games.php` serves two kinds of pages:

- `/battleground/games/` — a masthead over Battlegrounds art with the archive size,
  filters by hero, minion type and rating (plain links `?hero=…&type=…&rating=…` with
  counts; filtered selections are `noindex, follow` with the canonical on the feed), and
  game cards: hero with rating and minion type badges, the final board on a transparent
  background and the chronomal picks. Ten games per page (`/page/N/`, `noindex, follow`).
- `/battleground/games/{first 8 characters of the review id}/` — the game page: jump links,
  the final board, chronomal picks as rendered cards, «Статистика партии» (rating change,
  final strength, purchases, rerolls, best streak and four charts with table views:
  board strength on a log axis with tavern upgrades, health and armor of all eight heroes,
  purchases/sales/rerolls per turn, minions that dealt the most damage) and the path by
  tavern tier. Game pages are `noindex, follow`; a game leaves the stored window (newest 60)
  after a few days and its URL then answers 404.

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

Only games with a real final board are shown: the last board snapshot must be from the
last or second-to-last turn and the board must total at least 500 attack plus health.
Archives that stopped recording boards early are skipped for good before their replay is
downloaded; already stored ones are hidden when the feed is read.

## Data flow

1. WP-Cron `hs_bg_games_sync` (every 15 minutes) reads
   `/v1/battlegrounds/matches?complete=true&limit=30` through `Manacost_Koloda_API`.
2. For at most three new matches per run it reads the match JSON (hero, final board,
   `post_match.boardHistory`, `post_match.tavernTimings`) and downloads the replay ZIP.
3. `HS_BG_Games_Replay` streams `replay.xml` once: a purchase is a drag-to-buy play
   (`TB_BaconShop_DragBuy`, `TB_BaconShop_DragBuy_Spell`) at the player's tavern tier
   (tag 1377); a chronomal pick is a main-player choice whose source is the Black Market
   (`BG34_BlackMarket`). Counts were checked against `minionsBoughtOverTurn` on six real games.
4. `HS_BG_Games_Summary` stores a compact record (about 6 KB) in the non-autoloaded
   option `hs_bg_games_feed` (newest 60 games). The temporary archive is always deleted.
5. `HS_BG_Games_Catalog` keeps Russian names and base stats (golden variants included)
   in `hs_bg_games_catalog`, refreshed from `/api/v1/cards`, `/api/v1/timewarped-cards`
   and `/api/v1/heroes` at most 8 pages per run, once a day after a full cycle.
6. Games stored before the charts get their per-turn series from the match JSON
   (`backfill`, eight per run, no replay download). Cards the library pages do not list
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

## Operations

- First fill or a manual run (matches, catalog pages): `wp eval 'print_r( HS_BG_Games_Sync::run( 10, 25 ) );'`.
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

The integration run seeds twelve games built from a real match and its parsed replay,
then checks both routes, titles, robots, minion layers, the click and keyboard path from
the feed to a game page, 320–1440 px layouts, pagination and 404 answers in the Newspaper theme.
