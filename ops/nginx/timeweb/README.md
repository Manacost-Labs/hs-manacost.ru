# Moscow public edge

Only hs-manacost.ru, hs-manacost.com and their www redirects use this
listener. Keep test and direct on Novosibirsk. The former Moscow node stopped
answering on 22 December 2026. The provider may give its address to anybody, so
nothing may trust it, probe it or send it a certificate.

Timeweb runs nginx stream and sends PROXY v1 to three independent loopback
forwards. Its workers create the source address from the public connection.
No site private key or WordPress data is installed there. SSH clients on the
origin open the reverse forwards with an isolated account. They can reach
only the dedicated nginx Unix sockets. This separate TLS service checks SNI,
applies request limits and replaces forwarded addresses before sending the
request to the fixed, verified origin. WordPress, origin caching and WAF
continue to own delivery. The relay never caches a page or retries a write.

The relay asks the origin for uncompressed answers and compresses them itself at
level 5, which makes a page a quarter lighter than the origin's fast setting.
It also carries the traffic of Novosibirsk to the origin, see
[transit](../transit/README.md). To install a changed relay.conf, check `nginx -t`
on a copy of the private folder, save the installed file, replace it and run
`systemctl restart manacost-timeweb-relay`. Moscow pauses for half a second, so
no release may be running. The refresh timer restarts it the same way when a
certificate was renewed.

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

## Roll back

Take the node out of the `edge-ru` pool in Cloudflare. Novosibirsk receives all
Russian readers and London stays the reserve. Before that check the health of
Novosibirsk in the same pool and wait for a running release. Keep the listeners
for clients with cached DNS. If host configuration changed, restore only the
saved units and files, and validate nginx and sshd before reloading. Never flush
the firewall or caches.

The cutover from the former node is history: commit messages and
`ops/monitoring/timeweb-*.patch` keep it.
