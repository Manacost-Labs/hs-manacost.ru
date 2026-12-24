"""Offline contracts of the live audience report. No network, Plausible or production log is touched."""
import contextlib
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

from ops.traffic import aggregate, alerts, classify, collect, networks, notify, report

ROOT = Path(__file__).resolve().parents[1] / "ops/traffic"
CHROME = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/{}.0.0.0 Safari/537.36"
GOOGLEBOT = "Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)"
HOSTING, ACCESS, PROXY = (64500, "Cloud", "hosting"), (64501, "Home ISP", "access"), (64502, "Pool", "proxy")


def visitor(**changes):
    row = dict(n=1, pv=1, pages=[(100, "/deck/a/")], visits={"s": [1, 1]}, events=[(100, "/deck/a/")], actions=0, read=0,
               seconds=0, scroll=0, repeats=0, first=100, hour=12, browser="Chrome", version="159", os="Windows",
               country="RU", screen="Desktop", source="", net=ACCESS, robot=None, filters=0, landing=None, odd=False, mirror=False, entry="/deck/a/")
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
        return ("Googlebot", "search", True) if agent == "good" else ("SomeBot", "declared", False) if agent == "bot" else None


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
        self.assertEqual(rules["address"], {"requests": {"automated": 340, "human": 10}, "clients": {"automated": 1, "human": 1}})
        self.assertEqual(rules["network"]["requests"], {"automated": 160})
        self.assertNotIn("verified", rules["check"]["clients"])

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
    def test_one_day_from_events_and_logs(self):
        lo, _ = collect.bounds(date(2026, 12, 20))
        event = lambda user, at, name, path, country, ms=0: [user, user, lo + at, name, path, "Chrome", "159", "Windows", country,
                                                             "Desktop", "", 80 if ms else 0, ms, "hs-manacost.ru", 0]
        rows, tracker, main = [], [], []
        for i in range(100):
            at, address = 30 * i, f"10.0.0.{i}"
            rows.append(event(f"b{i}", at, "pageview", f"/meta/{i}/", "SG"))
            tracker.append((lo + at, address, "POST", "/mca/event", 202, f"https://hs-manacost.ru/meta/{i}/", CHROME.format(159)))
            main.append((lo + at, address, "GET", f"/meta/{i}/", 200, "-", CHROME.format(159)))
        rows += [event("p", 4000, "pageview", "/deck/x/", "RU"), event("p", 4030, "engagement", "/deck/x/", "RU", 30000)]
        tracker += [(lo + at, "20.0.0.1", "POST", "/mca/event", 202, "https://hs-manacost.ru/deck/x/", CHROME.format(159)) for at in (4000, 4030)]
        main.append((lo + 4000, "20.0.0.1", "GET", "/deck/x/", 200, "-", CHROME.format(159)))
        with patch.object(aggregate, "execute", side_effect=lambda sql: iter(rows if "events_v2" in sql else [["buffered", 62]])), \
                patch.object(aggregate, "log_lines", side_effect=lambda stem, *_: iter(tracker if "plausible" in stem else main)), \
                patch.object(aggregate, "dynamic", return_value={}):
            full = aggregate.day_report(date(2026, 12, 20), Table)
            blind = aggregate.day_report(date(2026, 12, 20), Table, logs=False)
            with patch.object(collect, "POSTS", 50), patch.object(aggregate, "POSTS", 50):
                cut = aggregate.day_report(date(2026, 12, 20), Table)
        self.assertEqual((full["quality"]["trackerCut"], cut["quality"]["trackerCut"]), (False, True))
        self.assertEqual(full["plausible"]["visitors"], {"human": 1, "verified": 0, "automated": 100, "suspicious": 0, "unknown": 0})
        self.assertEqual(full["http"]["pages"]["automated"], 100)
        self.assertEqual(full["plausible"]["live"], {"low": 1, "middle": 1, "high": 1})
        self.assertEqual((blind["mode"], blind["plausible"]["visitors"]["automated"], blind["plausible"]["visitors"]["suspicious"]), ("plausible", 0, 100))
        self.assertIsNone(re.search(r"[12]0\.0\.0\.\d", json.dumps([full, blind])))


def day_data(visitors=100, robots=10, pages=None, networks_=(), bounced=5, users=100):
    zero = dict.fromkeys(classify.CLASSES, 0)
    hours = {name: [0] * 24 for name in classify.CLASSES}
    hours["automated"] = [robots] * 24
    counts = zero | {"human": 2000}
    return {"day": "", "mode": "full", "metrica": {"people": {"users": 1000}},
            "plausible": {"hours": hours, "visits": counts, "bounces": zero | {"human": bounced * 20}, "live": {"middle": users * 10},
                          "visitors": counts, "pagesRobots": pages or [], "pagesHuman": [], "networks": list(networks_)}}


class AlertsTest(unittest.TestCase):
    now = datetime(2026, 12, 24, 15, 20, tzinfo=collect.MSK)

    def run_rules(self, today, history=None):
        days = {str(self.now.date() - timedelta(days=i)): history or day_data() for i in range(1, 9)}
        days[str(self.now.date())] = today
        for name, value in days.items():
            days[name] = {**value, "day": name}
        return [a["kind"] for a in alerts.evaluate(days, self.now)]

    def test_ordinary_day_is_silent(self):
        self.assertEqual(self.run_rules(day_data()), [])

    def test_each_warning(self):
        self.assertEqual(self.run_rules(day_data(robots=500)), ["automation"])
        self.assertEqual(self.run_rules(day_data(pages=[["/meta/", {"automated": 900}]])), ["page"])
        self.assertEqual(self.run_rules(day_data(networks_=[["Cloud|AS64500|hosting", {"automated": 900}]])), ["network"])
        self.assertEqual(self.run_rules(day_data(bounced=40)), ["bounce", "bounce"])
        moved = day_data()
        self.assertEqual(self.run_rules(moved, day_data(users=100)), [])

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


class ReportTest(unittest.TestCase):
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

            def day(at, nets, logs=True):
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

    def test_one_broken_day_does_not_hide_the_others(self):
        now = datetime(2026, 12, 24, 12, tzinfo=collect.MSK)
        zero = dict.fromkeys(classify.CLASSES, 0)

        def day(at, nets, logs=True):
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

        def day(at, nets, logs=True):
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
        kept = report.short(rows, 8)
        self.assertEqual(len(kept), 9)
        self.assertEqual(sum(sum(c.values()) for _, c in kept), 125)
        self.assertEqual(report.short(rows[:3], 8), rows[:3])

    def test_strange_metrica_answer_does_not_stop_the_report(self):
        for payload in (b"null", b'{"data": [{"dimensions": [], "metrics": []}]}', b'{"data": [{"dimensions": [null]}]}'):
            with patch("urllib.request.urlopen", return_value=contextlib.closing(io.BytesIO(payload))), self.assertRaises(networks.FAILURES):
                report.metrica("2026-12-01", "2026-12-02")

    def test_panel_loads_nothing_from_outside_and_builds_text_safely(self):
        page = (ROOT / "panel.html").read_text(encoding="utf-8")
        self.assertIn("default-src 'none'", page)
        self.assertNotIn("innerHTML", page)
        self.assertEqual(set(re.findall(r"https?://[^'\"\s`)]+", page)), {"http://www.w3.org/2000/svg"})


if __name__ == "__main__":
    unittest.main()
