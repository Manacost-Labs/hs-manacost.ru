# Private Moscow rehearsal

This is a standby path for anonymous reads on the two apex names only. It has
no DNS, Cloudflare, WordPress deployment, purge, or cache configuration.
Do not add this IP to discovery. TLS terminates inside a separate unprivileged
nginx on the origin. This tests complete transfers through the new Moscow
network, including the tunnel, but does not measure local TLS termination or
a warm Moscow page cache. No site keys go to Timeweb.

## Install from a reviewed revision

1. Confirm the staging smoke check and verify the host key independently.
   On the origin reserve a new root-only directory `/etc/manacost-timeweb`.
   Use two separate system accounts with no login or home, `hs-tw-standby`
   (with its own group) and `hs-tw-relay`. Generate a dedicated Ed25519
   `identity` there and pin the Timeweb public host key in `known`.
2. On Timeweb install Debian nginx and libnginx-mod-stream with package
   startup inhibited. Disable only a pristine package default site. Use
   a dedicated system account `hs-tw-link` with nologin and a root-owned
   home. Store its public key in /var/lib/hs-tw-link/forwarding.pub,
   root-owned with restrict,port-forwarding, from limited to the origin,
   and permitlisten for the two numeric loopback endpoints in ssh.conf.
   Install loopback.service as manacost-timeweb-loopback.service and
   enable it now. Only a successful OUTPUT guard may publish the key in
   /run after boot. Stop the unit before revoking the source key, since
   stopping removes the runtime copy but does not close an existing link.
   Check the rule and confirm a process other than www-data cannot connect
   to either forward once the link is up. The relay uses the unprivileged
   Timeweb address for origin identity, never the trusted probe IP.
   Validate the ssh.conf drop-in
   with sshd -t and sshd -T, compare effective admin settings before reload
   and keep the original management session open. Check that the account
   cannot open sessions or local forwards.
3. On the origin provision `ru.pem` from the existing Moscow full chain.
   Pipe its matching key over pinned SSH directly to systemd-creds encrypt
   with host binding and name `ru.key` into `ru.cred`. Never stage a key in
   the checkout. The mirror uses the local Certbot lineage. Check both SANs,
   dates, fingerprints and key pairs. Build `ca.pem` from the verified
   origin CA and system roots. Install relay.conf in the private directory,
   and relay.service and tunnel.service as `manacost-timeweb-*.service` in
   /etc/systemd/system. Verify with systemd-analyze, daemon-reload, then
   enable and start relay followed by tunnel. Confirm only the two loopback
   forwards exist. The production web server needs no reload or firewall edit.
4. Install edge.conf in /etc/nginx/modules-enabled/99-manacost-timeweb.conf
   after the stream module. Check nginx -t before enabling nginx. Check
   both names using curl --noproxy '*' --resolve HOST:443:91.198.220.213
   with normal certificate verification from all three allowed addresses.
   Expect the standby marker, ru-moscow region, canonical .ru, mirror noindex,
   complete HTML, matching PNG digest, correct redirects and 404s. Reject a
   different SNI, mismatched Host, disallowed source, admin and write requests.
   Restart the isolated tunnel and repeat checks. Compare public DNS, staging,
   origin and the existing proxies with the preflight results.

## Lifetime and rollback

Recheck certificate dates before each rehearsal. Refresh the encrypted .ru
credential and its chain after renewal, validate both pairs, then restart
the isolated relay to load fresh credentials (including renewed .com).
Keep this path out of rotation until certificate refresh, public traffic
rules, monitoring, real client attribution, cache policy and cutover are
separately approved and tested. If any gate fails, disable and stop only
the new nginx on Timeweb and the two manacost-timeweb units on the origin.
Stop the loopback unit and revoke only the dedicated forwarding key. Restore the previous SSH drop-in
state, check sshd -t, reload SSH and verify a fresh admin login before
closing the existing session. After both loopback listeners have closed,
disable the loopback unit and remove its exact tagged OUTPUT rule using
iptables -D with the same match arguments. Never flush the chain. Leave
all existing edges and DNS untouched.
