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
- One small piece of work per frame: the answer is cut out and its head read in two tasks, then in frames of their own
  the old long tables shed their lower rows from the bottom up (24 rows per `Range.extractContents`, about 6 ms a
  frame: taking ~340 laid-out rows out at once is itself a 25–65 ms task at 4×), the part is parsed, and put in place. Long
  tables go in by parts: the cached part keeps 10 rows per table, the rest is kept as batches of 12 rows, each parsed
  and put in its own frame. Rows the reader sees are never shed: the old table keeps the rows down to one screen
  below the view (now, or at the stored scroll of Back/Forward), and the new part comes with as many rows (deep in a
  table, one larger task); the stored scroll is applied after the first paint, so no empty area and nothing below
  the table passes through the view. A part still taking its rows when a newer swap sheds them waits
  for them to come back or for its replacement. The history entry is added after the first paint (added before it, Chrome lays the whole
  new part out inside the script task); the page script starts after the last rows, in a task of its own after
  `pushState`, so its own hash or query rewrite lands on the new entry. Page scripts read long tables in idle time
  (`card-tiers.js` reads rows a few milliseconds per idle callback, marks `hs-card-tiers:ranked` when done, and reads
  the rest at once on the first filter). The card table uses `table-layout: fixed` with the widths of the automatic
  layout, so rows put in cost no table-wide measuring.
- Each swap is marked with `performance.mark('hs-soft-nav:start')` and `hs-soft-nav:end`; the card tier suite holds the
  long animation frames from the start until the page script has ranked the rows to the budget, on every one of three
  production-size swaps of 352 rows: our script time (`soft-nav.js` + `card-tiers.js`) ≤ 50 ms a frame at 4× CPU and
  forced layout ≤ 15 ms. This budget runs in `tests/arena-card-tiers/perf.mjs`, a container of its own with two CPUs:
  under the one-CPU quota of the other browser checks the browser's compositor, GPU and network threads use up the
  quota and the page's main thread stops for up to ~100 ms at random inside whatever task runs (each step of a swap
  measures 1–5 ms at 4×). The CI runner is the reference; on a faster idle machine run it with `HS_PERF_CPU=6`.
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
