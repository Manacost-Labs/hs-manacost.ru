# Media pipeline

## Ownership chain

1. WordPress assigns a collision-safe upload path and stores `_wp_attached_file` plus `_wp_attachment_metadata`.
2. Check `wordpress/mu-plugins/hs-media-upload-accelerator.php`. A Newspaper upload can retain editor preview sizes and defer the rest. Compare the accepted upload, metadata immediately after insertion and metadata after the worker finishes. Distinguish client resizing and orientation normalization before measuring the immutable optimizer input. Run `python3 -B -m unittest tests.test_media_upload_accelerator` to exercise partial failure, retries and optimizer handoff.
3. `hs-local-image-optimizer` queues after metadata generation and processes the source plus all sub-sizes.
4. The optimizer writes adjacent sidecar candidates and atomically publishes only valid, smaller WebP/AVIF files.
5. `hs-manacost-s3-offload` copies and verifies `wp-content/uploads` and `uploads-webpc` in OVH Object Storage.
6. Nginx keeps the public original URL and selects AVIF, WebP, legacy `uploads-webpc`, or original based on `Accept` and availability.
7. Page, Cloudflare and regional proxy caches may retain an older selection.

## Local optimizer profiles

| Content | WebP | AVIF | Minimum saving |
|---|---|---|---|
| deck | quality 90 | disabled | 5% |
| transparent UI PNG (at least one pixel not fully opaque) | lossless | disabled | 5% |
| opaque PNG/text graphic, including PNGs whose alpha channel is opaque everywhere | quality 90 | quantizer 18 (4:4:4) | 5%; AVIF must also beat the WebP |
| editorial photo/art | quality 88 | quantizer 24 | 8%, compared with best baseline |

Transparency is real only when a pixel is not fully opaque: an RGBA/LA or tRNS PNG is
checked with ImageMagick `identify -format %[opaque]` (~20 ms); without `identify` it
keeps the lossless profile. Measured 2026-12-01 with SSIMULACRA2 on site images: AVIF
q18 for opaque graphics is 19% smaller than WebP q90 at the same score; photos have no
equal-quality gain with the installed avifenc 0.11 / aom 3.6; every lossy variant for
transparent PNGs fell below the visually lossless range, so they stay lossless.

The source image remains byte-for-byte intact. Candidate dimensions must equal source dimensions. Encoder commands use argv arrays, not shell interpolation.

## Required acceptance matrix

- same filename uploaded twice → distinct WordPress paths and unchanged first SHA256;
- AVIF-capable request → AVIF only when valid/current;
- WebP-capable request → WebP or safe fallback;
- legacy request → original MIME;
- missing sidecar → original remains available;
- missing local original but verified offload → S3 restoration/delivery succeeds;
- deletion of an attachment → only its own metadata and sidecars are removed;
- `.ru` and `.com` show the same intended image while retaining their SEO host policy.
