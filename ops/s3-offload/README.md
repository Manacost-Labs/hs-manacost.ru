# S3 media offload worker

`worker.sh` is the versioned source for
`/usr/local/libexec/hs-manacost-s3-offload/worker.sh`. The existing systemd timer
runs the installed copy every five minutes. Credentials remain in the protected
server JSON file and must not enter Git.

The worker copies eligible images to the public primary S3 bucket and to the
private `hs-manacost-backups-3az/media-offload` bucket. The second copy is in a
different bucket but uses the same storage account. Both copies retain the exact
source bytes; WebP/AVIF remain adjacent sidecars. WordPress creates responsive
sizes before the optimizer processes the attachment.

Local cleanup is disabled unless the service has `HS_S3_DELETE_LOCAL=1`. When
enabled, `verified_cleanup.py` considers files that are at least seven days
old, oldest first: 100 per run, or `HS_S3_CLEANUP_LIMIT` up to 500. For each file
it hashes the local bytes, restores the exact primary and backup objects into
temporary files in turn, compares both SHA256 digests, checks that the local file
stayed unchanged, removes the copy of this address from the origin image store
(`HS_S3_IMAGE_STORE`, see [its runbook](../nginx/media-negotiation/README.md)),
and only then unlinks the local file. A failed upload, unreadable bucket or
checksum mismatch retains the local file. WordPress can hydrate an offloaded source in the supported editor
and optimizer contexts. Disk-capacity monitoring remains necessary for the
seven-day working set and temporary restorations. The exact prepared article
cover paths in `RETAINED_LOCAL_MEDIA` continue to be copied to both buckets,
but are not local-cleanup candidates because their origin negotiation depends
on a local PNG and WebP pair. Both remote reads use
`rclone copyto` with a 180-second process timeout. On 2026-09-28, five reads of
the same 90 KB object had median times of 15 seconds with `cat` and 0.114 seconds
with `copyto`; all SHA256 digests matched. Only one restored object occupies
temporary space at a time.

### Files that stay local

Only the year folders of the media library are released. Plugins that own the
other upload folders, such as `hs-card-library` and `hs-archetypes`, look their
pictures up on disk, so those folders and loose files in the uploads root stay
local.

A file whose copies do not match is held in place and listed in
`HS_S3_HELD_STATE` (`/var/lib/hs-manacost-s3-offload/held.json`), so the next run
moves on to younger files. A differing copy is checked again after 30 days, an
unreadable one after a day, and any held file as soon as its size or modification
time changes. Repeated checks go after files not seen before. Losing or damaging
the list only repeats the checks. The worker never replaces a differing public
object: which version is right is an owner decision.

Install `held-state.conf` as a service drop-in and run `systemctl daemon-reload`
before installing the script. Without it the read-only file system rejects the
list and the oldest held files block the queue again.

Install `image-store.conf` the same way. Without it the service cannot write to
the image store and holds every file.

Before each run the worker asks both the sites and the bucket itself for one
image without credentials. The sites may answer from the image store, so only
the second answer proves that readers can still fetch a released image.

### Enabling, checking and rolling back

Before enabling cleanup on production, confirm a fresh database backup and a
successful restore drill, test one disposable image through primary delivery
and backup restoration, and verify that its attachment metadata remains
readable. Install the versioned `enable-verified-cleanup.conf` as the systemd
service drop-in only after those checks pass. Removing this drop-in and
restarting the timer is the immediate rollback switch; it leaves both S3 copies
intact. Do not switch back to `rclone move`.

Verify the candidate with `python3 -m unittest tests.test_s3_offload_worker tests.test_s3_verified_cleanup -v`,
`bash -n ops/s3-offload/worker.sh`, and `make check`. After the exact commit passes
staging, install both scripts in the runtime directory and compare their SHA256
with the committed files. Keep a private copy of the previous installed files
for rollback. Let the next timer run, then check the service result, local
source, both S3 objects and public image on origin and both regional proxies.

Rollback first disables `HS_S3_DELETE_LOCAL`, then restores the previous scripts
from the private copy and runs `bash -n` before the next timer event. If the
previous script uses `rclone move`, rollback resumes deletion of local originals,
so use it only after reviewing the data-loss risk.
