"""Check the real edge policy against a changing robots file and a cacheable sibling."""
import http.client
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import time
import unittest


NGINX = shutil.which("nginx") or "/usr/sbin/nginx"
RULE = Path(__file__).resolve().parents[1] / "ops/nginx/robots/edge.conf"


@unittest.skipUnless(Path(NGINX).is_file(), "nginx is not installed")
class RobotsEdgeTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory(prefix="hs-robots-")
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            self.port = sock.getsockname()[1]
        # Use the same inherited cache, Host and exact production location over a local socket.
        rule = RULE.read_text().replace("@REGION@", "eu-london").replace("https://", "http://")
        config = self.root / "nginx.conf"
        config.write_text(rf"""
            daemon off;
            master_process off;
            error_log {self.root}/error.log;
            pid {self.root}/nginx.pid;
            events {{ worker_connections 64; }}
            http {{
                access_log off;
                proxy_cache_path {self.root}/cache keys_zone=assets:1m use_temp_path=off;
                limit_req_zone $binary_remote_addr zone=hs_html:1m rate=50r/s;
                upstream hs_manacost_origin {{ server unix:{self.root}/origin.sock; }}
                map $host $mirror {{ hs-manacost.com "noindex, follow"; default ""; }}
                server {{
                    listen unix:{self.root}/origin.sock;
                    root {self.root}/$host;
                    add_header X-Robots-Tag $mirror always;
                    add_header Cache-Control "max-age=31536000, immutable" always;
                    add_header Expires "Thu, 31 Dec 2037 23:55:55 GMT" always;
                    try_files $uri =404;
                }}
                server {{
                    listen 127.0.0.1:{self.port};
                    proxy_set_header Host $host;
                    proxy_cache assets;
                    proxy_cache_key "$host:$uri";
                    set $edge_trace_id test-trace;
                    {rule}
                    location ~* \.txt$ {{
                        proxy_pass http://hs_manacost_origin;
                        add_header X-Proxy-Cache $upstream_cache_status always;
                    }}
                }}
            }}
        """)
        args = [NGINX, "-c", str(config), "-p", tmp.name]
        subprocess.run([*args, "-t"], check=True, capture_output=True)
        self.server = subprocess.Popen(args, stderr=subprocess.DEVNULL)
        self.addCleanup(self.stop)
        for _ in range(100):
            try:
                with socket.create_connection(("127.0.0.1", self.port), timeout=0.1):
                    return
            except OSError:
                if self.server.poll() is not None:
                    break
                time.sleep(0.02)
        self.fail((self.root / "error.log").read_text())

    def stop(self):
        self.server.terminate()
        self.server.wait(timeout=5)

    def request(self, host, path, status=200):
        client = http.client.HTTPConnection("127.0.0.1", self.port, timeout=4)
        try:
            client.request("GET", path, headers={"Host": host})
            response = client.getresponse()
            self.assertEqual(status, response.status)
            return response.headers, response.read()
        finally:
            client.close()

    def test_robots_reflects_origin_changes_and_preserves_noindex(self):
        for host in ("hs-manacost.ru", "hs-manacost.com"):
            with self.subTest(host=host):
                file = self.root / host / "robots.txt"
                file.parent.mkdir()
                file.write_bytes(b"old")
                self.assertEqual(self.request(host, "/robots.txt")[1], b"old")
                current = b"Sitemap: https://hs-manacost.ru/new.xml" if host.endswith(".ru") else b"User-agent: *"
                file.write_bytes(current)
                for path in ("/robots.txt", "/robots.txt?v=1"):
                    headers, body = self.request(host, path)
                    self.assertEqual(current, body)
                    self.assertEqual(["no-store"], headers.get_all("Cache-Control"))
                    self.assertNotIn("Expires", headers)
                    self.assertEqual("BYPASS", headers["X-Proxy-Cache"])
                    self.assertEqual("eu-london", headers["X-Proxy-Region"])
                    self.assertEqual("test-trace", headers["X-Request-ID"])
                    self.assertEqual("noindex, follow" if host.endswith(".com") else None, headers["X-Robots-Tag"])
                file.unlink()
                headers, _ = self.request(host, "/robots.txt", 404)
                self.assertEqual("no-store", headers["Cache-Control"])
        self.assertFalse(any(p.is_file() for p in (self.root / "cache").rglob("*")),
                         "robots.txt must not create cache files, even when reads bypass the cache")

    def test_llms_updates_on_both_hosts_and_has_a_bounded_browser_lifetime(self):
        for host in ("hs-manacost.ru", "hs-manacost.com"):
            page = self.root / host / "llms.txt"
            page.parent.mkdir()
            for body in (b"old", b"updated"):
                page.write_bytes(body)
                headers, current = self.request(host, "/llms.txt")
                self.assertEqual(current, body)
                self.assertEqual(["max-age=3600, must-revalidate"], headers.get_all("Cache-Control"))
                self.assertNotIn("Expires", headers)
                self.assertTrue(headers.get("Last-Modified"))
                self.assertEqual("noindex, follow" if host.endswith(".com") else None, headers["X-Robots-Tag"])

    def test_other_txt_keeps_static_cache(self):
        host = "hs-manacost.ru"
        (self.root / host).mkdir()
        (self.root / host / "other.txt").write_bytes(b"static")
        for expected in ("MISS", "HIT"):
            headers, body = self.request(host, "/other.txt")
            self.assertEqual(b"static", body)
            self.assertEqual(expected, headers["X-Proxy-Cache"])
            self.assertIn("immutable", headers["Cache-Control"])
