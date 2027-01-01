# Public navigation and image delivery

The shared navigation stylesheet opts public documents into a 180 ms native
cross-document fade. Links still perform ordinary document navigations; browser
history, scroll restoration and server rendering retain their owners. Browsers
without this API keep normal navigation. Reduced-motion preferences disable
the fade. No speculative article rendering or analytics gating was introduced.

Chromium starts the fade as soon as the new page has a body, often with the menu
only. Until January 2027 most changes on a slow phone therefore faded into an
empty page and the content then popped in. `hs-smooth-loading/first-screen.php`
gives the id `hs-first-screen` to the first link after the first 340 elements
behind the menu (the last link of a shorter page) in the page WP Rocket is about
to store. A script in the head asks the browser to draw nothing before that link
has arrived. It does so only for a reader who comes from a page of this site or
for a prerendered page: a first visit, a reload and reduced motion wait for
nothing, and after a second the wait ends in any case. On a phone slowed down four
times 21 of 24 changes showed an empty page before and none after; the new page
was complete about 0.1 s later. Pages that do not go through WP Rocket have no
mark and change as before. Measure with copies of the pages without their
speculation rules, or the prefetched original is used instead.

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
- A page of a tool prints its own pictures, so WP Rocket marks none of them.
  Large card renders carry `data-hs-skeleton="card"` from the server: a plate in
  the shape of a card, because the file has transparent margins. CSS alone shows
  and hides it, and only where scripts run. Do not print it on icons.
- A picture of the first screen has `loading="eager" data-no-lazy="1"`. Without
  them the lazy loader takes it and it comes after the scripts.
- The footer uses `content-visibility`; its height is reserved, so the page does
  not grow when the reader gets there. Measure it again after changing the
  footer: about 1060 px on phones, 560 px on wider screens.
- A failed picture leaves the skeleton at once; `hs-lost-images.php` decides
  what stands in its place.
- A failed answer never ends in silence. `window.hsLoadFailed(element, href)`
  writes «Не удалось загрузить. Повторить» under the element that did not
  change; `href` is the address of the same choice. It also brings back the
  article blocks of the theme, which the theme leaves at 0.1 opacity.
- Nothing is drawn over the old content while an answer is on its way.
- A block that opens inside a page does not make the rest jump.
  `window.hsUnfold(block, change)` lets what stands below slide to its place in
  200 ms and fades the block in; with reduced motion it only calls `change`. Used
  by the filters of the card library and of the deck feed.
- `content-visibility: auto` needs the real height of the block, or the page jumps
  when the block comes near. A short list does better without it: the twelve cards
  of the Arena feed had 52–72 px too much.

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
HS_JQUERY=/path/to/jquery.min.js node tests/smooth-loading/failed.mjs
node tests/smooth-loading/motion.mjs
bash ops/integration/image-frame.sh
```

`HS_JQUERY` is not needed while the integration site exists.

To switch it off, remove the MU plugin in an ordinary release: nothing is stored
in the database.

## Sizes of pictures inserted by address

WordPress knows the size of a picture from the media library only. About 850
articles, mostly guides moved from Koloda, hold pictures inserted by address, up
to 211 in one. Without `width` and `height` the text jumped as each one came.

`hs-image-sizes.php` prints both attributes while the page is rendered; the text
in the database stays as it is. The first uncached view of such an article queues
the cron event `hs_image_sizes_measure`. The job reads the first 128 KB of each
file, keeps the sizes in the post meta `_hs_image_sizes` and refreshes the cached
page of this article only, at both addresses of the site. One run takes at most
40 pictures or 10 seconds, the rest goes to the next run. The jobs stand 15
seconds apart and at most ten minutes ahead, so a wave of first views, after a
release for example, does not hold up the other cron jobs; an article that finds
no place asks at its next uncached view. Only the hosts in `HOSTS` are asked. A
lost file is asked for again after a month, a server that did not answer after a
day.

Left alone: pages (refreshing a parent page drops the copies of its children) and
pictures with a height of their own in `style`.

To measure one article at once:

```sh
wp cron event run hs_image_sizes_measure   # the queued ones
wp eval 'HS_Image_Sizes::measure(123);'
```

To measure it from scratch, delete its `_hs_image_sizes`. To switch the module
off, remove the MU plugin; the meta rows are harmless.

## Smaller copies of pictures

`hs-media-upload-accelerator.php` builds the smaller copies after an upload. A
command-line import may store a picture without any: phones then load the original,
2–2.5 MB for one deck in December 2026. Such a picture is now queued as well. For
an older one run the same job, which never touches the original:

```sh
wp eval 'HS_Media_Upload_Accelerator::generate_deferred_subsizes(123);'
```

Restore a missing local original from S3 first, and afterwards refresh the page
of the article.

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
