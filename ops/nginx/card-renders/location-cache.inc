    # server context of api.hs-manacost.ru, before its uncached /v1/renders/ route.
    location ~ ^/v1/renders/ {
        access_log /var/www/httpd-logs/api.hs-manacost.ru.access.log;
        access_log /var/log/nginx/hs-render-timing.log hs_render_cached;
        proxy_pass http://127.0.0.1:18197;
        proxy_connect_timeout 1s;
        # Must stay longer than --timeout of the mount, so that it can ask the storage again.
        proxy_read_timeout 10s;
        proxy_next_upstream off;
        proxy_buffering on;
        proxy_max_temp_file_size 0;
        proxy_cache $hs_render_zone;
        proxy_set_header Range $http_range;
        proxy_set_header If-Range $http_if_range;
        proxy_set_header If-None-Match $http_if_none_match;
        proxy_set_header If-Modified-Since $http_if_modified_since;
        proxy_set_header Cookie "";
        proxy_hide_header Set-Cookie;
        proxy_cache_key "$uri?v=$arg_v";
        proxy_cache_bypass $hs_render_skip $http_range $http_authorization;
        proxy_no_cache $hs_render_skip $http_range $http_authorization;
        # After 30 days a copy is renewed behind the reader's back, and it is still
        # given away while the storage does not answer.
        proxy_cache_valid 200 30d;
        proxy_cache_use_stale updating error timeout http_500 http_502 http_503 http_504;
        proxy_cache_background_update on;
        # The shared nginx keeps a deleted file open for two minutes.
        open_file_cache off;
        proxy_cache_lock on;
        proxy_cache_lock_timeout 11s;
        proxy_cache_lock_age 12s;
        add_header X-Render-Cache $upstream_cache_status always;
        proxy_intercept_errors off;
        add_header Cache-Control "public, max-age=2592000, immutable";
        add_header Access-Control-Allow-Origin "*" always;
        types { image/webp webp; video/webm webm; }
    }
