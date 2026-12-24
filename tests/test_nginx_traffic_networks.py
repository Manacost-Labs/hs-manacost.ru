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


@unittest.skipUnless(Path(NGINX).is_file(), "nginx is not installed")
class NetworkRulesTest(unittest.TestCase):
    def start(self, **rules):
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
        (lists / "remote.conf").write_text("198.51.100.0/24 64500;\n203.0.113.0/24 64501;\n")
        (root / "http.conf").write_text((ROOT / "traffic-networks-http.conf").read_text().replace("/etc/nginx/", f"{tmp.name}/"))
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
        location ~ ^/(?:mca|wp-content|quota)/ {{ proxy_pass http://unix:{root}/backend; }}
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

    def hit(self, path, ip=READER, method="GET", agent="Browser"):
        conn = http.client.HTTPConnection("127.0.0.1", self.port, timeout=3)
        try:
            conn.request(method, path, headers={"Host": "hs-manacost.ru", "X-Test-IP": ip, "User-Agent": agent})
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
        self.assertEqual(self.journal(), {(REFUSED, "Browser"): ["64500", 1, 0], ("2001:db8:5::1", "Browser"): ["64500", 1, 0]})

    def test_refusal_explains_itself_and_leaves_the_rest_alone(self):
        self.start(networks="on")
        for path in ("/", "/meta/", "/library/wild/?class=mage", "/wp-json/wp/v2/posts", "/hs-refusal"):
            self.assertEqual(self.hit(path, REFUSED, agent="Mozilla/5.0 (compatible; Googlebot/2.1)"), 403, path)
        self.assertIn("отключите его", self.body)
        self.assertEqual((self.answer.getheader("Cache-Control"), self.answer.getheader("Content-Type")), ("private, no-store", "text/html; charset=utf-8"))
        # The counter, robots.txt and files that the edges keep after a refusal stay open.
        for path in ("/robots.txt", "/.well-known/x", "/mca/event", "/wp-content/uploads/a.webp"):
            self.assertEqual(self.hit(path, REFUSED), 200, path)
        for ip in (READER, SEARCH, CLOUD):
            self.assertEqual(self.hit("/meta/", ip), 200)
        self.assertEqual(self.hit("/hs-refusal"), 404)
        self.assertEqual(self.journal(), {(REFUSED, "Mozilla/5.0 (compatible; Googlebot/2.1)"): ["64500", 5, 5]})

    def test_every_rule_can_be_switched_off(self):
        self.start(networks="off")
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

    def test_one_address_has_a_budget_of_filters(self):
        self.start(filters="on")
        answers = [self.hit(FILTER.format(i)) for i in range(25)]
        self.assertEqual((answers[:19], answers[-1]), ([200] * 19, 429))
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
        robots = [{"name": "Search", "group": "search", "token": "x", "ranges": ["feed"]},
                  {"name": "Yandex", "group": "search", "token": "y", "asn": [13238]}, {"name": "AI", "group": "ai", "token": "z", "ranges": ["other"]}]
        patcher = patch.object(guard, "CURATED", {"refuse": {"1": "Cloud"}, "robots": robots})
        patcher.start()
        self.addCleanup(patcher.stop)
        self.feeds = {"feed": {"nets": ["10.1.5.0/28"]}, "other": {"nets": ["10.9.0.0/24"]}}

    def route(self, first, last, asn, category="hosting"):
        self.db.execute("INSERT INTO route VALUES(?,?,?)", (networks.key(first), networks.key(last), asn))
        self.db.execute("INSERT OR IGNORE INTO owner VALUES(?,?,?)", (asn, f"AS{asn}", category))

    def test_lists(self):
        lists = guard.lists(self.db, self.feeds, {"192.0.2.10"})
        self.assertEqual(lists["refuse"], "10.1.0.0/16 1;\n2001:db8::/32 1;\n")
        self.assertEqual(lists["known"], "10.1.5.0/28 1;\n10.3.0.0/24 1;\n192.0.2.10/32 1;\n")
        self.assertNotIn("10.2.0.0", lists["remote"])
        self.assertIn("10.3.0.0/24 13238;", lists["remote"])

    def test_broken_source_data_writes_nothing(self):
        for feeds in ({}, {"feed": {"nets": []}}):
            with self.assertRaises(SystemExit):
                guard.lists(self.db, feeds, set())
        self.route("16.0.0.0", "31.255.255.255", 1)
        with self.assertRaises(SystemExit):
            guard.lists(self.db, self.feeds, set())
        self.db.execute("DELETE FROM route WHERE asn=1")
        with self.assertRaises(SystemExit):
            guard.lists(self.db, self.feeds, set())

    def test_nginx_and_the_report_count_the_same_filters_and_read_the_same_switches(self):
        conf = (ROOT / "traffic-networks-http.conf").read_text()
        names = re.search(r"\(\?:(class\|[\w|]+)\)", classify.FILTERS.pattern)[1]
        self.assertEqual(conf.count(f"(?:{names})="), 2)
        with patch.object(report, "MODES", ROOT / "traffic-networks-mode.conf"):
            self.assertEqual(report.modes(), {"networks": "record", "pages": "off", "filters": "off"})
        with patch.object(report, "MODES", ROOT / "absent"):
            self.assertEqual(report.modes(), {})


if __name__ == "__main__":
    unittest.main()
