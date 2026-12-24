"""Replay bursts against a disposable origin. The upstream never runs WordPress."""
import http.client
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import time
import unittest

NGINX = shutil.which("nginx") or "/usr/sbin/nginx"
ROOT = Path(__file__).resolve().parents[1] / "ops/nginx"
MAC = ("Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 "
       "(KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36")
FILTER = "/library/wild/?sort=name&class=mage&rarity=rare&cost=2&set=core"


@unittest.skipUnless(Path(NGINX).is_file(), "nginx is not installed")
class TrafficTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        root = Path(tmp.name)
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            self.port = sock.getsockname()[1]
        # Keep the real login location and monitor exception, replacing only FastCGI.
        guard = (ROOT / "resources/20-origin-guard.conf").read_text()
        login = guard[guard.index("location = /wp-login.php"):].split("    include ")[0]
        config = root / "nginx.conf"
        config.write_text(f"""
daemon off;
master_process off;
error_log {root}/error.log;
pid {root}/pid;
events {{ worker_connections 128; }}
http {{
    access_log off;
    map $request_method $post {{ default ""; POST $binary_remote_addr; }}
    limit_req_zone $post zone=hs_origin_login_post:1m rate=2r/m;
    include {ROOT}/traffic-http*.conf;
    upstream fixture {{ server unix:{root}/backend; }}
    server {{ listen unix:{root}/backend; return 200 ok; }}
    server {{
        listen 127.0.0.1:{self.port};
        set_real_ip_from 127.0.0.1;
        real_ip_header X-Test-IP;
        include {ROOT}/resources/05-traffic*.conf;
        {login} proxy_pass http://fixture; }}
        location / {{ try_files $uri /index.php?$args; }}
        location = /index.php {{ proxy_pass http://fixture; }}
    }}
}}
""")
        args = [NGINX, "-p", tmp.name, "-c", str(config)]
        result = subprocess.run([*args, "-t"], capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        server = subprocess.Popen(args, stderr=subprocess.DEVNULL)
        self.addCleanup(server.wait, timeout=5)
        self.addCleanup(server.terminate)
        # nginx creates the backend socket file before it opens the TCP port.
        deadline = time.monotonic() + 10
        while time.monotonic() < deadline and server.poll() is None:
            try:
                socket.create_connection(("127.0.0.1", self.port), timeout=1).close()
                return
            except OSError:
                time.sleep(.01)
        self.fail((root / "error.log").read_text())

    def hit(self, path, agent="Browser", host="hs-manacost.ru", ip="192.0.2.1",
            method="GET", ref=""):
        conn = http.client.HTTPConnection("127.0.0.1", self.port, timeout=3)
        try:
            conn.request(method, path, headers={"Host": host, "User-Agent": agent,
                                                "X-Test-IP": ip, "Referer": ref})
            return conn.getresponse().status
        finally:
            conn.close()

    def test_distributed_signature(self):
        for host in ("hs-manacost.ru", "hs-manacost.com"):
            self.assertEqual(self.hit(FILTER, MAC, host), 403)
            self.assertEqual(self.hit(FILTER, MAC, host, ref="https://" + host + "/library/"), 200)
            self.assertEqual(self.hit("/library/card-123/", MAC, host), 200)
            self.assertEqual(self.hit("/library/?cost=1", MAC, host), 200)
        burst = [self.hit("/library/?cost=2", MAC, ip=f"192.0.2.{i}") for i in range(2, 24)]
        self.assertIn(429, burst)
        self.assertEqual(self.hit(FILTER, "Googlebot"), 200)

    def test_per_client_and_search(self):
        for ua in ("Googlebot", "YandexBot", "bingbot", "OAI-SearchBot", "Browser"):
            for path in ("/robots.txt", "/sitemap.xml", "/library/card-123/", FILTER):
                self.assertEqual(self.hit(path, ua), 200)
        burst = [self.hit(f"/meta/?rank={i}", "Googlebot") for i in range(40)]
        self.assertIn(429, burst)
        self.assertEqual(self.hit(FILTER, ip="192.0.2.2"), 200)
        self.assertEqual(self.hit("/library/card-123/"), 200)

    def test_filter_sweep_recovers_and_isolates_clients(self):
        for i in range(11):
            self.assertEqual(self.hit(f"/battleground/?tier={i}"), 200)
        self.assertEqual(self.hit("/library/?cost=3", "Googlebot", method="HEAD"), 429)
        self.assertEqual(self.hit(FILTER, ip="2001:db8::1"), 200)
        self.assertEqual(self.hit(FILTER, method="POST"), 200)
        self.assertEqual(self.hit("/library/card-1/"), 200)
        self.assertEqual(self.hit("/article/?page=2"), 200)
        time.sleep(2.1)
        self.assertEqual(self.hit(FILTER), 200)
        self.assertEqual(self.hit(FILTER), 429)

    def test_sustained_catalog_reads_across_routes(self):
        # Stay within the existing short burst limit by spacing the batches.
        for batch in range(3):
            if batch:
                time.sleep(2.3)
            for i in range(18):
                self.assertEqual(self.hit(f"/library/card-{batch}-{i}/"), 200)
        statuses = [self.hit(f"/deck/{i}/") for i in range(8)]
        self.assertIn(429, statuses)
        self.assertEqual(self.hit("/robots.txt"), 200)
        self.assertEqual(self.hit("/deck/1/", ip="192.0.2.2"), 200)

    def test_mirror_and_collectors(self):
        for ua in ("KeenableBot", "meta-externalagent", "GPTBot/1.3", "ReflectionBot", "ShapBot",
                   "ElevenLabsCrawler", "CogBot", "MirendilBot/1.0 (+https://crawler.mirendil.dev/bot)",
                   "Mozilla/5.0 (compatible; CartographerBot/1.0)", "TokenFoundryBot/1.0", "Mozilla/5.0 (compatible; HaloBot/1.0)",
                   "Mozilla/5.0 (compatible; SERankingBacklinksBot/1.0)", "Mozilla/5.0 (compatible; BacklinksExtendedBot)"):
            self.assertEqual(self.hit("/library/card-123/", ua), 403)
            for path in ("/article/", "/wp-content/uploads/a.webp"):
                self.assertEqual(self.hit(path, ua, "hs-manacost.com"), 403)
            self.assertEqual(self.hit("/robots.txt", ua, "hs-manacost.com"), 200)
            # Robots of AI answers may bring readers, so articles stay open to them and closed to the rest.
            answers = ua.startswith(("meta-externalagent", "GPTBot"))
            for path in ("/", "/article/", "/wp-json/wp/v2/posts", "/feed/", "/sitemap.xml"):
                self.assertEqual(self.hit(path, ua), 200 if answers else 403, (ua, path))
            # An edge may keep a refusal of these files and show it to readers.
            for path in ("/robots.txt", "/.well-known/x", "/mca/event", "/wp-content/uploads/a.webp", "/wp-includes/js/a.js", "/pwa-icons/a.png",
                         "/favicon.ico", "/manifest.webmanifest", "/service-worker.js", "/offline.html"):
                self.assertEqual(self.hit(path, ua), 200, (ua, path))
        self.assertEqual(self.hit("/article/", "Browser", "hs-manacost.com"), 200)

    def test_mirror_catalog_budget(self):
        for host, ip in (("hs-manacost.com", "192.0.2.5"), ("www.hs-manacost.com", "2001:db8::5")):
            paths = ["/library/", "/deck/", "/meta/", "/matchups/", "/archetypes/",
                     "/deck-archetype/", "/battleground/", "/%6cibrary/"]
            statuses = [self.hit(paths[i % len(paths)] + str(i) + "/", "Browser", host, ip)
                        for i in range(24)]
            self.assertEqual(statuses[:20], [200] * 20)
            self.assertEqual(statuses[-1], 429)
            self.assertEqual(self.hit(FILTER, "Googlebot", host, ip, "HEAD"), 429)
            self.assertEqual(self.hit("/library/", host=host, ip="192.0.2.7"), 200)
            self.assertEqual(self.hit("/library/", ip=ip), 200)
            self.assertEqual(self.hit("/library/", host=host, ip=ip, method="POST"), 200)
            for path in ("/article/", "/robots.txt", "/sitemap.xml", "/wp-login.php"):
                self.assertEqual(self.hit(path, host=host, ip=ip), 200)

    def test_rotating_login_sources(self):
        for prefix in ("192.0.2.", "2001:db8:0:1::"):
            burst = [self.hit("/wp-login.php", ip=prefix + str(i), method="POST")
                     for i in range(1, 23)]
            self.assertEqual(burst[:3], [200] * 3)
            self.assertEqual(burst[-1], 429)
        self.assertEqual(self.hit("/wp-login.php", ip="2001:db8:0:2::1", method="POST"), 200)

    def test_normalized_route(self):
        self.assertEqual(self.hit("/%6cibrary/card-123/", "ShapBot"), 403)
        self.assertEqual(self.hit("//library/card-123/", "ShapBot"), 403)

    def test_login_and_probes(self):
        for path in ("/.git/config", "/.env.local", "/phpMyAdmin/", "/wp-config.php.bak"):
            self.assertEqual(self.hit(path), 404)
        for method in ("GET", "POST"):
            statuses = [self.hit("/wp-login.php", method=method) for _ in range(18)]
            self.assertEqual(statuses[0], 200)
            self.assertIn(429, statuses)
        self.assertEqual(self.hit("/wp-login.php?action=lostpassword", ip="198.51.100.1"), 200)
        self.assertEqual(self.hit("/wp-admin/admin-ajax.php", method="POST"), 200)
