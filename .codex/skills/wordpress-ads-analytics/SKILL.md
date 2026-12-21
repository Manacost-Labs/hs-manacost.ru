---
name: wordpress-ads-analytics
description: Protect advertising and measurement behavior for hs-manacost.ru when changing or diagnosing Playerok and other banners, ad slots, Plausible and Umami tracking, article read events, Newspaper view counters, cache invalidation, mirror delivery, or regional proxy differences. Use for stale ads, missing or duplicated analytics, wrong view counts, and cross-region inconsistencies on the primary and mirror hosts or in isolated CI.
---

# WordPress Ads Analytics

Keep commercial placements current and measurement trustworthy without turning tests into production traffic. Pair this skill with `hs-manacost-project`, `wordpress-runtime-stack`, `wordpress-observability`, and `playwright` for browser evidence.

## Measurement contract

- Render the currently configured Playerok banner and target once per intended slot. Do not allow an older cached creative to survive on any edge after a targeted release purge.
- Load one Plausible tracker per production page. Keep `data-domain="hs-manacost.ru"` as the shared reporting property unless an explicitly approved analytics migration changes it.
- A `.com` visit may be measured as mirror traffic, but one browser page load must not emit both mirror and primary pageviews or duplicate article events.
- Use isolated CI with disposable data and analytics disabled. For event tests, use a marked fixture and intercept all outbound events. Never generate synthetic production views.
- A single accepted Newspaper view action may increment `post_views_count` at most once. Cache replay, retries, the mirror rewrite, and multiple frontend handlers must not produce a second increment.

Read [references/measurement-contracts.md](references/measurement-contracts.md) before changing Plausible or view counting. Read [references/delivery-matrix.md](references/delivery-matrix.md) for banner/cache incidents.

## Ownership map

- Read `wordpress/mu-plugins/manacost-partner-placements.php` for header defaults and markup. Check `wordpress/mu-plugins/hs-manacost-ad-slots/partners.php` for overrides and `route.php` in the same directory for click routing.
- Plausible loader, article events, and event properties: `wordpress/mu-plugins/plausible-analytics.php`.
- Umami pageviews originate in `wordpress/mu-plugins/umami-views.php` on the primary frontend. Check this separately from Plausible.
- Article hits use `ops/nginx/resources/04-hs-views-counter.conf` and `hs-views-counter`. `wordpress/mu-plugins/hs-admin-ajax-guard.php` handles older Newspaper requests.
- Origin protection and public view routing: `ops/nginx/resources/20-origin-guard.conf`.
- First-party analytics proxy: `ops/nginx/resources/plausible-first-party.conf`.
- Runtime ad configuration in Newspaper, Ad Inserter, WP Rocket, Redis, and Cloudflare remains data/configuration; do not edit generated cache files as source.

## Workflow

1. Record the exact page, slot, expected creative URL/target, device, authentication state, region, response headers, and whether the response is cold or warm.
2. Check the effective slot configuration. For authorized production diagnostics, compare origin, Moscow, Novosibirsk, `.ru`, and `.com` before invalidating anything.
3. Start with the offline regression tests. They render the partner header with PHP and stub page fetching.

```bash
python3 -B -m unittest tests.test_marketing_ai_skills tests.test_partner_placements tests.test_umami_views
```

For a disposable CI instance, point the passive HTML audit at its local page. Use only a trusted instance with external traffic blocked.

```bash
python3 .agents/skills/wordpress-ads-analytics/scripts/audit_ads_analytics.py \
  --target ci=http://127.0.0.1:8888/
```

Use a clean document URL without a query string or fragment. Redirects fail closed. The audit reports Umami separately and rejects it on CI and the mirror. Verify primary Umami presence independently with the PHP fixture and an intercepted navigation. The audit checks one `/site-media/primary-mark/` image inside a link to `https://bit.ly/hsmanacostru1811` or its built-in counter `/ad-go/1000000001/`. It never follows the banner link or requests images. For an approved replacement, supply the effective `--expected-banner` and `--expected-target` as described in the [delivery matrix](references/delivery-matrix.md).

4. For browser verification in CI, block outbound analytics and impression requests before navigation. In a tracker-enabled fixture, check for one attempted pageview and the intended custom events.
5. Test view increments only on a disposable CI post. Read the counter, perform one action, wait for completion and verify a delta of zero or one according to the trigger. Simulate mirror routing locally and require no second increment from the same action.
6. Apply the smallest fix, invalidate the owning cache keys, then repeat the delivery matrix and inspect analytics/view logs for errors and duplicates.

## Evidence required

- Before/after creative URL and target for every affected slot.
- Response cache headers and body evidence for origin and both RU edges.
- Captured Plausible request count, domain, page URL, event name, and test marker with personal data removed.
- CI-only view-counter before/after values and action name.
- Confirmation that `.com` remains functional/noindex and analytics stays disabled in isolated CI.

## Hard stops

- Do not use a permanent public test site for verification.
- Do not click paid links, create impressions, or increment production counters merely to prove rendering.
- Do not use production Plausible dashboards or counters as destructive test fixtures.
- Do not load both a direct Plausible script and the first-party proxy.
- Do not change the canonical/noindex policy to simplify analytics.
- Do not start with purge-all, Redis flush, plugin disablement, or direct edits under `/var/www`.
