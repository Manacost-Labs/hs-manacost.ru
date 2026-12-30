"""Replay bursts against a disposable origin. The upstream never runs WordPress."""
import http.client
from pathlib import Path
import re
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
CHATGPT = "Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; ChatGPT-User/1.0; +https://openai.com/bot"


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
        (root / "hs-traffic").mkdir()
        (root / "hs-traffic/chatgpt.conf").write_text("198.51.100.32/28 1;\n")
        (root / "http.conf").write_text((ROOT / "traffic-http.conf").read_text().replace("/etc/nginx/", f"{tmp.name}/"))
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
    include {root}/http.conf;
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

    def test_a_question_to_chatgpt_is_not_limited(self):
        def ask(ip, agent=CHATGPT, host="hs-manacost.ru"):
            return [self.hit(f"/library/card-{i}/" + "?class=mage" * (i % 2), agent, host, ip) for i in range(120)]
        self.assertEqual(set(ask("198.51.100.33")), {200})
        # Neither the name nor the address is enough alone: anybody can write the name, and one published block is as big as 65,000 addresses of a cloud.
        self.assertIn(429, ask("198.51.100.48"))
        self.assertIn(429, ask("198.51.100.34", "Browser"))
        self.assertEqual(set(ask("198.51.100.35", "GPTBot/1.3")), {403})
        # The mirror is closed to search, so nobody is sent there from an answer.
        self.assertIn(429, ask("198.51.100.33", host="hs-manacost.com"))

    def test_mirror_and_collectors(self):
        for ua in ("KeenableBot", "meta-externalagent", "GPTBot/1.3", "ReflectionBot", "ShapBot",
                   "ElevenLabsCrawler", "CogBot", "MirendilBot/1.0 (+https://crawler.mirendil.dev/bot)",
                   "Mozilla/5.0 (compatible; CartographerBot/1.0)", "TokenFoundryBot/1.0", "Mozilla/5.0 (compatible; HaloBot/1.0)",
                   "Mozilla/5.0 (compatible; SERankingBacklinksBot/1.0)", "Mozilla/5.0 (compatible; BacklinksExtendedBot)"):
            self.assertEqual(self.hit("/library/card-123/", ua), 403)
            self.assertEqual(self.hit("/article/", ua, "hs-manacost.com"), 403)
            # Robots of AI answers and of search made for AI may bring readers: articles stay open to them, closed to the rest.
            answers = ua.startswith(("meta-externalagent", "GPTBot", "KeenableBot", "ShapBot"))
            for path in ("/", "/article/", "/wp-json/wp/v2/posts", "/feed/", "/sitemap.xml"):
                self.assertEqual(self.hit(path, ua), 200 if answers else 403, (ua, path))
            # An edge may keep a refusal of these files and show it to readers.
            for path in ("/robots.txt", "/.well-known/x", "/mca/event", "/wp-content/uploads/a.webp", "/wp-includes/js/a.js", "/pwa-icons/a.png",
                         "/favicon.ico", "/manifest.webmanifest", "/service-worker.js", "/offline.html"):
                for host in ("hs-manacost.ru", "hs-manacost.com"):
                    self.assertEqual(self.hit(path, ua, host), 200, (ua, host, path))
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


class EdgeRobotsTest(unittest.TestCase):
    """The edges refuse robots by name before the origin sees them, so a mistake there costs places in search and in AI answers."""

    def test_edges_agree_and_never_refuse_search_or_answers(self):
        found = []
        for path in ("timeweb/relay.conf", "edge-robots.conf"):
            names = re.search(r"map [$]http_user_agent [$](?:blocked|hs_bad)_bot [{]\s+default 0;\s+~[*][(](.+)[)] 1;", (ROOT / path).read_text())
            found.append(names[1])
        self.assertEqual(*found)
        refused = re.compile(found[0].replace("[[:space:]]", r"\s"), re.I)
        for name in ("Googlebot", "Google-InspectionTool", "GoogleOther", "YandexBot", "YandexAdditionalBot", "bingbot", "Applebot", "DuckDuckBot", "DuckAssistBot",
                     "Mail.RU_Bot", "OAI-SearchBot", "ChatGPT-User", "PerplexityBot", "Perplexity-User", "Claude-User", "Claude-SearchBot", "MistralAI-User",
                     "meta-webindexer", "meta-externalfetcher", "facebookexternalhit", "Amzn-SearchBot", "ShapBot", "KeenableBot", "TelegramBot", "vkShare"):
            self.assertIsNone(refused.search(f"Mozilla/5.0 (compatible; {name}/1.0)"), name)
        # These train models or collect data for sale and bring no reader.
        for name in ("GPTBot", "ClaudeBot", "CCBot", "Bytespider", "Applebot-Extended", "SemrushBot", "Screaming Frog SEO Spider"):
            self.assertIsNotNone(refused.search(f"Mozilla/5.0 (compatible; {name}/1.0)"), name)


@unittest.skipUnless(Path(NGINX).is_file(), "nginx is not installed")
class EdgeCacheTest(unittest.TestCase):
    """An edge answers from its own copy, so what the origin has to decide must pass it by, and a refusal must not stay there."""

    def test_edges_ask_the_origin_about_everybody_it_may_stop(self):
        edge, origin = ((ROOT / name).read_text() for name in ("edge-traffic.conf", "traffic-networks-http.conf"))
        body = lambda text, name: re.search(rf"map [^\n]+ [$]{name} [{{](.+?)\n[}}]", text, re.S)[1]
        self.assertEqual(body(edge, "hs_from_own_page"), body(origin, "hs_from_own_page"))
        asked, stopped = (re.findall(r'"~(.+)" \w+;', body(text, name)) for text, name in ((edge, "hs_origin_decides"), (origin, "hs_stale_chrome")))
        self.assertEqual((len(asked), len(stopped)), (1, 2))
        for system in ("Windows NT 10.0; Win64; x64", "Macintosh; Intel Mac OS X 10_15_7", "X11; Linux x86_64"):
            for version in range(10, 200):
                agent = f"0:Mozilla/5.0 ({system}) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/{version}.0.0.0 Safari/537.36"
                self.assertEqual(*(any(re.search(p, agent) for p in patterns) for patterns in (asked, stopped)), agent)

    def test_stale_chrome_reaches_the_origin_and_leaves_no_copy(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            port = sock.getsockname()[1]
        used = re.search(r"proxy_cache_bypass [^;]+;", (ROOT / "edge-traffic.conf").read_text())[0]
        config = Path(tmp.name) / "nginx.conf"
        config.write_text(f"""
daemon off; error_log {tmp.name}/error.log; pid {tmp.name}/pid;
events {{ worker_connections 64; }}
http {{
    access_log off;
    include {ROOT}/edge-traffic.conf;
    proxy_cache_path {tmp.name}/cache keys_zone=pages:1m use_temp_path=off;
    proxy_temp_path {tmp.name}/proxy;
    map $http_cookie $koloda_skip_cache {{ default 0; ~wordpress_logged_in 1; }}
    map $http_user_agent $refused {{ default 0; ~Chrome/149 1; }}
    server {{ listen unix:{tmp.name}/backend; if ($refused) {{ return 403 door; }} location / {{ return 200 page; }} }}
    server {{
        listen 127.0.0.1:{port};
        location / {{
            proxy_pass http://unix:{tmp.name}/backend;
            proxy_cache pages;
            proxy_cache_key $uri;
            proxy_cache_valid 200 301 302 10m;
            {used}
            add_header X-Proxy-Cache $upstream_cache_status always;
        }}
    }}
}}
""")
        server = subprocess.Popen([NGINX, "-p", tmp.name, "-c", str(config)], stderr=subprocess.DEVNULL)
        self.addCleanup(server.wait, timeout=5)
        self.addCleanup(server.terminate)

        def ask(version=159, path="/", tail="", browser=MAC, **headers):
            headers["User-Agent"] = browser.replace("142", str(version)) + tail
            connection = http.client.HTTPConnection("127.0.0.1", port, timeout=5)
            self.addCleanup(connection.close)
            for _ in range(50):
                try:
                    connection.connect()
                    break
                except ConnectionRefusedError:
                    time.sleep(0.1)
            connection.request("GET", path, headers={k.replace("_", "-"): v for k, v in headers.items()})
            with connection.getresponse() as answer:
                return answer.status, answer.getheader("X-Proxy-Cache")

        linux = MAC.replace("Macintosh; Intel Mac OS X 10_15_7", "X11; Linux x86_64")
        for path in ("/leaderboards/?region=eu&season=1&rank=2", "/meta/wild/?sort=a&min=1&class=mage&period=day",
                     "/meta/brawl/?rank=all&period=day&min=10", "/meta/?vs=mage&coin=first&data=fresh"):
            self.assertEqual(ask(path=path)[1], "MISS")
            self.assertEqual(ask(path=path, browser=linux)[1], "BYPASS")
            self.assertEqual(ask(161, path=path, browser=linux)[1], "BYPASS")
            self.assertEqual(ask(path=path, browser=linux, Sec_Fetch_Site="same-origin")[1], "HIT")
        self.assertEqual([ask(149, path="/new/"), ask(path="/new/")], [(403, "BYPASS"), (200, "MISS")])
        self.assertEqual([ask(), ask()], [(200, "MISS"), (200, "HIT")])
        # The edge knows no networks, so it lets every version through that the origin stops anywhere.
        for version in (89, 109, 125, 149, 154):
            self.assertEqual(ask(version)[1], "BYPASS", version)
        self.assertEqual({ask(version) for version in (155, 159, 160)}, {(200, "HIT")})
        self.assertEqual(ask(148, tail=" Edg/148.0.0.0"), (200, "HIT"))
        # After the click a reader gets the usual fast copy.
        self.assertEqual([ask(148, Referer="https://hs-manacost.ru/"), ask(148, Sec_Fetch_Site="same-origin")], [(200, "HIT")] * 2)
        self.assertEqual(ask(148, Referer="https://hs-manacost.ru.example/")[1], "BYPASS")
