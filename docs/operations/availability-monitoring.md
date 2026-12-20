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

Return 0 means below the thresholds, not proof that the site works. Return 1
means at least three 502/504 responses, more than 20 attributed non-WAF 5xx,
more than two unattributed 5xx, more than 350 likely WAF 503 responses, any
observed root/admin 403, or any matched upstream error. The 350 threshold is a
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

Reads are bounded to a 4 MiB tail per regular log, plus only recent `.1`–`.7`
plain/gzip rotations. Compressed input has a 4 MiB decompressed limit; exceeding
it is UNKNOWN, not a full-file decompression. A timestamp before the requested
window must be present at a clipped boundary. Worst case: 15 files per log,
bounded individually, and an independent 20s process deadline.
Current host error-log timezone is UTC. Rotated-file mtime must retain last-write
time (current logrotate behavior); a different rotation scheme requires adapting
the tests. No request records means no observed traffic, not proven health.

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

1. Run `python3 -m unittest discover -s tests -p test_availability_monitoring.py -v`,
   `python3 -m unittest discover -s tests -p test_nginx_wordfence_attribution.py -v`,
   `make check`, staged security scan and independent HIGH-risk review.
2. Shadow-run the exact candidate scripts with `HEALTHCHECK_LOG` pointing into
   a root-owned temporary directory and `HEALTHCHECK_NGINX_HELPER` pointing at
   the candidate helper. This writes no production configuration. Fixtures
   simulate inactive PHP, unreadable logs and corrupt rotations; never stop the
   shared production PHP service as a fault test.
3. Back up the exact two sbin scripts, two cron files, libexec runner and the
   existing `/usr/local/libexec/manacost-monitoring/nginx_recent.py`, retaining
   modes and ownership. Record whether `fpm_status.py` already exists, plus the
   candidate Git SHA and source/live SHA-256 per file.
4. Install `nginx_recent.py`, `fpm_status.py` and the runner into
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
`nginx_recent.py`, `run-healthcheck.sh`, `hs-manacost-healthcheck.cron` and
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

## Moscow HTTPS probe route on the origin

The European origin intermittently received only 16,366 body bytes of large
HTTP/2 responses from Moscow. The same public endpoint delivered the complete
files from Novosibirsk. For the RU pool, use the existing Novosibirsk SSH
jump host to reach **194.67.92.242:443**. Only the probe's source changes.
TLS verification, SNI, region checks, the three site checks, file hashes and
the two-cycle quarantine rules stay in force. No visitor routing, DNS,
nginx, origin tunnels or firewall rules are changed by the service.

The root-owned runtime directory is mode 0750. The socket is 0660 for root
and the existing production runner group. A missing or inaccessible socket
selects a direct check. A transfer failure on a selected route fails that
probe. The shared monitor records `transport` per signal. When time permits
it also records `moscow_direct`, a four-second EU file probe after the
regional decision. Check that field separately to track the EU path.
Novosibirsk connectivity is now a dependency of regional measurements.

### Activation and rollback

1. On the origin, verify the existing SSH alias `koloda-ru-novosibirsk-jump`,
   pinned host key and runner group. Verify `manacost-moscow-probe.service`
   with `systemd-analyze verify`. The two installed files in `/usr/local/sbin`
   must match these pre-change SHA-256 values. Stop on drift.
   - `hs-manacost-healthcheck` — `f27a5f5dd189268464546bc23acf077c2994b1efab7f1577e09961548d04e6b1`
   - `edge-multi-site-monitor` — `e57047a5ea516202d8f5c48d45ea0e3fde18accd6b84433dd7f50d80d6a3f637`
2. Back up both scripts with ownership and modes in a root-only directory.
   Record the Git SHA and whether the unit existed. The shared controller is
   host-managed. Apply `ops/monitoring/edge-multi-site-monitor.patch` to a
   private copy using `patch --batch -F0`. Verify Python syntax and SHA-256
   `710324ecd71b5a8093a0d0f3ba926da70331e67b483ac999acdaafc7c09ee22a`.
   Shadow-run with isolated state and logs, `--no-quarantine-act` and a
   temporary socket. Verify staging, the three regional SHA checks, rejection
   of a bad hash and an independent direct sample.
3. Install the reviewed unit under `/etc/systemd/system`, reload systemd and
   enable it with `--now`. Check socket permissions and run staging smoke as
   the runner. Atomically replace just the two scripts with their reviewed
   versions, preserving ownership and modes. Run production smoke and check
   the next scheduled cycles. Allow the controller to recover automatically.
   Verify the public Moscow health endpoint and watch all regional signals.
4. To roll back, restore the two saved scripts atomically after checking for
   drift. Disable and stop the new unit, remove only that unit if previously
   absent and reload systemd. The smoke script resumes direct connections
   when the socket disappears. Verify hashes, probes and controller state.
   Never change the quarantine file by hand.

## Keep direct.hs-manacost.ru independent of apex failover

The two Russian edges run the host-managed `hs-manacost-health-failover`
oneshot every minute. Moscow is the primary writer. Novosibirsk can take over
when Moscow fails. Both must manage only the A records for `hs-manacost.ru`.
Otherwise a healthy Moscow is re-added to `direct.hs-manacost.ru` even after
the operator has pinned it to Novosibirsk.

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

## Moscow direct HTTPS over HTTP/3

This is an IPv4 transport option for the Moscow edge. Keep the existing
TCP listeners, the direct TCP monitor, the regional checks, the Russian
pool and London steering. The WordPress promotion does not deploy edge
configuration. Never advertise HTTP/3 on an edge that has not passed the
direct transfer checks.

### Preconditions and offline validation

On Moscow only, take the operations lock and check the following SHA-256
values on the active files in `/etc/nginx/sites-enabled`. Only the mirror
is a symlink, to the file of the same name under `sites-available`.
Keep the three originals in a new root-only backup directory. Stop on
any drift or destination collision.

| File | Original SHA-256 |
| --- | --- |
| test.hs-manacost.ru.conf | `011f82fc7a8f9d7003ef20f4a686866e4ab51ee260c402b35ad7fa8aa975dd14` |
| hs-manacost.ru.conf | `1ed8fe0e848d7248d28073ebadfe41dc255d1aeae343f38b080ceed480393f07` |
| hs-manacost.com.conf | `fdbdb319014546ac945acb1059c6609d477bdc4049ce9249d4b6e2e8b103f367` |

Apply `ops/nginx/moscow-http3.patch` and then
`ops/nginx/moscow-http3-advertise.patch` with `patch --batch --forward -p1 -F0`
to private, dereferenced copies. Keep each intermediate version. Reverse both
patches in reverse order on copies and check the original hashes. Verify
the staging-only, listener and advertised configurations under a temporary
include directory with `nginx -t`. Preserve the existing first IPv4 QUIC
listener with its single `reuseport` and the explicit TCP defaults. Stop
if the listener order, site ownership or warnings differ from the plan.

### Activation and reversal

After the reviewed revision passes staging and production gates, check
each preimage again and install each phase by atomic replacement with the
original ownership and permissions. Validate with `nginx -t` before each
reload. Check HTTP/2 and HTTP/3 after each phase.

1. Install the listener version of staging alone. Verify the TLS hostname,
   401 Basic challenge and noindex on the protected root.
2. Install both public listener versions, retaining the mirror symlink.
   Prefix the two public entries in `sites-enabled` with `moscow-` so they
   load after the existing QUIC default. Leave staging at its original name.
   From Germany and London use an HTTP/3-capable curl with `--http3-only`
   and `--resolve HOST:443:194.67.92.242` for both public hosts. Require
   verified TLS, HTTP/3, region `ru-moscow`, complete HTML and a matching
   SHA-256 for `/pwa-icons/icon-512.png`. Compare with Novosibirsk and
   ordinary DNS. Check the mirror noindex policy and the primary host.
3. Only on success install the advertised versions. Verify a single
   `Alt-Svc` with a 60-second lifetime on each public catch-all, unchanged
   staging protection and successful staging and production smoke checks.

If checks fail, stop promotion. For rollback, restore the previous verified
phase, first withdrawing discovery, then restoring the original public
contents and entry names, then the original staging file. Test and reload
each phase, verify hashes and repeat the probes. Allow at least 60 seconds
for cached advertisements to expire before withdrawing a working listener.
