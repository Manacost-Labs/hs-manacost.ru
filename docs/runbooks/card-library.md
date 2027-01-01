# Card library (`/library/`)

Virtual pages of the MU-plugin `hs-card-library`, built like `/battleground/heroes/`: one card library
with three modes switched by a tab row under the category header — «Стандарт», «Вольный», «Поля
сражений». Data comes from the Koloda Data API through `Manacost_Koloda_API`; page views never call
the provider. The pages name no data source and carry no explanatory prose: the header (H1 and a
line of facts), controls, column headers, data and real empty states only. SEO text lives in the
title, description and schema.

## Card detail layout and load

Keep useful data together. Art, variants and tokens share one wrapping gallery. Avoid
empty columns, fixed-height rows and internal IDs as substitutes for missing pictures.
Keep artwork off the card face. Group original art, effects, audio and history in disclosures. Check short and long galleries
with failed images as well as a warm cache. Audio uses native controls with preload disabled.

The existing art cron processes one viewed card per pass for localized token names,
effects and alternate art. Its queue holds up to 120 cards. Successful entries refresh
after seven days. Failed refreshes retain prior data and back off for six hours.
The archetype importer builds a partitioned card-to-deck index from decoded deck lists.
A card page reads one partition and shows up to four builds ranked by games.

## Addresses

| Address | Page |
| --- | --- |
| `/library/` | Standard cards: grid or table, 48 per page |
| `/library/wild/` | Wild cards |
| `/library/<en-name>-<dbf>/` | Card page, one per constructed card (e.g. `/library/ebyssian-122871/`) |
| `/library/battlegrounds/` | Battlegrounds overview |
| `/library/battlegrounds/<kind>/` | `minions`, `spells`, `trinkets`, `anomalies`, `quests`, `rewards`, `darkmoon-prizes` |
| `/library/battlegrounds/<kind>/<en-name>-<dbf>/` | Battlegrounds card page |
| `/sitemap-library.xml` | Own sitemap |

301 redirects (query string kept): `/library/standard/` → `/library/`; `/library/{standard,wild}/<slug>/`,
`/library/<CARD_ID>/` (e.g. `CATA_553`), a bare or renamed `…-<dbf>/` → the card page; a Battlegrounds
card under a stale slug → its page; missing trailing slash → with slash. Unknown cards and kinds are
not claimed, so WordPress answers 404.

A constructed card has one page whatever its format: the address survives rotation from Standard to
Wild and the Standard and Wild lists link to the same page. Card slugs always end in `-<digits>`, so
they never collide with the reserved segments `wild`, `standard` and `battlegrounds`.

On production `url_to_postid()` resolves `/library/standard/`, `/library/wild/` and
`/library/battlegrounds/` to old attachments. The `request` filter claims `/library*` before the main
query, `posts_pre_query` returns no posts and `pre_handle_404` runs at priority 20, after Newspaper's
handler, which would force a 404 on an attachment hit. The integration setup recreates the trap
(a `library` page with attachments `standard`, `wild`, `battlegrounds`).

## Page contents

- Constructed lists: search over Russian and English names and the card text, class, type, rarity,
  set and sort selects (popularity, winrate, games, mana, name), statistics rank (legend, diamond),
  a mana link row, grid/table switch, pagination with `rel=prev/next`. Fields at their default stay
  out of the address. Without JavaScript the «Показать» button submits the GET form.
- Card page: art, text with bold/italic marks, facts, flavor, deck statistics (Standard and Wild
  columns, legend or diamond), similar cards of the same class and type, links to class decks,
  class cards, set cards, the set tag and the library. Win rates show only from 100 plays; rows
  empty in every column are left out.
- Card pages show no database numbers, statuses or list controls: a fact stays only when a player can use it.
  A generic picture label («Связанная карта») is hidden until the card's own name is known.
- Battlegrounds: kind tabs, tier-grouped grids («Таверна N»), local tribe icons and tier medals, a trinket-group select
  and pool/archive links. Minions show average place and impact (place without minus place with,
  positive is better), trinkets show pick rate. A sort is offered only when its statistic has values.
- Empty states: before the first import a short «обновляется» line and no filters or grid; a filter
  that finds nothing shows «Таких карт нет» with a reset link. The «Найдено N» line appears only on a
  filtered list (the header already counts the whole list).

Speed: the first four images are eager with `fetchpriority="high"` and `data-no-lazy`; the rest use
native `loading="lazy"` (`rocket_use_native_lazyload_images`). The grid uses versioned Manacost WebP
where available (see Card art). Only the constructed detail page loads versions.js and reads
/v1/cards/{id}. It keeps the initial image on failure. Full images and WebM require interaction. CSS and
JS load only on library pages (`library.css`, deferred `library.js`, excluded from RUCSS/delay JS by
path).

The sticky bar keeps the search visible on small screens. Left/Right move between tabs and Escape
clears search. Each active choice has a removal link. A 3–6 column preference (`hscl-columns`) is
applied before paint. The slider follows the grid limit (4 at 768–1023 px, 5 at 1024–1150 px,
6 above that). Below 768 px the grid has 3 columns (2 below 360 px) and no slider. The article
tooltip uses the visible grid art or a
local/direct full card for tiles. Overview links open their category directly, and large detail images
have no preview. Touch opens the lightbox on zoom links. Other cards preview on the
first tap and follow the link on the second (a Battlegrounds minion opens the comparison described below). The current list order stays in the tab (`hscl-order`).
Adjacent pages load only at list boundaries. Direct visits browse the same class or Battlegrounds pool.

Without reloads (`hs-soft-nav` requests and `library.js` incremental rendering): filters, search, the mana/tier/pool rows, grid/table, pages, the
Standard/Wild/Battlegrounds tabs, the Battlegrounds kind tabs and the card page's rank switch fetch the
same server-rendered address and swap only what changed. Containers on the way to the list and to the
focused field are walked, and their children are matched by tag and class (form fields also by their
control's name). A part that appears or disappears
(page links, the reset link) is inserted or removed alone; the form stays in place. The page markup is wrapped in `#hscl-root`
(`display: contents`) with an end marker, so the script parses only that slice; the list is in
`#hscl-results`. The address (`pushState`), title and Back/Forward follow; the browser keeps
`scrollRestoration = auto`, so Back from a card page lands where the list was.
- A select chosen with the mouse applies at once; arrow keys in a select apply after 700 ms of quiet or
  when the focus leaves, never once per key (WCAG 3.2.2). Search applies 250 ms after typing stops,
  Enter at once. The «Показать» button is hidden with the script.
- A new choice aborts the request in flight; a slower older answer is dropped. Back or Forward to the list
  on screen also drops the pending request. An answer that has arrived stays cached. The same address again
  (a double click, Enter during a pending search) keeps the one request. Changing a filter and changing
  it back while the answer is pending cancels the request and swaps nothing. Each request owns its
  abort signal, and an aborted or failed request leaves the memory cache at once. An answer redirected
  outside `/library/` is not swapped: the browser navigates to it normally. Answers are kept in memory
  (24 addresses, 10 minutes), the page itself included; hovering or focusing a tab prefetches it.
- Search keeps one history entry per search: the first swap pushes, later swaps while typing replace
  it. IME input applies on `compositionend`.
- The swapped parts fade in over 180 ms, the tab's gold bar slides over 200 ms, an answer slower than
  120 ms dims the old list under a gold progress line (`aria-busy`); `prefers-reduced-motion` turns all
  of it off. The results list keeps its height until the next input, so the related links and footer below
  it do not jump (CLS 0 in the
  tests, also with a 1.2 s answer). Parsing, the swap, the address update and painting run in
  separate tasks. A long list swaps in its first 8 cards or rows; the rest follow 8 per rendered frame; a hidden tab,
  which renders nothing, gets the whole rest in one task. The controls and the results are patched in
  two tasks. The results height is read once when the answer arrives, in a task of its own; no observer
  runs during the swap. Only the current swap releases the height hold, after the frame that shows the
  complete list; the swap ends one frame after that. The page
  links come after the last list of the part is complete; the status line is read from the new page
  before it is inserted, so it still names the page. When the focus was in the page links, it goes to the
  current page in the new ones, unless it has moved elsewhere meanwhile. Back/Forward swaps the whole list so the scroll position can be
  restored. Cards below the fold use `content-visibility: auto` with a placeholder height of 295 px
  (235 px under 768 px). The address update runs in its own task: `pushState` restyles every link,
  about 15 ms at 4×. A newer request holds it back: a cancelled request writes it, Back/Forward drops it. The scroll
  position is saved only into the entry of the list on screen. History calls sit in `try`, because Safari throws when they are rate-limited.
  The frame budget (`tests/card-library/perf.mjs`) runs in a container of its own with two CPUs where the time is
  judged (nightly, manual and local runs): under a one-CPU quota the browser's own threads stall the main thread at
  random. Pull requests, main and `--functional` run it beside the other parts and only record the time. It observes
  long animation frames at a 4× CPU slowdown (`HS_PERF_CPU` sets another rate, 2× on GitHub): per swap, at most 50 ms of
  `library.js` script, at most 15 ms of forced style and layout, and no frame blocking more than 10 ms. The gate also checks that the browser reports long animation
  frames, and that a control swap at 20× is attributed to `library.js`.
  Raw long tasks are only reported (`perf.json` → `frames`), because they also hold rendering time.
- A polite status outside the swapped markup (`#hscl-live`) reads the «Найдено N» line or the new
  heading. If the page has a Yandex Metrika counter (`yaCounterNNN`), each swap is sent to it as a
  page view. `gtag` and `plausible` are not called: both already count history changes. Umami, LiveInternet and
  the ad places know only loaded documents, so a swap that leads to another path also sends `hs:pageview` with
  `detail: { url, referrer }` to `document`. Each of them listens in its own file: `umami-views.php`,
  `manacost-performance-optimizer.php` (after the usual four seconds) and `hs-manacost-ad-slots/public.js` (under
  the usual two-minute limit). Another page, order or filter of the same list stays one view for them.
- The title, description, canonical and robots follow the address (`hsSoftNav.syncMeta`). The schema is not
  swapped: crawlers do not run the script, and every address renders in full on the server.

### Cards in place

Any plain library link without a target, hash or download (a card, «Предыдущая» / «Следующая», a crumb, a
similar card) opens the same way. A modified click, a failed request and an answer outside `/library/` stay
ordinary navigation.

- A link is fetched on press, or after the pointer or the focus has rested on it for 150 ms, together with the card's
  main picture (not on touch and not with data saving). At most 12 such pages a minute may stay unopened, and a failed
  one stops them for a minute: nginx lets one reader take 60 library pages a minute, 20 on the mirror. Speculation
  rules skip `/library/*` on library pages, because a prerendered document would be thrown away.
- Lists do not load the files of a card page (deck styles and script, `versions.js`). The server names them in
  `data-hscl-files` on `#hscl-root`. Styles are added before the swap and hold it for 1.5 s at most; scripts run
  after it, once per tab. A script that must work on every card listens to `hscl:navigated`.
- The old page stays readable while the answer is on its way. A gold line at the top of the window appears
  after 150 ms. There is no fade and no skeleton over it. A card picture that has not come yet shows the shape of a
  card (`data-hs-skeleton="card"`); the pictures both pages share are kept as they are.
- The new page starts at its banner and the focus goes to its heading. A step between neighbours keeps the
  scroll position and the focus on the same link. Back returns to the scroll position and to the card the reader
  opened. Every step sends one page view.
- A list the visit started on is kept for Back as it is. A card page is not: by then it holds players and
  switches whose copy would be dead, so Back asks the server for it again.

### Minion comparison

`#hscl-compare` is one panel per page. It is built on the first use, refilled for every minion and leaves the
document when it closes, so opening costs no new markup or styles.

- After the first pointer movement the 256 px golden pictures of the minions on screen are loaded in the
  background, four at a time. Only the 40 cards seen last wait in the queue. Touch, data saving and «Подсказки: выкл» turn it off.
- The panel opens with the picture the grid already has. The 512 px versions replace the small ones on dense
  screens after the pointer has stayed for 80 ms, so a quick pass over the grid requests nothing extra.
- The panel is a plain page surface with a thin border: no artwork behind it, no shadow, no second box
  around the numbers.

Reads per page (real catalog of 6,502 cards, measured on the integration stack): Standard list about
0.9 MB of options, Wild list 3.9 MB (every card), a card page about 0.5 MB (index, its chunk and
texts, its class chunks for related cards, one statistics part per format), a Wild neutral card
1.7 MB, an unknown `-<dbf>` address only the manifest and index (85 KB), a junk slug nothing.

Dark theme: own tokens under `html[data-hs-theme="dark"] #hs-card-library` with translucent fills.
The button gold is `#d6a03a` there: the site's dark script repaints opaque fills lighter than
luminance .45 and `#e2ac40` sits just above it.

## SEO and indexing

- Indexable: the clean landings (`/library/`, `/library/wild/`, `/library/battlegrounds/`, each kind)
  once they have data, and card pages with text or games played.
- Pages of a clean list (`?page=2` and further) are indexable too, like the pages of categories and tags on the site: own
  canonical, title («… — страница 2») and description, and the schema lists the cards of that page. They
  used to be `noindex` with the canonical on page 1, two signals that contradict each other, and the cards
  behind them had no indexable list leading to them. They stay out of the sitemap.
- Long lists link to the middle of each gap in the page numbers. Clean Battlegrounds lists
  also link to a selection of archived effects. Archived cards link to nearby names in
  alphabetical order so discovery works with JavaScript off and the archive filter stays optional.
- `noindex, follow` (meta robots and `X-Robots-Tag`) with the canonical on the clean path: any filter,
  search, sort, view, rank or archive state, with or without a page number; a page past the end of the list; vanilla cards without
  statistics; every page before the first import.
- A card's title and description give the English name next to the Russian one when it fits, and the schema has it in
  `alternateName`: players search for both.
- Own title (≤ 65 characters with « | Манакост») and description (≤ 165) per page; social tags
  rewritten in the buffered head; `og:url` added when the SEO plugin leaves it out.
- IndexPilot graph (`indexpilot_schema_graph`): `BreadcrumbList` matching the visible crumbs,
  `ImageObject`, an `ItemList` of the first ten cards of the shown page (lists) or a `Thing` (card URL, name, description and the same preview as Open Graph and Twitter; refresh `render-heights.json` with both render indexes via `tests/card-library/render-index.py`, or the existing cover is used for unknown versions), web page URL, name and description.
- Omit `dateModified` and XML `lastmod` until the source can identify a meaningful change
  to the individual page. Catalog and statistics import times apply to entire snapshots.
- `/sitemap-library.xml` lists every indexable address (no query strings) and is added to
  `robots.txt` at priority 10010 on the public primary host only; the `.com` mirror and staging do
  not advertise it.

## Data flow

1. WP-Cron `hs_card_library_sync` (hourly; 40-second budget). One run at a time: the lock is the
   option `hs_card_library_sync_lock`, taken with one `INSERT IGNORE` and released by the run that
   holds its token; a lock older than 300 seconds (a crashed run) is taken over. In the integration
   stacks `DISABLE_WP_CRON` is set, so no request ever runs the import there.
   - every 3 hours the statistics, one dataset at a time:
     `/datasets/hsreplay_cards_{,wild_}{legend,diamond}_{1d,3d,7d,patch}` (1–5 MB each; the shared client allows
     12 MB for exactly these keys, with a 20-second timeout, never caches them as a transient and
     reports `koloda_too_large` above the cap), `/v1/bg/minions`, `/api/bg/trinkets`. A failed,
     mislabelled, implausible or older answer keeps the stored slice;
   - once a day the catalog, paged at 100 rows: constructed collectible cards (`format=wild`, about
     66 pages), Battlegrounds minions and spells (pool and archive) and the five libraries. The job
     state (position, chunk list, indexes) lives in `hs_card_library_build`; while it is unfinished
     the single event `hs_card_library_sync_continue` runs the next step 2 minutes later. Each page
     is written straight into new chunk options, so no step holds the whole catalog. A failed page
     stops the step and is retried on the next one; a job older than two days, or one whose chunk
     write fails, is dropped together with its chunks.
   - Between pages and datasets the request's in-memory cache copies are released. Measured on the
     real catalog: a pass peaks about 35 MB above the WordPress baseline (the Wild diamond dataset
     decode), 95 MB in total under WP-CLI with the theme loaded.
2. A finished catalog replaces the stored one only with ≥ 1000 cards, ≥ 300 Standard cards and
   ≥ 90 % of the previous count; each Battlegrounds kind only when non-empty and ≥ 80 % of its
   previous count. Before the commit every chunk is trimmed to the rows the job state lists (a step
   that died before saving its state may have written more; the chunks are read one at a time and the
   request's in-memory option copies are released after each). A rebuild the stored manifest already
   points at (published by a pass whose state was not saved) is not committed again. The commit
   switches the manifest in one
   write; the previous chunks and indexes are recorded in `hs_card_library_build` as `retired` and
   removed by the first pass at least five minutes later (`RETIRE_DELAY`), so a request that read
   the old manifest still finds its chunks, and the pages are purged again after the removal. A
   completed rebuild also sweeps generation options (`hs_card_library_[cb]<hex>_<n>`, `…ci/cd/bi<hex>`,
   statistics parts) that neither a manifest nor the retired list references.
3. Non-autoloaded options, each at most 768 KB (`HS_Card_Library_Store::MAX_BYTES`; the largest real
   one is about 200 KB):
   - `hs_card_library_cards`: manifest of the constructed catalog (counts, chunk list, index names);
     chunks `hs_card_library_c<build>_<n>` of at most 250 cards, one partition per format group and
     class, with texts in `…_t` and folded search texts in `…_s`; `hs_card_library_ci<build>`
     (dbf → chunk) and `hs_card_library_cd<build>` (card id → dbf).
   - `hs_card_library_bg`: the same for Battlegrounds, partitioned by kind (`hs_card_library_b…`,
     index `hs_card_library_bi<build>`); `hs_card_library_bg_stats`.
   - `hs_card_library_stats`: manifest of the statistics slices; each slice in four parts
     `hs_card_library_stats_<format>_<rank>_<gen>_<0…3>` split by dbf. A refresh writes a new `gen`
     beside the published one and points the manifest at it; when any part or the manifest is
     refused, the new parts are removed and the old generation stays. Replaced parts are retired
     like chunks.
   - `hs_card_library_build`: the import state.
4. Every write is confirmed (`update_option` result, then a read-back); an oversized or refused write
   is reported. The result of each pass (`stats`, `pages`, `failed`, `completed`, `skipped`,
   `errors`, `memory` = peak bytes) goes to the action `hs_card_library_sync_result`, and any errors
   also to the PHP error log as `hs-card-library import: …`.
5. A change purges `/library/` (the whole cached folder) from WP Rocket on the primary host and the
   mirror.

## Operations

- Disable without a deploy: `wp option update hs_card_library_disabled 1` — the routes stop matching
  (404), the menu entries disappear, the cache is purged and the jobs remove themselves on their next
  run. Re-enable with `wp option delete hs_card_library_disabled`.
- Import now (repeat until `completed` is true): `wp eval 'print_r( HS_Card_Library_Sync::run() );'`
  prints `stats`, `pages`, `failed`, `completed`, `skipped`, `errors` and `memory`. `skipped: locked`
  means a run is in progress: check it with
  `wp db query "SELECT option_value FROM wp_options WHERE option_name = 'hs_card_library_sync_lock'"`
  (start time before the colon) and wait; do not delete the lock of a live run. A lock older than
  300 seconds is taken over by the next run by itself.
- Force a catalog rebuild: `wp eval '$b = get_option( "hs_card_library_build" ); $b["catalog_done"] = 0; update_option( "hs_card_library_build", $b, false );'`.
- Inspect: `wp eval 'echo HS_Card_Library_Snapshot::card_count(), " cards, ", gmdate( "c", HS_Card_Library_Snapshot::cards_fetched() ), "\n";'`.
- Sizes: `wp db query "SELECT option_name, LENGTH(option_value) FROM wp_options WHERE option_name LIKE 'hs\_card\_library\_%' ORDER BY 2 DESC LIMIT 10"`.
- `MANACOST_KOLODA_API_ENABLED=false` stops the import; the pages keep serving the stored data.

## Card art

Every whole card on the site comes from our picture server, `https://api.hs-manacost.ru/v1/renders/`
(owner, 28 December 2026). `HS_Card_Renders::url( $id, $size, $kind )` gives the address from the bundled
index or `''`; a caller then shows its previous source. The server has whole cards only: normal ones of
every mode, golden, signature and diamond. Deck strips, portraits and illustrations keep their sources, and so do
cards it does not know (boss tokens and other cards outside the collection). It is used by the library
with its versions, tooltips, card tiles and their lightbox, Arena, «Сборка», cosmetics and the picture
picker of the editor.

Refresh the bundled ID → normal render hash index after new sets or art changes with
`python3 tests/card-library/render-index.py`. Review the diff in renders.json,
finish-renders.json (golden, signature and diamond versions) and run
`python3 -m unittest tests.test_card_library`. The generator validates both 256 and 512 URLs.
The library, tooltip and editor share this local index. No per-card requests on listing pages.
Cards outside the index retain the previous source until refresh. Unframed illustrations,
table strips and board portraits keep their own sources. Review bg-renders.json too.
Numeric keys map DBF IDs to card IDs. The g prefix on a digest selects the separate golden
image, including TB_BaconUps. All indexed URLs must share a version across 256, 512 and full.
Detail pages resolve published token_ids in groups of three and reuse existing related cards.
A missing relationship leaves the imported gallery intact.

Readers in Russia often cannot reach `art.hearthstonejson.com`, and the site's image proxy
(`/?hs_tooltip_img=`) is rate limited (nginx answers 429 to a page of 48 pictures). The library therefore
serves legacy pictures from `wp-content/uploads/hs-card-library/art/` (`art.php`, `art-files.php`):

- **Names.** A file is named by the hash of its sources (`c/<2>/c<md5>.webp` card renders, `t/…` table
  strips, `u/…` Battlegrounds renders and 512 px renders). A new source address gives a new file, so a
  stored file never goes stale and needs no `?ver`.
- **Sources.** Card renders come from the HearthstoneJSON render of the card id first. The provider's
  `constructed-related` picture of some cards is a hero portrait without the card frame (Lone Ranger
  Reno, `WW_0700`), and its legendary frames are taller. The provider picture is the fallback while the
  render does not exist. Tile strips are cut from the square 256 px art (`v1/256x/<id>.jpg`, the band
  x 40–216, y 92–132, inside the white side bands of newer art). The game's own tile strips fade to a
  flat colour on the left, which reads as a gap.
- **Cards on solid black** (`art-frames.php`). HearthstoneJSON draws about 30 cards without
  transparency («Повелитель кошмаров Ксавий», `EDR_856`). The job reads the two upper corners of every
  downloaded card: when both are painted over, it takes our picture of the same id, then the next source
  and at last the provider's one. The black picture is kept only when no source has a better one. Art, board
  portraits and cosmetics are not judged. Readers see these files only when `api.hs-manacost.ru` does
  not answer.
- **Old black pictures** are looked through once, at most 10 seconds of a run, with the place kept in
  the option `hs_card_library_art_frames` (`after`, `over`, `replaced`; a new `sources` mark in the code
  starts the pass again). On 28 December 2026 there were
  82 of them: 25 card tiles and 57 larger renders. 75 have a transparent picture at the provider, seven
  do not or belong to addresses no page uses any more. The replacement is a file of its own,
  `<key>-clear.webp`: browsers and edges keep the old address for a year. The old file stays for pages
  still in a cache. To look through the store again: `wp option delete hs_card_library_art_frames`.
- **Until a picture is stored.** The page points it at its source. Only the first 8 pictures of a
  page get `data-fallback` to the proxy (the proxy shares nginx's per-IP limit with page loads); card
  tiles never fall back to it. One `onerror` swap goes to the proxy; a failure without a fallback hides
  the image over a neutral placeholder, so no broken-image icon shows. The page also queues the picture: the
  `hs_card_library_art_queue` option (not autoloaded, at most 1500 entries) and a single
  `hs_card_library_art` event about 30 s later.
- **The job** (`HS_Card_Library_Art::run()`, 25 s budget, 8 downloads at a time, cron only):
  1. stores the queue;
  2. then fills the rest of the library, most played cards first (tile strips, then the tiles of the
     Arena pages, which list their cards through the `hs_card_tile_ids` filter, then card renders,
     512 px lightbox renders and Battlegrounds renders);
  3. reschedules itself every 2 minutes until nothing is left;
  4. purges the library page cache at most every 10 minutes.

  Failed pictures are kept in `hs_card_library_art_miss` and are not retried for a day. After each
  import pass the job is woken again, so new cards are stored too. A page view adds to the queue only
  under the job's lock, and only when it shows pictures not queued yet. Downloads are capped at
  1.5 MB and 2048 px a side, and temporary files are removed even after a fatal error.
- **Lightbox.** A card in a grid leads to its page; the pictures on card pages open in the site lightbox. It shows the
  stored 512 px render, or the render's source until it is stored, never the proxy. Lightbox links
  carry `rel="nofollow"`, and the proxy answers with `X-Robots-Tag: noindex`.
- **Release step.** Right after a production promotion that touches the art, fill the store until
  nothing is left. The loop prints one JSON line per pass (`left` = -1 means the lock was busy):

  ```bash
  wp eval 'for ( $i = 0; $i < 300; $i++ ) { $r = HS_Card_Library_Art::run( 25 ); WP_CLI::log( wp_json_encode( $r ) ); if ( 0 === $r["left"] ) { break; } if ( $r["left"] < 0 ) { sleep( 5 ); } }'
  ```

  Expect `{"stored":0,"failed":…,"left":0}` at the end. Repeat once if it stops at 300 passes.
- Inspect: `du -sh wp-content/uploads/hs-card-library/art; find wp-content/uploads/hs-card-library/art -name "*.webp" | wc -l`.
  The whole library is about 13 000 files and a few hundred MB.
- Clear a failure record: `wp option delete hs_card_library_art_miss`. Remove the files only together
  with that option. Pages fall back to the sources until the job stores the files again.

Table rows and the similar-cards list use the shared deck-list tile (`hs-card-tile`: cost on the
rarity colour, the name over the art, copies or a legendary star); a row leads to the card page. Filter
links that combine two filters carry `rel="nofollow"`. The class column shows the site's
class crests and disappears when a class is chosen. The filters are links with pictures, not selects:
class crests, mana crystals and rarity gems. Set logos sit in the set list. Search, type, sort and the
statistics rank stay as fields. The picture assets (game assets of Blizzard Entertainment, set logos from
the Hearthstone Wiki game assets) are in `hs-card-library/icons/`: set logos 72 px,
rarity gems, and the mana crystal. The Battlegrounds filters reuse Blizzard game UI from
`hs-bg-timewarp/assets/tribe-*.webp` (via HSReplay) and `hs-bg-games/assets/tier*.webp`
(from the article tooltip). These assets remain proprietary.

## Checks

```bash
python3 -m unittest tests.test_card_library tests.test_koloda_api -v
bash ops/integration/card-library.sh   # disposable WordPress + Newspaper + Playwright + port audit
PLAYWRIGHT_EXECUTABLE_PATH=/usr/bin/chromium ./ops/smoke-check.sh ci
```

The browser part is eight scripts of `tests/card-library/` plus a unit test (`ops/integration/card-library.sh` lists them). A local run
takes them one by one; `HS_BROWSER_JOBS=4 HS_TIME_BUDGETS=report` runs four at once, as pull requests do.
`suite.mjs` holds what they share.

`tests/card-library/in-place.mjs` walks a list, two cards and back in Chromium, Firefox and WebKit: one document,
one page view per step, the scroll position and the focus; and checks that the comparison reuses one panel
and has its golden pictures before the pointer arrives.

The integration run imports the whole sample catalog through the real job and the WordPress HTTP API
(`tests/card-library/provider.php`), checks modes, redirects, the attachment trap, filters, search,
keyboard, card pages, 320–1440 px and the dark theme; the no-reload behaviour (a window marker survives
filters, tabs and pages; address, title, Back/Forward, memory cache, prefetch, slow answers and the
newest choice, a double click and a change-then-revert during a slow answer, Back then Forward during a
slow answer, a paginated swap without layout shift, one history entry per search, deep-scroll Back at
1440 and 375 px, the card page's rank switch, CLS, long tasks at 4× CPU slowdown, reduced motion, the status line) and the same form
without JavaScript; measures the options and peak memory a list, a
card page and junk addresses read (`card-library measure:` line), stores screenshots and the report in
`.artifacts/card-library/`, and runs `audit_port_page.py` on six saved pages with the test origin
mapped to `https://hs-manacost.ru`.

## Rollback

Revert the commit through the [CI and production workflow](../operations/ci-release.md). The options and cron events listed
above are harmless leftovers; remove them with
`wp db query "DELETE FROM wp_options WHERE option_name LIKE 'hs\_card\_library\_%'"` and
`wp cron event delete hs_card_library_sync hs_card_library_sync_continue`.
