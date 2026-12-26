# Card pictures on api.hs-manacost.ru/v1/renders/

Every card picture of the site, of manacost.net and of Deckview goes this way:

    Cloudflare → main nginx with a disk cache → hs-render-origin (a separate
    nginx, 127.0.0.1:18197) → S3

`hs-render-origin` asks `hs-render-signer` to sign every request to the storage. The
signer has the secret key and no network. The origin has the network and never sees the
key. The signer signs only reading, and only of card pictures.

| File here | Installed as |
|---|---|
| `http-cache.inc`, `location-cache.inc` | `/var/cache/nginx/hs-renders/`, inside the cache volume |
| `origin.conf` | `/etc/hs-render-origin/nginx.conf` |
| `sign.py` | `/usr/local/libexec/hs-render-signer/sign.py` |
| `hs-render-origin.service`, `hs-render-signer.service`, `hs-render-signer.socket` | `/etc/systemd/system/` |

The cache volume is the file `/data/hs-nginx-cache/volume.ext4` (26 GiB). Its
includes live inside it on purpose: if it is not mounted, nginx still starts and
the vhost uses its own route without a cache. The nightly backup of `/data` must
skip it: `/data/hs-nginx-cache` in `/etc/server-backup/data-volume.exclude`. The
WordPress deployment installs nothing from this folder.

## Why it is built so

On 18–25 December 2026 up to a thousand pictures a day were not delivered (504). The
origin read them from a folder, which rclone mounted from the storage. Each cause was
reproduced on a separate copy of the chain.

| Cause | Now |
|---|---|
| One silent storage connection stopped every picture. On 22 December nothing was delivered for exactly five minutes | it delays one picture for 3 s, then the next of the three addresses of the storage is asked |
| One worker waited for one picture, so a page with many new cards filled the queue | nginx reads the storage itself, no worker waits |
| Before a new picture the mount read lists of folders. The one of all 14,400 cards was read again every 15 s | no lists, one request for one picture |
| rclone kept files on the system disk. Another service copies a 5 GB database there every five minutes, and new pictures waited for the disk | no files, the cache of the main nginx is the only one |
| The cache held 3,600 pictures for up to 9 hours, English ones never | 7 GiB for tiles and 16 GiB for full size, 30 days, English too |

Measured on 26 December 2026: 45 pages of 10 tiles and 3 full size pictures that nobody
had asked for before, each page through both chains.

| Time until the picture is whole, median and p95 | Through the mount | Straight |
|---|---|---|
| tile | 2.2 s, 5.3 s | 0.1 s, 0.3 s |
| full size | 2.4 s, 6.0 s | 0.2 s, 0.6 s |
| all 13 pictures of a page | 3.0 s, 6.4 s | 0.4 s, 1.0 s |

300 new pictures at the same moment arrive within 2 s.

If the signer dies, systemd starts it again after 1 s, and requests wait for it in its
socket. What can still go wrong with a picture that is not on the disk yet (nothing of
this is kept, the next request asks again):

- All three addresses of the storage stay silent for 3 s each: 504.
- The storage pauses for 3 s in the middle of a picture: the reader gets only its beginning.
- The storage refuses the request (the key was replaced, the clock is wrong) or answers all
  three tries with an error: 502. The journal of `hs-render-origin` has a line with the
  answer, such as `refused: 403 /v1/renders/…`. After a new key restart `hs-render-signer`.
- The origin restarts: 502. It first finishes the open downloads. This takes about a second,
  or up to 9 s if one of them waits for a silent storage.
- The name server denies that the storage exists: 502, also for some seconds afterwards. If
  it is only silent, the origin goes on with the addresses it knows. An origin that has just
  started knows none and answers 502 until it learns them.

After 30 days a copy is renewed in the background, and the reader gets the old one at
once. Only the next request on the same connection waits for that renewal, for 10 s at
most if the storage is silent.

## A replaced picture

Pictures are replaced in place, and a page asks for the new one by a new `?v=` stamp.
Whatever was given away under a stamp stays there for 30 days: here, in Cloudflare and in
browsers.

- Upload first, wait 20 s, then write the stamp. `ops/card-render/release.py` and
  everything that uploads in `/srv/hs-cards/jobs` do so. The storage gives a picture away
  whole, the old one or the new one, but does not promise that the new one is seen at once.
- An address without a stamp is never kept here, and elsewhere for 5 minutes. Only our
  own tools use such addresses, pages must not.
- The wait protects only the new stamp. Whoever asks for the previous one meanwhile may
  leave the new picture under it. So after the rollback of a picture release drop the
  pictures of its cards under both stamps.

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
runs or shortly before the nightly restart (04:00 UTC).

1. `python3 -B -m unittest tests.test_nginx_card_renders`.
2. Copy the installed files with `cp -a` into a dated private folder outside nginx
   and compare them with the previous revision of this folder. Stop on any drift.
3. Signer: install `sign.py` and both units, run `systemctl daemon-reload` and
   `systemctl enable --now hs-render-signer.socket`. After a change of `sign.py`, of the key
   or of the service unit restart `hs-render-signer`: requests wait in the socket meanwhile.
   After a change of the socket unit restart `hs-render-signer.socket`, this restarts the
   signer too. A changed unit needs `systemctl daemon-reload` first.
4. Origin: replace `nginx.conf`, then `systemctl reload hs-render-origin`. Open downloads
   get 15 s to finish. A changed unit needs `systemctl daemon-reload` and a restart instead:
   meanwhile new pictures get 502, which nobody remembers.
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
  without `?v=` is always `BYPASS`. Ask the server itself with `curl --resolve`, because
  Cloudflare repeats the header of the answer it keeps.
- One tile and one full size picture on hs-manacost.ru, hs-manacost.com and manacost.net.
- `sudo journalctl -u hs-render-origin | grep -c 'upstream timed out'` counts silent
  answers of the storage. Most of them were repeated at another address and cost 3 s.
- `/var/log/nginx/hs-render-timing.log`. Requests, refusals, cut pictures, from the disk:

```bash
sudo awk '{split("",f); for(i=1;i<=NF;i++){split($i,p,"="); f[p[1]]=p[2]}}
  f["status"]>=500{r++} f["cache"]~/^(HIT|STALE|UPDATING)$/{h++}
  f["status"]==200 && f["length"]!="-" && f["bytes"]<f["length"]{c++}
  END{print NR, r+0, c+0, h+0}' /var/log/nginx/hs-render-timing.log
```

A cut picture is often a reader who left the page. Many of them with `request_time`
of 3 s and more mean that the storage stopped in the middle.

## Rollback

Return the saved files and repeat the steps for them in the reverse order: cache rules,
origin, signer.

The version before 26 December 2026 needs the mount. Its unit `hs-cards-renders-s3.service`
is in the history of this folder. Start it first, check that a picture can be read in
`/srv/hs-cards/renders-s3`, and only then return the origin.
