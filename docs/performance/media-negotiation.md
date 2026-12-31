# S3-aware media negotiation: bounded rollout

## Scope and current status

The new configuration is deliberately separate from the active resources. It is
not included by the normal WordPress deployment. The initial route matches only
the four synthetic `hs-media-7716-dfxxbv2-{staging,production}-{png,jpg}` prefixes
under uploads/2026/09. Arbitrary articles, old images, GIF, native WebP/AVIF,
upload handlers and the separate Koloda WordPress are outside this phase.

The previous media worker correction is committed as fd89f0a in PR64. It is
already present in the three-file production hotfix; a full runtime release
must include that commit. This Nginx change does not deploy WordPress/main.

## Lossless effort and missed uploads

Transparent PNGs are encoded with lossless method 4. A candidate that misses the
5% saving is encoded again with method 6, which wins on some large screenshots
(`mulligan-1-4.png`, 567 KB: 714 KB against 380 KB). On 83 large transparent PNGs
this took 92 s of CPU instead of 678 s for method 6 alone, at 3% more bytes.

The hourly `hs_local_image_optimizer_requeue_lost` sweep also queues JPEG/PNG
uploads from the last 30 days that have neither a queue nor a result mark. Import
scripts that insert attachments without generating metadata skip the usual hook.
It takes at most 20 per run and only while the queue is idle. The backfill below
covers 2021-2025; about 7800 uploads from January to September 2026 without a
result are in neither set and need a separate run with explicit `ids=`.

## Edge purge after sidecars appear

Edges cache the first format they fetch, so an image opened before its sidecars
exist stays an original there. On 2026-12-22 Chrome got originals for 22 of 31
recovered images from London and 26 of 31 from Novosibirsk; Moscow does not cache
uploads (since 2026-12-31 the [origin image store](../../ops/nginx/media-negotiation/README.md)
covers it). When the optimizer finishes an attachment, `manacost_cache_purge_images`
removes only its image URLs from every configured edge. It runs 3 minutes later:
`open_file_cache` on the origin remembers a missing sidecar for up to 120 s. An
unreachable edge is skipped for 10 minutes; a failed batch is repeated hourly,
three attempts in total. Browsers may still keep their own copy for up to 7 days. The archive
backfill runs jobs directly, without a queue mark, so it does not schedule these
purges and keeps its own purge step below.

To check an edge, send a GET with Chrome's full image header
`image/avif,image/webp,image/apng,image/svg+xml,image/*,*/*;q=0.8`: a short Accept
or a HEAD request uses a different cache entry and can hide a stale original.

## 2021-2025 archive: sidecar backfill, then routing

Approved by the owner on 2026-10-20: originals stay untouched; WebP/AVIF
sidecars are created next to them by the installed optimizer and served the
same way as 2026+ uploads. The route now matches 2021 through 2099. Activate
it only after the backfill has covered the archive (otherwise every cold miss
adds two S3 sidecar probes).

Backfill runs as the PHP-FPM user in bounded batches. Production uses a
nightly timer (hourly 00:00-06:00 Moscow time, 55-minute batches):

```bash
sudo install -d -m 755 /usr/local/libexec/hs-manacost-media-backfill
sudo install -m 644 ops/media/backfill-sidecars.php /usr/local/libexec/hs-manacost-media-backfill/
sudo install -m 755 ops/media/backfill-run.sh /usr/local/libexec/hs-manacost-media-backfill/
sudo install -m 644 ops/systemd/hs-manacost-media-backfill.{service,timer} /etc/systemd/system/
sudo install -D -m 644 ops/s3-offload/backfill-cleanup-limit.conf \
  /etc/systemd/system/hs-manacost-s3-offload.service.d/backfill-cleanup-limit.conf
sudo systemctl daemon-reload && sudo systemctl enable --now hs-manacost-media-backfill.timer
```

Progress: `journalctl -u hs-manacost-media-backfill` (JSON lines per attachment
and a summary per batch) and `systemctl list-timers hs-manacost-media-backfill.timer`.
When no unfinished attachment remains, the runner prints `complete`, the
wrapper writes `/var/lib/hs-manacost-media-backfill/complete` and the service
disables its timer. Remove that file to allow another run.

The runner processes only attachments without `_hs_local_image_optimizer_finished_at`,
newest first (or explicit `ids=`), and calls the optimizer synchronously. Before
each attachment it waits while the one-minute load exceeds `max_load`, while the
optimizer lock is held or fresh new-upload jobs are due (a backlog overdue by
more than ten minutes means no queue runner and is ignored), and stops below
`min_free_gb` or at `max_minutes`. The optimizer hydrates absent sources from
the public bucket; the runner deletes only those temporary local copies
afterwards, so the offload worker does not re-upload the originals and disk
stays bounded. Sidecars stay local until the offload worker copies them to the
primary and backup buckets; verified cleanup removes them after seven days. The
drop-in raises `HS_S3_CLEANUP_LIMIT` from 100 to 500 files per run while the
backfill produces ~26 sidecars per attachment; remove it after completion.

Coverage (finished and successfully processed attachments per year):

```bash
sudo -u koloda wp --path=/var/www/koloda/data/www/hs-manacost.ru eval-file \
  /usr/local/libexec/hs-manacost-media-backfill/backfill-sidecars.php years=2021-2025 coverage=1
```

For archive activation at 95 percent coverage or higher, run `make nginx-media-test`.
With separate origin approval, save both live includes in a new private backup
directory and compare them with the reviewed files. Preserve any additional
live TLS settings, including `proxy_ssl_verify_depth`. Prepare both candidates
away from the active includes and review the resulting diff before installation.
Install `server.conf` and `proxy.conf` together before testing or reloading.
Mixing versions can duplicate `proxy_next_upstream` or change the retry policy.

```bash
sudo nginx -t && sudo systemctl reload nginx
```

Check one backfilled URL on the origin with `Accept: image/avif,image/webp,*/*`
(expect `Content-Type: image/avif` or `image/webp`, `Vary: Accept`) and without
Accept (expect the original). Edges cache uploads per Accept variant for 30
days, so purge `/wp-content/uploads/202[1-5]/` on Moscow, Novosibirsk and
London, then repeat the check through each edge with `curl --resolve`.

If validation fails, restore both saved files before any reload. For an
approved rollback of archive activation, restore both includes, run
`nginx -t`, reload and purge the same prefix. Preserve sidecars and originals.

## Next source candidate: new uploads

The next candidate expands only the Nginx match from the synthetic fixture to
calendar upload paths from 2026 through 2099. It still excludes the pre-2026
archive, GIF, explicit WebP/AVIF URLs, upload handlers and Koloda. The same
bounded sidecar fallback remains in place: an unavailable AVIF or WebP returns
the canonical original instead of an error. This is a held source candidate:
`deploy-canary.sh` must not be used to widen the active fixture canary. The
staging virtual host has an independent media route, so a separately reviewed
staging install/rollback and a real authenticated staging media probe are
required before an exact commit can be activated there or in production.

## Delivery contract

1. Explicit AVIF support with positive quality: try the adjacent local sidecar,
   then the exact S3 sidecar key.
2. Unavailable AVIF and explicit WebP support: try local WebP, then S3 WebP.
3. No acceptable/available variant: try the original local path, then original
   S3 key. A failure of the canonical object retains its real failure status.

Only optimizer-published sidecars are eligible; the optimizer already validates
dimensions, decoding and savings before publication. Nginx does not encode,
modify, copy or delete images. S3 is a fixed HTTPS destination, with certificate
verification. Cookies, Authorization, client bodies and S3 request identifiers
are not forwarded/exposed. Negotiated canonical URLs return full 200 responses
for Range/If-Range requests: S3 conditional range support and date validators
shared across formats must not splice bytes of different representations.
Explicit sidecar URLs retain the existing range behavior.

Absent/wildcard/malformed Accept values conservatively select the original.
Explicit q=0 excludes a format, including contradictory duplicates. Relative
quality weights do not override server preference among explicitly supported
formats; this is not a general-purpose Accept parser.

All negotiated branches emit Vary: Accept. Successful public results have a
five-minute cache lifetime, not immutable/year-long caching. Errors are no-store;
staging is private/no-store. A local mtime/length ETag cannot alias two formats:
local ETags and If-Modified-Since comparisons are disabled in these branches.

## Regression checks

`make nginx-media-test` starts an unprivileged isolated Nginx, fake S3 and two
independent loopback cache proxies. It is part of `make check` and CI. It covers
local/remote AVIF/WebP/original, missing 403/404, 429/5xx, unsupported Accept,
explicit-format URLs, HEAD/Range, encoded names/query strings, anonymous and
BasicAuth states, upload rejection, credential isolation and cache variation.
It also drops the first request to each of two loopback object-storage peers,
then proves the next request reaches a recovered peer without entering a
`no live upstreams` interval. Default passive failure accounting produced
`502, 502, 502`; the protected source produces `502, 502, 200`.

The fixed S3 host uses `max_fails=0`. All resolved addresses serve the same
dependency. These are per-operation limits.

### Origin image store (2026-12-31)

On 2026-12-30 the TLS endpoint of the S3 region became slow: TCP connected in
5 ms without loss, while the handshake took up to 6 s and the first byte up to
12.5 s. Timeouts in the origin error log grew from 32 to 2049 per hour. Images
absent on the local disk answered 504, most of all through Moscow, which has no
image cache. Longer waits for the original (PR #951) helped 82 % of JPEG/PNG
requests, 14 % of readers left before the answer.

Both public routes now read S3 only through a private server on
`127.0.0.1:18098`, which keeps images on `/data`. It allows 5 s to connect and
12 s between reads, up to three attempts started within 8 s, and finishes the
download after the reader has left. An HTTP answer never triggers a retry. The
public routes wait 2 s for an optional AVIF or WebP and 25 s for the original,
without retries of their own. Storage rules, purge, installation and rollback
are in [the store runbook](../../ops/nginx/media-negotiation/README.md).

The initial assertion failed against the previous JPEG-only route before the
new configuration was written.

### Connection reuse (2026-10-27)

The S3 pool `hs_media_verified_s3` keeps idle connections. Since 2026-12-31 it
also serves `resources/00-object-storage-fallback.conf` through the image store.
Before this, every object storage miss opened a new TCP+TLS connection to Paris
(30-60 ms measured from the origin). In the 24 hours to 2026-10-27 16:20 UTC the origin logged 293
upstream timeouts, 290 of them on this route (99 while TLS handshaking, mostly
AVIF/WebP variant probes), and an original-format miss surfaced to a client as
504 after a handshake timeout. OVH closes an idle connection after 60 s
(measured), so `keepalive_timeout 20s` expires pooled connections first; the
static check asserts that the pool declares `keepalive` and stays below 60 s.
On the fallback route the change was measured on the origin before being
codified: S3-only 2015-2016 JPEGs went from p50 60-72 ms to 21-41 ms.

This test does not prove the live regional cache configuration, real upload
latency, realistic compression ratios or authenticated production editor flows.

## Activation gates and rollback

Install reviewed immutable copies of these four files under
`/etc/nginx/hs-media-negotiation/`. Include `http.conf` at HTTP context and
`server.conf` before general upload regexes in the target virtual host. Staging
has its own media locations: changing production resources alone cannot test
staging. Retain BasicAuth and each host's robots policy throughout.

Before any live activation: independent review, passing full checks, exact-file
backups, `nginx -t`, and a named restore path. Ordinarily activate staging first.
On 2026-09-10 the user explicitly directed immediate production optimization
instead of supplying access through staging BasicAuth. For this phase that
authorizes only the bounded production fixture canary after isolated tests;
it does not authorize bypassing authentication or widening the rollout blindly.
Compare
real S3 fixture bytes/MIME/status for modern/WebP/legacy Accept, missing variants
and first/repeated requests. Rehearse exact config rollback. Then activate only
the canary on primary and mirror; repeat pinned-TLS origin, public DNS, Moscow
and Novosibirsk comparisons, alternating formats through the same URL/cache.

Rollback removes only the new include(s) and restores their recorded previous
files, runs `nginx -t`, gracefully reloads and repeats the same fixture checks.
No cache purge-all, Redis flush, source deletion or broad media processing is
part of activation or rollback.

## Before broadening beyond the canary

- Confirm both actual regional cache layers honor Vary or use representation
  keys; otherwise fix that owning layer first.
- Measure cold/warm timings and S3 request amplification. This bounded canary
  adds up to two sidecar probes per cold original request. The image store above
  now remembers both a found and a missing sidecar.
- Select a verified-availability index or bounded cache strategy if missing
  variants add unacceptable latency/load. Do not infer existence from filenames.
- Check original source hashes and dimensions/visual quality on real deck/text,
  alpha and photographic samples; do not use padded synthetic size reductions
  as advertised savings.
- Only then expand to new uploads and separately inventory older images.

## First production attempts and corrected boundary

The first immediate post-reload request reached an old worker (original MIME,
year-long cache header). Automatic disable succeeded. Subsequent activation
waited for an actual new Vary/300-second response before checking the matrix.

The next attempt correctly delivered the selected origin formats and multiple
regional responses, but one mirror WebP request fell back to JPEG. The image
remained available and the canary was disabled. The origin recorded S3 TLS
verification error19; three independent SNI/CA handshakes verified successfully.
Session reuse from the legacy unverified implicit S3 upstream is a suspected
cause, not a conclusively traced handshake. The corrected candidate uses a
dedicated named verified upstream to isolate its peer/session state while
retaining certificate verification and the same fixed S3 hostname.

No article, image source, object or regional configuration changed. Both failed
attempts exercised the restore path; their evidence and retained inactive
configuration are preserved under the named production backup directory.

## Completed production canary, 2026-09-10

Runtime configuration revision: `e0a8833` (PR69). The worker hotfix PR64 was
merged as `a1eb727`; its main Quality and staging deployment passed. No full
WordPress production deployment was performed during this phase.

The TLS mechanism was independently reproduced with a disposable CA and real
loopback Nginx: unverified legacy request200, verified shared upstream502 with
exact certificate error19, dedicated verified upstream200 twice. This is now a
durable `make nginx-media-test` regression using the actual source proxy/maps.

| Final v2 operation | Real HTTP checks | Result |
| --- | ---: | --- |
| Enable verified upstream | 84 | Expected bytes, MIME, Vary and five-minute TTL |
| Disable / rollback | 12 | Original formats and exact original fixture bytes |
| Re-enable same artifacts | 84 | Expected formats and bytes on all seven routes |

Each enabled matrix covered PNG/JPEG, modern/WebP/legacy Accept, first/repeat,
origin, public DNS, mirror DNS and both regional nodes for both hosts. Direct
edge responses included verified cache HITs without changing representation.
Queries were unique per operation/node and retained by the configured cache
key; this avoids confusing an old original-only cache entry with new behavior.
Existing no-query image cache entries were not purged. No TLS error recurred
during the two final matrices; this is a bounded observation, not a lifetime
availability guarantee.

The synthetic696px PNG was4762bytes original /842WebP; JPEG14623original /
4074WebP /961AVIF. These prove delivery, not representative compression savings
or an authenticated editor/page-speed improvement.

Final configuration files live under `/etc/nginx/hs-media-negotiation/`; only
two new autoload includes were added. All29 pre-existing production resource
files and allthree existing vhost files matched their before-hashes afterward.
Nginx, PHP84 and the S3 timer remained active. No database, image, S3 object,
article, credential, regional configuration or existing WordPress runtime file
was edited.

- Current exact artifacts and reversible operation state:
  `/var/backups/hs-manacost-deploy/20260910-media-negotiation.3oJvCT`.
- Superseded inactive artifacts remain recoverable in
  `/var/backups/hs-manacost-deploy/20260910-media-negotiation.KauCFD/inactive-v1`.
- HTTP evidence: `/tmp/hs-media-negotiation-live.rvAQoC`.
- Executable rollback: run the committed `deploy-canary.sh disable` with the
  current backup path, wait for an actual original-only response, then verify.
  `systemctl reload` alone is not proof that new workers are answering yet.

Current activation is still **only the four synthetic prefixes**, not all new
uploads or the whole library. Broadening requires the availability/cache work
listed above, real-content quality sampling, public cache Range/If-Range checks,
and an upload/editor benchmark. Persisted local cleanup, independent restore,
old-media backfill and the50MiB authenticated HTTP/editor flow remain separate
unfinished plan items. No production optimization of Koloda was included here.
