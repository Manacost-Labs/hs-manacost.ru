"""Offline contracts of the live audience report. No network, Plausible or production log is touched."""
import contextlib
import gzip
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
               country="RU", screen="Desktop", source="", net=ACCESS, robot=None, filters=0, odd=False, entry="/deck/a/")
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

    def test_same_crowd_from_home_providers_stays_suspicious(self):
        crowd = [visitor(country="US", os="Mac", version="150", net=(64600 + i, "ISP", "access")) for i in range(80)]
        self.assertEqual(self.judge(crowd[0], crowd=crowd[1:]), ["suspicious"])

    def test_scripted_wave_is_caught_even_when_it_pretends_to_read(self):
        wave = [visitor(os="GNU/Linux", net=(64700 + i, "Cable", "access"), filters=5, n=2, seconds=11, scroll=57,
                        entry="/library/wild/", source="Google") for i in range(60)]
        stranger = visitor(filters=4, entry="/library/wild/")
        self.assertEqual(self.judge(wave[0], stranger, crowd=wave[1:]), ["automated", "unknown"])

    def test_pace(self):
        pages = [(100 + 2 * i, f"/deck/{i}/") for i in range(20)]
        fast = visitor(pv=20, n=20, pages=pages)
        even = visitor(pv=20, n=20, pages=[(100 + 60 * i, f"/deck/{i}/") for i in range(20)], net=HOSTING)
        self.assertEqual(self.judge(fast, even), ["suspicious", "automated"])
        self.assertIn("Больше 10 разных страниц за 30 секунд", fast["reasons"])

    def test_reading_counts_outside_data_centres_only(self):
        self.assertEqual(self.judge(reader(), reader(net=HOSTING), visitor(net=None)), ["human", "unknown", "unknown"])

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
        with patch.object(networks, "download", download), patch.object(networks, "build", self.build(networks.build)):
            self.nets = networks.Networks(self.folder, own={"192.0.2.200"}, fetch=self.feed)
        self.addCleanup(self.nets.db.close)

    @staticmethod
    def build(real):
        def small(folder):
            source = Path(networks.__file__).read_text(encoding="utf-8").replace("count < 100_000", "count < 3")
            scope = vars(networks).copy()
            exec(source[source.index("def build("):source.index("def read_routes(")], scope)  # The size floor only.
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

    def test_browsers_and_the_yandex_app_are_not_robots(self):
        for agent in (CHROME.format(159), "Mozilla/5.0 (Linux; Android 9; wv) Chrome/99.0.0.0 Mobile Safari/537.36 YandexSearch/9.5",
                      "Mozilla/5.0 (Linux; arm_64; Android 14) Chrome/140.0.0.0 YaBrowser/26.1 Mobile Safari/537.36"):
            self.assertIsNone(self.nets.robot("192.0.2.99", agent), agent)

    def test_failed_feed_keeps_the_last_ranges(self):
        saved = json.loads((self.folder / "robots.json").read_text())
        for feed in saved.values():
            feed["at"] = 0
        (self.folder / "robots.json").write_text(json.dumps(saved))

        def broken(url):
            raise OSError
        with contextlib.redirect_stdout(io.StringIO()):
            self.assertEqual(networks.load_ranges(self.folder, broken), saved)


class CollectTest(unittest.TestCase):
    def test_events_fold_into_one_visitor(self):
        base = ["Chrome", "159", "Windows", "RU", "Desktop", "Google"]
        rows = [["u", "s", 1000, "pageview", "/a/", *base, 0, 0], ["u", "s", 1001, "pageview", "/a/", *base, 0, 0],
                ["u", "s", 1030, "engagement", "/a/", *base, 60, 12000], ["u", "t", 4600, "deck_copy_success", "/a/", *base, 0, 0]]
        v = collect.visitors(rows, 0)["u"]
        self.assertEqual((v["n"], v["pv"], v["repeats"], v["actions"], v["seconds"], v["scroll"]), (4, 2, 1, 1, 12, 60))
        self.assertEqual(v["visits"], {"s": [2, 3], "t": [0, 1]})

    def test_visitor_is_tied_to_the_client_that_sent_its_events(self):
        a, b = CHROME.format(159), CHROME.format(150)
        post = lambda at, address, url, agent: (at, address, "POST", "/mca/event", 202, url, agent)
        site = "https://hs-manacost.ru"
        clients = collect.Clients([
            post(100, "192.0.2.1", site + "/library/wild/?class=mage&cost=2&rarity=rare&sort=name", a),
            post(100, "192.0.2.2", site + "/library/wild/", b), post(101, "192.0.2.3", site + "/%D0%B0/", a), post(101, "192.0.2.4", site + "/%D0%B0/", a)])
        class Lookup:
            lookup = staticmethod(lambda address: HOSTING)
            robot = staticmethod(lambda address, agent: None)
        people = {"one": visitor(events=[(100, "/library/wild/")], entry="/library/wild/", net=None),
                  "tie": visitor(events=[(101, "/а/")], entry="/а/", net=None), "none": visitor(events=[(900, "/x/")], net=None)}
        owners = collect.attach(people, clients, Lookup)
        self.assertEqual(owners, {("192.0.2.1", a): [people["one"]]})
        self.assertEqual((people["one"]["filters"], people["one"]["net"]), (4, HOSTING))
        self.assertEqual((people["tie"]["net"], people["none"]["net"]), (HOSTING, None))

    def test_log_reader_skips_broken_lines_and_other_days(self):
        with tempfile.TemporaryDirectory() as tmp:
            lo, hi = collect.bounds(date(2026, 12, 18))
            line = '192.0.2.1 - - [{}] "GET /a/?x=1 HTTP/1.1" 200 5 "-" "Agent"\n'
            Path(tmp, "x.log").write_text(line.format("17/Dec/2026:20:00:00 +0000") + "torn 192.0.2.9 [18/Dec\n"
                                          + line.format("17/Dec/2026:21:00:07 +0000") + line.format("18/Dec/2026:21:05:00 +0000"))
            with patch.object(collect, "LOGS", Path(tmp)):
                self.assertEqual(list(collect.log_lines("x.log", lo, hi)), [(lo + 7, "192.0.2.1", "GET", "/a/?x=1", 200, "-", "Agent")])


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
        event = lambda user, at, name, path, country, ms=0: [user, user, lo + at, name, path, "Chrome", "159", "Windows", country, "Desktop", "", 80 if ms else 0, ms]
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

    def test_new_article_read_by_people_is_not_an_anomaly(self):
        self.assertEqual(self.run_rules(day_data(pages=[["/novaya-statya/", {"human": 900}]])), [])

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
            plan = [((today - day).days, logs, final) for day, logs, final in report.due(folder, today, now)]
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
                    patch.object(report, "BATCH", 300), contextlib.redirect_stdout(io.StringIO()):
                report.refresh(state, web, set(), now)
            data = json.loads((web / "data.json").read_text())
            page = (web / "summary.html").read_text()
        self.assertEqual((min(data["days"]), max(data["days"])), ("2026-12-01", "2026-12-24"))
        self.assertEqual(data["days"]["2026-12-05"]["http"]["sources"], [])
        self.assertEqual(data["days"]["2026-12-20"]["http"]["sources"], [{"address": "10.0.0.1"}])
        self.assertIn("≈1 500", page)
        self.assertIn("25%", page)

    def test_panel_loads_nothing_from_outside_and_builds_text_safely(self):
        page = (ROOT / "panel.html").read_text(encoding="utf-8")
        self.assertIn("default-src 'none'", page)
        self.assertNotIn("innerHTML", page)
        self.assertEqual(set(re.findall(r"https?://[^'\"\s`)]+", page)), {"http://www.w3.org/2000/svg"})


if __name__ == "__main__":
    unittest.main()
