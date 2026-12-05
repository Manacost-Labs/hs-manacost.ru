# Battlegrounds games feed

`wordpress/mu-plugins/hs-bg-games.php` serves two kinds of pages:

- `/battleground/games/` — a feed of recent complete Battlegrounds games: the hero with
  rating and minion type badges, the final board on a transparent background and the
  chronomal (timewarped) picks as art tiles. Ten games per page
  (`/battleground/games/page/N/`, `noindex, follow`); the first page keeps the site's
  robots with a self canonical. The «Путь к столу» button opens the game page.
- `/battleground/games/{first 8 characters of the review id}/` — the game page:
  chronomal picks as rendered cards, the final board and the path to it: tavern tier
  shields lead to every tier, each with its board, chronomal picks and purchases as
  round portraits with copies; plus a link to the Firestone replay. Game pages are `noindex, follow` because a game leaves the stored window
  (newest 60) after a few days; afterwards its URL answers 404.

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
6. After new games are stored, WP Rocket copies of the feed are purged on the primary
   host and the mirror. Page views never call the provider.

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
