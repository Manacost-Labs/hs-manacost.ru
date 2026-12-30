"""Offline contracts of the live audience report. No network, Plausible or production log is touched."""
import contextlib
import fcntl
import gzip
import http.client
import io
import json
import os
import re
import sys
import tempfile
import time
import unittest
from datetime import date, datetime, timedelta
from pathlib import Path
from unittest.mock import patch

from ops.traffic import aggregate, alerts, classify, collect, digest, networks, notify, report

ROOT = Path(__file__).resolve().parents[1] / "ops/traffic"
CHROME = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/{}.0.0.0 Safari/537.36"
GOOGLEBOT = "Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)"
HOSTING, ACCESS, PROXY = (64500, "Cloud", "hosting"), (64501, "Home ISP", "access"), (64502, "Pool", "proxy")


def visitor(**changes):
    row = dict(n=1, pv=1, pages=[(100, "/deck/a/")], visits={"s": [1, 1]}, events=[(100, "/deck/a/")], actions=0, read=0,
               seconds=0, scroll=0, repeats=0, first=100, hour=12, browser="Chrome", version="159", os="Windows",
               country="RU", screen="Desktop", source="", net=ACCESS, robot=None, filters=0, landing=None, odd=False, split=False, finished=set(), mirror=False, entry="/deck/a/")
    return row | changes


def reader(**changes):
    return visitor(n=4, seconds=40, scroll=80, **changes)


class ClassifyTest(unittest.TestCase):
    def judge(self, *people, crowd=()):
        everyone = [*people, *crowd, *(reader() for _ in range(30))]
        classify.classify(everyone)
        return [v["class"] for v in people]

    def test_forbidden_reasons_together_never_make_a_robot(self):
        # Country, VPN, Linux, one page, a short visit and no click, all at once.
        lone = visitor(country="SG", os="GNU/Linux", net=HOSTING)
        self.assertEqual(self.judge(lone), ["unknown"])
        self.assertLess(lone["score"], classify.SUSPICIOUS_AT)

    def test_crowd_from_one_data_centre_is_automated_but_a_person_in_it_is_not(self):
        crowd = [visitor(country="SG", version=str(120 + i % 30), net=HOSTING) for i in range(400)]
        person = visitor(country="SG", net=HOSTING, n=3, actions=1)
        self.assertEqual(self.judge(crowd[0], person, crowd=crowd[1:]), ["automated", "human"])
        self.assertIn("Сеть дата-центра или прокси", crowd[0]["reasons"])

    def test_vpn_reader_beside_a_crowd_of_another_browser_is_not_a_robot(self):
        # One provider is one fact, however many robots it hosts.
        crowd = [visitor(country="SG", version="150", net=HOSTING) for _ in range(120)]
        reader_ = visitor(country="DE", os="iOS", browser="Safari", version="27", net=HOSTING)
        same_system = visitor(country="DE", net=HOSTING)
        self.assertEqual(self.judge(reader_, same_system, crowd=crowd), ["suspicious", "suspicious"])
        self.assertEqual(self.judge(crowd[0], crowd=crowd[1:]), ["automated"])

    def test_same_crowd_from_home_providers_stays_suspicious(self):
        crowd = [visitor(country="US", os="Mac", version="150", net=(64600 + i, "ISP", "access")) for i in range(80)]
        self.assertEqual(self.judge(crowd[0], crowd=crowd[1:]), ["suspicious"])

    def test_split_download_convicts_only_together_with_other_evidence(self):
        lone = visitor(net=HOSTING, split=True)
        crowd = [visitor(country="SG", net=(64600 + i, "Cloud", "hosting"), split=True, seconds=20, n=2) for i in range(5)]
        silent = [visitor(country="SG", version="150", net=HOSTING, split=True) for _ in range(40)]
        person = visitor(net=HOSTING, split=True, n=3, actions=1)
        self.assertEqual(self.judge(lone, person, crowd[0], crowd=crowd[1:]), ["suspicious", "human", "suspicious"])
        self.assertEqual(self.judge(silent[0], crowd=silent[1:]), ["automated"])
        self.assertIn("Страницу скачал один адрес, а счётчик отправил другой", lone["reasons"])

    def test_scripted_wave_is_caught_even_when_it_pretends_to_read(self):
        landing = lambda i, query: visitor(os="GNU/Linux", net=(64700 + i, "Cable", "access"), filters=5, landing=query, n=2, seconds=11,
                                           scroll=57, entry="/library/wild/", source="Google")
        wave = [landing(i, f"class=mage&cost={i}") for i in range(60)]
        stranger = visitor(filters=4, landing="class=mage", entry="/library/wild/")
        self.assertEqual(self.judge(wave[0], stranger, crowd=wave[1:]), ["automated", "unknown"])
        # The same link followed by sixty readers is one address, not a wave.
        shared = [landing(i, "class=mage&cost=1") for i in range(60)]
        self.assertEqual(self.judge(shared[0], crowd=shared[1:]), ["human"])
        # Someone who reads for minutes in the hour of the wave stays out of it.
        patient = landing(99, "class=mage&cost=1") | {"seconds": 300}
        self.assertNotEqual(self.judge(patient, crowd=wave), ["automated"])

    def test_pace(self):
        pages = [(100 + 2 * i, f"/deck/{i}/") for i in range(20)]
        fast = visitor(pv=20, n=20, pages=pages)
        even = visitor(pv=20, n=20, pages=[(100 + 60 * i, f"/deck/{i}/") for i in range(20)], net=HOSTING)
        self.assertEqual(self.judge(fast, even), ["suspicious", "automated"])
        self.assertIn("Больше 10 разных страниц за 30 секунд", fast["reasons"])

    def test_reading_counts_outside_data_centres_only(self):
        glance = visitor(n=2, seconds=0.4, scroll=30)
        self.assertEqual(self.judge(reader(), reader(net=HOSTING), visitor(net=None), glance), ["human", "unknown", "unknown", "unknown"])

    def test_robot_needs_its_owners_address(self):
        self.assertEqual(self.judge(visitor(robot=("Googlebot", "search", True)), visitor(robot=("Googlebot", "fake", False))),
                         ["verified", "automated"])


class NetworksTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.folder = Path(tmp.name)
        routes = ["192.0.2.0\t192.0.2.255\t64500\tUS\tX", "198.51.100.0\t198.51.100.255\t29182\tRU\tX",
                  "203.0.113.0\t203.0.113.255\t0\tNone\tNot routed", "2001:db8::\t2001:db8:ffff:ffff:ffff:ffff:ffff:ffff\t203061\tLT\tX"]

        def download(url, target, _):
            if url == networks.ROUTES:
                target.write_bytes(gzip.compress("\n".join(routes).encode()))
            else:
                target.write_text('[{\n "asn": 64500,\n "metadata": {"description": "Cloud", "category": "hosting"},\n "x": 1\n},{\n'
                                  ' "asn": 29182,\n "metadata": {"description": "JSC", "category": "hosting"}\n}]')
        self.feed = lambda url: {"prefixes": [{"ipv4Prefix": "192.0.2.0/28"}]}
        self.download = download
        with patch.object(networks, "download", download), patch.object(networks, "build", self.build(networks.build)):
            self.nets = networks.Networks(self.folder, own={"192.0.2.200"}, fetch=self.feed)
        self.addCleanup(self.nets.db.close)

    @staticmethod
    def build(real):
        def small(folder):
            source = Path(networks.__file__).read_text(encoding="utf-8")
            scope = vars(networks) | {"ROUTES_MIN": 3, "OWNERS_MIN": 2}  # The size floors only.
            exec(source[source.index("def build("):source.index("def read_routes(")], scope)
            scope["build"](folder)
        return small

    def test_lookup_and_overrides(self):
        self.assertEqual(self.nets.lookup("192.0.2.9"), (64500, "Cloud", "hosting"))
        self.assertEqual(self.nets.lookup("198.51.100.1")[2], "access")
        self.assertEqual(self.nets.lookup("2001:db8::5")[2], "proxy")
        self.assertIsNone(self.nets.lookup("203.0.113.1"))
        self.assertIsNone(self.nets.lookup("not an address"))
        self.assertEqual(sorted(p.name for p in self.folder.iterdir()), ["networks.sqlite", "robots.json"])

    def test_name_alone_does_not_verify_a_search_robot(self):
        self.assertEqual(self.nets.robot("192.0.2.3", GOOGLEBOT), ("Googlebot", "search", True))
        self.assertEqual(self.nets.robot("192.0.2.99", GOOGLEBOT), ("Googlebot", "fake", False))
        self.assertEqual(self.nets.robot("192.0.2.99", "KeenableBot/1.0"), ("KeenableBot", "declared", False))
        self.assertEqual(self.nets.robot("192.0.2.200", "node"), ("Свои сервисы", "internal", True))
        self.assertIsNone(self.nets.robot("192.0.2.200", CHROME.format(159)))

    def test_robots_behind_ai_answers_are_told_from_training_robots(self):
        for name in ("OAI-SearchBot", "ChatGPT-User", "PerplexityBot", "Perplexity-User", "Claude-User", "Claude-SearchBot", "DuckAssistBot", "MistralAI-User"):
            self.assertEqual(self.nets.robot("192.0.2.3", f"Mozilla/5.0 (compatible; {name}/1.0)")[1:], ("answers", True), name)
            self.assertEqual(self.nets.robot("192.0.2.99", f"Mozilla/5.0 (compatible; {name}/1.0)")[1:], ("fake", False), name)
        for name in ("GPTBot", "ClaudeBot"):
            self.assertEqual(self.nets.robot("192.0.2.3", f"Mozilla/5.0 (compatible; {name}/1.3)")[1:], ("ai", True), name)
        self.assertIn("answers", networks.TRUSTED)

    def test_browsers_and_the_yandex_app_are_not_robots(self):
        for agent in (CHROME.format(159), "Mozilla/5.0 (Linux; Android 9; wv) Chrome/99.0.0.0 Mobile Safari/537.36 YandexSearch/9.5",
                      "Mozilla/5.0 (Linux; arm_64; Android 14) Chrome/140.0.0.0 YaBrowser/26.1 Mobile Safari/537.36",
                      "Mozilla/5.0 (Linux; Android 11; CUBOT X50 Build/RP1A) Chrome/140.0.0.0 Mobile Safari/537.36"):
            self.assertIsNone(self.nets.robot("192.0.2.99", agent), agent)

    def test_failed_feed_keeps_the_last_ranges(self):
        saved = json.loads((self.folder / "robots.json").read_text())
        for feed in saved.values():
            feed["at"] = 0
        (self.folder / "robots.json").write_text(json.dumps(saved))

        def broken(url):
            raise OSError
        cut = lambda url: (_ for _ in ()).throw(http.client.IncompleteRead(b""))
        for failure in (broken, cut, lambda url: None, lambda url: {"prefixes": [{}]}):
            with contextlib.redirect_stdout(io.StringIO()):
                self.assertEqual(networks.load_ranges(self.folder, failure), saved)
        (self.folder / "robots.json").write_text("{torn")
        self.assertEqual(networks.load_ranges(self.folder, self.feed).keys(), saved.keys())

    def test_failed_download_keeps_the_last_network_list(self):
        def torn(url, target, _):
            target.write_bytes(gzip.compress(b"192.0.2.0\t192.0.2.255\t64500\tUS\tX\n" * 50)[:-9] if url == networks.ROUTES else b"[")
        os.utime(self.folder / "networks.sqlite", (1, 1))
        def half(url, target, limit):
            self.download(url, target, limit)
            if url == networks.OWNERS:
                target.write_text(target.read_text()[:-2])
        for download in (torn, half, lambda *_: (_ for _ in ()).throw(http.client.IncompleteRead(b""))):
            with patch.object(networks, "download", download), patch.object(networks, "build", self.build(networks.build)), \
                    contextlib.redirect_stdout(io.StringIO()) as journal:
                nets = networks.Networks(self.folder, fetch=self.feed)
            self.assertIn("Network list kept", journal.getvalue())
            self.addCleanup(nets.db.close)
            self.assertEqual(nets.lookup("192.0.2.9")[0], 64500)


class CollectTest(unittest.TestCase):
    def test_events_fold_into_one_visitor(self):
        base = ["Chrome", "159", "Windows", "RU", "Desktop", "Google"]
        site = "hs-manacost.ru"
        rows = [["late", "s", 5, "engagement", "/a/", *base, 60, 12000, site, 0],
                ["u", "s", 1000, "pageview", "/a/", *base, 0, 0, site, 0], ["u", "s", 1001, "pageview", "/a/", *base, 0, 0, site, 0],
                ["u", "s", 1030, "engagement", "/a/", *base, 60, 12000, site, 0], ["u", "t", 4600, "deck_copy_success", "/a/", *base, 0, 0, site, 0],
                ["m", "s", 5000, "pageview", "/a/", *base, 0, 0, "hs-manacost.com", 0], ["m", "s", 5001, "Scroll Depth", "/a/", *base, 0, 0, "hs-manacost.com", 0],
                ["d", "s", 6000, "pageview", "/a/", *base, 0, 0, site, 0], ["d", "s", 6001, "Scroll Depth", "/a/", *base, 0, 0, site, 75]]
        found = collect.visitors(rows, 0)
        self.assertEqual({user: v["mirror"] for user, v in found.items()}, {"u": False, "m": True, "d": False})
        # Leaving an article at its top also sends an event, which is not scrolling.
        self.assertEqual((found["m"]["scroll"], found["d"]["scroll"]), (0, 75))
        v = found["u"]
        self.assertEqual((v["n"], v["pv"], v["repeats"], v["actions"], v["seconds"], v["scroll"]), (4, 2, 1, 1, 12, 60))
        self.assertEqual(v["visits"], {"s": [2, 3], "t": [0, 1]})

    def test_broken_letters_in_an_address_do_not_stop_the_day(self):
        with tempfile.TemporaryDirectory() as tmp:
            docker = Path(tmp, "docker")
            docker.write_bytes(b"#!/bin/sh\nprintf '[\"/tag/\\320\\274\\320\"]\\n[\"/a/\"]\\n'\n")
            docker.chmod(0o755)
            with patch.dict(os.environ, {"PATH": f"{tmp}:{os.environ['PATH']}"}):
                self.assertEqual(list(collect.execute("SELECT 1")), [["/tag/м\ufffd"], ["/a/"]])

    def test_endless_visitors_fail_loudly(self):
        rows = ([str(i), "s", 1000, "pageview", "/", "Chrome", "159", "Mac", "RU", "Desktop", "", 0, 0, "hs-manacost.ru", 0] for i in range(9))
        with patch.object(collect, "VISITORS", 5), self.assertRaises(collect.Flood):
            collect.visitors(rows, 0)

    def test_version_is_compared_whole(self):
        clients = collect.Clients([(100, "192.0.2.1", "POST", "/mca/event", 202, "https://hs-manacost.ru/a/", CHROME.format(159))])
        self.assertEqual(clients.owners(visitor(events=[(100, "/a/")], version="15")), [])
        self.assertEqual(len(clients.owners(visitor(events=[(100, "/a/")], version=""))), 1)

    def test_visitor_is_tied_to_the_client_that_sent_its_events(self):
        a, b = CHROME.format(159), CHROME.format(150)
        post = lambda at, address, url, agent: (at, address, "POST", "/mca/event", 202, url, agent)
        site = "https://hs-manacost.ru"
        clients = collect.Clients([
            post(100, "192.0.2.1", site + "/library/wild/?class=mage&cost=2&rarity=rare&sort=name", a),
            post(100, "192.0.2.2", site + "/library/wild/", b), post(160, "192.0.2.2", site + "/library/wild/?class=mage&cost=2&rarity=rare", b),
            post(100, "192.0.2.8", "foo", a), post(100, "192.0.2.8", "about:blank", a), post(100, "192.0.2.8", "http://[", a), post(101, "192.0.2.3", site + "/%D0%B0/", a), post(101, "192.0.2.4", site + "/%D0%B0/", a),
            post(200, "192.0.2.5", site + "/?class=mage&page=2", a)])
        class Lookup:
            lookup = staticmethod(lambda address: HOSTING)
            robot = staticmethod(lambda address, agent: None)
        wild = dict(events=[(100, "/library/wild/")], pages=[(100, "/library/wild/")], entry="/library/wild/", net=None)
        people = {"one": visitor(**wild), "later": visitor(**wild | {"version": "150"}), "mirror": visitor(**wild | {"mirror": True}),
                  "tie": visitor(events=[(101, "/а/")], entry="/а/", net=None), "none": visitor(events=[(900, "/x/")], net=None),
                  # This reader opened the page before 03:00, when Plausible changes its key, and acted after.
                  "resumed": visitor(events=[(200, "/")], pages=[], entry="", net=None)}
        owners = collect.attach(people, clients, Lookup)
        self.assertEqual(owners, {("192.0.2.1", a): [people["one"]], ("192.0.2.2", b): [people["later"]], ("192.0.2.5", a): [people["resumed"]]})
        self.assertEqual(people["resumed"]["filters"], 0)
        self.assertEqual((people["one"]["filters"], people["one"]["net"]), (4, HOSTING))
        # Filters chosen on the page a minute later are not the address the reader arrived at.
        self.assertEqual((people["later"]["filters"], people["mirror"]["net"]), (0, None))
        self.assertEqual((people["tie"]["net"], people["none"]["net"]), (HOSTING, None))

    def test_page_downloaded_by_a_neighbour_from_the_same_data_centre(self):
        opened = dict(pages=[(100, "/library/wild/")], entry="/library/wild/", net=HOSTING)
        filtered = opened | {"landing": "class=mage&cost=2"}
        names = {"10.0.0.1": filtered, "10.0.0.2": opened, "10.0.0.3": filtered | {"landing": "class=rogue"}, "10.0.0.4": filtered | {"pages": [(900, "/library/wild/")]},
                 "10.0.0.6": filtered | {"pages": [(70, "/library/wild/")]},
                 "20.0.0.1": filtered | {"net": ACCESS}, "30.0.0.1": filtered | {"net": PROXY}, "10.0.0.5": filtered | {"pages": [], "entry": ""}}
        people = {address: visitor(**row) for address, row in names.items()}
        downloads = collect.Downloads({(address, "Chrome"): [v] for address, v in people.items()})
        downloads.add(90, "10.0.0.9", "/library/wild/?class=mage&cost=2")
        downloads.add(99, "10.0.0.2", "/library/wild/")
        downloads.add(99, "10.0.0.8", "/library/wild/?utm_source=vk")
        downloads.mark(Table)
        # The second fetched the page itself, the third opened another one, the others came much later or before. Home networks
        # change addresses on their own, and the proxy's page went to a different network.
        self.assertEqual([address for address, v in people.items() if v["split"]], ["10.0.0.1"])

    def test_appeal_is_counted_even_after_a_flood_of_refused_clients(self):
        with tempfile.TemporaryDirectory() as tmp, patch.object(collect, "LOGS", Path(tmp)), patch.object(collect, "CLIENTS", 2):
            now = int(time.time())
            line = lambda i, mode: f"{now}.5\t10.0.0.{i}\t{mode}\tcatalog\t403\tx\n"
            Path(tmp, collect.GUARD).write_text("".join(line(i, "on") for i in range(5)) + "".join(line(i, "appeal") for i in (9, 8, 7)) + "broken\n")
            self.assertEqual(collect.guarded(now - 9, now + 9), {("10.0.0.0", "x"): {"catalog": [1, 1, 0]}, ("10.0.0.1", "x"): {"catalog": [1, 1, 0]},
                                                                 ("10.0.0.9", "x"): {"catalog": [1, 0, 1]}, ("10.0.0.8", "x"): {"catalog": [1, 0, 1]}})

    def test_log_reader_skips_broken_lines_and_other_days(self):
        with tempfile.TemporaryDirectory() as tmp:
            lo, hi = collect.bounds(date(2026, 12, 18))
            line = '192.0.2.1 - - [{}] "GET /a/?x=1 HTTP/1.1" 200 5 "-" "Agent"\n'
            Path(tmp, "x.log").write_text(line.format("17/Dec/2026:20:00:00 +0000") + "torn 192.0.2.9 [18/Dec\n"
                                          + line.format("17/Dec/2026:21:00:07 +0000") + line.format("18/Dec/2026:21:05:00 +0000"))
            with patch.object(collect, "LOGS", Path(tmp)):
                self.assertEqual(list(collect.log_lines("x.log", lo, hi)), [(lo + 7, "192.0.2.1", "GET", "/a/?x=1", 200, "-", "Agent")])

    def test_rotated_logs_are_read_once_and_name_their_beginning(self):
        line = '192.0.2.1 - {} [{}] "GET /{}/ HTTP/1.1" 200 5 "-" "Agent"\n'
        with tempfile.TemporaryDirectory() as tmp, patch.object(collect, "LOGS", Path(tmp)), contextlib.redirect_stdout(io.StringIO()) as journal:
            for stem in (collect.MAIN, collect.TRACKER):
                old = line.format("-", "18/Dec/2026:00:00:01 +0000", "old") * 200
                Path(tmp, stem + ".1").write_text(old)
                Path(tmp, stem + ".1.gz").write_bytes(gzip.compress(old.encode())[:40])
                Path(tmp, stem).write_text(line.format("two words", "19/Dec/2026:00:00:01 +0000", "new"))
            lo, _ = collect.bounds(date(2026, 12, 18))
            self.assertEqual(len(list(collect.log_lines(collect.MAIN, lo, lo + 9 * 86400))), 201)
            self.assertEqual(collect.since(), lo + 3 * 3600 + 1)
            self.assertEqual(journal.getvalue(), "")
            Path(tmp, collect.MAIN + ".1").unlink()
            list(collect.log_lines(collect.MAIN, lo, lo + 9 * 86400))
            self.assertIn("partly", journal.getvalue())
            Path(tmp, collect.TRACKER + ".1").unlink(), Path(tmp, collect.TRACKER + ".1.gz").unlink(), Path(tmp, collect.TRACKER).unlink()
            self.assertGreater(collect.since(), time.time())


class Table:
    """Networks by address prefix: 10 is a data centre, 20 a home provider."""
    lookup = staticmethod(lambda address: {"10": HOSTING, "20": ACCESS, "30": PROXY}[address[:2]])

    @staticmethod
    def robot(address, agent):
        return {"good": ("Googlebot", "search", True), "answer": ("ChatGPT", "answers", True), "ai": ("OpenAI", "ai", True), "bot": ("SomeBot", "declared", False)}.get(agent)


class RequestsTest(unittest.TestCase):
    def build(self, spent=None):
        requests = aggregate.Requests(0, spent or {})
        for i in range(400):
            requests.add(i, "10.0.0.1", "GET", f"/library/{i}/?class=mage&cost={i}", 200, "bot")
        for i in range(60):
            requests.add(i, f"10.0.1.{i}", "GET", "/meta/", 200, "crowd")
        for i in range(70):
            requests.add(i, "20.0.0.1", "GET", "/", 200, "person")
        requests.add(5, "20.0.0.2", "GET", "/wp-content/a.css", 200, "quiet")
        requests.add(5, "20.0.0.3", "GET", "/robots.txt", 200, "good")
        requests.add(5, "20.0.0.3", "GET", "/", 200, "good")
        person = visitor(actions=1)
        person["class"] = "human"
        requests.classify({("20.0.0.1", "person"): [person]}, Table)
        return requests

    def test_classes_are_exclusive_and_complete(self):
        data = self.build().report()
        self.assertEqual(data["pages"], {"human": 70, "verified": 1, "automated": 460, "suspicious": 0, "unknown": 0})
        self.assertEqual(sum(data["requests"].values()), 400 + 60 + 70 + 1 + 2)
        self.assertEqual(sum(map(sum, data["hours"].values())), sum(data["pages"].values()))

    def test_neighbours_and_blockers_are_not_judged_by_the_network_alone(self):
        requests = aggregate.Requests(0, {})
        for i in range(60):
            requests.add(i, f"10.0.1.{i}", "GET", "/meta/", 200, "crowd")
        # The edges answer for styles and scripts, so a blocker's single page is all that reaches the origin.
        requests.add(5, "10.0.2.1", "GET", "/meta/", 200, "blocker")
        homes = {"mixed": ("human", "automated"), "doubt": ("automated", "unknown"), "robots": ("automated", "automated"), "family": ("human", "unknown")}
        owners = {}
        for i, (home, names) in enumerate(homes.items()):
            requests.add(5, f"20.0.0.{i}", "GET", "/", 200, home)
            for agent, name in zip("ab", names):
                person = visitor()
                person["class"] = name
                owners[f"20.0.0.{i}", agent] = [person]
        requests.classify(owners, Table)
        named = {agent: c.group for (_, agent), c in requests.clients.items()}
        self.assertEqual(named, {"crowd": "automated", "blocker": "suspicious", "mixed": "unknown", "doubt": "unknown", "robots": "suspicious", "family": "human"})
        self.assertEqual(requests.rehearsal()["check"]["requests"], {"automated": 60, "suspicious": 1})

    def test_flood_and_hostile_strings_stay_bounded(self):
        with patch.object(aggregate, "CLIENTS", 5), patch.object(aggregate, "HITS", 7):
            requests = aggregate.Requests(0, {})
            for i in range(20):
                requests.add(i, f"20.0.0.{i % 10}", "GET", "/", 200, "x")
            requests.classify({}, Table)
            data = requests.report()
        self.assertEqual((sum(data["pages"].values()), sum(data["requests"].values()), data["pages"]["unknown"]), (20, 20, 20))
        self.assertEqual((data["beyond"], sum(data["hours"]["unknown"])), (13, 20))
        started = time.process_time()
        for letters in ("a", "-", "bo", "."):
            for _ in range(200):
                networks.label(("curl/" + letters * 8000)[:collect.AGENT])
        self.assertLess(time.process_time() - started, 0.4)

    def test_only_heavy_data_centre_addresses_are_kept(self):
        requests = self.build()
        self.assertEqual([s["address"] for s in requests.sources()], ["10.0.0.1"])
        self.assertIsNone(re.search(r"\d+\.\d+\.\d+\.\d+", json.dumps([requests.report(), requests.rehearsal(), requests.load()])))

    def test_rehearsal_shows_people_a_limit_would_touch(self):
        rules = self.build().rehearsal()
        # One request every ten seconds is let through above the first fifty-five.
        self.assertEqual(rules["address"], {"requests": {"automated": 306, "human": 9}, "clients": {"automated": 1, "human": 1}})
        self.assertEqual(rules["network"]["requests"], {})
        self.assertNotIn("verified", rules["check"]["clients"])

    def test_rehearsal_counts_like_nginx_across_a_slot_border(self):
        requests = aggregate.Requests(0, {})
        for i in range(40):
            requests.add(560 + 2 * i, "20.0.0.1", "GET", f"/library/wild/?class=mage&cost={i}", 200, "person")
            requests.add(560 + 2 * i, "20.0.0.2", "GET", f"/library/wild/?class=mage&cost={i}", 200, "good")
        for i in range(300):
            requests.add(5, f"10.0.{i % 3}.1", "GET", f"/deck/{i}/", 200, "crowd")
        requests.classify({}, Table)
        rules = requests.rehearsal()
        # At once nineteen filters or 271 pages of a network, then one every thirty or two seconds.
        self.assertEqual([sum(rules[rule]["requests"].values()) for rule in ("filters", "network")], [19, 29])

    def test_only_robots_of_search_and_ai_answers_count_as_limited_search(self):
        requests = self.build()
        for agent, status in (("good", 429), ("good", 403), ("answer", 429), ("ai", 429), ("bot", 429)):
            requests.add(9, "20.0.0.3", "GET", "/", status, agent)
        requests.classify({}, Table)
        self.assertEqual(requests.report()["searchLimited"], 2)

    def test_refused_requests_are_counted_by_class(self):
        data = self.build().guard({("10.0.0.1", "bot"): {"64500": [400, 390, 0]}, ("20.0.0.1", "person"): {"64500": [2, 0, 2], "door": [3, 0, 0]}, ("10.9.9.9", "late"): {"64501": [1, 1, 0]}})
        self.assertEqual((data["appeals"], data["trusted"]), (1, 0))
        self.assertEqual({k: v for k, v in data["requests"].items() if v}, {"automated": 400, "human": 5, "unknown": 1})
        self.assertEqual((data["refused"]["automated"], data["refused"]["human"], data["clients"]["human"]), (390, 0, 1))
        self.assertEqual(data["networks"], {"64500": {"automated": 400, "human": 2}, "64501": {"unknown": 1}, "door": {"human": 3}})
        self.assertEqual(data["readers"], {"64500": 1, "door": 1})
        # Google's robot is never to be refused. An AI collector may be, though its address is verified as well.
        requests = self.build()
        for agent in ("good", "ai"):
            requests.add(9, "20.0.0.3", "GET", "/", 200, agent)
        requests.classify({}, Table)
        data = requests.guard({("20.0.0.3", "good"): {"catalog": [2, 2, 0]}, ("20.0.0.3", "ai"): {"catalog": [5, 5, 0]}})
        self.assertEqual((data["refused"]["verified"], data["trusted"]), (7, 2))

    def test_load_follows_the_class_of_the_client(self):
        spent = {("10.0.0.1", "bot"): {"seconds": 90.4, "count": 400, "odd": 400, "hours": {0: 90.4}},
                 ("20.0.0.1", "person"): {"seconds": 10, "count": 70, "odd": 0, "hours": {0: 10}}}
        data = self.build(spent).load()
        self.assertEqual((data["seconds"]["automated"], data["seconds"]["human"], data["requests"]["automated"]), (90, 10, 400))

    def test_header_signal_is_dropped_when_it_marks_real_people(self):
        owners = {("a", str(i)): [visitor(actions=1)] for i in range(100)}
        row = lambda odd: {"seconds": 1, "count": 1, "odd": odd}
        self.assertTrue(aggregate.trustworthy(owners, {c: row(0) for c in owners}))
        self.assertFalse(aggregate.trustworthy(owners, {c: row(int(c[1]) < 5) for c in owners}))
        self.assertFalse(aggregate.trustworthy(owners, {}))

    def test_addresses_that_could_name_a_person_are_not_stored(self):
        for path in ("/user/12/", "/author/name/", "/a@b.ru/", "/preview/79261234567/"):
            self.assertEqual(aggregate.public_path(path)[0], "…", path)
        self.assertEqual(aggregate.public_path("/library/wild/?q=secret"), "/library/wild/")


class DayTest(unittest.TestCase):
    def test_rank_filters_are_specific_to_the_page(self):
        for path in ("/meta", "/meta/wild", "/meta/brawl"):
            self.assertIsNotNone(collect.rank_filters(path, "vs=mage&coin=first&data=fresh"))
            self.assertEqual(collect.rank_filters(path, "min=2&class=mage&period=day&utm_source=x"),
                             collect.rank_filters(path, "period=day&min=2&class=mage"))
            self.assertIsNotNone(collect.rank_filters(path, "period=day&min=2&class=mage"))
            self.assertIsNone(collect.rank_filters(path, "period=day&min=2&min=4&class=mage"))
            self.assertIsNone(collect.rank_filters(path, "region=asia&season=1&rank=all"))
        self.assertIsNone(collect.rank_filters("/leaderboards", "rank=1&season=1&utm_source=x"))

    def test_ranking_wave_requires_many_distinct_filters_and_passive_visits(self):
        agent = CHROME.format(161).replace("Windows NT 10.0; Win64; x64", "X11; Linux x86_64")

        def judge(count, shared=False, missing=False, ambiguous=False, path="/leaderboards/"):
            rows, posts = [], []
            for i in range(count + 4):
                at = 10 * i
                filters = "season=1&region=eu" if path == "/leaderboards/" else "class=mage&sort=a"
                query = f"{filters}&rank={1 if shared else i}&utm_content={i}"
                if i % 2:
                    query = "&".join(reversed(query.split("&")))
                events = ["pageview", "engagement"]
                if i == count:
                    events.append("menu_click")
                for name in events:
                    rows.append([str(i), str(i), at, name, path, "Chrome", "161", "GNU/Linux", "US",
                                 "Desktop", "Google" if i == count + 1 else "", 44, 20000 if i == count + 2 else 3000,
                                 "hs-manacost.ru", 0])
                if not missing and i != count + 3:
                    posts.append((at, f"20.0.0.{i}", "POST", "/mca/event", 202, "https://hs-manacost.ru" + path + "?" + query, agent))
            if ambiguous:
                posts.append((0, "20.0.0.90", *posts[0][2:]))
            people = collect.visitors(rows, 0)
            collect.attach(people, collect.Clients(posts), Table)
            classify.classify(list(people.values()))
            return {int(k) for k, v in people.items() if v["class"] == classify.AUTOMATED}

        self.assertEqual(judge(30), set(range(30)))
        for path in ("/meta/", "/meta/wild/", "/meta/brawl/"):
            self.assertEqual(judge(30, path=path), set(range(30)))
            self.assertEqual(judge(40, path=path, shared=True), set())
        self.assertEqual(judge(29), set())
        self.assertEqual(judge(40, shared=True), set())
        self.assertEqual(judge(40, missing=True), set())
        self.assertEqual(judge(30, ambiguous=True), set())
        with patch.object(collect, "POSTS", 30):
            self.assertEqual(judge(40), set())

    def test_one_day_from_events_and_logs(self):
        lo, _ = collect.bounds(date(2026, 12, 20))
        event = lambda user, at, name, path, country, ms=0: [user, user, lo + at, name, path, "Chrome", "159", "Windows", country,
                                                             "Desktop", "", 80 if ms else 0, ms, "hs-manacost.ru", 0]
        rows, tracker, main, carried = [], [], [], []
        for i in range(100):
            at, address = 30 * i, f"10.0.0.{i}"
            rows.append(event(f"b{i}", at, "pageview", f"/meta/{i}/", "SG"))
            tracker.append((lo + at, address, "POST", "/mca/event", 202, f"https://hs-manacost.ru/meta/{i}/", CHROME.format(159)))
            # The page of b2 went to a neighbour. What a neighbour of b3 and b4 asked for was not a page.
            method, status = {3: ("POST", 200), 4: ("GET", 403)}.get(i, ("GET", 200))
            main.append((lo + at, f"10.0.9.{i}" if i in (2, 3, 4) else address, method, f"/meta/{i}/", status, "-", CHROME.format(159)))
        rows += [event("p", 4000, "pageview", "/deck/x/", "RU"), event("p", 4030, "engagement", "/deck/x/", "RU", 30000),
                 event("p", 4040, "pageview", "/gajd/", "RU"), event("p", 4060, "pageview", "/gajd/", "RU"), event("p", 4070, "Article Read", "/gajd/", "RU"),
                 event("p", 4080, "pageview", "/user-7912345678/", "RU"), event("b1", 4090, "pageview", "/gajd/", "SG")]
        tracker += [(lo + at, "20.0.0.1", "POST", "/mca/event", 202, "https://hs-manacost.ru/deck/x/", CHROME.format(159)) for at in (4000, 4030)]
        main.append((lo + 4000, "20.0.0.1", "GET", "/deck/x/", 200, "-", CHROME.format(159)))
        with patch.object(aggregate, "execute", side_effect=lambda sql: iter(carried if "DISTINCT" in sql else rows if "events_v2" in sql else [["buffered", 62]])), \
                patch.object(aggregate, "log_lines", side_effect=lambda stem, *_: iter(tracker if "plausible" in stem else main)), \
                patch.object(aggregate, "dynamic", return_value={}), \
                patch.object(aggregate, "guarded", return_value={("10.0.0.1", CHROME.format(159)): {"64500": [3, 0, 0]}}):
            gone, unknown = {}, {}
            full = aggregate.day_report(date(2026, 12, 20), Table, verdicts=gone)
            blind = aggregate.day_report(date(2026, 12, 20), Table, logs=False, verdicts=unknown)
            with patch.object(collect, "POSTS", 50), patch.object(aggregate, "POSTS", 50):
                cut = aggregate.day_report(date(2026, 12, 20), Table)
            named = {"b7": False}
            # Visits that began yesterday: today may clear them and not accuse them.
            carried += [["b5"], ["b6"], ["p"]]
            over = {"b6": True}
            aggregate.day_report(date(2026, 12, 20), Table, verdicts=over)
            carried.clear()

            def verified(people):
                rules = classify.classify(people)
                people[0]["class"] = "verified"
                return rules
            with patch.object(aggregate, "classify", verified):
                aggregate.day_report(date(2026, 12, 20), Table, verdicts=named)
        self.assertEqual((full["quality"]["trackerCut"], cut["quality"]["trackerCut"]), (False, True))
        self.assertEqual(full["plausible"]["visitors"], {"human": 1, "verified": 0, "automated": 100, "suspicious": 0, "unknown": 0})
        self.assertEqual(sum(dict(full["plausible"]["reasons"])["Страницу скачал один адрес, а счётчик отправил другой"].values()), 1)
        self.assertEqual(full["http"]["pages"]["automated"] + full["http"]["pages"]["suspicious"], 99)
        self.assertEqual(full["plausible"]["articles"], [["/gajd/", [1, 2, 1, 2]]])
        self.assertEqual(full["plausible"]["remote"], [["Cloud|AS64500|hosting", {"automated": 100}]])
        self.assertEqual((full["guard"]["clients"]["automated"], "guard" in blind), (1, False))
        self.assertEqual(full["plausible"]["live"], {"low": 1, "middle": 1, "high": 1})
        # Only the visits of proven robots leave the main statistics, and without logs nothing is proven.
        self.assertEqual((gone, unknown), ({f"b{i}": True for i in range(100)} | {"p": False}, {}))
        self.assertEqual(named, gone | {"b7": False})
        self.assertEqual(over, {visit: robot for visit, robot in gone.items() if visit != "b5"})
        # The day is counted from both sites, so what has moved is still in it.
        self.assertIn(f"site_id IN ({collect.MAIN_SITE},{collect.ROBOTS_SITE})", collect.EVENTS)
        self.assertEqual((blind["mode"], blind["plausible"]["visitors"]["automated"], blind["plausible"]["visitors"]["suspicious"]), ("plausible", 0, 100))
        self.assertIsNone(re.search(r"[12]0\.0\.0\.\d", json.dumps([full, blind])))


def day_data(visitors=100, robots=10, pages=None, networks_=(), bounced=5, users=100):
    zero = dict.fromkeys(classify.CLASSES, 0)
    hours = {name: [0] * 24 for name in classify.CLASSES}
    hours["automated"] = [robots] * 24
    counts = zero | {"human": 2000}
    return {"day": "", "mode": "full", "metrica": {"people": {"users": 1000}},
            "plausible": {"hours": hours, "visits": counts, "bounces": zero | {"human": bounced * 20}, "live": {"middle": users * 10},
                          "visitors": counts, "pagesRobots": pages or [], "pagesHuman": [], "networks": list(networks_),
                          "devices": [["Mobile", {"human": 800, "unknown": 200}]]}}


class AlertsTest(unittest.TestCase):
    now = datetime(2026, 12, 24, 15, 20, tzinfo=collect.MSK)

    def run_rules(self, today, history=None, past=8, yesterday=None, **rules):
        days = {str(self.now.date() - timedelta(days=i)): history or day_data() for i in range(1, past + 1)}
        days[str(self.now.date())] = today
        days[str(self.now.date() - timedelta(days=1))] = yesterday or history or day_data()
        for name, value in days.items():
            days[name] = {**value, "day": name}
        return [a["kind"] for a in alerts.evaluate(days, self.now, rules)]

    def test_ordinary_day_is_silent(self):
        self.assertEqual(self.run_rules(day_data()), [])

    def test_each_warning(self):
        self.assertEqual(self.run_rules(day_data(robots=500)), ["automation"])
        self.assertEqual(self.run_rules(day_data(pages=[["/meta/", {"automated": 900}]])), ["page"])
        self.assertEqual(self.run_rules(day_data(networks_=[["Cloud|AS64500|hosting", {"automated": 900}]])), ["network"])
        self.assertEqual(self.run_rules(day_data(bounced=40)), ["bounce", "bounce"])
        moved = day_data()
        self.assertEqual(self.run_rules(moved, day_data(users=100)), [])

    def test_a_rule_that_touches_people_is_reported_only_while_it_works(self):
        zero = dict.fromkeys(classify.CLASSES, 0)
        touched = lambda name, trusted=0: day_data() | {"guard": {"refused": zero | {name: 1, "automated": 900}, "appeals": 0, "trusted": trusted}}
        for report_ in (touched("human"), touched("verified", trusted=1)):
            for rule in ("networks", "catalog", "headers"):
                self.assertEqual(self.run_rules(report_, **{rule: "on"}), ["guard"])
            self.assertEqual(self.run_rules(report_, networks="record", catalog="record"), [])
        for name in ("unknown", "verified"):
            self.assertEqual(self.run_rules(touched(name), networks="on"), [])
        self.assertEqual(self.run_rules(day_data() | {"guard": {"refused": zero | {"suspicious": 3}, "appeals": 1, "trusted": 0}}, networks="on"), ["guard"])
        limits = lambda count: day_data() | {"http": {"networks": [], "status": {"429": {"human": count, "automated": 900}}}}
        self.assertEqual(self.run_rules(day_data() | {"http": {"networks": [], "status": {}, "searchLimited": 11}}, pages="on"), ["guard"])
        for rule in ("pages", "filters"):
            self.assertEqual([self.run_rules(limits(count), **{rule: "on"}) for count in (10, 11)], [[], ["guard"]])
        self.assertEqual(self.run_rules(limits(11)), [])

    def test_fewer_phones_than_on_the_same_weekday_is_reported(self):
        few = day_data()
        few["plausible"] = few["plausible"] | {"devices": [["Mobile", {"human": 500}]]}
        self.assertEqual(self.run_rules(day_data(), past=30, yesterday=few), ["phones"])
        self.assertEqual(self.run_rules(day_data(), past=8, yesterday=few), [])
        self.assertEqual(self.run_rules(day_data(), past=30), [])

    def test_last_hour_of_the_day_is_checked_after_midnight(self):
        late = datetime(2026, 12, 24, 0, 20, tzinfo=collect.MSK)
        days = {str(late.date() - timedelta(days=i)): day_data() for i in range(9)}
        days["2026-12-23"]["plausible"]["hours"]["automated"][23] = 900
        found = alerts.evaluate(days, late)
        self.assertEqual([a["kind"] for a in found], ["automation"])
        self.assertIn("Вчера", found[0]["text"])

    def test_new_article_read_by_people_is_not_an_anomaly(self):
        self.assertEqual(self.run_rules(day_data(pages=[["/novaya-statya/", {"human": 900}]])), [])

    def test_cut_input_is_reported(self):
        self.assertEqual(self.run_rules(day_data() | {"quality": {"trackerCut": True}}), ["flood"])
        self.assertEqual(self.run_rules(day_data() | {"http": {"beyond": 7, "networks": []}}), ["flood"])

    def test_provider_growth_is_not_a_network_alarm(self):
        self.assertEqual(self.run_rules(day_data(networks_=[["ISP|AS1|access", {"automated": 900}]])), [])

    def test_short_history_gives_no_verdict(self):
        self.assertEqual(alerts.evaluate({str(self.now.date()): day_data(robots=9999)}, self.now), [])

    def test_each_warning_is_sent_once_and_hides_the_token(self):
        with tempfile.TemporaryDirectory() as tmp, patch.dict(os.environ, {"TELEGRAM_BOT_TOKEN": "t0ken", "TELEGRAM_CHAT_ID": "1"}, clear=True), \
                contextlib.redirect_stdout(io.StringIO()):
            source, sent, messages = Path(tmp, "a.json"), Path(tmp, "s.json"), []
            source.write_text(json.dumps([{"id": "d:page:/x/", "title": "Рост", "text": "Текст"}]))
            deliver = lambda token, chat, text: messages.append(text)
            self.assertEqual([notify.main(source, sent, deliver), notify.main(source, sent, deliver)], [1, 0])
            self.assertIn("Рост", messages[0])
            self.assertNotIn("t0ken", messages[0] + sent.read_text())
            with patch("urllib.request.urlopen", side_effect=OSError("https://api.telegram.org/bott0ken")), self.assertRaises(SystemExit) as caught:
                notify.send("t0ken", "1", "x")
            self.assertNotIn("t0ken", str(caught.exception))


class DigestTest(unittest.TestCase):
    now = datetime(2026, 12, 28, 9, 20, tzinfo=collect.MSK)

    def reports(self, days=8, **changes):
        zero = dict.fromkeys(classify.CLASSES, 0)
        cloud, vpn = ["Cloud|AS64500|hosting", {"automated": 30, "suspicious": 10}], ["VPN|AS64501|hosting", {"automated": 90, "human": 1}]
        plausible = {"live": {"low": 900, "middle": 1050, "high": 1300}, "visitors": zero | {"human": 900, "automated": 100}, "devices": [["Mobile", {"human": 600}]],
                     "sources": [["Google", {"automated": 90, "human": 300}], ["Прямой заход", {"human": 540}], ["vk.com", {"human": 30}], ["away.vk.ru", {"human": 25}], ["Остальные", {"human": 5}]],
                     "articles": [["/feedback/", [500, 1, 1, 1]], ["/gajd/", [400, 1, 1, 1]]], "remote": [cloud, vpn, ["Tencent|AS132203|hosting", {"automated": 900}]]}
        return {str(self.now.date() - timedelta(days=i)): {"mode": "full", "final": True, "plausible": plausible, **changes} for i in range(1, days + 1)}

    def test_morning_message(self):
        titles = {"/feedback/": "", "/gajd/": "Гайд по сезону"}
        reports = self.reports()
        reports["2026-12-20"]["plausible"] = reports["2026-12-20"]["plausible"] | {"live": {"middle": 1000}}
        message, = digest.digest(reports, self.now, titles)
        self.assertEqual((message["id"], message["kind"]), ("2026-12-28:digest", "digest"))
        for part in ("за воскресенье, 27 декабря", "Живых ≈ 1 050 (от 900 до 1 300), +5% к прошлой неделе", "С телефонов 600, как неделю назад",
                     "Откуда: напрямую 60%, Google 33%, ВКонтакте 6%", "1. Гайд по сезону (400)", "10% посетителей, неделю назад 10%", "Cloud (AS64500): 280 роботов"):
            self.assertIn(part, message["text"])
        self.assertNotIn("feedback", message["text"])
        reports["2026-12-20"]["mode"] = "plausible"
        self.assertIn("10% посетителей\n", digest.digest(reports, self.now, titles)[0]["text"])
        self.assertNotIn("Правила", message["text"])
        guard = {"requests": {"automated": 1200}, "refused": {"automated": 0}, "clients": {"human": 0}, "networks": {}, "appeals": 2}
        reports["2026-12-27"]["guard"] = guard
        self.assertIn("записали, не блокируя, запросов: 1 200. Живых посетителей среди них: 0.", digest.digest(reports, self.now, titles)[0]["text"])
        reports["2026-12-27"]["guard"] = guard | {"refused": {"automated": 1100}}
        self.assertIn("отклонили запросов: 1 100. Об ошибке с закрытой страницы сообщили: 2.", digest.digest(reports, self.now, titles)[0]["text"])
        self.assertNotIn("Живых посетителей среди", digest.digest(reports, self.now, titles)[0]["text"])

    def test_nothing_is_sent_before_morning_or_about_an_unfinished_day(self):
        self.assertEqual(digest.digest(self.reports(), self.now.replace(hour=8), {}), [])
        self.assertEqual(digest.digest(self.reports(final=False), self.now, {}), [])
        self.assertEqual(digest.digest({}, self.now, {}), [])
        self.assertEqual(len(digest.digest(self.reports(days=1), self.now, {})), 1)

    def test_a_network_is_proposed_after_a_whole_week_without_one_reader(self):
        today = self.now.date()
        self.assertEqual(digest.candidates(self.reports(), today), [["Cloud", "AS64500", 280, 0]])
        self.assertEqual(digest.candidates(self.reports(days=6), today), [])
        reports = self.reports()
        reports["2026-12-27"]["plausible"]["remote"][0][1]["unknown"] = 3
        self.assertIn("Cloud (AS64500): 280 роботов за неделю, ни одного живого, неопределённых 21", digest.digest(reports, self.now, {})[0]["text"])
        self.assertEqual(digest.candidates(self.reports(mode="plausible"), today), [])

    def test_a_refused_network_that_went_silent_is_named_after_a_month(self):
        refused = networks.CURATED["refuse"]
        guard = {"networks": {asn: {"automated": 1} for asn in refused if asn != "18779"}}
        self.assertEqual(digest.idle(self.reports(days=30, guard=guard), self.now.date()), [["EGIHosting", "AS18779"]])
        self.assertEqual(digest.idle(self.reports(days=29, guard=guard), self.now.date()), [])
        only_catalog = {"networks": {"catalog": {"automated": 1}, "door": {"automated": 1}}}
        self.assertEqual(digest.idle(self.reports(days=30, guard=only_catalog), self.now.date()), [])

    def test_message_and_warnings_go_out_separately(self):
        with tempfile.TemporaryDirectory() as tmp, patch.dict(os.environ, {"TELEGRAM_BOT_TOKEN": "t", "TELEGRAM_CHAT_ID": "1"}, clear=True), \
                contextlib.redirect_stdout(io.StringIO()):
            source, messages = Path(tmp, "a.json"), []
            source.write_text(json.dumps([{"id": "1", "kind": "digest", "title": "", "text": "Утро"}, {"id": "2", "kind": "page", "title": "Рост", "text": "Текст"}]))
            notify.main(source, Path(tmp, "s.json"), lambda token, chat, text: messages.append(text))
        self.assertEqual(len(messages), 2)
        self.assertTrue(messages[0].startswith("Утро"))
        self.assertNotIn("Утро", messages[1])

    def test_failed_warning_does_not_repeat_the_morning_message(self):
        with tempfile.TemporaryDirectory() as tmp, patch.dict(os.environ, {"TELEGRAM_BOT_TOKEN": "t", "TELEGRAM_CHAT_ID": "1"}, clear=True), \
                contextlib.redirect_stdout(io.StringIO()):
            source, sent, messages = Path(tmp, "a.json"), Path(tmp, "s.json"), []
            source.write_text(json.dumps([{"id": "1", "kind": "digest", "title": "", "text": "Утро"}, {"id": "2", "kind": "page", "title": "Рост", "text": "Текст"}]))

            def broken(token, chat, text):
                if "Рост" in text:
                    raise SystemExit("Telegram failed")
                messages.append(text)
            for _ in range(2):
                with self.assertRaises(SystemExit):
                    notify.main(source, sent, broken)
            self.assertEqual(len(messages), 1)
            self.assertEqual(notify.main(source, sent, lambda token, chat, text: messages.append(text)), 1)


class ReportTest(unittest.TestCase):
    def setUp(self):
        for name, value in (("digest", []), ("modes", {"networks": "record"})):
            patcher = patch.object(report, name, return_value=value)
            patcher.start()
            self.addCleanup(patcher.stop)
        patcher = patch.object(report.move, "robots")
        self.moved = patcher.start()
        self.addCleanup(patcher.stop)

    def test_article_titles_are_asked_for_once(self):
        answer = json.dumps([{"slug": "gajd", "title": {"rendered": "Гайд &#8212; <em>сезон</em>"}}, {"slug": "gajd-%e2%80%94", "title": {"rendered": "Тире"}}]).encode()
        with tempfile.TemporaryDirectory() as tmp, contextlib.redirect_stdout(io.StringIO()):
            path = Path(tmp, "titles.json")
            with patch("urllib.request.urlopen", side_effect=lambda *a, **k: contextlib.closing(io.BytesIO(answer))) as asked:
                for _ in range(2):
                    self.assertEqual(report.names(path, ["/gajd/", "/feedback/", "/gajd/", "/gajd-—/"]), {"/gajd/": "Гайд — сезон", "/feedback/": "", "/gajd-—/": "Тире"})
                self.assertEqual(asked.call_count, 1)
            for broken in (OSError, lambda *a, **k: contextlib.closing(io.BytesIO(b'{"code": "error"}'))):
                with patch("urllib.request.urlopen", side_effect=broken):
                    self.assertEqual(report.names(path, ["/new/"])["/gajd/"], "Гайд — сезон")
            self.assertNotIn("/new/", json.loads(path.read_text()))

    def test_plan_reopens_only_unfinished_days(self):
        with tempfile.TemporaryDirectory() as tmp, patch.object(report, "HISTORY_DAYS", 9):
            folder, today = Path(tmp), date(2026, 12, 24)
            now = datetime(2026, 12, 24, 5, tzinfo=collect.MSK)
            for back in range(1, 10):
                old = back >= 8
                state = {"final": back != 1, "rules": report.RULES_VERSION - (back in (3, 9)), "mode": "full" if back != 8 else "plausible"}
                (folder / f"{today - timedelta(days=back)}.json").write_text(json.dumps(state))
            plan = [((today - day).days, logs, final) for day, logs, final in report.due(folder, today, now, collect.bounds(today - timedelta(days=6))[0])]
        # Today is open, yesterday was not final, day 3 has old rules and logs. Day 9 has old rules but its logs are gone.
        self.assertEqual(plan, [(0, True, False), (1, True, True), (3, True, True)])

    def test_publish_keeps_history_and_drops_old_addresses(self):
        with tempfile.TemporaryDirectory() as tmp:
            state, web = Path(tmp), Path(tmp, "web")
            web.mkdir()
            now = datetime(2026, 12, 24, 12, tzinfo=collect.MSK)
            zero = dict.fromkeys(classify.CLASSES, 0)

            def day(at, nets, logs=True, verdicts=None):
                if at < date(2026, 12, 1):
                    return {"plausible": {"raw": {"events": 0}}}
                return {"day": str(at), "mode": "full", "plausible": {"raw": {"events": 5}, "visitors": zero | {"human": 1500, "automated": 500},
                        "live": {"low": 1500, "middle": 1500, "high": 1600}}, "http": {"sources": [{"address": "10.0.0.1"}]}}
            with patch.object(report, "Networks", lambda *a, **k: type("N", (), {"updated": 1})()), patch.object(report, "day_report", side_effect=day), \
                    patch.object(report, "evaluate", return_value=[]), patch.object(report, "metrica", side_effect=OSError), \
                    patch.object(report, "since", return_value=0), patch.object(report, "BATCH", 300), contextlib.redirect_stdout(io.StringIO()):
                report.refresh(state, web, set(), now)
            data = json.loads((web / "data.json").read_text())
            page = (web / "summary.html").read_text()
        self.assertEqual((min(data["days"]), max(data["days"])), ("2026-12-01", "2026-12-24"))
        self.assertEqual(data["days"]["2026-12-05"]["http"]["sources"], [])
        self.assertEqual(data["days"]["2026-12-20"]["http"]["sources"], [{"address": "10.0.0.1"}])
        # The strip shows the last finished day, not the one that goes on.
        self.assertIn("2026-12-23 ·", page)
        self.assertIn("≈1 500", page)
        self.assertIn("25%", page)

    def test_the_whole_run_is_alone(self):
        def refresh(state, web, own):
            with (state / "robots.lock").open("w") as other, self.assertRaises(BlockingIOError):
                fcntl.flock(other, fcntl.LOCK_EX | fcntl.LOCK_NB)
        with tempfile.TemporaryDirectory() as tmp, patch.object(report, "refresh", side_effect=refresh) as run, \
                patch.object(report, "infrastructure"), patch("sys.argv", ["report", "--state", tmp, "--web", f"{tmp}/web"]):
            report.main()
        self.assertEqual(run.call_count, 1)

    def test_robots_leave_plausible_after_every_count(self):
        now = datetime(2026, 12, 24, 12, tzinfo=collect.MSK)
        zero = dict.fromkeys(classify.CLASSES, 0)

        order = []

        def day(at, nets, logs=True, verdicts=None):
            verdicts[at.day] = True
            order.append(f"count {at.day}")
            return {"day": str(at), "mode": "full", "plausible": {"raw": {"events": 5}, "visitors": zero | {"human": 10},
                    "live": {"low": 10, "middle": 10, "high": 10}}}
        with tempfile.TemporaryDirectory() as tmp, patch.object(report, "Networks", lambda *a, **k: type("N", (), {"updated": 1})()), \
                patch.object(report, "day_report", side_effect=day), patch.object(report, "evaluate", return_value=[]), \
                patch.object(report, "metrica", side_effect=OSError), patch.object(report, "since", return_value=0), \
                patch.object(report, "HISTORY_DAYS", 1), contextlib.redirect_stdout(io.StringIO()):
            state, web = Path(tmp), Path(tmp, "web")
            web.mkdir()
            self.moved.side_effect = lambda state, begun: order.append(f"move {sorted(report.move.waiting(state))} {begun}")
            report.refresh(state, web, set(), now)
            # First what a broken run has left in both sites, or it would be counted twice.
            self.assertEqual(order, ["move [] True", "count 24", "count 23", "move [23, 24] False"])
            # A failure is reported, and the panel still gets its numbers.
            self.moved.side_effect = RuntimeError("The copy differs")
            (web / "data.json").unlink()
            with self.assertRaisesRegex(SystemExit, "Robots stay in the main statistics"):
                report.refresh(state, web, set(), now)
            self.assertTrue((web / "data.json").exists())
            (web / "data.json").unlink()
            (state / report.move.WAITING).write_text("[1,,2]")
            self.moved.side_effect = lambda state, begun: report.move.waiting(state)
            with self.assertRaisesRegex(SystemExit, "Robots stay in the main statistics"):
                report.refresh(state, web, set(), now)
            self.assertTrue((web / "data.json").exists())

    def test_one_broken_day_does_not_hide_the_others(self):
        now = datetime(2026, 12, 24, 12, tzinfo=collect.MSK)
        zero = dict.fromkeys(classify.CLASSES, 0)

        def day(at, nets, logs=True, verdicts=None):
            if at.day == 23:
                raise MemoryError
            return {"day": str(at), "mode": "full", "plausible": {"raw": {"events": 5}, "visitors": zero | {"human": 10},
                    "live": {"low": 10, "middle": 10, "high": 10}}}
        with tempfile.TemporaryDirectory() as tmp, patch.object(report, "Networks", lambda *a, **k: type("N", (), {"updated": 1})()), \
                patch.object(report, "day_report", side_effect=day) as counted, patch.object(report, "evaluate", return_value=[]), \
                patch.object(report, "metrica", side_effect=OSError), patch.object(report, "since", return_value=0), \
                patch.object(report, "HISTORY_DAYS", 3), contextlib.redirect_stdout(io.StringIO()):
            state, web = Path(tmp), Path(tmp, "web")
            web.mkdir()
            with self.assertRaises(SystemExit):
                report.refresh(state, web, set(), now)
            # The verdicts about the broken day are old, so nobody leaves with them.
            self.assertEqual([call.kwargs for call in self.moved.call_args_list], [{"begun": True}])
            data = json.loads((web / "data.json").read_text())
            self.assertEqual((sorted(data["days"]), data["broken"]), (["2026-12-21", "2026-12-22", "2026-12-24"], ["2026-12-23"]))
            # A killed run leaves its mark. The next one skips that day once and publishes the rest.
            for mark, tried in (("2026-12-24", [23]), ("2026-12-24 2026-12-23", [])):
                (state / "counting").write_text(mark)
                counted.reset_mock()
                with self.assertRaises(SystemExit):
                    report.refresh(state, web, set(), now)
                self.assertEqual([call.args[0].day for call in counted.call_args_list], tried)
                self.assertFalse((state / "counting").exists())
            # A run killed while a marked day is left out keeps both marks.
            (state / "counting").write_text("2026-12-24")
            with patch.object(report, "day_report", side_effect=KeyboardInterrupt), self.assertRaises(KeyboardInterrupt):
                report.refresh(state, web, set(), now)
            self.assertEqual(set((state / "counting").read_text().split()), {"2026-12-24", "2026-12-23"})

    def test_flooded_day_is_closed_and_failures_stop_the_run(self):
        now = datetime(2026, 12, 24, 12, tzinfo=collect.MSK)
        zero = dict.fromkeys(classify.CLASSES, 0)

        def day(at, nets, logs=True, verdicts=None):
            if at.day in (24, 23):
                raise collect.Flood
            return {"day": str(at), "mode": "full", "plausible": {"raw": {"events": 5}, "visitors": zero | {"human": 10},
                    "live": {"low": 10, "middle": 10, "high": 10}}}
        with tempfile.TemporaryDirectory() as tmp, patch.object(report, "Networks", lambda *a, **k: type("N", (), {"updated": 1})()), \
                patch.object(report, "day_report", side_effect=day) as counted, patch.object(report, "evaluate", return_value=[]), \
                patch.object(report, "metrica", side_effect=OSError), patch.object(report, "since", return_value=0), \
                patch.object(report, "HISTORY_DAYS", 5), contextlib.redirect_stdout(io.StringIO()):
            state, web = Path(tmp), Path(tmp, "web")
            web.mkdir()
            # Today may still be counted later, yesterday never: it is closed at once and stays named in the panel.
            for tried in ([24, 23, 22, 21, 20, 19], [24]):
                counted.reset_mock()
                with self.assertRaises(SystemExit):
                    report.refresh(state, web, set(), now)
                self.assertEqual([call.args[0].day for call in counted.call_args_list], tried)
                self.assertEqual(json.loads((web / "data.json").read_text())["broken"], ["2026-12-23", "2026-12-24"])
            self.assertIn("2026-12-22 ·", (web / "summary.html").read_text())
            # Three failures in a row mean the source is down, so the rest is left for the next run.
            for saved in (state / "days").glob("2026-12-2[0-3].json"):
                saved.unlink()
            counted.reset_mock()
            counted.side_effect = RuntimeError
            with self.assertRaises(SystemExit):
                report.refresh(state, web, set(), now)
            self.assertEqual(counted.call_count, 3)
            # Without a finished day the strip says that its day goes on.
            unfinished = {"final": False, "plausible": {"visitors": zero, "live": {"low": 1, "middle": 1, "high": 1}}}
            self.assertIn("день ещё не закончен", report.summary("2026-12-24", unfinished))

    def test_shortened_lists_keep_their_sum(self):
        rows = [[str(i), {"human": 2, "automated": 1}] for i in range(40)] + [["Остальные", {"human": 5}]]
        kept = aggregate.fold(rows, 8)
        self.assertEqual(len(kept), 9)
        self.assertEqual(sum(sum(c.values()) for _, c in kept), 125)
        self.assertEqual(aggregate.fold(rows[:3], 8), rows[:3])
        # A country with many readers stays in sight however many robots come from the others.
        crowd = [[str(i), {"automated": 100 - i}] for i in range(40)] + [["BY", {"human": 30}]]
        self.assertIn(["BY", {"human": 30}], aggregate.fold(crowd, 8))
        self.assertEqual(sum(sum(c.values()) for _, c in aggregate.fold(crowd, 8)), sum(sum(c.values()) for _, c in crowd))

    def test_strange_metrica_answer_does_not_stop_the_report(self):
        for payload in (b"null", b'{"data": [{"dimensions": [], "metrics": []}]}', b'{"data": [{"dimensions": [null]}]}'):
            with patch("urllib.request.urlopen", return_value=contextlib.closing(io.BytesIO(payload))), self.assertRaises(networks.FAILURES):
                report.metrica("2026-12-01", "2026-12-02")

    def test_panel_loads_nothing_from_outside_and_builds_text_safely(self):
        page = (ROOT / "panel.html").read_text(encoding="utf-8")
        self.assertIn("default-src 'none'", page)
        self.assertNotIn("innerHTML", page)
        # The second is where the links to articles lead. The policy above keeps the page from loading it.
        self.assertEqual(set(re.findall(r"https?://[^'\"\s`)]+", page)), {"http://www.w3.org/2000/svg", "https://hs-manacost.ru"})


if __name__ == "__main__":
    unittest.main()
