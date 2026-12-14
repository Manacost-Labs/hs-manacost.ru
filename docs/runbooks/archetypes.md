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
retired archetype is a real 404. Old addresses `/standard/archetypes/`, `/standard/archetypes/wild/`,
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
- a class filter of crests with the number of archetypes under each (hidden on phones), the class name
  in the tooltip and for screen readers (`?class=<key>`);
- a search field (`?q=`, names and class names, Russian and English). The script filters the rows in
  place as you type and keeps `q` in the address and the filter links; without the script the form
  loads the filtered list. Search addresses are `noindex, follow`;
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
  (`.is-loading`, `aria-busy`);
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
- up to five builds: the three most played and the best winrate builds with enough games. Each is the
  deck feed's own list row (filter `hs_decks_embed` of the decks plugin): class crest, card portraits
  with the site tooltip and lightbox, mana curve, games, winrate, «Скопировать код» and a link to the
  site's deck with the same code. «Строкой / Картинками» switches all builds to the full card images
  (ruRU renders 256×388, lazy, a tap opens the 512 px image) in place. Builds are named «Самая
  популярная сборка», then by the two cards they have and the most popular build lacks («С картой …»);
- a mulligan guide (Standard): cards to keep and cards to replace, plus a sortable table. Every card
  is the feed's portrait (tooltip on hover, lightbox on tap), cost and Russian name. Cards seen in the
  opening hand fewer than max(20, 1% of the most kept card) times are hidden;
- matchups (Standard: class and archetype; Wild: archetype only):
  - against classes, a grid of crest cells tinted by distance from 50 % (`--hs-heat`), games in small
    print, ordered in place by winrate, games or class;
  - against archetypes (legend, current patch, from the matchup matrix), a sortable table with art,
    a tinted winrate and how often the opponent is met, a tally of favourable / even / hard matchups,
    twelve rows first and «Все матчапы (N)» unfolding the rest in place.
  The mulligan and class matchups carry one sample label, e.g. «Легенда · 7 дней · <date>»;
- inline-SVG winrate and popularity trends, with one point a day for up to 120 days;
- «Другие архетипы: <класс>»: up to eight archetypes of the class by popularity, as rows with art,
  winrate and popularity;
- «Колоды на сайте»: the four newest published, not archived decks of the archetype's
  `deck_archetype` term as feed cards (without the feed's outside archetype link), and one
  «Все колоды архетипа (N)» button to `/deck-archetype/<term>/`.

Lists with filters (rank, period, class, sort) are `noindex, follow` with the canonical on the plain list.
An archetype page with fewer than 1000 games is `noindex, follow` and stays out of the sitemap.

## Canonical split with `/deck-archetype/<term>/`

The decks plugin's taxonomy pages hold the site's own deck collections. They stay indexable and canonical
for «колоды <архетип>». `/archetypes/<slug>/` is a different intent: statistics such as winrate by rank,
mulligan and matchups. The two cross-link and neither canonicalises to the other:
- the statistics page links to the term;
- the term template fires `hs_deck_archetype_before_list`, and this plugin prints a link to the
  statistics there.

Terms are matched by the `_hs_archetype_key` term meta, which equals the detector's normalised name.

## Data flow

1. WP-Cron `hs_archetypes_sync` runs hourly within a 40-second budget, under the transient lock
   `hs_archetypes_sync_lock`. It calls `Manacost_Koloda_API::get()`:
   - `/v1/hsguru/archetypes?format=standard|wild&has_decks=1`: the catalogue with deck lists, paged
     100 at a time and at most 6 pages. Every page must carry the same `fetched_at`, or the import
     keeps the stored data. Archetypes with fewer than 100 games are left out;
   - `/v1/hsguru/meta?format&rank&period`: all 24 rank × period slices;
   - `/v1/hsguru/archetypes/history?format&archetype` and, for Standard only,
     `/v1/hsguru/archetypes/analysis?format&archetype` (mulligan, card and class matchups; Wild
     answers 404). About 40 archetypes a run, never-imported first, then the most played; each is
     refreshed after 20 hours;
   - `/api/v1/constructed-cards/by-dbf/<dbf>`: the Russian card name, cost and rarity for deck lists
     and the mulligan. 150 cards a run. A card the library does not know is retried after a day
     (transient `hs_archetypes_card_misses`). Before any request, cards that are missing or have only an
     English name are filled from the site card tooltip dictionary (`hs_smart_tooltip_get_dictionary()`,
     keyed by dbf and card id), which also covers names the API lacks (e.g. «Озарение»). Pages fall
     back to the same dictionary, so a Latin-only name is shown only when no Russian name exists;
   - `/datasets/hsguru_matchups_legend` and `/datasets/hsguru_matchups_wild_legend`: the archetype ×
     archetype winrate matrix (headers, a popularity row, then «winrate, archetype, cells…»). Refreshed
     after 50 minutes; a broken, short or older matrix keeps the stored one.

   **Signature art** (`HS_Archetypes_Assets`): per archetype, the card most often in the opening hand
   (mulligan statistics, never the Coin); without statistics (Wild), the card in most builds, legendary
   first. Each card's 512 px art is downloaded once from `art.hearthstonejson.com/v1/512x/<id>.jpg`
   (12 a run, a failure retried after a day), cropped square and stored in
   `uploads/hs-archetypes/art/<id>-128|512.webp` and `.avif` when the image editor writes AVIF. Pages
   serve it from the site with `?ver=<download time>`; it never goes through the rate-limited image
   proxy. An archetype without stored art shows its class crest.

   When work is left over, the single event `hs_archetypes_sync_more` runs details and cards again
   180 s later. The first fill of an empty site therefore takes a few follow-up runs.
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
   - `hs_archetypes_m_standard`, `hs_archetypes_m_wild`: the matchup matrices, read by archetype pages;
   - `hs_archetypes_art`: signature card per archetype, stored files and failed downloads, read by lists
     and archetype pages (row art, masthead).

   An option whose value did not change is not written again. Deck and detail options of archetypes
   that left the catalogue are deleted. A slice that comes back empty counts as a failed import: the
   stored slice is kept until the provider answers with rows again.
4. After an import that changed something, the section's own paths are purged from WP Rocket on
   `hs-manacost.ru` and `hs-manacost.com`. Page views never call the API.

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
./ops/smoke-check.sh staging
```

The integration run:
- imports the fixtures through the real client;
- drives the format switch, rank switch, class filter, search, sorting (mouse and keyboard), detail
  navigation, code copy, the build view switch, the card tooltip and lightbox (no long tasks), the
  matchup order, unfolding and sorting, and the related blocks;
- serves signature art from a generated JPEG (the real webp/avif conversion) and drops one API card
  name, so the site dictionary must supply «Озарение»;
- checks 320–1440 px, the dark theme, the 404s and the legacy 301s;
- repeats the pages on a hidden site.

It stores screenshots, the raw HTML and the report in `.artifacts/archetypes/`.

## Known gaps

- Wild has no mulligan or class matchup data, because the API answers 404. Those parts are left out;
  Wild archetype matchups come from the Wild matrix.
- The matchup matrix is the legend bracket of the current patch only; it does not follow the rank and
  period of the archetype page's other sections.
- A retired archetype's page answers 404 as soon as it leaves the catalogue.

## Rollback

Revert the commit through the staging/production pipeline, or switch the section off first. The leftover
options and cron events are harmless. Remove them with:
- `wp option list --search='hs_archetypes_*' --field=option_name | xargs -n1 wp option delete`;
- `wp cron event delete hs_archetypes_sync`;
- the art files: `uploads/hs-archetypes/art/`.
