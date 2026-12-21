# Cache layers and invalidation

## Request path

Think from the requester inward:

1. Browser cache.
2. Public/regional proxy and Cloudflare edge behavior.
3. Web server/PHP delivery.
4. WP Rocket page cache and optimized assets.
5. WordPress plus Redis object cache.
6. Database, S3/media and other sources of truth.

A correct origin response does not prove a correct public response. A stale browser response does not prove the origin is stale.

## Locate a stale or private response

| Observation | Next check |
|---|---|
| Editor sees a new title, guest still sees the old one | Compare the stored revision, filtered content, guest origin HTML, then each edge. Record UTC, host, path, device, cache state, Age and a hash of the same stable fragment. Exclude timestamps, nonces and rotating ads. |
| Guest returning after a comment sees personalized output | Check `hs-edge-cache-guard.php` and WP Rocket rejection rules. Run `python3 -B -m unittest tests.test_edge_cache_guard`. Compare ordinary guest, rejected cookie and link preview user agent. In CI prove an unrelated guest never receives the private variant. |
| Theme setting changed twice in quick succession | Trace `update_option_td_011` to `manacost-cache-purge/theme-options.php`. A real change invalidates public caches without OPcache, an unchanged value does nothing and a throttled change schedules `manacost_cache_async_purge` with `deferred_change`. Check queued and completed work separately. |
| Markup is fresh but an asset is stale | Compare the HTML asset URL, content hash, negotiation headers and validators. Verify cache-busting and exact invalidated URLs on both domains before touching page caches. |

Check the theme-option branches locally with PHP stubs from the repository root

```bash
python3 -B -m unittest tests.test_cache_purge_opcache.CachePurgeOpcacheTest.test_newspaper_theme_option_changes_invalidate_every_public_cache_layer \
  tests.test_cache_purge_opcache.CachePurgeOpcacheTest.test_unchanged_newspaper_theme_options_do_not_purge \
  tests.test_cache_purge_opcache.CachePurgeOpcacheTest.test_throttled_theme_option_change_is_deferred_instead_of_dropped
```

These tests exercise dispatch and scheduling. They cannot establish that an external edge accepted a purge.

## Targeted content purge

For a changed article:

1. Confirm the database/source update succeeded and the uncached origin can produce the intended result.
2. Let `manacost-cache-purge` and WP Rocket invalidate the article and known dependent archives.
3. Purge the exact HTML URLs from Cloudflare and configured regional proxy caches when their normal integration did not do so.
4. Purge/version only affected asset URLs if the issue is an asset, not article HTML.
5. Warm the canonical public URL and required archive URLs through the intended public paths.
6. Compare a cold miss and subsequent warm hit on origin/public/proxy routes.

Do not flush Redis for an ordinary post update. Clear a narrow object group/key only after proving that object data is stale; use a full flush only for a separately authorized incident with understood impact.

## Safe diagnostics

- Use unique query values only to distinguish browser/proxy observations; do not assume they bypass every configured cache.
- Compare status, final URL, cache-related response headers, age, content hash and canonical/robots output.
- Test anonymous and authenticated/editor requests separately. Preview, login, cart-like personalization, AJAX and REST writes must bypass public page cache appropriately.
- Avoid copying secret cookies or authorization headers into logs or tickets.

## Official references

- [WP Rocket cache preloading](https://docs.wp-rocket.me/article/8-preload-cache)
- [WP Rocket cache lifespan](https://docs.wp-rocket.me/article/78-how-often-is-the-cache-updated)
- [WP Rocket programmatic cache clearing](https://docs.wp-rocket.me/article/1801-how-to-programmatically-clear-the-cache-and-optimizations)
- [Cloudflare cache purge](https://developers.cloudflare.com/cache/how-to/purge-cache/)
- [Cloudflare single-file purge](https://developers.cloudflare.com/cache/how-to/purge-cache/purge-by-single-file/)

Prefer URL/tag/host-level purge when available. Purge Everything has a large performance and availability blast radius and is not a default troubleshooting step.
