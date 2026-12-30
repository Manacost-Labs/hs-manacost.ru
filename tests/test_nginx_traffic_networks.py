"""The rules against robots of data centres, replayed in a real nginx. The upstream never runs WordPress."""
import http.client
import re
import shutil
import socket
import sqlite3
import subprocess
import tempfile
import time
import unittest
from pathlib import Path
from unittest.mock import patch

from ops.traffic import classify, collect, guard, networks, report

NGINX = shutil.which("nginx") or "/usr/sbin/nginx"
ROOT = Path(__file__).resolve().parents[1] / "ops/nginx"
READER, REFUSED, SEARCH, CLOUD = "192.0.2.1", "198.51.100.7", "198.51.100.200", "203.0.113.5"
FILTER = "/library/wild/?class=mage&cost={}"
DEEP = "/library/wild/?class=mage&cost=1&rarity=free&sort=name"
CHROME = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36"
STALE = CHROME.replace("159", "149")


@unittest.skipUnless(Path(NGINX).is_file(), "nginx is not installed")
class NetworkRulesTest(unittest.TestCase):
    def start(self, scheme="https", **rules):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        root = self.root = Path(tmp.name)
        lists = root / "hs-traffic"
        lists.mkdir()
        mode = (ROOT / "traffic-networks-mode.conf").read_text()
        for name, value in rules.items():
            mode, count = re.subn(rf"(\$hs_rule_{name} {{ default )\w+", rf"\g<1>{value}", mode)
            self.assertEqual(count, 1)
        (lists / "mode.conf").write_text(mode)
        (lists / "known.conf").write_text(f"{SEARCH}/32 1;\n")
        (lists / "refuse.conf").write_text("198.51.100.0/24 64500;\n2001:db8:5::/48 64500;\n")
        (lists / "remote.conf").write_text("198.51.100.0/24 64500;\n203.0.113.0/24 64501;\n10.32.0.0/16 32934;\n10.9.0.0/16 9123;\n")
        (root / "http.conf").write_text((ROOT / "traffic-networks-http.conf").read_text().replace("/etc/nginx/", f"{tmp.name}/").replace("$scheme", scheme))
        (root / "rules.conf").write_text((ROOT / "resources/21-traffic-networks.conf").read_text().replace("/var/www/httpd-logs", tmp.name))
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            self.port = sock.getsockname()[1]
        config = root / "nginx.conf"
        config.write_text(f"""
daemon off; master_process off; error_log {root}/error.log; pid {root}/pid;
events {{ worker_connections 128; }}
http {{
    access_log off;
    include {ROOT}/traffic-load-http.conf;
    include {root}/http.conf;
    limit_req_zone $arg_old zone=old:1m rate=1r/m;
    server {{ listen unix:{root}/backend; location / {{ return 200 $request_uri; }} location /quota {{ return 429 "wordpress"; }} }}
    server {{
        listen 127.0.0.1:{self.port};
        set_real_ip_from 127.0.0.1;
        real_ip_header X-Test-IP;
        recursive_error_pages on;
        limit_req_status 429;
        limit_req zone=old;
        include {root}/rules.conf;
        location / {{ try_files $uri /index.php?$args; }}
        location = /index.php {{ proxy_pass http://unix:{root}/backend; }}
        location ~ ^/(?:mca|mcv|wp-content|wp-includes|pwa-icons|quota)/ {{ proxy_pass http://unix:{root}/backend; }}
    }}
}}
""")
        args = [NGINX, "-p", tmp.name, "-c", str(config)]
        result = subprocess.run([*args, "-t"], capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.server = subprocess.Popen(args, stderr=subprocess.DEVNULL)
        self.addCleanup(self.server.wait, timeout=5)
        self.addCleanup(self.server.terminate)
        deadline = time.monotonic() + 10
        while time.monotonic() < deadline and self.server.poll() is None:
            try:
                socket.create_connection(("127.0.0.1", self.port), timeout=1).close()
                return
            except OSError:
                time.sleep(.01)
        self.fail((root / "error.log").read_text())

    def hit(self, path, ip=READER, method="GET", agent="Browser", **headers):
        conn = http.client.HTTPConnection("127.0.0.1", self.port, timeout=3)
        try:
            conn.request(method, path, headers={"Host": "hs-manacost.ru", "X-Test-IP": ip, "User-Agent": agent, **{k.replace("_", "-"): v for k, v in headers.items()}})
            answer = conn.getresponse()
            self.answer, self.body = answer, answer.read().decode()
            return answer.status
        finally:
            conn.close()

    def journal(self):
        self.server.terminate()  # Stopping nginx flushes the buffered log.
        self.server.wait(timeout=5)
        now = time.time()
        with patch.object(collect, "LOGS", self.root):
            return collect.guarded(int(now) - 60, int(now) + 60)

    def test_recording_refuses_nobody_and_names_whom_it_would(self):
        self.start()
        for ip in (READER, REFUSED, SEARCH, CLOUD, "2001:db8:5::1"):
            self.assertEqual(self.hit("/meta/", ip), 200)
        self.assertEqual(self.hit("/mca/event", REFUSED, "POST"), 200)
        self.assertEqual(self.hit("/hs-refusal-appeal", method="POST"), 200)
        self.assertEqual(self.body, "/index.php")  # WordPress answers: the page exists only for the refused.
        self.assertEqual(self.journal(), {(REFUSED, "Browser"): {"64500": [1, 0, 0]}, ("2001:db8:5::1", "Browser"): {"64500": [1, 0, 0]}})

    def test_refusal_explains_itself_and_leaves_the_rest_alone(self):
        self.start(networks="on")
        for path in ("/", "/meta/", "/library/wild/?class=mage", "/wp-json/wp/v2/posts", "/hs-refusal"):
            self.assertEqual(self.hit(path, REFUSED, agent="Mozilla/5.0 (compatible; Googlebot/2.1)"), 403, path)
        self.assertIn("отключите его", self.body)
        self.assertEqual((self.answer.getheader("Cache-Control"), self.answer.getheader("Content-Type")), ("private, no-store", "text/html; charset=utf-8"))
        self.assertEqual((self.answer.getheader("X-Content-Type-Options"), self.answer.getheader("X-Frame-Options")), ("nosniff", "SAMEORIGIN"))
        # The counter, robots.txt and files that an edge could keep after a refusal stay open.
        for path in ("/robots.txt", "/.well-known/x", "/mca/event", "/mcv/event", "/wp-content/uploads/a.webp", "/wp-includes/js/a.js", "/pwa-icons/a.png",
                     "/favicon.ico", "/manifest.webmanifest", "/service-worker.js", "/offline.html"):
            self.assertEqual(self.hit(path, REFUSED), 200, path)
        for ip in (READER, SEARCH, CLOUD):
            self.assertEqual(self.hit("/meta/", ip), 200)
        self.assertEqual(self.hit("/hs-refusal"), 404)
        self.assertEqual(self.journal(), {(REFUSED, "Mozilla/5.0 (compatible; Googlebot/2.1)"): {"64500": [5, 5, 0]}})

    def test_refused_reader_can_say_that_it_is_a_mistake(self):
        self.start(networks="on")
        self.assertEqual(self.hit("/meta/", REFUSED), 403)
        action, = re.findall(r"<form method='post' action='([^']+)'", self.body)
        self.assertEqual(self.hit(action, REFUSED), 403)  # A robot that follows links does not press buttons.
        self.assertEqual(self.hit(action, REFUSED, "POST"), 200)
        self.assertIn("Спасибо", self.body)
        self.assertEqual(self.answer.getheader("Cache-Control"), "private, no-store")
        self.assertEqual(self.journal(), {(REFUSED, "Browser"): {"64500": [3, 2, 1]}})

    def test_data_centres_do_not_walk_through_the_filters_of_the_catalogue(self):
        self.start(networks="record", catalog="on")
        self.assertEqual(self.hit(FILTER.format(1), CLOUD), 403)
        self.assertIn("отключите его", self.body)
        self.assertEqual(self.answer.getheader("Cache-Control"), "private, no-store")
        self.assertEqual(self.hit("/hs-refusal-appeal", CLOUD, "POST"), 200)
        # One filter, another page, the counter and every reader's own network stay as they were.
        for path in ("/library/wild/", "/library/wild/?class=mage", "/library/wild/?class=mage&utm_source=vk", "/library/wild/?class=mage&page=2&sort=cost&view=list", "/decks/?class=mage&cost=1", "/mca/event",
                     "/library/?utm_source=vk&%20utm_medium=post&utm%5Fterm=a&%D0%BA=1&class%5B%5D=mage"):
            self.assertEqual(self.hit(path, CLOUD), 200, path)
        for ip, agent in ((READER, "Browser"), (SEARCH, "Browser"), ("10.32.0.1", "facebookexternalhit/1.1")):
            self.assertEqual(self.hit(FILTER.format(1), ip, agent=agent), 200, ip)
        for path in ("/library/?tribe=beast&pool=core", "/library/wild/?class[]=mage&q=a", "/index.php/library/wild/?class=mage&cost=1", "/library?class=mage&cost=1",
                     "/library/wild/?class%5B0%5D=mage&class%5B1%5D=druid", "/library/wild/?%63lass=mage", "/library/wild/?ran%6B=1", "/library/wild/?ti%65r=1", "/library/wild/?%74ype=spell", "/library/wild/?%5Aset=1",
                     "/library/wild/?class%00=mage", "/library/wild/?+class=mage", "/library/wild/?%20class[]=mage"):
            self.assertEqual(self.hit(path, "203.0.113.9"), 403, path)
        # Where the first rule only records, the second still refuses.
        self.assertEqual((self.hit(FILTER.format(1), REFUSED), self.hit("/meta/", REFUSED, agent="Other")), (403, 200))
        self.assertEqual(self.journal(), {(CLOUD, "Browser"): {"catalog": [2, 1, 1]}, (REFUSED, "Browser"): {"catalog": [1, 1, 0]}, (REFUSED, "Other"): {"64500": [1, 0, 0]},
                                          ("203.0.113.9", "Browser"): {"catalog": [13, 13, 0]}})

    def test_catalogue_rule_records_first(self):
        self.start(networks="on")
        self.assertEqual(self.hit(FILTER.format(1), CLOUD), 200)
        self.assertEqual(self.hit("/hs-refusal-appeal", CLOUD, "POST"), 200)
        self.assertEqual(self.body, "/index.php")
        self.assertEqual(self.hit(FILTER.format(1), REFUSED), 403)
        self.assertEqual(self.journal(), {(CLOUD, "Browser"): {"catalog": [1, 0, 0]}, (REFUSED, "Browser"): {"64500": [1, 1, 0]}})

    def test_data_centre_that_only_calls_itself_a_browser_is_refused(self):
        self.start(networks="off", headers="on", chrome="off")
        browser = {"Accept_Language": "ru", "Sec_Fetch_Site": "none"}
        for headers in ({}, {"Accept_Language": "ru"}, {"Sec_Fetch_Site": "none"}):
            self.assertEqual(self.hit("/meta/", CLOUD, agent=CHROME, **headers), 403, headers)
        self.assertEqual(self.hit("/hs-refusal-appeal", CLOUD, "POST", CHROME), 200)
        self.assertIn("Спасибо", self.body)
        # A VPN reader has the headers, an old Safari never had the second one, and a home network is not judged at all.
        old = "Mozilla/5.0 (iPhone; CPU iPhone OS 15_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/15.0 Safari/604.1"
        self.assertEqual((self.hit("/meta/", CLOUD, agent=CHROME, **browser), self.hit("/meta/", CLOUD, agent=old, Accept_Language="ru")), (200, 200))
        for ip in (READER, SEARCH):
            self.assertEqual(self.hit("/meta/", ip, agent=CHROME), 200, ip)
        # Programs that give their own name, and addresses that are not pages.
        for agent in ("Feedly/1.0", "Mozilla/5.0 (compatible; Discordbot/2.0)"):
            self.assertEqual(self.hit("/meta/", CLOUD, agent=agent), 200, agent)
        old_chrome = CHROME.replace("159", "94")
        self.assertEqual((self.hit("/meta/", CLOUD, agent=old_chrome, Accept_Language="ru"), self.hit("/meta/", "10.9.0.1", agent=CHROME + " Timeweb-Cloud-Monitoring")), (200, 200))
        for path in ("/robots.txt", "/sitemap.xml", "/feed/", "/category/news/feed", "/feed/rss2/", "/category/news/feed/atom", "/wp-json/x", "/wp-content/a.css", "/mca/event", "/.well-known/x"):
            self.assertEqual(self.hit(path, CLOUD, agent=CHROME), 200, path)
        self.assertEqual(self.journal(), {(CLOUD, CHROME): {"headers": [4, 3, 1]}})

    def test_plain_http_is_left_to_the_redirect(self):
        self.start(scheme="http", networks="off", headers="on")
        self.assertEqual(self.hit("/meta/", CLOUD, agent=CHROME), 200)

    def test_catalogue_opened_at_once_with_three_filters_asks_for_one_click(self):
        self.start(networks="off", catalog="on", door="on")
        for headers in ({}, {"Referer": "https://www.google.com/"}, {"Referer": "https://hs-manacost.ru.example/"}, {"Referer": "https://example.com/?https://hs-manacost.ru/"},
                        {"Sec_Fetch_Site": "cross-site"}, {"Sec_Fetch_Site": "none"}):
            self.assertEqual(self.hit(DEEP, **headers), 403, headers)
        self.assertIn("Открыть страницу", self.body)
        self.assertNotIn("mage", self.body)  # Nothing of the request is repeated in the page.
        self.assertEqual((self.answer.getheader("Cache-Control"), self.answer.getheader("X-Robots-Tag")), ("private, no-store", "noindex"))
        self.assertEqual(re.findall(r"class='go' href='([^']*)'", self.body), [""])  # An empty link opens the same address.
        for headers in ({"Referer": f"https://hs-manacost.ru{DEEP}"}, {"Referer": "https://arena.hs-manacost.ru/"}, {"Referer": "http://www.hs-manacost.com/library/"},
                        {"Sec_Fetch_Site": "same-origin"}, {"Sec_Fetch_Site": "same-site"}):
            self.assertEqual(self.hit(DEEP, **headers), 200, headers)
        # A shared link with two filters, the next page of it, other sections and search robots open as before.
        for path in ("/library/wild/?class=mage&set=core&page=2&sort=cost&view=list&utm_source=vk", "/library/", "/decks/?class=mage&cost=1&rarity=free", "/mca/event"):
            self.assertEqual(self.hit(path), 200, path)
        self.assertEqual((self.hit(DEEP, SEARCH), self.hit(DEEP, "10.32.0.1", agent="facebookexternalhit/1.1")), (200, 200))
        # A data centre gets the plain refusal of its own rule, with the button.
        self.assertEqual(self.hit(DEEP, CLOUD), 403)
        self.assertIn("отключите его", self.body)
        self.assertEqual(self.journal(), {(READER, "Browser"): {"door": [6, 0, 0]}, (CLOUD, "Browser"): {"catalog": [1, 1, 0]}})

    def test_the_strictest_answer_wins(self):
        self.start(networks="record", catalog="record", door="on")
        self.assertEqual(self.hit(DEEP, REFUSED), 403)
        self.assertIn("Открыть страницу", self.body)
        self.assertEqual(self.journal(), {(REFUSED, "Browser"): {"door": [1, 0, 0]}})

    def test_direct_linux_rank_walk_needs_one_click(self):
        self.start(chrome="on")
        agent = CHROME.replace("Windows NT 10.0; Win64; x64", "X11; Linux x86_64")
        for path in ("/leaderboards/?region=eu&season=1&rank=2", "/meta/?sort=a&min=1&class=mage&period=day",
                     "/meta/wild/?rank=1&class=mage&sort=a&min=2", "/meta/brawl/?rank=all&period=day&min=10",
                     "/meta/?vs=mage&coin=first&data=fresh", "/meta/wild/?region=asia&vs=druid&period=3h"):
            self.assertEqual(self.hit(path, agent=agent), 403)
            self.assertIn("Открыть страницу", self.body)
            self.assertIn("no-store", self.answer.getheader("Cache-Control"))
            self.assertEqual(self.hit(path, agent=agent, Sec_Fetch_Site="same-origin"), 200)
            self.assertEqual(self.hit(path, agent=agent, Referer="https://www.google.com/"), 200)
            self.assertEqual(self.hit(path, SEARCH, agent=agent), 200)
            self.assertEqual(self.hit(path, agent=CHROME), 200)
        for path in ("/meta/?class=mage", "/leaderboards/", "/article/?a=b&c=d&e=f", "/mca/event"):
            self.assertEqual(self.hit(path, agent=agent), 200)

    def test_rank_walk_survives_browser_updates_without_catching_campaigns(self):
        self.start(chrome="on")
        agent = CHROME.replace("Windows NT 10.0; Win64; x64", "X11; Linux x86_64").replace("159", "161")
        path = "/leaderboards/?player=abc&region=eu&season=1"
        self.assertEqual(self.hit(path, agent=agent), 403)
        self.assertEqual(self.hit("/meta/?class=mage&period=day&sort=a", agent=agent), 403)
        self.assertEqual(self.hit(path, agent=agent, Referer="https://hs-manacost.ru/"), 200)
        self.assertEqual(self.hit(path, SEARCH, agent=agent), 200)
        self.assertEqual(self.hit(path, agent=agent + " Edg/161.0"), 200)
        self.assertEqual(self.hit("/meta/?utm_medium=a&utm_campaign=b&utm_source=c", agent=agent), 200)
        self.assertEqual(self.hit("/leaderboards/?rank=5&region=us", agent=agent), 200)

    def test_stale_chrome_asks_for_one_click(self):
        self.start(networks="off", headers="off", chrome="on")
        for path, headers in (("/", {}), ("/meta/", {"Referer": "https://www.google.com/"}), ("/article/?utm_source=vk", {"Sec_Fetch_Site": "none"}), ("/library/index.php", {})):
            self.assertEqual(self.hit(path, CLOUD, agent=STALE, Accept_Language="en", **headers), 403, path)
        self.assertIn("Открыть страницу", self.body)
        self.assertEqual(self.hit("/meta/", CLOUD, "HEAD", STALE), 403)
        # The click comes from our own page.
        for headers in ({"Referer": "https://hs-manacost.ru/meta/"}, {"Sec_Fetch_Site": "same-origin"}):
            self.assertEqual(self.hit("/meta/", CLOUD, agent=STALE, **headers), 200, headers)
        # Search robots, link previews, fresh Chrome and every other browser never see the page.
        self.assertEqual(self.hit("/meta/", SEARCH, agent=STALE), 200)
        engine = "AppleWebKit/537.36 (KHTML, like Gecko)"
        for agent in (CHROME, CHROME.replace("159", "155"), STALE.replace("Safari/537.36", "YaBrowser/26.8.0 Safari/537.36"), STALE + " Edg/149.0.0.0", STALE + " OPR/133.0.0.0",
                      f"Mozilla/5.0 (Linux; Android 10; K) {engine} Chrome/149.0.0.0 Mobile Safari/537.36", f"Mozilla/5.0 (compatible; Bot) {engine} Chrome/149.0.0.0 Safari/537.36"):
            self.assertEqual({self.hit("/meta/", ip, agent=agent) for ip in (CLOUD, READER)}, {200}, agent)
        # A reader comes back from the sign-in of Google or Yandex to /reader-auth/, and its address must not reach this log.
        for path in ("/robots.txt", "/sitemap.xml", "/feed/", "/feed/rss2/", "/wp-json/x", "/wp-login.php", "/wp-content/a.css", "/mca/event", "/.well-known/x",
                     "/reader-auth/callback?code=x&state=y", "/reader-api/me", "/mcp", "/mcp-oauth/authorize"):
            self.assertEqual({self.hit(path, ip, agent=STALE, Sec_Fetch_Site="cross-site") for ip in (CLOUD, READER)}, {200}, path)
        self.assertEqual(self.hit("/meta/", CLOUD, "POST", STALE), 200)
        # At home many readers still have 109, the last one for Windows 7, and 125.
        for number, answers in {99: (403, 200), 109: (403, 200), 110: (403, 403), 125: (403, 200), 126: (403, 403), 154: (403, 403), 155: (200, 200)}.items():
            self.assertEqual(tuple(self.hit("/meta/", ip, agent=STALE.replace("149", str(number))) for ip in (CLOUD, READER)), answers, number)
        self.assertEqual(self.hit("/meta/", agent=STALE, Referer="https://hs-manacost.com/"), 200)
        self.assertEqual(self.journal()[CLOUD, STALE], {"chrome": [5, 0, 0]})

    def test_stale_chrome_is_named_after_the_stricter_rules(self):
        self.start(networks="record", catalog="on", headers="record", door="on", chrome="on")
        self.assertEqual([self.hit(path, CLOUD, agent=STALE) for path in (DEEP, "/meta/")], [403, 403])
        self.assertEqual(self.hit("/library/?q=a&%20class=mage", agent=STALE), 403)
        self.assertEqual(self.journal(), {(CLOUD, STALE): {"catalog": [1, 1, 0], "chrome": [1, 0, 0]}, (READER, STALE): {"door": [1, 0, 0]}})

    def test_new_rules_record_first(self):
        self.start(networks="record", catalog="record")
        self.assertEqual((self.hit(DEEP), self.hit("/meta/", CLOUD, agent=CHROME), self.hit(DEEP, CLOUD, agent=CHROME)), (200, 200, 200))
        self.assertEqual(self.hit("/meta/", REFUSED, agent=CHROME), 200)
        self.assertEqual(self.hit("/meta/", CLOUD, agent=STALE, Accept_Language="en", Sec_Fetch_Site="none"), 200)
        self.assertEqual(self.journal(), {(CLOUD, STALE): {"chrome": [1, 0, 0]}, (READER, "Browser"): {"door": [1, 0, 0]}, (CLOUD, CHROME): {"headers": [1, 0, 0], "catalog": [1, 0, 0]},
                                          (REFUSED, CHROME): {"64500": [1, 0, 0]}})

    def test_long_addresses_do_not_slow_the_rules(self):
        self.start(door="on", catalog="on")
        begun = time.monotonic()
        for tail in ("&" * 6000, "&class" * 1000, "&class[" * 900, "&cost=" * 1000, "&%6" * 1500):
            self.assertIn(self.hit("/library/?class=mage&cost=1" + tail), (200, 403))
        self.assertLess(time.monotonic() - begun, 1)

    def test_every_rule_can_be_switched_off(self):
        self.start(networks="off", catalog="off", headers="off", door="off", chrome="off")
        self.assertEqual((self.hit(DEEP), self.hit("/meta/", CLOUD, agent=CHROME), self.hit("/meta/", CLOUD, agent=STALE)), (200, 200, 200))
        self.assertEqual(self.hit(FILTER.format(1), CLOUD), 200)
        self.assertEqual({self.hit(f"/deck/{i}/", REFUSED) for i in range(300)}, {200})
        self.assertEqual({self.hit(FILTER.format(i)) for i in range(40)}, {200})
        self.assertEqual(self.journal(), {})

    def test_one_network_has_a_budget_of_pages_whatever_address_asks(self):
        self.start(networks="off", pages="on")
        answers = [self.hit(f"/deck/{i}/", f"203.0.113.{i % 250}") for i in range(290)]
        self.assertEqual(answers[:271], [200] * 271)
        self.assertIn(429, answers[271:])
        self.assertIn("Слишком много запросов", self.body)
        self.assertEqual((self.answer.getheader("Cache-Control"), self.answer.getheader("Retry-After")), ("private, no-store", "120"))
        time.sleep(2.1)  # Two seconds give one more page.
        self.assertEqual([self.hit("/deck/", CLOUD) for _ in range(2)], [200, 429])
        for path in ("/wp-content/a.css", "/feed/a.xml", "/wp-json/x", "/robots.txt"):
            self.assertEqual(self.hit(path, CLOUD), 200, path)
        self.assertEqual({self.hit(f"/deck/{i}/", ip) for ip in (READER, SEARCH) for i in range(290)}, {200})

    def test_services_in_shared_networks_need_both_the_name_and_the_network(self):
        self.start(networks="off", pages="on")
        monitor, preview = "Mozilla/5.0 (Timeweb-Cloud-Monitoring)", "facebookexternalhit/1.1"
        for ip, agent in (("10.9.0.1", monitor), ("10.32.0.1", preview)):
            self.assertEqual({self.hit("/", ip, agent=agent) for _ in range(290)}, {200}, agent)
        for ip, agent in (("10.9.0.1", "Browser"), ("10.32.0.1", "meta-externalagent/1.1"), (CLOUD, monitor)):
            self.assertIn(429, [self.hit("/", ip, agent=agent) for _ in range(290)], agent)

    def test_the_index_of_meta_ai_is_open_and_its_training_robot_is_not(self):
        self.start(catalog="on", headers="on", door="on", chrome="on")
        index, training = (f"{STALE} (compatible; {name}/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler))" for name in ("meta-webindexer", "meta-externalagent"))
        for path in ("/", "/library/", DEEP):
            self.assertEqual(self.hit(path, "10.32.0.1", agent=index), 200, path)
            self.assertEqual(self.hit(path, "10.32.0.1", agent=training), 403, path)
        # Meta documents the short forms, its logs show the browser one. The fetcher opens a link for a person who asks Meta AI.
        for agent in (index, "meta-webindexer/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler)", "meta-webindexer/1.1", "meta-externalfetcher/1.1"):
            self.assertEqual(self.hit(DEEP, "10.32.0.1", agent=agent), 200, agent)
            self.assertEqual(self.hit(DEEP, CLOUD, agent=agent), 403, agent)  # The name alone proves nothing.

    def test_one_address_has_a_budget_of_filters(self):
        self.start(filters="on", door="off")
        answers = [self.hit(FILTER.format(i)) for i in range(25)]
        self.assertEqual((answers[:19], answers[-1]), ([200] * 19, 429))
        self.assertIn(429, [self.hit(f"/library/wild/?class[]=mage&cost%5B%5D={i}", "192.0.2.2") for i in range(25)])
        self.assertEqual({self.hit(path) for path in ("/library/wild/?class=mage", "/library/wild/?class=&cost=", "/meta/", "/?utm_source=a&x=1")}, {200})
        self.assertEqual({self.hit(FILTER.format(i), SEARCH) for i in range(40)}, {200})

    def test_wordpress_keeps_its_own_answers(self):
        self.start()
        self.assertEqual((self.hit("/quota/"), self.body), (429, "wordpress"))
        self.assertEqual([self.hit("/meta/?old=1") for _ in range(2)], [200, 429])
        self.assertIn("Слишком много запросов", self.body)


class ListsTest(unittest.TestCase):
    """The lists behind the rules come from the same data as the report."""

    def setUp(self):
        self.db = sqlite3.connect(":memory:")
        self.addCleanup(self.db.close)
        self.db.execute("CREATE TABLE owner(asn INTEGER PRIMARY KEY, name TEXT, category TEXT)")
        self.db.execute("CREATE TABLE route(start BLOB PRIMARY KEY, stop BLOB, asn INTEGER)")
        self.route("10.1.0.0", "10.1.255.255", 1)
        self.route("10.2.0.0", "10.2.0.255", 2, "isp")
        self.route("2001:db8::", "2001:db8:ffff:ffff:ffff:ffff:ffff:ffff", 1)
        self.route("10.3.0.0", "10.3.0.255", 13238)
        self.route("10.4.0.0", "10.4.0.255", 47541)
        self.route("10.5.0.0", "10.5.0.255", 9123)
        robots = [{"name": "Search", "group": "search", "token": "x", "ranges": ["feed"]},
                  {"name": "Previews", "group": "service", "token": "p", "asn": [47541]}, {"name": "Monitor", "group": "internal", "token": "m", "asn": [9123]},
                  {"name": "Yandex", "group": "search", "token": "y", "asn": [13238]}, {"name": "AI", "group": "ai", "token": "z", "ranges": ["other"]},
                  {"name": "Answers", "group": "answers", "token": "w", "ranges": ["ask", guard.CHATGPT]}]
        patcher = patch.object(guard, "CURATED", {"refuse": {"1": "Cloud"}, "robots": robots})
        patcher.start()
        self.addCleanup(patcher.stop)
        self.feeds = {"feed": {"nets": ["10.1.5.0/28"]}, "other": {"nets": ["10.9.0.0/24"]}, "ask": {"nets": ["10.8.0.0/24"]}, guard.CHATGPT: {"nets": ["10.7.0.0/24"]}}

    def route(self, first, last, asn, category="hosting"):
        self.db.execute("INSERT INTO route VALUES(?,?,?)", (networks.key(first), networks.key(last), asn))
        self.db.execute("INSERT OR IGNORE INTO owner VALUES(?,?,?)", (asn, f"AS{asn}", category))

    def test_lists(self):
        lists = guard.lists(self.db, self.feeds, {"192.0.2.10"})
        self.assertEqual(lists["refuse"], "10.1.0.0/16 1;\n2001:db8::/32 1;\n")
        self.assertEqual(lists["known"], "10.1.5.0/28 1;\n10.3.0.0/24 1;\n10.4.0.0/24 1;\n10.7.0.0/24 1;\n10.8.0.0/24 1;\n192.0.2.10/32 1;\n")
        self.assertEqual(lists["chatgpt"], "10.7.0.0/24 1;\n")
        self.assertNotIn("10.2.0.0", lists["remote"])
        self.assertIn("10.3.0.0/24 13238;", lists["remote"])

    def test_broken_source_data_writes_nothing(self):
        for feeds in ({}, {"feed": {"nets": []}}, {**self.feeds, "ask": {"nets": []}}, {k: v for k, v in self.feeds.items() if k != guard.CHATGPT}):
            with self.assertRaises(SystemExit):
                guard.lists(self.db, feeds, set())
        self.route("16.0.0.0", "31.255.255.255", 1)
        with self.assertRaises(SystemExit):
            guard.lists(self.db, self.feeds, set())
        self.db.execute("DELETE FROM route WHERE asn=1")
        with self.assertRaises(SystemExit):
            guard.lists(self.db, self.feeds, set())

    def test_the_list_of_chatgpt_is_downloaded_every_day(self):
        self.assertIn(guard.CHATGPT, [url for robot in networks.CURATED["robots"] if robot["group"] == "answers" for url in robot["ranges"]])
        self.assertIn("include /etc/nginx/hs-traffic/chatgpt.conf;", (ROOT / "traffic-http.conf").read_text())

    def test_nginx_and_the_report_count_the_same_filters_and_read_the_same_switches(self):
        conf = (ROOT / "traffic-networks-http.conf").read_text()
        names = re.search(r"\(\?:(class\|[\w|]+)\)", classify.FILTERS.pattern)[1]
        self.assertEqual(conf.count(f"(?:{names})(?:"), 2)
        library = (ROOT.parents[1] / "wordpress/mu-plugins/hs-card-library/filters.php").read_text()
        order = re.findall(r"'(\w+)'", re.search(r"\$order = array\(([^)]*)\)", library)[1])
        filters = [name for name in order if name not in ("rank", "period", "sort", "reverse", "view", "page")]
        self.assertEqual(conf.count(f"(?:{'|'.join(filters)})(?:"), 3)
        shared = {asn for robot in networks.CURATED["robots"] if robot["group"] == "internal" for asn in robot["asn"]}
        self.assertIn(f'"~^(?:{"|".join(map(str, sorted(shared)))}):.*Timeweb-Cloud-Monitoring" 1;', conf)
        with patch.object(report, "MODES", ROOT / "traffic-networks-mode.conf"):
            self.assertEqual(report.modes(), {"networks": "record", "catalog": "record", "headers": "record", "door": "record", "chrome": "record", "pages": "off", "filters": "off"})
        with patch.object(report, "MODES", ROOT / "absent"):
            self.assertEqual(report.modes(), {})


if __name__ == "__main__":
    unittest.main()
