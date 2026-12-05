# CORS for WordPress fonts at the proxies

The London, Moscow and Novosibirsk Nginx proxies add a public CORS header in the
font locations for both production domains. The origin also adds it, so a
browser rejects the font even when HTTP returns 200.

Install `ops/nginx/edge-font-cors.conf` as
`/etc/nginx/snippets/hs-manacost-font-cors.conf`. Include it only in the
existing `woff2?|ttf|otf|eot` regex location for `hs-manacost.ru` and
`hs-manacost.com`, beside the other `proxy_hide_header` directives. Keep the
existing `add_header Access-Control-Allow-Origin "*" always;`. Do not change
origin, staging, DNS, WordPress or any cache keys.

Deploy one edge at a time. Back up the resolved vhost files before applying the
diff, then run `nginx -t` and gracefully reload. Verify an existing cached font
and a cold variant with an `Origin: https://hs-manacost.ru` request. Both must
return one `Access-Control-Allow-Origin: *`, a font MIME type and the existing
cache policy. Compare the font hash to origin and check the article in
Chromium. Verify the normal production smoke matrix after all edges. No cache
purge is needed because Nginx filters the header on delivery.

To roll back, restore the two vhosts from that node's pre-change backup, run
`nginx -t`, reload and repeat the same checks. Keep the versioned snippet and
the backup available during rollout.
