import contextlib
import io
import sqlite3
from unittest.mock import patch
import unittest
from datetime import date, datetime
from zoneinfo import ZoneInfo

from ops.analytics.plausible_report import main, report_query


class PlausibleReportTest(unittest.TestCase):
    def setUp(self):
        self.db = sqlite3.connect(":memory:")
        self.addCleanup(self.db.close)
        self.db.execute("ATTACH ':memory:' AS plausible_events_db")
        self.db.execute("""CREATE TABLE plausible_events_db.sessions_v2 (
            site_id, hostname, start, sign, acquisition_channel, referrer_source,
            screen_size, browser, browser_version, is_bounce, duration, pageviews, events, entry_page
        )""")
        self.db.create_function("toDate", 2, lambda start, zone:
            datetime.fromisoformat(start).astimezone(ZoneInfo(zone)).date().isoformat())

    def visit(self, **changes):
        row = dict(site_id=1, hostname="hs-manacost.ru", start="2026-12-19T21:00:00+00:00",
                   sign=1, acquisition_channel="Direct", referrer_source="", screen_size="Desktop",
                   browser="Chrome", browser_version="147.0", is_bounce=1, duration=0,
                   pageviews=1, events=1, entry_page="/")
        row.update(changes)
        self.db.execute("INSERT INTO plausible_events_db.sessions_v2 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
                        tuple(row.values()))

    def report(self):
        return self.db.execute(report_query(date(2026, 12, 20), date(2026, 12, 21))).fetchall()

    def test_only_exact_profile_is_removed(self):
        for major in range(147, 152):
            self.visit(browser_version=f"{major}.0")
        for change in (dict(browser_version="146.0"), dict(browser_version="152.0"),
                       dict(browser_version="149.1"), dict(browser="Edge"), dict(screen_size="Mobile"),
                       dict(acquisition_channel="Paid Search"), dict(referrer_source="Google"),
                       dict(is_bounce=0), dict(duration=1), dict(events=2), dict(pageviews=2)):
            self.visit(**change)
        self.assertEqual(self.report(), [("2026-12-20", 16, 5, 11, 17, 5, 12)])

    def test_updated_session_date_boundaries_and_host_scope(self):
        self.visit()
        self.visit(sign=-1)
        self.visit(pageviews=3, events=3, duration=80, is_bounce=0)
        self.visit(hostname="hs-manacost.com", start="2026-12-20T21:00:00+00:00")
        self.visit(start="2026-12-19T20:59:59+00:00")
        self.visit(start="2026-12-21T21:00:00+00:00")
        self.visit(hostname="example.org")
        self.visit(site_id=2)
        self.visit(pageviews=0)
        # A proven robot that ops/traffic/move.py took out of the main site.
        self.visit(site_id=8, pageviews=4)
        self.assertEqual(self.report(), [("2026-12-20", 2, 0, 2, 7, 0, 7),
                                         ("2026-12-21", 1, 1, 0, 1, 1, 0)])

    def test_breakdown_preserves_ambiguous_and_updated_visits(self):
        for section in ("library", "deck", "archetypes", "battleground", "arena"):
            self.visit(entry_page=f"/{section}/item")
        self.visit(entry_page="/deck/")
        self.visit(entry_page="/deck-other/item")
        self.visit(entry_page="/article")
        self.visit(entry_page="/library/item", browser_version="152.0")
        self.visit(entry_page="/library/item", events=2)
        self.visit(entry_page="/deck/updated")
        self.visit(entry_page="/deck/updated", sign=-1)
        self.visit(entry_page="/deck/updated", events=3, pageviews=3)
        day = date(2026, 12, 20)
        result = self.db.execute(report_query(day, day, breakdown=True))
        self.assertEqual(result.fetchall(), [(day.isoformat(), 11, 8, 3, 13, 8, 5, 5, 3, 1, 6, 8)])

    @patch("ops.analytics.plausible_report.subprocess.run")
    def test_by_host_separates_moved_organic_visits_and_signed_views(self, run):
        for site in (1, 8):
            self.visit(site_id=site, acquisition_channel="Organic Search")
            self.visit(site_id=site, acquisition_channel="Organic Search", sign=-1)
            self.visit(site_id=site, acquisition_channel="Organic Search", pageviews=site + 1)
        self.visit(site_id=8)
        self.visit(hostname="hs-manacost.com", acquisition_channel="Organic Search")
        self.visit(site_id=2)
        self.visit(hostname="example.org")
        self.visit(pageviews=0)
        self.visit(start="2026-12-17T20:59:59+00:00")
        self.visit(start="2026-12-17T21:00:00+00:00")
        self.visit(site_id=8, start="2026-12-24T21:00:00+00:00")
        self.visit(start="2026-12-25T21:00:00+00:00")
        run.return_value.returncode = 0
        self.assertEqual(main(["2026-12-17", "2026-12-25", "--by-host"]), 0)
        command = run.call_args.args[0]
        self.db.row_factory = sqlite3.Row
        rows = self.db.execute(command[command.index("--query") + 1]).fetchall()
        self.assertEqual([(r["day"], r["hostname"], r["classification"]) for r in rows], [
            ("2026-12-17", "hs-manacost.ru", "unsplit"),
            ("2026-12-18", "hs-manacost.ru", "backfill"),
            ("2026-12-20", "hs-manacost.com", "backfill"),
            ("2026-12-20", "hs-manacost.ru", "backfill"),
            ("2026-12-25", "hs-manacost.ru", "hourly"),
        ])
        for metric, expected in (("visits", (1, 3, 1)), ("views", (1, 12, 1)),
                                 ("organic_visits", (1, 2, 0))):
            self.assertEqual(tuple(r["all_" + metric] for r in rows[2:]), expected)
        self.assertEqual((rows[3]["main_visits"], rows[3]["robot_visits"]), (1, 2))
        self.assertEqual((rows[3]["main_views"], rows[3]["robot_views"]), (2, 10))
        self.assertEqual((rows[2]["main_organic_visits"], rows[2]["robot_organic_visits"]), (1, 0))
        self.assertEqual((rows[3]["main_organic_visits"], rows[3]["robot_organic_visits"]), (1, 1))
        self.assertEqual((rows[4]["main_visits"], rows[4]["robot_visits"]), (0, 1))

    @patch("ops.analytics.plausible_report.subprocess.run")
    def test_recent_uses_completed_moscow_days_across_year_boundary(self, run):
        for day in ("2026-12-29", "2026-12-30", "2026-12-31", "2027-01-01"):
            self.visit(start=day + "T12:00:00+00:00")
        run.return_value.returncode = 9
        with patch("ops.analytics.plausible_report.datetime", wraps=datetime) as clock:
            clock.now.side_effect = lambda zone: datetime.fromisoformat(
                "2026-12-31T21:05:00+00:00").astimezone(zone)
            self.assertEqual(main(["--recent", "2", "--breakdown"]), 9)
        command = run.call_args.args[0]
        self.assertIn("--readonly=1", command)
        rows = self.db.execute(command[command.index("--query") + 1])
        self.assertIn("conservative_visits", [field[0] for field in rows.description])
        self.assertEqual([row[0] for row in rows], ["2026-12-30", "2026-12-31"])

    @patch("ops.analytics.plausible_report.subprocess.run")
    def test_invalid_windows_never_query_clickhouse(self, run):
        for args in (["--recent", "0"], ["--recent", "367"], ["--recent", "1", "2026-01-01"],
                     ["2026-01-02", "2026-01-01"]):
            with self.subTest(args=args), contextlib.redirect_stderr(io.StringIO()), self.assertRaises(SystemExit):
                main(args)
        run.assert_not_called()
