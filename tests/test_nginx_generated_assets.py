"""Run a real nginx cache in front of a file that appears after two 404s."""
import http.client
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import time
import unittest


NGINX = shutil.which("nginx") or "/usr/sbin/nginx"
POLICY = Path(__file__).resolve().parents[1] / "ops/nginx/generated-assets"


class GeneratedAssetTest(unittest.TestCase):
    def test_patch_and_reverse_inside_both_vhosts(self):
        old = """        proxy_cache_key "wp-static:v1:$scheme:$request_method:HOST:$uri$is_args$args";
        proxy_cache_valid 200 301 302 30d;
        proxy_cache_valid 404 2m;
        proxy_cache_use_stale error timeout updating http_500 http_502 http_503 http_504;
        proxy_cache_background_update on;
        proxy_cache_lock on;
        proxy_cache_bypass $koloda_skip_method;
        proxy_no_cache $koloda_skip_method $upstream_http_set_cookie;
        proxy_hide_header Cache-Control;
        proxy_hide_header Expires;
        proxy_ignore_headers Cache-Control Expires Set-Cookie;
        add_header Cache-Control $hs_static_cache_control always;
        add_header Pragma $hs_static_pragma always;
        add_header Expires $hs_static_expires always;
"""
        new = """        proxy_cache_key "wp-generated:v2:$scheme:$request_method:HOST:$uri$is_args$args";
        include /etc/nginx/snippets/hs-generated-assets.conf;
"""
        patch = (POLICY / "sites.patch").read_bytes()
        with tempfile.TemporaryDirectory() as name:
            files = {}
            for host in ("hs-manacost.ru", "hs-manacost.com"):
                groups = "fonts|" if host.endswith(".com") else ""
                location = (
                    "server {\n"
                    f"    location ~* ^/wp-content/cache/(?:{groups}min|perfmatters|busting|autoptimize|wpfc-minified)"
                    r"/.*\.(?:css|js|mjs)$ {" "\n"
                    "        proxy_pass https://hs_manacost_origin;\n"
                    "        proxy_cache wp_static_cache;\n"
                    "POLICY"
                    "        add_header X-Proxy-Region eu-london always;\n    }\n}\n"
                )
                path = Path(name) / f"{host}.conf"
                files[path] = [location.replace("POLICY", block.replace("HOST", host)) for block in (new, old)]
                path.write_text(files[path][1])

            for i, flag in enumerate(("--forward", "--reverse")):
                subprocess.run(["patch", "--batch", "--fuzz=0", "-p1", flag],
                               input=patch, cwd=name, check=True, capture_output=True)
                for path, versions in files.items():
                    self.assertEqual(path.read_text(), versions[i])

    @unittest.skipUnless(Path(NGINX).is_file(), "nginx is not installed")
    def test_missing_then_published_and_cached(self):
        self.check_asset_delivery()

    @unittest.skipUnless(Path(NGINX).is_file(), "nginx is not installed")
    def test_mirror_rewrites_published_css_and_redirects_missing_styles(self):
        mirror = (POLICY.parent / "mirror.conf").read_text()
        block = mirror.partition("# BEGIN MIRROR CSS HOST REWRITE")[2].partition("# END MIRROR CSS HOST REWRITE")[0]
        self.check_asset_delivery(mirror_css=block)

    def check_asset_delivery(self, mirror_css=None):
        with tempfile.TemporaryDirectory(prefix="hs-edge-") as name:
            folder = Path(name)
            with socket.socket() as sock:
                sock.bind(("127.0.0.1", 0))
                port = sock.getsockname()[1]
            conf = folder / "nginx.conf"
            conf.write_text(f"""
                daemon off;
                master_process off;
                error_log {folder}/error.log;
                pid {folder}/nginx.pid;
                events {{ worker_connections 64; }}
                http {{
                    access_log off;
                    proxy_cache_path {folder}/cache keys_zone=assets:1m use_temp_path=off;
                    include "{POLICY}/cache-policy.conf";
                    server {{
                        listen unix:{folder}/origin.sock;
                        root {folder};
                        add_header Cache-Control "public, max-age=31536000, immutable" always;
                        add_header X-Accel-Expires 60 always;
                        add_header Expires "Thu, 31 Dec 2037 23:55:55 GMT" always;
                        open_file_cache max=20000 inactive=60s;
                        open_file_cache_valid 120s;
                        open_file_cache_min_uses 2;
                        open_file_cache_errors on;
                        types {{ text/css css; }}
                        {mirror_css or ''}
                        include "{POLICY.parent}/resources/static-cache.conf";
                    }}
                    server {{
                        listen 127.0.0.1:{port};
                        set $koloda_skip_method 0;
                        set $hs_static_cache_control "public, max-age=31536000, immutable";
                        set $hs_static_expires "";
                        set $hs_static_pragma "";
                        location / {{
                            proxy_pass http://unix:{folder}/origin.sock;
                            proxy_cache assets;
                            include "{POLICY}/edge.conf";
                            add_header X-Proxy-Cache $upstream_cache_status always;
                        }}
                    }}
                }}
            """)
            args = [NGINX, "-c", str(conf), "-p", name]
            subprocess.run([*args, "-t"], check=True, capture_output=True)
            server = subprocess.Popen(args, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            try:
                for _ in range(100):
                    try:
                        with socket.create_connection(("127.0.0.1", port), timeout=0.1):
                            break
                    except OSError:
                        if server.poll() is not None:
                            self.fail((folder / "error.log").read_text())
                        time.sleep(0.02)
                # Stale HTML may outlive individual WP Rocket files. A temporary
                # same-host redirect keeps CSS-relative URLs and proxy routes valid.
                for path in (
                    "wp-content/mu-plugins/manacost-site-navigation.js",
                    "wp-content/mu-plugins/hs-manacost-category-archive/category-archive.js",
                    "wp-content/mu-plugins/hs-manacost-category-archive/category-archive.css",
                    "wp-content/mu-plugins/hs-manacost-site-feed/feed.js",
                    "wp-content/plugins/manacost-shortcodes/includes/js/shortcodes/index.js",
                    "wp-content/plugins/manacost-shortcodes/includes/css/shortcodes.css",
                    "wp-content/plugins/td-composer/legacy/Newspaper/js/tdModalPostImages.js",
                    "wp-content/plugins/td-composer/legacy/Newspaper/js/tdLogin.js",
                    "wp-content/plugins/td-composer/legacy/Newspaper/js/tdPostImages.js",
                    "wp-content/plugins/td-composer/legacy/Newspaper/js/tdAjaxCount.js",
                    "wp-content/plugins/wp-manacost-decks_old/assets/js/hs-decks-front.js",
                    "wp-content/mu-plugins/hs-article-cards/components.css",
                    "wp-content/mu-plugins/hs-article-cards/components.js",
                    "wp-content/mu-plugins/hs-article-cards/manacost-tokens.css",
                    "wp-content/mu-plugins/hs-article-image-frame/frame.css",
                    "wp-content/mu-plugins/hs-article-image-frame/frame.js",
                    "wp-content/mu-plugins/hs-bg-games/editor.js",
                    "wp-content/mu-plugins/hs-bg-games/games.js",
                    "wp-content/mu-plugins/hs-card-tile/tile.css",
                    "wp-content/mu-plugins/hs-manacost-ad-slots/public.js",
                    "wp-content/mu-plugins/hs-manacost-lightbox/lightbox.css",
                    "wp-content/mu-plugins/hs-manacost-lightbox/lightbox.js",
                    "wp-content/mu-plugins/hs-manacost-search/search.js",
                    "wp-content/mu-plugins/hs-manacost-seo-audit/events.js",
                    "wp-content/mu-plugins/hs-related-tag-tabs/related-tag-tabs.js",
                    "wp-content/mu-plugins/hs-soft-nav/soft-nav.js",
                    "wp-content/mu-plugins/hs-soft-nav/tools.css",
                    "wp-content/mu-plugins/manacost-color-scheme/toggle.js",
                    "wp-content/mu-plugins/manacost-smart-sidebar.js",
                    "wp-content/mu-plugins/plausible-analytics/covers.js",
                    "wp-content/plugins/koloda-content-shortcodes/modules/polls/assets/css/poll-style.css",
                    "wp-content/plugins/td-composer/assets/fonts/td-multipurpose/td-multipurpose.css",
                    "wp-content/plugins/td-composer/legacy/Newspaper/js/tdLoadingBox.js",
                    "wp-content/plugins/td-composer/legacy/Newspaper/js/tdMenu.js",
                    "wp-content/plugins/td-composer/legacy/Newspaper/js/tdSocialSharing.js",
                    "wp-content/plugins/wp-manacost-decks_old/assets/css/hs-decks-front.css",
                    "wp-content/themes/Newspaper_new/style.css",
                    "wp-content/plugins/td-standard-pack/Newspaper/assets/css/td_standard_pack_main.css",
                    "wp-content/plugins/td-composer/legacy/Newspaper/assets/css/td_legacy_main.css",
                    "mca/script.js",
                ):
                    if path != "mca/script.js":
                        original = POLICY.parents[2] / path.replace("wp-content/", "wordpress/", 1)
                        self.assertTrue(original.is_file(), path)
                    generated = "wp-content/cache/min/1/" + path
                    url = "/" + generated + "?ver=42&v=1"
                    for _ in range(2):
                        response, _body = self.request(port, url)
                        self.assertEqual(response.status, 307, path)
                        self.assertEqual(response.getheader("Location"), "/" + path + "?ver=42&v=1")
                        self.assertEqual(response.getheader("X-Proxy-Cache"), "MISS")
                        self.assertEqual(response.headers.get_all("Cache-Control"), ["no-store"])
                    response, body = self.request(port, url, method="HEAD")
                    self.assertEqual((response.status, body), (307, b""))
                    response, _body = self.request(port, url, method="POST")
                    self.assertEqual(response.status, 405)
                    self.assertIsNone(response.getheader("Location"))
                    file = folder / generated
                    file.parent.mkdir(parents=True, exist_ok=True)
                    published = expected = b"minified"
                    if mirror_css is not None and path.endswith(".css"):
                        published = b'body{background:url(https://hs-manacost.ru/art.png)}'
                        expected = b'body{background:url(https://hs-manacost.com/art.png)}'
                    file.write_bytes(published)
                    for cache in ("MISS", "HIT"):
                        response, body = self.request(port, url)
                        self.assertEqual((response.status, body), (200, expected))
                        self.assertEqual(response.getheader("X-Proxy-Cache"), cache)
                for other in (
                    "1/mca/other.js", "2/mca/script.js", "1/wp-content/themes/other/style.css",
                    "1/wp-content/plugins/shortcodes-ultimate/includes/css/shortcodes.css",
                    "1/wp-content/mu-plugins/hs-manacost-site-feed/other.js",
                    "1/wp-content/mu-plugins/hs-bg-games/editor.css",
                    "1/wp-content/plugins/wp-manacost-decks_old/assets/css/hs-decks-front.js",
                ):
                    response, _body = self.request(port, "/wp-content/cache/min/" + other)
                    self.assertEqual(response.status, 404)
                    self.assertIsNone(response.getheader("Location"))
                for ext in ("js", "css", "mjs"):
                    with self.subTest(ext=ext):
                        path = f"wp-content/cache/min/1/late.{ext}"
                        file = folder / path
                        file.parent.mkdir(parents=True, exist_ok=True)
                        url = "/" + path + "?ver=1"
                        for _ in range(2):
                            response, _body = self.request(port, url)
                            self.assertEqual(response.status, 404)
                            self.assertEqual(response.getheader("X-Proxy-Cache"), "MISS")
                            self.assertEqual(response.headers.get_all("Cache-Control"), ["no-store"])
                            self.assertIsNone(response.getheader("Expires"))

                        file.write_bytes(b"published")
                        for cache in ("MISS", "HIT"):
                            response, body = self.request(port, url)
                            self.assertEqual(response.status, 200)
                            self.assertEqual(response.getheader("X-Proxy-Cache"), cache)
                            self.assertEqual(body, b"published")
                            self.assertEqual(response.headers.get_all("Cache-Control"),
                                             ["public, max-age=31536000, immutable"])
            finally:
                if server.poll() is None:
                    server.terminate()
                    server.wait(timeout=5)

    @staticmethod
    def request(port, path, method="GET"):
        client = http.client.HTTPConnection("127.0.0.1", port, timeout=3)
        try:
            client.request(method, path)
            response = client.getresponse()
            return response, response.read()
        finally:
            client.close()
