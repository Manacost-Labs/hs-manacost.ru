# Shared origin availability monitoring — release 1

Owner: shared-origin-availability-monitoring. Source is `ops/monitoring` in
the HS repository because both WordPress sites use this origin. This package
is NOT WordPress runtime code and is NOT installed by `ops/deploy.sh`.
Do not promote unrelated WordPress changes to install these host tools.

## Scope and acceptance

- HS checks php-fpm84 plus php-fpm81 (still serves the login override),
  MariaDB, Redis and both PHP sockets. It also reads bounded aggregate status
  from both HS pools through their local Unix sockets. Koloda checks php-fpm84
  and its socket.
- Koloda checks canonical `.com`, all three configured A records, and the
  legacy `.ru` redirect separately. Public HTTPS verifies certificates.
- Quick local service/socket/log checks each minute, except full-check minutes.
  Existing detailed DNS, pages, assets, firewall and cache checks remain at 5m.
- One shared full/quick lock per site. Quick deadline 40s, full deadline 240s,
  followed by a 5s hard-kill bound. Lock contention, exec failure, timeout and
  check failures are written to existing logs and syslog.
- HS full run probes all three edges (MSK, NSK, DE; 9 attempts each) in
  parallel: 80s HTTP budget per edge, plus 36s DNS (12 lookups), 20s log parser
  and 30s local headroom: 166s within the 240s runner deadline.
- `dns_a` expects geo-steered answers: 1.1.1.1 (no ECS) returns the DE edge,
  77.88.8.8 the RU edges; a foreign-region answer from a public resolver is a
  WARN. Each authoritative NS is also asked with ECS subnets (Moscow,
  Novosibirsk, Germany, US), where a wrong-region answer is a FAIL.
  An offline failure-path test verifies every attempt and this budget. A
  pathological local stall can still hit the outer deadline and emits UNKNOWN.
- No new secrets, packages, listeners, database writes, cache purges, service
  restarts, firewall rules or changes to user authentication.

## Evidence semantics

`nginx_recent.py` counts a 300s window and emits aggregate counters only.
It never logs raw IPs, URLs, query values, headers or exception text.
When the sanitized attribution stream is configured, likely Wordfence blocks
are `wordpress` 503 responses with an upstream 503 and `Retry-After`. They are
reported separately from gateway and non-WAF failures; this remains an
attribution candidate rather than proof of the originating plugin.
The two `/mca` locations retain their separate standard access log and attach
the sanitized attribution format at the same location level. The monitor reads
that standard log as an additional input so its total and attributed counts
remain comparable without copying analytics requests into the main access log.

For the uploads SLO, use `upload_5xx` and `upload_responses` from the same
access window. Both count the original uploads and uploads-webpc routes,
including responses served locally. The broader `media_5xx` also includes
scripts, styles and the tooltip proxy. The attribution log only covers
failures and cannot supply a denominator. `upload_5xx_ppm` truncates to
whole parts per million and reports `na` for no observations. At 1,000 ppm
(0.1%) or above, the site operator should inspect the origin and image
fallback. Compare disjoint windows using summed counts. Consecutive
health checks overlap, and these observations describe the origin only.
For optional WebP/AVIF fetches, `variant_connect_timeouts`,
`variant_tls_timeouts` and `variant_header_timeouts` identify the phase
reported by nginx, even if the original image then succeeded. They measure
neither latency nor final client failures. Alert thresholds are unchanged.

Return 0 means below the thresholds. It can include a logged warning. Return 1
means at least three 502/504 responses, more than 20 attributed non-WAF 5xx,
more than two unattributed 5xx, more than 350 likely WAF 503 responses, any
observed root/admin 403, or any matched upstream error by default. The 350 threshold is a
bounded security-surge guard above the measured seven-day five-minute maximum;
ordinary WAF blocks do not page availability on-call. Without an attribution
argument, the helper retains the legacy >20 total-5xx threshold for Koloda and
offline compatibility. The HS wrapper requires its dedicated attribution log.
Return 2 (`UNKNOWN`) means logs are missing, unreadable, malformed, rotating
during the read, incomplete or too large to cover the window within budget.
Unprefixed error-log lines after a record (PHP stack traces, `print_r()`
dumps copied from FastCGI stderr) belong to that record; more than 200 of
them, or a log that does not start with a record, is still `UNKNOWN`.
Shell wrappers make either nonzero result fail the overall check.

The HS wrapper explicitly passes `--warn-recovered`. Only with matching access
and attributed 5xx totals, no home or media 5xx, no gateway errors and no
admin 403 can up to two events combined in five minutes result in a `WARN`.

- For each GET/HEAD 403 on the root, require at least four successful plain
  GETs of the home page and one such success at or after the latest denial.
  Requests with a query do not constitute evidence of recovery.
- For each optional AVIF/WebP timeout, require an nginx connection, handshake
  or header timeout on exactly the corresponding upstream sidecar and a 200
  for the same unversioned upload path within eight seconds. Count a success
  only once. Any 4xx or 5xx for the same unversioned GET in those eight
  seconds rules out recovery. Correlation cannot identify an individual client.
  Original, ambiguous or unmatched upstream errors still fail the check.

Keep the raw event totals, `matched_variant_timeouts` and `upload_404` in the
aggregate log. Investigate sustained warnings alongside regional probes.
Removing the flag restores strict thresholds. The Koloda wrapper stays strict.
The full HS check warns the origin operator below 10% or 20 GiB available on
`/` or `/data`, at 90% of a configured Redis memory limit, or at 4 GiB used
when Redis is uncapped. This initial warning threshold allows investigation
well before host exhaustion. Compare the trend with fork memory, queue growth,
I/O pressure and backup staging needs. Defer discretionary jobs if necessary.
Do not evict shared queues, flush Redis or prune backups in response to a warning.

The full check also reads the local backup health report. It warns if the
report is missing, invalid or older than an hour, or if database (9 h), core
(35 h) or media (35 h) backups failed or expired. No storage access is needed.
A warning does not mark the public site down.

Quick and full HS checks also report kernel I/O pressure from `/proc/pressure/io`.
Warn if the full-stall 60-second average reaches 5% or the reading is missing.
Check the competing disk workloads and free space before tuning PHP workers.

`fpm_status.py` accepts only the fixed PHP-FPM status fields and persists a
root-private aggregate state under `/run/lock/manacost-monitoring`. It returns
failure when a nonempty listen queue or at least 75% pool utilization persists
for two consecutive samples 30–150 seconds apart, or when `max children reached`
increments. A PHP master restart resets deltas by `start time`. Slow-request
deltas are reported for diagnosis but do not page by themselves. A failed,
too-early or stale measurement breaks streak continuity. The helper does not
retain process rows, request paths or client data.

Activation requires verifying the live pool contracts before installation:
PHP 8.4 must use `/var/www/php-fpm/hs-manacost-php84.sock`,
`pm.status_path=/fpm-status-hs-manacost` and `pm.max_children=32`; PHP 8.1 must
use `/var/www/php-fpm/6.sock`, the same status path and `pm.max_children=48`.
These values are explicit monitor inputs, not auto-discovered limits. Any drift
holds the release until the source defaults and tests are deliberately updated.

The parser considers the active log and only those plain or gzip rotations
(`.1`–`.7`) whose last write falls at or after the window start. This relies
on logrotate preserving mtime and the origin logging errors in UTC.
Plain files keep a 4 MiB tail. By default a gzip rotation that expands beyond
4 MiB yields `UNKNOWN`. Koloda keeps this default.

Only the HS wrapper passes `--gzip-tail`. During the first five minutes after
rotation this lets the parser reach recent requests behind a large old prefix.
It streams each eligible gzip through EOF to verify the CRC and retains only
its final 4 MiB. All gzip inputs together share 32 MiB compressed and 256 MiB
expanded per run, including old records in the main and Plausible access logs,
error log and attribution log. One extra decoded byte detects overflow. The
20s process deadline and alarm thresholds stay unchanged. `--warn-recovered`
has no effect on these limits.

For every clipped file the parser drops the first fragment and requires the
first complete timestamp to precede the window. Insufficient coverage, a
partial last row, corrupt gzip, a changed rotation, ambiguous copies or either
budget overrun yield `UNKNOWN` without emitting records or partial counts.
An empty sample means only that the parser observed no traffic.

## Alert triage

- `gateway_5xx>=3`: inspect the bounded owner counters, both FPM lines and the
  matching Nginx error category. Treat this as an availability incident; do not
  increase PHP workers until queue, CPU, memory and database evidence agree.
- `unattributed_5xx>2` or `UNKNOWN nginx_recent`: verify that the attribution
  include, vhost resource, log permissions and rotation are the exact deployed
  revision. Do not silence the alert by dropping the required log argument.
- `waf_503_candidate>350`: handle as a security surge and correlate aggregate
  Wordfence evidence. The signal is not proof that Wordfence caused every 503;
  do not disable the firewall to make the availability check green.
- `FAIL fpm_status`: distinguish a sustained queue, sustained 75% utilization
  and a new `max_children_delta`. Preserve the state file for the next sample.
  `UNKNOWN fpm_status` requires checking the local socket, CGI client, helper
  and root-private state directory before interpreting utilization.

## Verification and release

### HS-only gzip activation

After the checks and review in step 1 below, confirm that the HS cron entry
sets `HEALTHCHECK_NGINX_HELPER` to `/usr/local/lib/hs-manacost/nginx_recent.py`.
Back up this helper and `/usr/local/sbin/hs-manacost-healthcheck` with their
ownership, modes and SHA-256 digests. Shadow-test the pair with a synthetic
large rotation and compare only aggregates and exit codes.

For an authorized host installation, replace the dedicated HS helper first,
then its caller, each by atomic rename in its own directory. The old caller
omits `--gzip-tail` and remains compatible. Verify both installed digests
against `config/site-host.json`, quick and full checks, and the five scheduled
samples after the next rotation. Leave cron, logrotate, nginx and the shared
Koloda helper and wrapper unchanged.

For an authorized rollback restore the saved caller first, then the saved
helper. Verify both original digests and scheduled checks. The old pair can
again report `compressed_rotation_exceeds_budget` after rotation.

### Full installation for both sites

1. Run `python3 -m unittest discover -s tests -p test_availability_monitoring.py -v`,
   `python3 -m unittest discover -s tests -p test_nginx_wordfence_attribution.py -v`,
   `make check`, staged security scan and independent HIGH-risk review.
2. Shadow-run the exact candidate scripts with `HEALTHCHECK_LOG` pointing into
   a root-owned temporary directory and `HEALTHCHECK_NGINX_HELPER` pointing at
   the candidate helper. This writes no production configuration. Fixtures
   simulate inactive PHP, unreadable logs and corrupt rotations; never stop the
   shared production PHP service as a fault test.
3. Back up the exact two sbin scripts, two cron files, libexec runner, dedicated
   HS parser at `/usr/local/lib/hs-manacost/nginx_recent.py` and the
   existing `/usr/local/libexec/manacost-monitoring/nginx_recent.py`, retaining
   modes and ownership. Record whether `fpm_status.py` already exists, plus the
   candidate Git SHA and source/live SHA-256 per file.
4. Install the HS copy of `nginx_recent.py` at
   `/usr/local/lib/hs-manacost/nginx_recent.py` before updating its caller.
   The manual HS command uses the same path as the scheduled check.
   Install `nginx_recent.py`, `fpm_status.py` and the runner into
   `/usr/local/libexec/manacost-monitoring`;
   scripts into `/usr/local/sbin/{hs-manacost-healthcheck,koloda-healthcheck.sh}`;
   tmpfiles definition into `/etc/tmpfiles.d/manacost-monitoring.conf`.
   Create only `/run/lock/manacost-monitoring` root:root 0700 with tmpfiles.
   Use same-directory temporary files and atomic rename, then install the exact
   two cron files `/etc/cron.d/{hs-manacost-healthcheck,koloda-healthcheck}` last.
5. Exercise installed quick/full runs, confirm cron-produced timestamps, compare
   real homepage/article HTML from origin and regional delivery paths. An origin
   self-signed certificate is a separate TLS boundary, not a reason to disable
   certificate verification in public probes.

The HS Nginx attribution include, server resource and both location-level
Plausible directives must be installed and validated before the updated HS
healthcheck and cron are activated. After the graceful reload, wait more than
the 300-second observation window before the first candidate monitor run. The
parser skips pre-window legacy attribution records but treats a legacy record
inside the active window as `UNKNOWN`; this makes schema transition explicit
without deleting history. Shadow-run both FPM pools with a temporary root-owned
state directory; never stop or saturate a production pool as a fault test.

Rollback: disable the two candidate cron entries first. Restore the exact
recorded pre-state of `hs-manacost-healthcheck`, `koloda-healthcheck.sh`,
both copies of `nginx_recent.py`, `run-healthcheck.sh`, `hs-manacost-healthcheck.cron` and
`koloda-healthcheck.cron`; an originally absent target is moved into the release
backup rather than left active. Then restore the named Nginx files in the order
defined by the attribution runbook, run `nginx -t` and reload gracefully. This
prevents the new parser or runner from reading newly produced legacy-schema
records. No PHP/DB reload is needed. The inert new `fpm_status.py` and tmpfiles
definition may remain; do not delete logs or backups. Verify original hashes,
cron contents and every scheduled entrypoint against the recorded pre-state.
Do not roll back accurate failure reporting merely because an old hidden problem
becomes visible. Retain shadow and post-install evidence outside Git (no raw
production logs committed).

## Remaining stages — not part of this release

1. Independent outside-origin probes and notification delivery/heartbeat tests.
   Current syslog emission is not a tested phone/Telegram/pager alert.
2. Investigate retained firewall and asset-proxy failures; distinguish access
   policy denials from real reader failures before changing thresholds.
3. Measure FPM queue/utilization history before changing worker limits or cgroup
   limits for browser-heavy background work. Keep current PHP worker limits
   until CPU, RSS and DB evidence justify a change.
4. Thirty-day incident retention with measured disk budget, including PHP84
   slowlogs; attribution of slow cron/SQL queries and bounded background work.
5. Remove daily reboot only after replacement safety measures are verified;
   preserve regional stale-cache privacy and independently test tunnel paths.
6. Observe at least 24h then seven days before claiming a reduced incident rate.
   A short successful probe is not proof that intermittent 502s are eliminated.

## Regional route controller

`ops/monitoring/edge-multi-site-monitor.py` is the full source of
`/usr/local/sbin/edge-multi-site-monitor`, started every minute by
`edge-multi-site-monitor.timer` on the origin. It probes London, Moscow and
Novosibirsk and may take one Russian node out of rotation: it creates that
node's quarantine file, `/_edge_lb_health` answers 503 and Cloudflare stops
sending readers there.

- Moscow is `91.198.220.213`. It forwards TCP and serves hs-manacost alone, so
  its quarantine file is on the origin: `/run/manacost-timeweb/quarantine`. The
  file of Novosibirsk is `/run/edge-route-quarantine` on that node.
- The two are compared only on hs-manacost. A Koloda or HearthPulse failure is
  recorded and moves nobody: those sites have no second Russian node.
- The test file is compared with the last three versions the origin served, so an
  update of WordPress does not look like a broken node.
- Two failed runs in a row take a node out, ten clean runs in a row return it.
  Both nodes are never out at once.
- State: `/var/lib/koloda-monitor/edge-multi-site-state.json`. Log:
  `/var/log/edge-multi-site-monitor.jsonl`. A run takes about 22 seconds.

Until 25 December 2026 it probed the former Moscow node, which had stopped
answering on 22 December. Each run died on the time limit, so Novosibirsk stayed
in rotation with half of its packets lost.

To change it: run `python3 -m unittest tests.test_edge_multi_site_monitor`, then
the candidate on the origin with `--no-quarantine-act`, which writes neither
state nor log. Save the installed file, replace it atomically and read the next
two log lines. To roll back, restore the saved file. Never change a quarantine
file by hand.

## Keep direct.hs-manacost.ru independent of apex failover

Novosibirsk runs the host-managed `hs-manacost-health-failover` oneshot every
minute. The second writer lived on the former Moscow node and is gone. The
remaining one must manage only the A records for `hs-manacost.ru`. Otherwise a healthy Moscow is
re-added to `direct.hs-manacost.ru` even after the operator has pinned it to
Novosibirsk.

The current DNS policy is one DNS-only A record for the direct hostname (186.246.28.244, TTL 60). The retired test hostname keeps TXT only. Follow [the release runbook](ci-release.md) for its deny-only vhosts. Do not apply historical test routing, staging smoke or listener instructions below.

### Historical configuration before retirement

The former DNS state for `test.hs-manacost.ru` and `direct.hs-manacost.ru`
is one DNS-only A record each, `186.246.28.244`, TTL 60. These two names
depend on Novosibirsk. Both Russian proxies must remain eligible on the public
domains. Keep the existing Cloudflare load balancers and health checks.

1. Confirm staging still challenges unauthenticated requests and returns
   `noindex` through Novosibirsk. Verify the direct hostname's certificate,
   complete homepage and SHA-256 of the 512px PWA icon on that edge.
2. On private copies of `/usr/local/sbin/hs-manacost-health-failover` from
   **both** hosts verify SHA-256
   `50166ece322201cd684b0a84f9f56bf79441a864ad2e40520106c72e3ad5343e`.
   Apply `ops/monitoring/hs-manacost-health-failover.patch` with
   `patch --batch -F0`. Run
   `python3 ops/monitoring/verify-edge-failover.py PATH_TO_PATCHED_COPY`.
   It checks the reviewed digest and exercises the real DNS planner offline.
   Running the live controller with `--dry-run` still writes health state.
3. This host configuration is separate from the WordPress deployment. On
   Novosibirsk first, then Moscow, take the service's exclusive
   `/run/hs-manacost-health-failover.lock`, recheck the original digest,
   back up the original in a root-only directory and atomically install
   the checked copy with unchanged ownership and permissions. Verify SHA-256
   `1697694fdcd7797aae7b0cc8fac0b09a9ba67052b72aa48ab281552693775cbd`.
   Keep the timers active. Stop on any unexpected state.
4. Only after both writers have changed, confirm the exact DNS records
   and remove only the Moscow A record for `direct` if still present.
   Wait for two successful timer cycles and at least one TTL. Verify both
   authoritative nameservers and regional resolvers, TLS, full transfers,
   staging protection and the original steering for both public domains.
   Test the public Moscow IP from Russia and track the European probe separately.

For an authorized rollback, check the installed digest, restore both backups
under the same locks and verify the original checksums. The next primary
cycle can restore Moscow on `direct`. Recheck authoritative answers and
regional transfers. Restoring the separate staging A record to Moscow needs
its own DNS reversal. Never change the staging TXT record.
