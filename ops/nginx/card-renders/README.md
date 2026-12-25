# Card pictures on api.hs-manacost.ru/v1/renders/

Every card picture of the site, of manacost.net and of Deckview goes this way:

    Cloudflare → main nginx with a disk cache → hs-render-origin (a separate
    nginx, 127.0.0.1:18197) → hs-cards-renders-s3 (read-only rclone mount) → S3

| File here | Installed as |
|---|---|
| `http-cache.inc`, `location-cache.inc` | `/var/cache/nginx/hs-renders/`, inside the cache volume |
| `origin.conf` | `/etc/hs-render-origin/nginx.conf` |
| `hs-render-origin.service`, `hs-cards-renders-s3.service` | `/etc/systemd/system/` |

The cache volume is the file `/data/hs-nginx-cache/volume.ext4` (26 GiB). Its
includes live inside it on purpose: if it is not mounted, nginx still starts and
the vhost uses its own route without a cache. The nightly backup of `/data` must
skip it: `/data/hs-nginx-cache` in `/etc/server-backup/data-volume.exclude`. The
WordPress deployment installs nothing from this folder.

## Why these values

On 18–25 December 2026 up to a thousand pictures a day were not delivered (504).
Each cause was reproduced on a separate copy of the chain.

| Cause | Before | Now |
|---|---|---|
| One silent storage connection stopped every picture until rclone gave it up. On 22 December nothing was delivered for exactly five minutes | `--timeout` 5 min | 5 s: the slowest picture waits 6–7 s and none is lost |
| One worker waits for one picture, so a page with many new cards filled the queue | 4 workers: 305 of 440 lost | 32 workers: none lost |
| The cache held 3,600 pictures for up to 9 hours, English ones never | 1 GiB, 24 h | 7 GiB for tiles and 16 GiB for full size, English too |

A replay of that week gives readers 9 of 10 pictures from the disk instead of 1 of 4.

The mount reads its folder list again every 15 s, so the first copy of a picture
takes 1–2 s. Do not raise `--dir-cache-time`: pictures are replaced in place, and
with an old list the previous picture would be stored under the new stamp for a year.

## Install

Take the files from the merged revision. Do not start while `Promote production`
runs or shortly before the nightly restart (04:00 UTC).

1. `python3 -B -m unittest tests.test_nginx_card_renders`.
2. Copy the installed files with `cp -a` into a dated private folder outside nginx
   and compare them with the previous revision of this folder. Stop on any drift.
3. Cache rules: replace the two `.inc` files, run `nginx -t`, then
   `systemctl reload nginx`. Sizes may change freely. A zone with another folder also
   needs another name: nginx refuses such a reload, and `nginx -t` does not notice it.
   Delete the old folder after the old workers exit.
4. Workers: replace `nginx.conf` of the origin and its unit, run `systemctl daemon-reload`,
   then `systemctl reload hs-render-origin`. Open downloads are not cut.
5. Mount: replace the unit and run `systemctl daemon-reload`. Then stop
   `hs-render-origin`, restart `hs-cards-renders-s3` and start `hs-render-origin`.
   With the origin stopped a new picture gets 502 for these seconds. Without that
   step it would get 404, which Cloudflare remembers.

To enlarge the volume without stopping anything: `fallocate -l SIZE` on the file,
`losetup -c` and `resize2fs` on its loop device. Backups stop when `/data` has less
than about 50 GiB free.

## Check

- The same stamped address twice: `X-Render-Cache` is `MISS`, then `HIT`. An address
  without `?v=` is always `BYPASS`.
- `/var/log/nginx/hs-render-timing.log`: count `status=504` and `cache=HIT`.
- One tile and one full size picture on hs-manacost.ru, hs-manacost.com and manacost.net.

## Rollback

Return the saved files, then repeat the reload or restart of the same step. The
larger volume can stay.

## Remember

- Never search recursively in `/srv/hs-cards/renders-s3`: every folder is a request
  to the storage.
- To drop one wrong picture from the disk cache, delete the file named by the MD5 of
  its key, `/v1/renders/CARD/normal_512.webp?v=STAMP`, then clear the same address in
  Cloudflare.
