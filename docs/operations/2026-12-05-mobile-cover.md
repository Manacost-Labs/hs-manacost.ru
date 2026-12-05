# Compact mobile article cover and priority

Anonymous mobile articles can use a prepared crop alongside an existing 696w
PNG candidate. The original size, desktop markup, attachment metadata, image
link, alt text and no-JavaScript fallback are unchanged. The existing original
candidate remains in use when either asset is absent. Nginx chooses WebP or the
original PNG on a versioned URL, so this change does not replace immutable
cached URLs or the standard optimizer sidecars.

For the Renolock article, prepare the files beside
`2026/12/reno-chernoknizhnik-696x353.png`. Save an exact copy of this 696×353
crop as `reno-chernoknizhnik-696x353.manacost-mobile-v1.png`. Encode the
original crop using `cwebp -q 76 -sharp_yuv -m 6`, keeping alpha, to the
adjacent `.png.webp` sidecar. Verify SHA-256, MIME, dimensions and alpha and
install the new files without overwriting existing ones. They are media data
for the existing offload service, never Git artifacts. Verify modern WebP and
legacy PNG delivery while the original still matches its pre-change digest.

The two eagerly loaded cards on the anonymous homepage can use the same
prepared pair below 768px. The first card's mobile preload uses the same URL as
its picture source. Signed-in users, desktop, paged listings and cards without
a complete prepared pair keep their existing sources. No additional renditions
are generated.

The copy stage continues to upload both rendition files to primary and backup
S3. Deploy the reviewed `ops/s3-offload/verified_cleanup.py` from the exact
staging-tested commit as a separate worker update, so the two allowlisted
paths are not removed after seven days. The ordinary WordPress deploy does
not install this file. Keep a backup of the previously installed cleanup
script and do not manually run deletion to verify the change.

On the same mobile pass, small article illustrations with a known fixed slot
can use a size already in WordPress's srcset if it supplies between 1.5× and 2×
the declared width. Explicitly eager or excluded images, card layouts, the
lightbox source, and desktop are unchanged. For hosted Google Fonts CSS,
preserve all font faces, active stylesheet and no-JavaScript fallback, lower
only the priority of the asynchronous stylesheet and suppress the old Rocket
preload if a separate Perfmatters URL is now used.

Exercise core, Rocket and Perfmatters flows on staging before production.
Compare fresh mobile page loads and verify the image chosen over both regional
proxies, the public route, the mirror and direct origin. If reverting code,
the existing page cache invalidation brings back the old HTML. The added
versioned images may remain unused; no media deletion is needed for rollback.

## Regenerated WP Rocket drop-in

If a regional mobile cache receives desktop HTML despite a valid
`index-mobile-https-webp.html`, compare the installed WP Rocket buffer's
detector class to the class loaded in generated `wp-content/advanced-cache.php`.
The plugin release here requires `WP_Rocket_Mobile_Detect` during early cache
lookup. A drop-in from another release can instead load a namespaced class and
silently choose the desktop file.

Generate a candidate with the installed plugin's `rocket_container`
`advanced_cache` service and its `get_advanced_cache_content()` method. Verify
the class and paths, lint the candidate, rehearse on staging and back up the
previous drop-in before atomic installation. Do not copy the staging file onto
production because the paths differ. Keep Rocket options and the plugin package
unchanged. Verify separate mobile and desktop responses at origin before the
regional smoke tests. Roll back by restoring only the saved generated drop-in.
