# Manacost content lightbox

The site-wide image viewer is owned by the first-party MU-plugin
`wordpress/mu-plugins/hs-manacost-lightbox.php`. It replaces the Newspaper
`tdModalPostImages` frontend handler without modifying the Newspaper theme or
tagDiv plugins.

## Coverage

- Singular public posts, pages and custom post types only; archives and
  administration do not load it.
- Article/page content, WordPress galleries, tagDiv smart lists and Reader
  comment attachments.
- Linked full-size JPEG, PNG, WebP, AVIF and GIF files, plus explicitly marked
  image endpoints such as Reader attachments.
- Bare content images use their large/original/current source.

Advertisements, site logos, avatars, controls, small external icons and nodes
marked with `data-no-lightbox` or `.no-lightbox` are not intercepted. Modified
clicks keep the browser's native open-in-new-tab behavior.

## Interaction and accessibility

The dialog is created only after the first activation. It uses the native
`dialog` element, has named controls, moves focus to Close, restores focus to
the triggering image, closes with Escape or the backdrop, supports arrow keys
and swipe navigation, exposes a counter and keeps the original file link.
Controls remain at least 44 by 44 CSS pixels and the image is contained within
the dynamic viewport at the project viewport/zoom matrix. Flat navy controls
with 4px corners and the site gold (`#e2ac40`) for icons, hover and focus, and
inset navigation keep the viewer calm next to the artwork. Mobile navigation
stays in a centered bottom dock.

The viewer matches the article image frame (`hs-article-image-frame`): a page
picture marked `.hs-img-full` keeps its 6px corners in the viewer with a soft
deep shadow; cut-out art stays square and shadowless. The caption is written
like the caption over article pictures: site font, bold white with a dark halo,
no box. The page behind is dimmed and softly blurred (6px).

## Motion

- Opening zooms the picture from its exact place and size on the page to its
  centred place (FLIP: `translate` + `scale`, 300 ms,
  `cubic-bezier(.2,.8,.2,1)`), while the backdrop and controls fade in. The
  picture is decoded before the first frame and its page copy steps aside only
  when the zoom takes its place.
- Closing (Escape, Close, backdrop) plays the zoom back onto the page copy,
  which reappears only when the picture lands; focus then returns to the opener.
  A page copy that is now off-screen or hidden gets a short fade and slight
  scale-down instead. Closing during the opening zoom reverses it.
- Previous/next crossfades with a 24px slide (200 ms). The outgoing picture is
  an out-of-flow copy, so nothing in the dialog changes size or place.
- Only `transform` and `opacity` animate; `will-change` is set only while a
  picture moves. With `prefers-reduced-motion: reduce` the viewer appears,
  changes and closes at once.

## CORS pictures

A page picture with a `crossorigin` attribute (hotlinked CDN GIFs) was loaded
in CORS mode, and the browser reuses that copy only for a request in the same
mode. The viewer, the neighbour preloads and pair images therefore copy the
attribute as it is when shown, so a 20–50 MB GIF is not downloaded twice; a
picture whose attribute was dropped after a failed CORS load is requested
without it. A linked full-size file on a host without CORS that fails in CORS
mode loads once more as a plain image.

## Performance and compatibility

The viewer has no library or jQuery dependency. JavaScript is deferred and the
dialog DOM and image decoding only start after user activation. The active
image receives high fetch priority; only unique adjacent sources preload, at
low priority and after the active image is ready. Newspaper's dedicated
8,892-byte `tdModalPostImages.js` is removed on covered requests. The complete
unminified first-party payload is 41,654 bytes (11,560 bytes with gzip,
measured 2026-12-06). The CSS/JS remain minifiable, but are excluded from
delayed-JS and remove-unused-CSS transforms because those optimizations would
otherwise break the first click or remove runtime-only dialog selectors.

Asset query versions are source hashes stored in the MU-plugin, so WP Rocket,
Perfmatters and proxy caches receive a new URL only when the asset changes.

## Release and rollback

Run `make lightbox-test`, `make lightbox-browser-test`, `make check`,
`make code-quality`, `make integration`, `make visual`, the staged security
scan and strict Newspaper audit. Deploy the merged exact SHA to staging first.
Rollback is the previous source SHA; no database, media or option migration is
involved.
