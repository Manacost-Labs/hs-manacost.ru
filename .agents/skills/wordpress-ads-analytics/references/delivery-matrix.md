# Advertising and cache delivery matrix

## Required dimensions

Run pre-release checks in isolated CI. Use production routes only for authorized passive comparisons.

| Dimension | Cases |
|---|---|
| Host | `.ru`, `.com` and their local CI fixtures |
| Route | origin, London, Moscow and Novosibirsk edges, normal public DNS |
| Cache | cold diagnostic request, warm repeated request |
| Browser | anonymous/incognito, authenticated editor when the slot differs |
| Device | desktop and mobile viewport/user agent |
| Asset | creative URL, target URL, status, MIME, dimensions |

## Stale banner triage

1. Compare source configuration with rendered origin HTML.
2. Compare referenced creative bytes or validators (`ETag`, `Last-Modified`, length) at origin and each edge.
3. Identify whether stale data belongs to Newspaper/Composer, WordPress object cache, WP Rocket page cache, Cloudflare, or a regional edge.
4. Invalidate only the affected page/asset keys at the first divergent layer.
5. Recheck cold and warm requests through every route.

## Direct partner header

- The default Playerok image is `/site-media/primary-mark/`. The MU-plugin serves WebP bytes from its fixed `PLAYEROK_SOURCE`. The upstream upload URL belongs only in source diagnostics. Sirus uses `/site-media/secondary-mark/`.
- The Playerok destination is `https://bit.ly/hsmanacostru1811`. The ad slots filter can wrap it with `/ad-go/1000000001/` for `header_1`. Verify the mapping in source without navigating to either address. A separate fallback text link does not prove that the linked image is correct.
- Check `manacost_partner_item` and the approved schedule before declaring a mismatch. A managed replacement may use `--expected-banner '/site-media/mark/7/?v=1' --expected-target /ad-go/7/`. Use the actual ID and version. Supply exact root-relative paths or HTTPS URLs without credentials, ports or fragments. Root paths also match an absolute URL on the audited origin. An explicit target replaces both defaults. Never derive expectations from the HTML under test.
- For a deliberately hidden slot, verify absence in a dedicated fixture. The positive banner audit requires a visible placement. The obsolete `/wp-content/uploads/2026/03/heartstone_sajt.png.webp` remains forbidden by default.

Verify loaded, slow, blocked and missing images; CSS image hiding; JavaScript disabled;
keyboard focus, hover/visibility pause and reduced motion. There are no visible
carousel buttons or counters; loaded partners rotate automatically every six seconds by default. Keep both creative layers in
their final positions before JavaScript loads; delayed initialization must not move
the second creative or cause CLS at its first reveal. Automatic rotation requires
two successfully loaded images, pauses while hidden/hovered/focused, and crossfades
only opacity. Failed images retain a readable partner link. Filters hiding the whole
placement can still suppress it; do not add reinsertion loops or blocking gates.
