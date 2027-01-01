# Dynamic robots.txt on London and Novosibirsk

Both production hosts use WordPress to generate `/robots.txt`. The general media
location previously cached it under the media version and advertised a year of
immutable browser caching. The exact location bypasses reads and writes for
this path. The second exact location bypasses the static cache for the generated
`/llms.txt` and allows browsers to reuse it for at most one hour. The mirror retains its own Host and upstream noindex header.
The Moscow relay already bypasses the static cache. Staging has its own policy.

## Rollout

1. Run `python3 -B -m unittest tests.test_nginx_robots` with nginx installed.
   Record the origin and edge bodies, headers and current vhost checksums.
   Wait for the reviewed revision to pass isolated CI and production smoke checks.
   The WordPress workflow leaves nginx deployment separate.
2. On London first, then Novosibirsk, save private backups with metadata for
   the real targets of affected production sites-enabled entries. Keep the existing
   five-minute ads and llms rule on the Novosibirsk primary vhost, including
   its direct-host robots policy. Skip this vhost entirely. Render
   `@REGION@` in `edge.conf` as `eu-london` or `ru-novosibirsk` respectively.
   Verify the region matches the existing server header. In private copies
   verify the installed robots block against the previous revision and replace it
   once with both locations. For a fresh install insert the block after the unique
   `# END SEO SITEMAP AND PAGINATION RULES` marker in each TLS server.
   Stop on duplicate locations, a missing marker, or drift.
3. Test the complete candidate configuration with `nginx -t -c` using an
   isolated sites-enabled include. Confirm removing the inserted block
   restores each original byte for byte. Recheck hashes and replace affected
   real targets atomically per file, preserving permissions and symlinks.
   Validate with `nginx -t` before `systemctl reload nginx`.
4. Request each host twice with TLS verification. Compare bytes to the
   matching origin, check BYPASS and no-store, the primary sitemap directive,
   mirror noindex and absence of mirror sitemap directives. Verify `/llms.txt` has the current body, a single one-hour policy,
   and no immutable directive. Check the region,
   request ID, a static file, the sitemap and home page before proceeding.
   Finish with production smoke checks. No global cache purge.

## Rollback

Stop the rollout on failure. Verify the installed files still match the
recorded candidates, restore only the changed targets from their backups,
validate with `nginx -t`, reload and repeat the probes. Work backwards through
the changed nodes. Restoring the media rule may expose old cached responses.
