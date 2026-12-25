# http context. Read by /etc/nginx/conf.d/55-hs-render-cache.conf only while the
# cache volume is mounted: without it the vhost falls back to the uncached route.
#
# Tiles have their own zone: all current ones take 5.4 GiB, and full size pictures
# (68 GiB in storage) must not push them out.
proxy_cache_path /var/cache/nginx/hs-renders/small levels=1:2 keys_zone=hs_render_small:32m
                 max_size=7g min_free=512m inactive=90d use_temp_path=off;
proxy_cache_path /var/cache/nginx/hs-renders/large levels=1:2 keys_zone=hs_render_large:8m
                 max_size=16g min_free=512m inactive=90d use_temp_path=off;

map $uri $hs_render_zone {
    default hs_render_large;
    "~_(256|512)\.webp$" hs_render_small;
}
# Without a stamp the picture may be replaced at any moment and is never stored.
map $request_uri $hs_render_skip {
    default 1;
    "~^/v1/renders/(en/)?[A-Za-z0-9_]+/[a-z0-9_-]+\.(webp|webm)\?v=[0-9a-f]{12}$" 0;
}
# The same for Cloudflare and browsers.
map $hs_render_skip $hs_render_lifetime {
    default "public, max-age=300";
    0 "public, max-age=2592000, immutable";
}

# No client addresses or programs. A picture with bytes below length was cut.
log_format hs_render_cached 'ts=$msec status=$status request_time=$request_time '
    'upstream_header_time=$upstream_header_time upstream_status=$upstream_status '
    'cache=$upstream_cache_status zone=$hs_render_zone skip=$hs_render_skip '
    'bytes=$body_bytes_sent length=$sent_http_content_length uri=$uri';
