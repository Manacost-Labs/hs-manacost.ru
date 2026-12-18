# Moscow public edge

Only hs-manacost.ru, hs-manacost.com and their www redirects use this
listener. Keep test and direct on Novosibirsk. The legacy Moscow endpoint
remains available for staging probes, rollback and other sites.

Timeweb runs nginx stream and sends PROXY v1 to three independent loopback
forwards. Its workers create the source address from the public connection.
No site private key or WordPress data is installed there. SSH clients on the
origin open the reverse forwards with an isolated account. They can reach
only the dedicated nginx Unix sockets. This separate TLS service checks SNI,
applies request limits and replaces forwarded addresses before sending the
request to the fixed, verified origin. WordPress, origin caching and WAF
continue to own delivery. Only the library pilot below may cache HTML. Writes are never retried.

## Prepare and test outside DNS

1. Record both balancers, pool references, address records, monitor and health.
   Verify the legacy route and keep root-only backups of every changed host
   file and unit state. Keep an existing SSH session open during validation.
   Validate the staging deployment and the protected staging smoke checks.
2. On the origin keep the two no-login service accounts hs-tw-relay and
   hs-tw-standby and the private /etc/manacost-timeweb directory. Use a
   dedicated Ed25519 identity, a separately verified pinned known file, and
   ca.pem containing the verified private origin CA and system roots.
   Issue the .ru and www certificate using Certbot DNS validation in the
   hs-manacost-timeweb lineage. Keep the existing .com lineage. Confirm the
   Certbot renewal timer, both chain checks and matching key pairs.
3. On Timeweb install Debian nginx and libnginx-mod-stream without a default
   site. Set worker_connections to 16384 in the existing events block.
   Preserve SSH admin settings. Use a dedicated no-login hs-tw-link account.
   Configure its public key in /var/lib/hs-tw-link/forwarding.pub, owned by
   root with restrict,port-forwarding, from limited to the origin and one
   permitlisten for every numeric endpoint in ssh.conf. Check sshd -t and
   sshd -T for both roles before reload. Install loopback.service as
   manacost-timeweb-loopback.service and enable it now. Only a successful
   OUTPUT guard may publish the runtime key. Verify the rule and confirm
   a user other than www-data cannot connect to any forward before use.
4. Install relay.conf and executable refresh-certificates.sh in the private
   origin directory. Install the systemd units with the manacost-timeweb-
   prefix and verify them. Replace the single rehearsal transport with
   tunnel@3, tunnel@4 and tunnel@5. Start the relay, three tunnels and the
   refresh timer. Confirm six loopback listeners. Run the refresh service
   once and check that unchanged credentials leave the relay running.
5. On Timeweb load edge.conf as /etc/nginx/modules-enabled/99-manacost-timeweb.conf
   after the stream module. Check nginx -t before reload. Verify both sites
   directly with curl --resolve and normal TLS verification from Germany,
   London and Novosibirsk. Check canonical, mirror noindex, www, HTTP redirects,
   login, reader, assets, public REST, protected paths, SHA-256, origin client
   IP and the upstream-backed health route. Stop one transport, repeat and
   restore it. Do not send live form submissions for a probe.

## Cutover

Keep the geo policy, weights, EU endpoints and Novosibirsk unchanged. Check
that edge-ru is referenced by these two domains only. Give its Moscow endpoint
a health check for hs-manacost.ru on /_edge_lb_health. Never attach the other
site used by the shared monitor to Timeweb. Check the effective health of both
Russian endpoints and roll back the exact change if the new one fails.

The DNS-only A records underneath the balancers also need the new address.
The active failover controllers on Novosibirsk and legacy Moscow manage the
.ru apex. Apply ops/monitoring/timeweb-failover.patch to the previously reviewed
controller (SHA-256 1697694fdcd7797aae7b0cc8fac0b09a9ba67052b72aa48ab281552693775cbd).
Verify the patched copy with ops/monitoring/verify-edge-failover.py. Serialize
the record change and installation using the controllers' existing exclusive
locks. Update only the former Moscow records. Keep timers running. Install the
project healthcheck and apply timeweb-monitors.patch to the mirror and world
monitors after digest checks. Keep the multi-site legacy Moscow monitor for
the remaining sites and rollback endpoint.

After at least one TTL and two controller cycles, check authoritative ECS
answers for both names in Russia, CIS, Germany and the US, live TLS responses,
the direct and staging routes, logs and all smoke checks.

## Rollback

Keep the legacy address healthy. On an unsuccessful switch restore the saved
pool origin and monitor settings, A records, controllers under the same locks,
and previous monitoring files, guarding against concurrent changes. Verify DNS
and all regions again. Retain the new listeners for clients with cached DNS.
If reverting host configuration, restore only the saved units and files and
validate nginx and sshd before reloading. Never flush the firewall or caches.

## Moscow library pilot

Only GET and HEAD for the exact https://hs-manacost.ru/library/ URL without
query, Cookie (including login, comment, post password and commerce cookies),
Authorization, Range or body framing enter the guest location. Other requests
retain the original headers and bypass both reads and fills. The guest upstream
receives a fixed header allowlist. Separate variants use User-Agent, Accept
and Accept-Encoding. Keep nginx's default Set-Cookie, Vary and Cache-Control
protections. Cache only 200 HTML for 10 minutes by default (origin freshness
headers take priority). During refresh the previous copy can serve concurrent
readers. X-Proxy-Cache reports MISS, HIT, STALE, UPDATING or BYPASS.

The colocated WordPress guard switches an empty directory symlink atomically
on save_post and after_rocket_clean_files, after_rocket_clean_home and
after_rocket_clean_domain. The relay uses the resolved directory as a cache
generation, never as a public file location. Old or concurrent fills become
unreachable immediately and expire from the bounded runtime cache. Never
grant PHP access to the nginx cache. A missing generation causes BYPASS.

1. Test on isolated WordPress with a dedicated relay and matching content
   path. Pass the PHP change through staging and production promotion first.
   With WP CLI in the target WordPress run
   `wp eval 'HS_Edge_Cache_Guard::rotate_library_cache();'` as the site user.
   Verify the relay user can resolve wp-content/cache/hs-relay/current to a
   g-* directory. Stop if that fails. Check PHP logs for filesystem errors.
2. On 151 back up /etc/manacost-timeweb/relay.conf with cp -a to a dated
   root-only location. Validate the candidate with nginx -t using the same
   credential prefix and service user in isolation. During the agreed window
   replace only relay.conf, preserving ownership and mode. Restart
   manacost-timeweb-relay.service (LoadCredential snapshots at startup).
   Verify all three tunnels, health, primary, mirror and other regions.
3. Pin 91.198.220.213 with curl --resolve for the canonical host. Expect
   MISS then HIT with identical headers on the guest requests. Check HEAD,
   query, admin, login and POST bypass on staging. Edit a disposable staging
   post and invoke each Rocket hook independently. Expect MISS then HIT
   after every event. Check anonymous content after a logged-in request.
4. On privacy, freshness, latency or health regression restore the saved
   relay.conf first, validate and restart the relay again. Confirm BYPASS
   and health before reverting the PHP commit through the normal pipeline.
   Do not purge unrelated caches or change DNS.
