# Switching tool pages in place (`hs-soft-nav`)

`wordpress/mu-plugins/hs-soft-nav.php` and `hs-soft-nav/soft-nav.js` let a tool page change between its
server-rendered addresses (a class, a slice) without a page load. Used by the Arena card tier list, BG heroes and BG
timewarp; the page stays a normal server page for crawlers, links and readers without JavaScript.

## Wiring a page

1. Wrap the changing part on the server: `HS_Soft_Nav::region( '<key>', $html )`. It prints
   `<div class="hs-swap" data-hs-swap="<key>">…</div><template data-hs-swap-end="<key>"></template>`.
2. Mark the links: a switcher block with `data-hs-swap-nav="<name>"` (its `aria-current` item gets the sliding bar
   `.hs-swap-bar`, styled by the page CSS), or a single link with `data-hs-soft`. Only same-site links inside the part
   are handled.
3. Add `HS_Soft_Nav::dependency()` to the page script's dependencies (empty when the helper is missing, so the page
   script still loads), and restart the page script on
   `document.addEventListener('hs:swap', e => e.detail.key === '<key>' && boot())`; listeners on `document` and
   `window` take an `AbortController` signal so the old ones go.

## What the helper does

- Fetches the link's own address (the page cache answers it), takes only the marked part, parses it with
  `DOMParser` (scripts stay inert) and adopts it; header, footer, styles and scripts stay.
- `pushState` with the real address, `popstate` for Back/Forward (hash-only entries are left to the page),
  `document.title`, canonical, robots, description and `og:` tags follow; the new title is read out through a polite
  status line. The scroll position is kept per entry; `history.scrollRestoration` stays `auto`.
- Focus returns to the same link or list. A `<details>` unfolded in a `data-hs-soft` form
  stays unfolded, so its list can take the focus.
- A newer click cancels an older request (one history entry); a click (or Back) to the page still shown while a swap
  is on its way calls the swap off and undoes the dimming, and the address bar returns to that page. Back while a
  click's swap is still on its way goes to the entry before the page shown (the clicked page has no entry yet); a
  click on the shown page then puts its address back. A part already put in place is finished while it stays in the
  page (all its rows, its page script and its height released), even when a newer click overtakes it; the history
  entry, scroll and read-out belong to the newest choice. A same-site redirect puts its final address into history.
  Parts are kept in memory for 10 minutes (16 at most); a link is fetched ahead when the pointer rests on it or it
  gets focus (not with Save-Data). All canonical/robots/description/`og:` tags of the head follow the new address.
- The part keeps its height while it changes and until the new content fills it (otherwise until the reader's next
  tap or key); everything but the clicked switcher dims, a slow answer marks the part `aria-busy`, the new content
  fades in over 180 ms; no motion with `prefers-reduced-motion`.
- One small piece of work per frame. Per-task bound: no task of the helper parses, inserts or removes more than one
  batch (12 rows parsed, or up to 24 rows taken out, about 6 ms a frame), plus putting the prepared part in place.
  - Layout is read only where it is clean: in the click (before the bar moves: the bar moves through `go()`'s `before`
    hook after the reads), and right after a painted frame before any write of that task. Nothing reads `scrollY` or a
    box after putting rows in in the same task (only a resize observer does, after the frame's own layout); spacer
    heights come from the row height measured once and the row counts. The suite
    reports the script and character position of the frame that forced the most layout.
  - The answer is cut out and its head read in two tasks.
  - The old long table keeps only the rows in view (± half a screen), measured right before the trim, after a painted
    frame (filter-hidden rows count as no height). Rows below go from the bottom up; rows above go from the view upwards into a
    spacer row that grows by exactly their height, so nothing in view moves. Back/Forward first scrolls to the stored
    scroll (as the browser itself does), so the old part keeps the rows of that view.
  - The new part comes with the rows of the view the reader gets (the stored scroll of Back/Forward, otherwise the
    view now): at least 3 batches, enough for a tall screen, parsed a batch per frame before it goes in, between a
    top and a bottom spacer sized to the rows still to come. The table has its full height at once: no empty area
    and nothing below the table passes through the view. With rows of one height the scroll is exact; with rows of
    varied height the spacers are estimates, so Back comes near the rows left (not exactly on them) and the view
    stays still from then on.
  - The rest follows a batch per frame: the rows below the view first, then those above it (each in place of its
    share of a spacer); the spacers go at the end. Scroll anchoring does not follow a part put in place by script, so
    the helper keeps the view still itself, with the browser's anchoring off the part meanwhile: rows put in above the
    view move the view by their real height less their share, and a spacer above the view that goes moves it by what
    it still held. The view moves in a resize observer's first call after the change: after the frame's layout and
    before its paint, so the read forces no layout and the reader never sees the jump.
  - The history entry is added after the first paint (added before it, Chrome lays the whole new part out inside the
    script task); the page script starts after the last rows, in a task of its own after `pushState`, so its own hash
    or query rewrite lands on the new entry. Page scripts read long tables in idle time (`card-tiers.js` reads rows a
    few milliseconds per idle callback, marks `hs-card-tiers:ranked` when done, and reads the rest at once on the
    first filter). The card table uses `table-layout: fixed` with the widths of the automatic layout, so rows put in
    cost no table-wide measuring.
  - A part still taking its rows stops taking them the moment a newer swap starts (frozen): that swap measures and
    trims it as it stands. It takes the rest again if the newer swap is called off, or leaves with its replacement.
    Its height holds place holders sized by estimate, so it is no measure for the kept height: after a swap from such
    a part the kept height goes once the new part has all its rows.
- Each swap is marked with `performance.mark('hs-soft-nav:start')` and `hs-soft-nav:end`; the card tier suite holds the
  long animation frames from the start until the page script has ranked the rows to the budget, on every one of nine
  production-size swaps of 352 rows (three clicks from the top, a click from the bottom of a filtered table, a click
  near the top and Back from 9200 px to it, a click from 9000 px and Back to 9000 px, and a click overtaking a part
  still taking its rows: rows in view every frame, the kept height gone after): our script time (`soft-nav.js` +
  `card-tiers.js`) ≤ 50 ms a frame at 4× CPU and forced layout ≤ 15 ms. The browser suite holds rows of varied height
  still in view during Back from deep in the table. This budget is `tests/arena-card-tiers/perf.mjs`. Nightly, manual and local runs judge its time in a container of
  its own with two CPUs: under the one-CPU quota of the other browser checks the browser's compositor, GPU and network
  threads use up the quota and the page's main thread stops for up to ~100 ms at random inside whatever task runs (each
  step of a swap measures 1–5 ms at 4×). Pull requests, main and `--functional` run it beside the other parts and only
  record the time. GitHub runs it at 2×. On a faster idle machine use `HS_PERF_CPU=6`.
  Reported, not gated: blocking time (the frame of the click itself is mostly Chrome's hit-testing of a page with
  ~11 000 layout objects, and in the one-CPU container every painting frame of this page costs 50–70 ms at 4×), and
  the p90 of render-only frames during the swaps against frames repainting the same page with no swap (the swap's
  frames lay out and paint the new rows; a bare repaint stays under the 50 ms the browser reports).
- Anything unexpected (another site, an error, a part missing from the answer) falls back to a normal page load.

The site counter (Plausible) records each `pushState` as a page view by itself; nothing extra is sent.

## Checks

`python3 -m unittest tests.test_soft_nav`, `php tests/fixtures/soft-nav.php`, and the browser suites of the pages
(`ops/integration/arena-card-tiers.sh`, `bg-heroes.sh`, `bg-timewarp.sh`): in-place switch, prefetch reuse,
Back/Forward with scroll, newest click wins, A→B→A on a slow answer, A→B→A→B while B's rows are still coming in,
Back during a swap and then a click on the shown page, no layout shift on a slow answer, reduced motion,
no-JS links, the first insertion holding a screen of rows, and the frame budget above.

## Rollback

Revert the page's `region()` call (or the whole helper): the links are plain links again.
