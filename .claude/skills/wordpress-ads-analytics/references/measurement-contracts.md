# Measurement contracts

## Plausible

- One tracker element per rendered production page.
- One configured reporting domain: `hs-manacost.ru`.
- One pageview attempt per real navigation. Client-side custom events must not recreate a pageview.
- Mirror traffic may use the same reporting property, but must retain its actual page URL so mirror usage can be segmented without a second beacon.
- Isolated CI uses disposable data with no live tracker or outbound production events.
- Article event properties must remain bounded, sanitized, and free of secrets or personal data.

Use browser request interception to count attempts without delivering events. Assert URL, method, domain, event name and payload shape; abort the request before it reaches Plausible.

## Umami

Count `https://hs-manacost.ru/mcv/script.js` independently of Plausible. The primary WordPress frontend loads one script with `data-auto-track="false"`. Verify one manual pageview on DOM readiness or after prerender activation, zero for an abandoned prerender, and no production script on mirror, admin or CI. Use `tests.test_umami_views` for rendered markup and optimization exclusions. Intercept requests before navigation for actual attempt counts. Never send the event to prove delivery.

## Newspaper views

The authoritative stored counter is `post_views_count`. Recent-window metadata is derived behavior and must remain consistent with the accepted increment.

Trace `/views/hit` through `ops/nginx/resources/04-hs-views-counter.conf` to the counter service. `hs-manacost-newspaper-trim.php` suppresses the native duplicate counter. The legacy update handler in `hs-admin-ajax-guard.php` can report `newspaper_view_go_primary` without writing the authoritative total.

Use a disposable CI post and a local counter service with isolated storage. If only a stub exists, report request behavior and leave the persisted delta unverified.

1. Read the authoritative counter through WP-CLI.
2. Capture attempts to `/views/hit`, `td_ajax_update_post_views`, `td_ajax_update_views`, `td_ajax_get_views`, and `manacost_monitoring_hit`.
3. Perform exactly one navigation/action.
4. Compare the total after the service has persisted an accepted hit. Assert zero change for read-only and legacy compatibility requests.
5. Repeat a retry/reload scenario and verify deduplication expectations.
6. Simulate `.com` routing locally and ensure a single action cannot trigger an additional `.ru` beacon.
7. Delete the disposable fixture and record the result.

Never execute this mutation test on a real production article.
