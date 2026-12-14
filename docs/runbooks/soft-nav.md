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
  is on its way calls the swap off and undoes the dimming. A same-site redirect puts its final address into history.
  Parts are kept in memory for 10 minutes (16 at most); a link is fetched ahead when the pointer rests on it or it
  gets focus (not with Save-Data). All canonical/robots/description/`og:` tags of the head follow the new address.
- The part keeps its height while it changes and until the new content fills it (otherwise until the reader's next
  tap or key); everything but the clicked switcher dims, a slow answer marks the part `aria-busy`, the new content
  fades in over 180 ms; no motion with `prefers-reduced-motion`.
- Long tables go in by parts: the cached part keeps 20 rows per table, the rest is kept as batches of 30 rows that are
  parsed and put in a frame each. The history entry is added after the first paint (added before it, Chrome lays the
  whole new part out inside the script task); the page script starts after the last rows, in a task of its own after
  `pushState`, so its own hash or query rewrite lands on the new entry. Page scripts read long tables in batches too
  (`card-tiers.js` reads 60 rows a task and the rest on the first filter).
- Each swap is marked with `performance.mark('hs-soft-nav:start')` and `hs-soft-nav:end`; the card tier suite holds the
  long animation frames between them to the budget (our script time per frame ≤ 50 ms at 4× CPU, best of three
  production-size swaps of 352 rows; forced layout of the helper ≤ 15 ms; blocking time is reported, not gated: in the
  one-CPU CI container every painting frame of this page costs 50–70 ms at 4×).
- Anything unexpected (another site, an error, a part missing from the answer) falls back to a normal page load.

The site counter (Plausible) records each `pushState` as a page view by itself; nothing extra is sent.

## Checks

`python3 -m unittest tests.test_soft_nav`, `php tests/fixtures/soft-nav.php`, and the browser suites of the pages
(`ops/integration/arena-card-tiers.sh`, `bg-heroes.sh`, `bg-timewarp.sh`): in-place switch, prefetch reuse,
Back/Forward with scroll, newest click wins, A→B→A on a slow answer, no layout shift on a slow answer, reduced motion,
no-JS links, the first insertion holding a screen of rows, and the frame budget above.

## Rollback

Revert the page's `region()` call (or the whole helper): the links are plain links again.
