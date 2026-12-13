# Generated asset caching on London and Novosibirsk

The two nginx hosts serve hs-manacost.ru and hs-manacost.com. Their existing
generated CSS/JS locations ignore upstream expiry headers, so even a missing
file can be cached. Drop the negative TTL, reject 404 cache writes and return
`Cache-Control: no-store` on those errors. Keep the existing 30-day proxy TTL,
browser policy and cookie/method exclusions for successful assets.

The new key prefix `wp-generated:v2` isolates the affected locations from
previously stored 404s. This also makes their first successful request cold.
Other locations keep their current keys. Leave their caches intact.

## Apply one node at a time

1. Run `python3 -B -m unittest tests.test_nginx_generated_assets` with nginx
   installed. Verify the approved revision on staging. Record a twice-requested
   missing script and a known working generated asset for both production hosts.
2. Resolve the real targets of both sites-enabled entries. Save private
   copies of their current files with permissions and checksums. Confirm that
   the two include paths below are unused on first installation.
3. In a private directory with copies of both vhosts named hs-manacost.ru.conf
   and hs-manacost.com.conf, apply `patch --batch --fuzz=0 -p1 < sites.patch`.
   Inspect both changes and verify that reversing the patch restores the
   original files byte-for-byte. Preserve the region and tracing headers.
4. Install cache-policy.conf as /etc/nginx/conf.d/hs-generated-assets.conf
   and edge.conf as /etc/nginx/snippets/hs-generated-assets.conf. Check for
   drift and atomically replace each real vhost file, retaining symlinks.
   Run `nginx -t` before `systemctl reload nginx`.
5. Check each host directly with TLS verification. Request the same missing
   generated URL twice. Both responses must be 404 with no-store and no HIT.
   A real file must return its original bytes and become a HIT on repeat.
   Check mirror noindex, the health endpoint and the home page before proceeding
   to the next node. Run the production smoke checks after both nodes.

## Rollback

On failure, stop the rollout. Confirm that each target still matches the
installed version before restoring its saved copy. Restore only touched
vhosts, retire the two new includes, validate with `nginx -t`, reload and
repeat the node checks. Roll back earlier nodes in reverse order if required.
The old key prefix becomes active again. No global purge is necessary.
