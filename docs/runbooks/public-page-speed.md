# Public navigation and image delivery

The shared navigation stylesheet opts public documents into a 160 ms native
cross-document fade. Links still perform ordinary document navigations; browser
history, scroll restoration and server rendering retain their owners. Browsers
without this API keep normal navigation. Reduced-motion preferences disable
the fade. No speculative article rendering or analytics gating was introduced.

Boosty creatives retain their original files and dimensions. The first-party
renderer offers 400, 800 and original-width WebP files, with explicit responsive
sizes for the mobile content width and 350 px desktop sidebar. WP Rocket owns
viewport-based loading when enabled; the renderer does not bypass it. Native
`loading="lazy"` remains the fallback when the site lazy loader is unavailable.
This avoids the browser fetching below-fold mobile banners far ahead of the
viewport and selecting an original-width image before layout is resolved.

## Loading states

`hs-smooth-loading.php` owns what a reader sees while a page is still arriving.
It prints its rules inline in the head and a small script inline at the end.

- A lazy picture keeps its box and shows a translucent tone instead of a white
  hole or a half-loaded strip. The server marks WP Rocket pictures with
  `data-hs-skeleton`; the script marks covers the browser loads itself.
  Icons and pictures under 64×48 px have no skeleton.
- Only a lazy picture (`data-lazy-src` or `loading="lazy"`) is hidden until it is
  complete. The article cover and the first listing thumbnail are made eager
  after WP Rocket has marked them, so they keep the tone but are never hidden,
  even with the script blocked. Keep that condition in the selector.
- Nothing fades before the reader scrolls: a fade on the first screen delays
  LCP. With reduced motion nothing fades at all.
- WP Rocket decides when a picture starts: 300 px before the screen, and it
  cancels one that has left the screen. Do not start them earlier. A larger
  threshold adds a dozen covers to the first screen of the home page and
  delayed its LCP by about 170 ms in a desktop lab run. A second loader with
  1000 px after the first scroll helped slow reading a little, but a fast
  scroll to the comments at 1.6 Mbit/s then waited 20 s for the pictures on
  the screen instead of 1 s.
- The footer uses `content-visibility`; its height is reserved, so the page does
  not grow when the reader gets there. Measure it again after changing the
  footer: about 1060 px on phones, 560 px on wider screens.
- A failed picture leaves the skeleton at once; `hs-lost-images.php` decides
  what stands in its place.

A page may be cached with either kind of lazy pictures, so check both. A WP
Rocket picture leaves the skeleton in two independent ways, by this script and
by the class `lazyloaded`. Native pictures are marked only by the script itself.

Related rules live with their owners: the phone background of the first frame in
`manacost-performance-optimizer.php`, the title font of the article header in
[cover-hero](cover-hero.md), the outline of a loading comment in
`hs-manacost-reader/comments.css`, the four-second wait of the plain partner
links in `partner-placements.css` (none with reduced motion).

```sh
python3 -m unittest tests.test_smooth_loading -v
node tests/smooth-loading/browser.mjs
bash ops/integration/image-frame.sh
```

To switch it off, remove the MU plugin in an ordinary release: nothing is stored
in the database.

## Selected background maintenance, 2026-10-12

The existing background `2026/09/temnaya-versiya-v2.png` is a fully opaque
2400×1500 RGBA PNG. Its original SHA256 is
`ecbe045a9fefe38df780cc58f627b2cf4b71a6928948da0c5aa06eec183452e2`.
Do not apply this maintenance profile to another file or a changed original.

The installed `HS_Local_Image_Worker` can rebuild this one image with the
existing opaque-PNG profile:

```php
$worker->process($working_copy_png, array('has_alpha' => false));
```

Use a temporary working copy, validate the known original hash, 2400×1500
dimensions and full opacity, then publish only the WebP candidate through
`HS_Local_Image_Candidate_Publisher::publish`. Never replace the PNG. Test in
staging first and retain the previous sidecar in a private backup. This profile
produced a 179,258-byte WebP, SHA256
`dbb69dab33b50f9124ee3bca50454b1e97bfe81694ab991b67a2446fd3172e2c`.
The previously delivered WebP was 1,111,292 bytes.

The normal S3 worker uses `--ignore-existing`; it cannot replace an existing
sidecar. An authorized maintenance run must back up and copy the exact one
sidecar to the primary and independent backup buckets, verify both restored
hashes, and preserve all original and unrelated objects. Credentials stay in
the existing private configuration and never enter commands or output.

The public `option_td_011` filter adds `mc_background=opaque-20261012` only to
this image's delivery URL on project hosts. It leaves stored options, other
backgrounds, other settings, other themes and wp-admin unchanged. The new URL
avoids an old immutable browser/edge response. Release cache invalidation must
refresh the affected public HTML; verify both Accept variants, primary, mirror,
origin, Moscow and Novosibirsk. Old browser URLs remain valid.

Rollback: promote the previously staged production SHA for code. Restore the
precise previous WebP from the private backup for media, verify both S3 copies,
then invalidate the affected asset URL. The original PNG stays available.

## Measurement

Compare home, `/hearthstone-top-decks/` and a free article with five samples per
viewport before/after. Record network and CPU emulation, browser version,
document cache state, navigation order, TTFB, LCP, layout shifts, transferred
bytes and errors. Block synthetic analytics/view mutations while allowing
read-only application requests; state this limitation with lab results. Do not
present these lab samples as real-user INP or a production CWV percentile.
