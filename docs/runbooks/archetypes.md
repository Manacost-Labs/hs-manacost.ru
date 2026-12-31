# Archetype statistics (`/archetypes/`)

Virtual pages of the MU-plugin `hs-archetypes`, built like the other statistics sections
(`hs-bg-heroes`, `hs-arena-class-tiers`): ladder statistics of Constructed archetypes, read through the
Koloda Data API and stored in WordPress. The pages never name a data source; they speak of the chosen
sample (rank bracket and period).

| URL | Page |
| --- | --- |
| `/archetypes/` | Standard list |
| `/archetypes/wild/` | Wild list |
| `/archetypes/<slug>/` | Standard archetype, e.g. `/archetypes/c-thun-druid/` |
| `/archetypes/wild/<slug>/` | Wild archetype, e.g. `/archetypes/wild/shadow-priest/` |

`wild`, `standard`, `page` and `feed` are reserved and are never archetype slugs (an archetype whose name
reduces to one of them gets `-deck` appended). Any other `/archetypes/...` path, an unknown slug, or a
retired archetype is a real 404, unless `/meta/` still counts it: a deck below 100 games has a short
`noindex` page there ([rare archetypes](meta.md#редкие-архетипы), filter `hs_archetypes_page_item`).
Old addresses `/standard/archetypes/`, `/standard/archetypes/wild/`,
`/standard/archetypes/(standard|wild)/<slug>/` and `?format=wild` move here with one 301 that keeps
`?class`. Slashless paths get a 301 to the slashed one.

Routing follows the virtual-page pattern: a `request` filter, `posts_pre_query` with no posts, and
`pre_handle_404` at priority **20**. On production, `url_to_postid()` maps `/archetypes/wild/` and some detail
slugs, such as `/archetypes/cthun-druid/`, to old attachments, and tagDiv would force a 404 at priority 10.
The SEO audit plugin's legacy 301 `/archetypes/` → `/hearthstone-top-decks/` (the old WordPress page) steps
aside while this section is on and comes back when it is switched off.

## What the pages show

**List.** It has:
- the category masthead (Brann for Standard, Elise for Wild), breadcrumbs and the update time;
- the Standard and Wild switch;
- rank brackets: all, Diamond 4–Legend, Legend, top Legend (`?rank=all|diamond|legend|top`), and
  periods: current patch, week, day (`?period=patch|week|day`), each as a compact segmented group
  (group names for screen readers only). Choices without data are not offered;
- a class filter of crests, the class name
  in the tooltip and for screen readers (`?class=<key>`);
- a search field (`?q=`, names and class names, Russian and English). The server prints every row and
  marks the non-matching ones `is-unmatched` (hidden by CSS), so a loaded search can be widened in place.
  Every filter, sort and format link of a search address carries `q` (only the «Показать все архетипы»
  of an empty search drops it), so rank, period, class and format changes keep the search with and
  without the script. The script filters as you type, reads `q` back from the address after every swap
  and keeps it in the address and the links; while the reader types during a swap, the typed text wins
  and moves into the new field (the focused field is read again right before the view is replaced). A class filter that leaves no found row shows «Ничего не найдено». Search addresses are `noindex, follow`; a blank `q` is the plain list;
- the table: each row has the archetype's signature card art with the class crest, then winrate,
  popularity with a bar, games, average turns and duration. It sorts in place by script, and without
  the script by the `?sort=` header links;
- links to related deck pages.

**Filters without page loads** (owner rule: a filter never reloads the page, motion is smooth, nothing
lags). Every filter is a plain link to a server-rendered address, so search engines and visitors without
JavaScript get full pages. `archetypes.js` enhances them:
- a class choice on a table that holds every class hides rows in place, with no request;
- other choices read the same address from this site (`fetch`, same origin, list paths only), parse only
  the masthead and `<main>` with `DOMParser`, swap the masthead, the switches and `.hs-arch-view`, and
  push the real URL. Back and forward swap in place too; the document title follows;
- only the title, masthead and `<main>` text of a view is kept in memory (16 views, 10 minutes); views
  are read ahead on hover or focus. Any new choice, including a class chosen in place, aborts the
  request in flight, so a late answer never overrides it. A view that takes over 150 ms dims
  (`.is-loading`, `aria-busy`) until its last changed part is in place;
- a swap is a queue of small jobs, one per frame and one frame callback at a time: parsing the answer;
  masthead facts; switches; bars (positions read a frame later, after the browser laid the switches
  out); title, history entry and counter; comparing the old and new view; each changed part of the view
  (class strip, table). A new choice (also back or forward) drops a queued swap that has not touched the
  page yet, and finishes one that has at once, without its title, history entry or page view. Only
  the choice still wanted may fall back to a full page load. Every frame of jobs leaves a `hs-arch:job`
  performance mark and every job a `hs-arch:<job>` measure; the browser report lists them per long frame. Unchanged parts and options stay in the page. The new rows take their place in one go and fade in over 180 ms (Web Animations),
  so nothing moves after the fact. A format switch fades the new masthead art in once decoded;
- one gold bar per option group slides to the chosen option. `prefers-reduced-motion` turns every
  transition and animation off;
- the browser keeps its own scroll restoration (`auto`); list history entries carry the scroll offset
  (refreshed at most once a second while scrolling and on leaving; a history call the browser refuses,
  as Safari does past about 100 calls in 30 s, never stops a swap), which an in-page back or forward
  restores after the swap. A `#fragment` change keeps the view, unless a newer view is still loading or
  half put in: then back or forward wins over it. A redirected answer is not swapped in; the browser
  loads its target (same origin) or the address asked for;
- a screen-reader status line reads the new table caption, also for a class chosen in place;
- Yandex Metrika, when loaded, gets a virtual page view per new history entry: `ym(id, 'hit', url)` for
  every counter of `Ya.Metrika2.counters()`. Back and forward send nothing. Google Analytics 4 is not
  called: its enhanced measurement counts history changes itself. The counter code lives outside this
  repository.
The browser suite checks: no page load (a window marker survives), URL, back and forward, the cache,
an aborted request, a class chosen during a slow request, the loading state, layout shift 0 also after a
slow answer, scroll after back from an archetype page and after an in-page back, a hash change, the
counter (no page view on back, none for a swap cut short by back), back during a slow newer choice, and
the long animation frames of six
swaps at 4x CPU. A frame is the swap's when archetypes.js ran in it, a job mark falls inside it, or it
has no scripts (rendering only) and starts after the click and within 50 ms of the last job mark. Every
such frame must have a `blockingDuration` of at most 10 ms: as that value already leaves out the first
50 ms of each task, no task of a swap, rendering included, may run longer than about 60 ms. The report
lists them with their script attribution (`swapFrames`, `otherFrames`). So the gate cannot pass blind,
each measured swap must leave at least seven job marks and its `parse` and `history` measures, and a
positive control (a job mark followed by 120 ms of work in one frame) must be seen as ours with more
than 10 ms blocking; the control stays out of the swap figures (`loafControl`, `swapMarks`). Also
reduced motion and the no-JavaScript links. It records `.artifacts/archetypes/video/filters.webm`.

The owner's rule: no explanatory or SEO prose in the page body. No intro paragraphs, how-to hints
or repeated counts. The body has only the H1, one subtitle line in the masthead, control labels,
column headers, data and real empty-state messages. SEO text lives in the title, description and schema.

**Archetype page.** Every section is printed only when it has data:
- a summary: games, winrate, popularity, turns and duration;
- winrate by rank and period;
- the masthead shows the archetype's signature card art (below);
- up to 40 validated, distinct builds by games played, six per page, in the deck
  feed's three views (filter `hs_decks_embed` of the decks plugin, `rows` + `wrap`). «Картинки», the
  first one, is the deck rendered by Deckview. «Плитки» is the feed card: name, class and format, winrate and games beside
  «Скопировать код», then the card list as card tiles. «Список» is the feed row: class crest, card
  portraits, mana curve, games, winrate, copy button. The switch is the feed's («Картинки»/«Плитки»/«Список»),
  one choice for every deck list of the site (`localStorage['hs-decks-view-v3']`,
  applied by an inline script before paint). The code field also serves visitors without the script.
  Builds are named «Самая популярная сборка», then by the two cards they have and the most popular build
  lacks («С картой …»). Without the decks plugin each build shows its name, a code field and the tiles;
- a mulligan guide (Standard): cards to keep and cards to replace, plus a sortable table. Every card is
  the site's card tile (`HS_Card_Tile` of `hs-card-tile`: cost in a rarity gem, Russian name over the
  tile art, self-hosted by the card library where it has the strip), the winrate change beside it. A tile opens the 512 px
  card in the site lightbox (`hs-manacost-lightbox`, enabled on these pages). Tile art that does not
  load (the card CDN is unreachable from some networks) is hidden, never a broken image. Cards seen in
  the opening hand fewer than max(20, 1% of the most kept card) times are hidden;
- matchups (Standard: class and archetype; Wild: archetype only):
  - against classes, a grid of crest cells tinted by distance from 50 % (`--hs-heat`), games in small
    print, sorted by winrate;
  - against archetypes (legend, current patch, from the matchup matrix), a sortable table with art,
    a tinted winrate and how often the opponent is met, a tally of favourable / even / hard matchups,
    twelve rows first and «Все матчапы (N)» unfolding the rest in place.
  The mulligan and class matchups carry one sample label, e.g. «Легенда · 7 дней · <date>»;
- inline-SVG winrate and popularity trends, with one point a day for up to 120 days;
- «Другие архетипы: <класс>»: up to eight archetypes of the class by popularity, as rows with art,
  winrate and popularity;
- Only imported builds appear here and on card details. The latter use the same two views,
  with links to archetypes. Local deck posts remain in the dedicated feed.
- under the related blocks: the archetype in the other format, when it has a page there, and «Все
  архетипы Стандарта / Вольного формата».

Embedded deck blocks carry `data-hs-decks-embed`: the feed script leaves them out of its paging, ads and
`deck_view` counts. The view switch toggles one class per block and nothing else (no fade of the whole
block, which made the browser repaint it as one layer); cards off screen stay unrendered
(`content-visibility: auto`), and the cards of a switched block are shown one per frame (`is-staged`,
`content-visibility: hidden` until its turn, holding the height of a card of the target view: about
1080 px for a feed card, 160 px for a feed row, 260 px for a row on phones), so no frame lays out the
whole grid at once. The click's own frame only changes the class; the first card follows in the next. Mana costs the card dictionary lacks come from the feed's card database
(filter `hs_decks_card_mana`).

**Deck cards everywhere** (feed, deck pages, archetype term pages): the «Об архетипе» box links to the
site's archetype page of the deck's format, with the archetype's art and name (filter
`hs_decks_archetype_page`, answered by `HS_Archetypes_Links::deck_page()` from the option
`hs_archetypes_lookup`: by archetype term, else by name within the class). Without a page there is no
box. A changed
lookup (compared in a fixed order, so the API's row order alone is no change) and switching the section
off or on fire `hs_archetypes_lookup_updated`, which makes the decks plugin rebuild its cached feed HTML.
A deploy that changes the deck card markup bumps `FEED_MARKUP_VERSION`; purge the WP Rocket copy of the
feed after the promote.
The transient keys for rendered feeds, filter results, archive HTML and deck links include the site
URL. Only anonymous requests read or populate shared feed HTML, including AJAX and archive wrappers.
Embedded decks require public visibility or permission to edit that deck. A password unlocks only
the single post. Check the same class on both hosts after warming either one. Internal deck links must stay on the
requested host, and canonical URLs must use the primary domain.

Lists with filters (rank, period, class, sort) are `noindex, follow` with the canonical on the plain list.
An archetype page with fewer than 1000 games is `noindex, follow` and stays out of the sitemap.
When an observed sample rises through that threshold, the saved `listed_at` records this transition.
The first import does not assign a historical crossing date. Check the same data modification time in
the XML and WebPage schema. The navigation, title and description use the sections actually rendered.

## Deck feed pagination

The public deck manager supplies the page count for clean class and catalogue routes through
`hs_decks_public_feed_pages`. If a selection fits the configured scan limit (600 by default),
the first page counts all visible results after filtering, including game and duplicate checks.
Larger searches retain the bounded scan and normal SQL pagination. When a page crosses the
scan limit, its filtered entries are followed by the remaining rows of that SQL page. For
16 cards per page, page 38 must include deck 601 and page 39 starts at 609 in an unfiltered feed.
The route caches only the
page count for anonymous visitors for two minutes, keyed by class, page size and deck cache
version. Check that the last link on page one has visible cards and the next page returns 404.

## Archive redirects

For a live mapping with an indexable destination,
`/deck-archetype/<term>/` redirects with HTTP 301 to the corresponding `/archetypes/`
detail URL, preferring Standard unless the request selects Wild. Feeds, unsupported formats
and terms with no eligible match keep their archive. When several archetypes in the selected
format share a term, the archive stays available regardless of provider order. On upgrade the
legacy lookup cannot redirect before the first sync rebuilds its eligible term list.

The archive supplies its public modes to `/sitemap-deck-archetypes.xml` through
`hs_decks_archetype_primary_modes`. The newest visible deck determines the default mode.
The feed excludes passwords, hidden and archived decks, and recorded game counts below
its threshold (10 by default). A zero count means statistics are unavailable.
An empty mode stays accessible with `noindex`. Terms without a public mode are omitted
from the sitemap, which is invalidated on a deck cache version change. IndexPilot's
`#decks` list comes from the first eight cards in the visible feed via
`hs_decks_archetype_schema_items`. Superseded versions are excluded. Check both
`hs_mode=standart` and `hs_mode=volnyj` against the page, including empty selections.

The `builds` and `site_decks` parameter pages use `noindex, follow` and canonicalise to the
clean detail URL.

Terms are matched by the `_hs_archetype_key` term meta, which equals the detector's normalised name.

## Data flow

1. WP-Cron `hs_archetypes_sync` runs hourly; the core data (catalogue, slices, details, card names) has
   a 40-second budget and is saved and purged first; matchups and art then run on their own 20-second
   budget, so they never starve the core data. The run is under the transient lock
   `hs_archetypes_sync_lock`. It calls `Manacost_Koloda_API::get()`:
   - `/v1/hsguru/archetypes?format=standard|wild&has_decks=1`: the catalogue with deck lists, paged
     100 at a time and at most 6 pages. Every page must carry the same `fetched_at`, or the import
     keeps the stored data. Archetypes with fewer than 100 games are left out. When the decks
     plugin is active, each catalogue code must match the game format and the supplied class,
     including when recovering a saved build. At equal provider time, the importer validates
     unconfirmed builds from older snapshots before keeping them. A code rejected for that
     archetype stays excluded from older windows and saved data for the rest of the pass.
     The importer discards the rejection list after the pass. Class-neutral archetypes such as
     Whizbang can contain validated builds for multiple heroes.
   - `/v1/hsguru/meta?format&rank&period`: all 24 rank × period slices;
   - `/v1/hsguru/archetypes/history?format&archetype` and, for Standard only,
     `/v1/hsguru/archetypes/analysis?format&archetype` (mulligan, card and class matchups; Wild
     answers 404). About 40 archetypes a run, never-imported first, then the most played; each is
     refreshed after 20 hours. The importer records the exact archetype and format with each
     analysis. It accepts dated samples with an explicit UTC offset, allowing up to five minutes
     of clock skew. It compares valid sample dates only when both identities match. This allows a correctly
     identified response to repair an older import that stored another archetype's statistics.
   - `/v1/constructed/decks` for eligible Standard archetypes missing catalogue builds. The import
     considers at most ten candidates by English name and checks the archetype, hero class, format,
     date and decoded deck before displaying an example. The example expires after seven days and
     carries its own date without any claim about games or winrate. Pages showing an example
     send no-cache headers and bypass WP Rocket until the example expires or a catalogue build
     replaces it. No provider lookup runs on page views;
   - `/api/v1/constructed-cards/by-dbf/<dbf>`: the Russian card name, cost and rarity for deck lists
     and the mulligan. 150 cards a run. A card the library does not know is retried after a day
     (transient `hs_archetypes_card_misses`). Before any request, cards that are missing or have only an
     English name are filled from the site card tooltip dictionary (`hs_smart_tooltip_get_dictionary()`,
     keyed by dbf and card id), which also covers names the API lacks (e.g. «Озарение»). Pages fall
     back to the same dictionary, so a Latin-only name is shown only when no Russian name exists;
   - `/datasets/hsguru_matchups_legend` and `/datasets/hsguru_matchups_wild_legend`: the archetype ×
     archetype winrate matrix (headers, a popularity row, then «winrate, archetype, cells…»). Refreshed
     after 50 minutes; a broken, short or older matrix keeps the stored one.

   **Signature art** (`HS_Archetypes_Assets`): one shared assignment for Standard and Wild. Prefer defining cards
   from the actual builds, recurring cards and cards uncommon in other archetypes. Opening-hand
   statistics supplement incomplete dictionaries. Core and Vanilla reprints share an art key.
   A constrained archetype can move another to a free alternative. An archetype left without
   a card, usually for lack of builds and statistics, repeats the art of its other format, or of the legendary card its name carries
   («И'Шарадж Охотник»). Without builds in the catalogue the card lists of our own deck feed help
   (filter `hs_morph_archetype_cards`, empty until a provider of deck archetypes is installed), then the art of the base archetype. Without any of these the tables show the
   hero of the class; a bare crest means the class itself is unknown. The masthead clips padded edges inside the shared category fade.
   Each card's 512 px art is downloaded once from `art.hearthstonejson.com/v1/512x/<id>.jpg`
   (12 a run; the attempt is recorded before the download, a failure is retried after a day; JPEG only,
   64–1024 px a side), cropped square and stored in
   `uploads/hs-archetypes/art/<id>-128|256|512.webp` and `.avif` when the image editor writes AVIF. Pages
   serve it from the site with `?ver=<download time>`; it never goes through the rate-limited image
   proxy. Files stored before the 256 px width get it from the 512 px one, 40 a run, the follow-up job goes on until none is left (`tile` in the index; `tried` is a failed attempt, repeated after a day). The lists and `/meta/` are cleared once, after the last batch. Files and misses of cards no archetype
   uses any more are kept for a day (`gone` in the index; cached feed HTML may still show them) and
   then deleted. A sync that adds or changes art fires `hs_archetypes_lookup_updated`, so the feed's
   cached «Об архетипе» boxes are rebuilt with the new files.

   When work is left over (details, card names or art), the single event `hs_archetypes_sync_more` runs
   again 180 s later. A run reports `updated`, `details`, `cards`, `backlog`, `art`, `art_left` and
   `elapsed`. With the site card dictionary a first fill often finishes in one run.
2. Russian archetype names come from the decks plugin's dictionary
   (`Unified_HS_Archetype_Translations::lookup()`, option `unified_hs_archetype_dictionary`). A name the
   dictionary does not know stays in English.
3. Storage. Every option has autoload off:
   - `hs_archetypes_index`: format patch and update time, list fields of every archetype, and the number
     of rows of every slice. Routing, 404s, lists, SEO and the sitemap read it; an unknown slug reads
     nothing else;
   - `hs_archetypes_s_<format>_<rank>_<period>`: the numbers of one slice, read by the list showing it
     and by archetype pages (rank table);
   - `hs_archetypes_k_s_<slug>` and `hs_archetypes_k_w_<slug>`: decks and the site term, read by that
     archetype's page only;
   - `hs_archetypes_d_s_<slug>` and `hs_archetypes_d_w_<slug>`: per-archetype history and analysis;
   - `hs_archetypes_state`: detail refresh times, read by the import only;
   - `hs_archetypes_cards`: the card dictionary;
   - `hs_archetypes_terms`: term id → archetype, for the term-page link;
   - `hs_archetypes_lookup`: per format, term id and name key → slug, with name and class, for the
     «Об архетипе» box of deck cards; checked every run, written only on change;
   - `hs_archetypes_m_standard`, `hs_archetypes_m_wild`: per format the opponent shares and the
     archetypes with a stored row (`HS_Archetypes_Matchups`);
   - `hs_archetypes_m_<format>_<slug>`: one archetype's matchup row (archetypes with a page only), the
     only matchup data an archetype page reads; rows of archetypes that leave the catalogue are deleted.
     A matrix stored before this split still serves its rows until the next import;
   - `hs_archetypes_art`: signature card per archetype, stored files and failed downloads, read by lists
     and archetype pages (row art, masthead).

   An option whose value did not change is not written again. Deck and detail options of archetypes
   that left the catalogue are deleted. A slice that comes back empty counts as a failed import: the
   stored slice is kept until the provider answers with rows again.
4. After an import that changed something, the section's own paths are purged from WP Rocket on
   `hs-manacost.ru` and `hs-manacost.com`: all of them for list changes, only the changed archetype pages
   for a changed matchup row, the archetype page and its list for new art. Page views never call the API.

The Data API collects the statistics upstream (see the API repository `Manacost-Labs/api.kolodahearthstone.com`).

## SEO

- Own titles and data-driven descriptions (≤ 170 characters). Canonicals have no query string.
- The default list and the archetype pages are `og:url`.
- The IndexPilot graph gets:
  - a `BreadcrumbList` matching the visible crumbs (Главная → Колоды → Архетипы → [Вольный формат] →
    archetype);
  - on lists, a `CollectionPage` with an `ItemList` of the ten most played archetypes;
  - on archetype pages, a `WebPage` about the archetype;
  - `dateModified` from the data time.
- AIOSEO (staging) and `wp_robots` get the same robots rule. On a site hidden from search engines
  (`blog_public=0`, staging) the robots are left alone, so they stay `noindex, nofollow`.
- `/sitemap-archetypes.xml` lists both lists and the indexable archetype pages. `robots.txt` names it
  at priority 10010 on the public primary host only: not on the mirror, not on staging, not while the
  section is off.
- Menu: Колоды → Мета → «Архетипы», hidden while the section is off.

## Morph names

The hourly catalogue hook checks the main commit of Manacost-Labs/Morph. Only a new
commit triggers downloads of both files under data/names at that SHA. The last
complete pair lives in the non-autoloaded option `hs_archetypes_morph_names` with
`sha` and `updated`. Before the first success the site reads the packaged JSON.
Malformed files or the loss of more than 10% of either dictionary retain the old pair.
Check `hs_archetypes_morph_result` for the outcome. The option
`hs_archetypes_morph_disabled` pauses downloads when set to 1.

The display layer combines Standard and Wild in that order. The catalogue, guides,
meta, matchups, radar and linked decks keep stable URLs even when names coincide.
Imports, term assignments and manually authored titles retain their own identities.
A change purges both formats and guide pages on both hosts. Individual library
and player pages pick up the labels when their cached HTML expires.

## Operations

- Switch the section off without a deploy: `wp option update hs_archetypes_disabled 1`.
  - Every `/archetypes/` path answers 404 and `/archetypes/` goes back to its old 301.
  - The menu item, the sitemap and the term-page link disappear.
  - The cron jobs remove themselves on their next run.
  - The switch is read only on `/archetypes` and `/standard/archetypes` requests.
  - Switch back on with `wp option delete hs_archetypes_disabled`.
- Import now: `wp eval 'print_r( HS_Archetypes_Sync::run() );'`. It prints `updated`, `unchanged`,
  `failed`, `details`, `cards`, `backlog` and `skipped` (`locked`, `disabled`).
- Inspect: `wp eval 'foreach ( array( "standard", "wild" ) as $f ) { echo $f, " ", count( HS_Archetypes_Data::items( $f ) ), "\n"; }'`.
- `MANACOST_KOLODA_API_ENABLED=false` stops the import. The pages keep serving the stored data.
- After the first deploy, purge `/archetypes/` on the reverse proxies and edges. Until now that path
  answered a 301 to `/hearthstone-top-decks/`, and edges may keep it.

## Checks

```bash
python3 -m unittest tests.test_archetypes tests.test_koloda_api tests.test_site_header tests.test_seo_audit_fixes -v
WP_TEST_PORT=<free port> bash ops/integration/archetypes.sh   # disposable WordPress + Newspaper + Playwright
python3 .agents/skills/hearthpulse-page-port/scripts/audit_port_page.py \
  --url https://hs-manacost.ru/archetypes/ --expect-canonical https://hs-manacost.ru/archetypes/
PLAYWRIGHT_EXECUTABLE_PATH=/usr/bin/chromium ./ops/smoke-check.sh ci
```

The integration run (browser parts `swaps`, `detail`, `browser` and `search` in `tests/archetypes/`, one by one locally,
four at once in pull requests):
- imports the fixtures through the real client;
- drives the format switch, rank switch, class filter, search, sorting (mouse and keyboard), detail
  navigation, search after loads and swaps, code copy, the two deck views and their remembered choice,
  the card tiles and the site lightbox, tile art blocked on a touch phone, no feed
  `deck_view` from embedded decks, the matchup order, unfolding and sorting, the related blocks and the
  «Об архетипе» box on a site deck page (no HearthPulse links);
- seeds Russian archetype names and installs the ru_RU core pack, so dates read «14 декабря»;
- serves signature art from a generated JPEG (the real webp/avif conversion) and drops one API card
  name, so the site dictionary must supply «Озарение»;
- checks 320–1440 px, the dark theme, the 404s and the legacy 301s;
- repeats the pages on a hidden site;
- measures frames in a container of its own with two CPUs (`tests/archetypes/perf.mjs`, as the card
  library's): every deck view switch at 4× CPU throttling (`HS_PERF_CPU`) and the lightbox open at 1×
  leave no long animation frame of their own with more than 10 ms blocking in the median of three
  rounds; a 20× run of the switch must show such frames (positive control). The swap gate of
  `swaps.mjs` measures every view at least twice in the container of the browser parts (one CPU where time
  is judged) and fails when each of its swaps is slow. GitHub uses 2× instead of 4×. Pull requests record these times
  without judging them (`HS_TIME_BUDGETS=report`, see [ci-release.md](../operations/ci-release.md)).
  The lightbox's open forces one style pass of the whole page (`showModal`), about 50–90 ms
  at 4×: a cost of the shared `hs-manacost-lightbox`, not of these pages.

It stores screenshots, the raw HTML and the report in `.artifacts/archetypes/`.

## Known gaps

- Wild has no mulligan or class matchup data, because the API answers 404. Those parts are left out;
  Wild archetype matchups come from the Wild matrix.
- The matchup matrix is the legend bracket of the current patch only; it does not follow the rank and
  period of the archetype page's other sections.
- A retired archetype's page answers 404 as soon as it leaves the catalogue.

## Rollback

Revert the commit through the [CI and production workflow](../operations/ci-release.md), or switch the section off first. The leftover
options and cron events are harmless. Remove them with:
- `wp option list --search='hs_archetypes_*' --field=option_name | xargs -n1 wp option delete`;
- `wp cron event delete hs_archetypes_sync`;
- the art files: `uploads/hs-archetypes/art/`.
