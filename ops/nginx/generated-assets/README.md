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

## Temporary fallback for stale HTML

This update applies to nodes already using the v2 key. Leave the proxy vhosts
and existing cache keys in place. The allowlist in resources/static-cache.conf
covers public URLs observed in minified-asset 404s with verified originals.
Keep CSS paths in sync with the earlier host rewrite in mirror.conf and
exercise both locations in tests/test_nginx_generated_assets.py. The origin returns
a relative 307 only for an absent generated script or stylesheet on GET
or HEAD. The browser requests the original on the same host, including
the query string. This preserves relative CSS references and the existing
first-party analytics route. Unlisted assets retain the existing 404 policy.

Run the isolated nginx test above first. It verifies repeat misses, temporary
redirects, method handling and the transition to MISS and HIT on publication.
Check the deployed templates for drift, including Moscow, which may have a
different cache configuration. Do not copy a London vhost to another node.
Back up each affected file privately with its mode, owner and checksum.
On compatible proxies that lack the 307 policy, apply cache-policy.conf
and edge.conf together before enabling the origin rule. Leave verified
proxies unchanged. Verify nginx -t and the normal health
checks per node. Confirm that a 307 cannot be stored or advertised as
immutable on every route, including any external cache. Hold origin activation
if any route still caches redirects. Staging keeps its authentication and
analytics policy.

On the origin, apply the reviewed changes to resources/static-cache.conf
and the HTTPS CSS rewrite in mirror.conf together. Preserve unrelated local
directives. Run nginx -t on the full configuration before one approved
graceful reload. If validation fails, restore both backups before proceeding.

Check a naturally missing allowlisted asset, if available, and one existing
asset on both domains via the origin and each proxy. Do not remove minified
files to elicit a miss. Confirm same-host Location, no-store, original MIME,
successful script or CSS delivery and no redirect chain. Compare min_asset_404
and final asset errors over equal, non-overlapping windows after a deployment.
To roll back, restore both origin files together first. Validate with nginx -t
and reload once. Only on proxies changed in this release, restore both snippets
as a pair per node. Recheck nginx -t before each reload and repeat the probes.
