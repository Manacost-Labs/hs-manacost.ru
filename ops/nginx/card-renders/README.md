# Card pictures on api.hs-manacost.ru/v1/renders/

Every card picture of the site, of manacost.net and of Deckview goes this way:

    Cloudflare → main nginx with a disk cache → hs-render-origin (a separate
    nginx, 127.0.0.1:18197) → hs-cards-renders-s3 (read-only rclone mount) → S3

| File here | Installed as |
|---|---|
| `http-cache.inc`, `location-cache.inc` | `/var/cache/nginx/hs-renders/`, inside the cache volume |
| `origin.conf` | `/etc/hs-render-origin/nginx.conf` |
| `hs-render-origin.service`, `hs-cards-renders-s3.service` | `/etc/systemd/system/`, the second one also `/srv/hs-cards/deploy/` |

The cache volume is the file `/data/hs-nginx-cache/volume.ext4` (26 GiB). Its
includes live inside it on purpose: if it is not mounted, nginx still starts and
the vhost uses its own route without a cache. The nightly backup of `/data` must
skip it: `/data/hs-nginx-cache` in `/etc/server-backup/data-volume.exclude`. The
WordPress deployment installs nothing from this folder.

## Why these values

On 18–25 December 2026 up to a thousand pictures a day were not delivered (504).
Each cause was reproduced on a separate copy of the chain, the last one next to the
live mount.

| Cause | Before | Now |
|---|---|---|
| One silent storage connection stopped every picture until rclone gave it up. On 22 December nothing was delivered for exactly five minutes | `--timeout` 5 min | 5 s: with 10–40 pictures a second the slowest one waited 7 s and none was lost |
| One worker waits for one picture, so a page with many new cards filled the queue | 4 workers: 305 of 440 lost | 32 workers: none lost |
| The cache held 3,600 pictures for up to 9 hours, English ones never | 1 GiB, 24 h | 7 GiB for tiles and 16 GiB for full size, 30 days, English too |
| rclone kept files on the system disk. Another service copies a 5 GB database there every five minutes, and new pictures waited for the disk | in four runs during such a copy 139 of 2,575 pictures took over 3 s, the longest 12.9 s | no files, nginx is the only cache: 14 of 2,575, the longest 4.3 s |

A replay of that week gives readers 9 of 10 pictures from the disk instead of 1 of 4.

What still gets lost: a picture that is not on the disk while the storage stays silent
twice in a row or needs more than 5 s for every answer. The next request asks again.
If rclone itself dies, systemd starts it again after 10 s. Until then new pictures get
500, or 404 if the folder is not mounted at all: after an unmount by hand, or as long as
the storage does not answer.

What is still slow: the mount reads the list of all 14,400 card folders again when it is
older than 15 s. That takes 1.3–2.2 s, and every new picture asked for meanwhile waits.

After 30 days a copy is renewed in the background, and the reader gets the old one at
once. Only the next request on the same connection waits for that renewal, for 10 s at
most if the storage is silent.

## A replaced picture

Pictures are replaced in place, and a page asks for the new one by a new `?v=` stamp.
For up to 16 s (`--dir-cache-time` 15 s and `--attr-timeout` 1 s) the mount may still
remember the previous length of the file. Whoever asks for the new stamp in that time may
leave a cut picture under it: here for 30 days, in Cloudflare and in browsers as well.

- Upload first, wait 20 s, then write the stamp. `ops/card-render/release.py` and
  everything that uploads in `/srv/hs-cards/jobs` do so. Do not raise either of the
  two times.
- An address without a stamp is never kept here, and elsewhere for 5 minutes. Only our
  own tools use such addresses, pages must not.
- The wait protects only the new stamp. Whoever asks for the previous one meanwhile may
  leave the new picture, even a cut one, under it. So after the rollback of a picture
  release drop the pictures of its cards under both stamps.

To drop one picture, delete its file and then clear the same address in Cloudflare.
A picture removed from the storage needs this too, otherwise it is given away for as
long as somebody asks for it. Tiles are in `small`, full size pictures and films in `large`:

```bash
key='/v1/renders/CARD/normal_512.webp?v=STAMP'
h=$(printf %s "$key" | md5sum | cut -c1-32)
sudo rm "/var/cache/nginx/hs-renders/small/${h: -1}/${h: -3:2}/$h"
```

## Install

Take the files from the merged revision. Do not start while `Promote production`
runs or shortly before the nightly restart (04:00 UTC). Keep the order: the new cache
remembers for a month, so the mount must stop giving away old and cut pictures first.

1. `python3 -B -m unittest tests.test_nginx_card_renders`.
2. Copy the installed files with `cp -a` into a dated private folder outside nginx
   and compare them with the previous revision of this folder. Stop on any drift.
3. Workers: replace `nginx.conf` of the origin and its unit, run `systemctl daemon-reload`,
   then `systemctl reload hs-render-origin`. Open downloads get 15 s to finish.
4. Mount: replace the unit and run `systemctl daemon-reload`. Then stop
   `hs-render-origin`, restart `hs-cards-renders-s3` and start `hs-render-origin`.
   With the origin stopped a new picture gets 502 for these seconds. Without that
   step it would get 404, which Cloudflare remembers.
5. Cache rules: replace the two `.inc` files, run `nginx -t`, then
   `systemctl reload nginx`. Sizes may change freely. A zone with another folder also
   needs another name: nginx refuses such a reload, and neither `nginx -t` nor
   `systemctl` notices it. Only the check below proves that the new rules work.
   Delete the folder of an old zone when no nginx process has a file open in it.

To enlarge the volume without stopping anything: `fallocate -l SIZE` on the file,
`losetup -c` and `resize2fs` on its loop device. Backups stop when `/data` has less
than about 50 GiB free.

## Check

- The same stamped address twice: `X-Render-Cache` is `MISS`, then `HIT`. An address
  without `?v=` is always `BYPASS`.
- One tile and one full size picture on hs-manacost.ru, hs-manacost.com and manacost.net.
- `sudo journalctl -u hs-cards-renders-s3 | grep 'corrupted on transfer'` names the
  pictures that somebody read while they were replaced. They may be cut: drop them.
  An empty answer proves nothing: rclone may not check a picture that two readers ask
  for at once.
- `/var/log/nginx/hs-render-timing.log`. Requests, refusals, cut pictures, from the disk:

```bash
sudo awk '{split("",f); for(i=1;i<=NF;i++){split($i,p,"="); f[p[1]]=p[2]}}
  f["status"]>=500{r++} f["cache"]~/^(HIT|STALE|UPDATING)$/{h++}
  f["status"]==200 && f["length"]!="-" && f["bytes"]<f["length"]{c++}
  END{print NR, r+0, c+0, h+0}' /var/log/nginx/hs-render-timing.log
```

A cut picture is often a reader who left the page. Many of them with `request_time`
of 10 s and more mean that the storage stopped in the middle.

## Rollback

Return the saved files in the reverse order. Cache rules always go first, because they
need the new mount: reload nginx and check that an English picture says `BYPASS` again.
Then the mount as in step 4. If rclone is dead, run
`sudo fusermount -uz /srv/hs-cards/renders-s3` before its start: the unit of #848 does
not do that, and nothing comes back. Then the workers, with a restart of
`hs-render-origin`, because its previous unit cannot be reloaded. The larger volume can
stay.

## Remember

Never search recursively in `/srv/hs-cards/renders-s3`: every folder is a request to
the storage. That is why only `www-data` and root can list folders there. Everybody
else can still read a picture by its full name.
