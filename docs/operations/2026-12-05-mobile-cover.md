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

## WP Rocket 3.21.3 → 3.24.3 and the mobile cache

Both releases use `wp-content/advanced-cache.php` before regular plugins load.
3.21.3 looks for `WP_Rocket_Mobile_Detect` and 3.24.3 looks for
`WP_Rocket\Dependencies\Detection\MobileDetect`. Keeping the 3.21.3
drop-in after the update makes an iPhone select the desktop cache file.

Before merging the plugin update or starting its staging deployment, use the
reviewed release checkout on the origin to install the transition on staging.
The operator tool verifies the vendor template digest and matches the existing
drop-in byte for byte. It preserves the site's mobile setting and renders the
absolute plugin, cache and configuration paths for that environment. When
mobile caching is active it loads each available version's detector. The
transition requires PHP 7.4 or newer. The deployed PHP runtime is 8.4.

```bash
sudo /usr/bin/python3 -I ops/plugins/rocket-dropin.py staging check
sudo /usr/bin/python3 -I ops/plugins/rocket-dropin.py staging install
sudo /usr/bin/python3 -I ops/plugins/rocket-dropin.py staging check
```

Check a prepared public article on staging using desktop and iPhone user agents
with the same WebP Accept header. Verify the respective HTML and cache filenames
`index-https-webp.html` and `index-mobile-https-webp.html`. Once staging
passes, run the same three commands with `production` **before the release
can be promoted**. This transition also works while production still runs
3.21.3. After the staging upgrade callback has run, repeat `staging install`
and `staging check`: the callback can regenerate the writable staging file as
the native 3.24.3 loader. Expect `transition` with the original mobile setting,
then repeat the staging device checks before promotion. After the production
upgrade, repeat `production install` and `production check`, then check both
devices at origin, on the canonical site and mirror, and through the Moscow
and Novosibirsk proxies.

The tool verifies a mode-0600 backup in the private directory
`/var/backups/hs-rocket-dropin-3.24.3/`, prints its path and commits the
replacement with a same-filesystem rename. It verifies the installed bytes,
owner, group and mode. An unrecognized installed file, unsupported permissions
or a backup mismatch stops installation for investigation.

Immediately before rolling back the plugin on either site, run `install` and
`check` for that site again and confirm `transition` with the original mobile
setting. If the callback regenerated the native loader, reinstallation requires
the verified backup of the original 3.21.3 loader for that site and mobile
setting. A missing or damaged backup blocks the package rollback for investigation.
Then restore the outgoing plugin through the approved release procedure.
Once 3.21.3 is back, use the matching site name
with `rollback` and then `check` to restore and verify the exact original
bytes from its backup. Repeat the two device checks.
