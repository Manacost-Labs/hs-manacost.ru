"""Proven robots leave the main Plausible statistics, and nothing is ever lost on the way."""
import contextlib
import fcntl
import io
import re
import subprocess
import tempfile
import time
import unittest
from functools import partial
from pathlib import Path
from unittest.mock import patch

from ops.traffic import move

IMAGE = "clickhouse/clickhouse-server:24.12-alpine"
SCHEMA = """
CREATE DATABASE IF NOT EXISTS plausible_events_db;
CREATE TABLE plausible_events_db.events_v2 (timestamp DateTime, name LowCardinality(String), site_id UInt64, user_id UInt64, session_id UInt64,
    pathname String, revenue Nullable(Decimal(18, 3)), path String ALIAS pathname, long UInt8 MATERIALIZED length(pathname) > 3)
    ENGINE = MergeTree PARTITION BY toYYYYMM(timestamp) ORDER BY (site_id, toDate(timestamp), name, user_id, timestamp) SAMPLE BY user_id;
CREATE TABLE plausible_events_db.sessions_v2 (session_id UInt64, sign Int8, site_id UInt64, user_id UInt64, timestamp DateTime, start DateTime,
    pageviews Int32, events Int32, duration UInt32)
    ENGINE = VersionedCollapsingMergeTree(sign, events) PARTITION BY toYYYYMM(start) ORDER BY (site_id, toDate(start), user_id, session_id) SAMPLE BY user_id;
"""


def installed():
    try:
        return not subprocess.run(["docker", "image", "inspect", IMAGE], capture_output=True, timeout=20).returncode
    except (OSError, subprocess.SubprocessError):
        return False


class ListTest(unittest.TestCase):
    """The list of robots outlives failures. ClickHouse itself is played by a dictionary: visit -> seconds since its last event."""

    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.state, self.sites, self.shifted, self.broken = Path(folder.name), {1: {}, 8: {}}, [], set()
        for name, value in (("found", self.found), ("shift", self.shift), ("BATCH", 3)):
            patcher = patch.object(move, name, value)
            patcher.start()
            self.addCleanup(patcher.stop)

    def told(self, visits):
        move.remember(self.state, dict.fromkeys(visits, True))

    def found(self, site, run, some, idle):
        wanted = set(map(int, re.findall(r"\d+", some)))
        return [visit for visit, ago in self.sites[site].items() if ago >= idle and (not some or visit in wanted)]

    def shift(self, source, target, visits, run):
        self.shifted.append(len(visits))
        for visit in set(visits) - self.broken:
            self.sites[target][visit] = self.sites[source].pop(visit)

    def test_a_visit_that_goes_on_waits_for_its_hour(self):
        self.sites[1] = {visit: 7200 for visit in range(1, 9)} | {4: 2400}
        self.told(["1", "2"])
        self.told([2, 3, 4, 5, 6, 7])
        move.robots(self.state)
        self.assertEqual((sorted(self.sites[1]), sorted(self.sites[8]), move.waiting(self.state)), ([4, 8], [1, 2, 3, 5, 6, 7], {4}))
        self.assertEqual(self.shifted, [3, 3])
        self.sites[1][4] = 3700
        move.robots(self.state)
        self.assertEqual((sorted(self.sites[1]), move.waiting(self.state)), ([8], set()))

    def test_one_broken_visit_does_not_hold_the_others(self):
        self.sites[1], self.broken = {1: 7200, 2: 7200, 3: 7200}, {2}
        self.told([1, 2, 3])
        with self.assertRaisesRegex(RuntimeError, "1 visits differ"):
            move.robots(self.state)
        self.assertEqual((sorted(self.sites[8]), move.waiting(self.state)), ([1, 3], {2}))

    def test_a_better_verdict_takes_a_visit_off_the_list(self):
        self.sites = {1: {1: 7200, 2: 7200, 3: 7200}, 8: {3: 7200}}
        self.told([1, 2, 3])
        # Before the count only what is copied already may go: an hour ago 1 looked like a robot, now it is a reader.
        move.robots(self.state, begun=True)
        self.assertEqual((sorted(self.sites[1]), move.waiting(self.state)), ([1, 2], {1, 2}))
        move.remember(self.state, {"1": False, "2": True, "5": False})
        move.robots(self.state)
        self.assertEqual((sorted(self.sites[1]), sorted(self.sites[8]), move.waiting(self.state)), ([1], [2, 3], set()))

    def test_the_owner_takes_everything_back_and_may_change_their_mind(self):
        self.sites[1] = {1: 7200, 2: 7200, 9: 7200}
        self.told([1, 2])
        move.robots(self.state)
        move.back(self.state)
        self.assertEqual((sorted(self.sites[1]), self.sites[8]), ([1, 2, 9], {}))
        self.told([9])
        move.robots(self.state)
        self.assertEqual(self.sites[8], {})
        (self.state / move.STAY).unlink()
        move.robots(self.state)
        self.assertEqual((self.sites[1], sorted(self.sites[8])), ({}, [1, 2, 9]))

    def test_two_runs_wait_for_each_other(self):
        with move.alone(self.state), (self.state / "robots.lock").open("w") as other, self.assertRaises(BlockingIOError):
            fcntl.flock(other, fcntl.LOCK_EX | fcntl.LOCK_NB)
        with move.alone(self.state):
            pass
        with patch.object(move, "alone", side_effect=lambda: contextlib.nullcontext()) as lock, patch.object(move, "back") as back, \
                patch("sys.argv", ["move", "back"]), contextlib.redirect_stdout(io.StringIO()):
            move.main()
        self.assertEqual((lock.call_count, back.call_count), (1, 1))


@unittest.skipUnless(installed(), "the ClickHouse image of Plausible is not here")
class ClickHouseTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.name = subprocess.run(["docker", "run", "-d", "--rm", "--network=none", "--memory=1g", "--cpus=1", "-e", "CLICKHOUSE_SKIP_USER_SETUP=1", IMAGE],
                                  capture_output=True, text=True, check=True).stdout.strip()
        cls.addClassCleanup(subprocess.run, ["docker", "rm", "-f", cls.name], capture_output=True)
        client = ["docker", "exec", "-i", cls.name, "clickhouse-client"]
        for _ in range(60):
            if not subprocess.run([*client, "-q", "SELECT 1"], capture_output=True).returncode:
                break
            time.sleep(1)
        subprocess.run([*client, "--multiquery"], input=SCHEMA, text=True, check=True)

    def setUp(self):
        self.run_sql = partial(move.write, container=self.name)
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.state = Path(folder.name)
        for table in ("events_v2", "sessions_v2"):
            self.run_sql(f"TRUNCATE TABLE {table}")
        # Visits 1-4 are robots, 5-7 readers. Visit 4 goes on, visit 3 has crossed midnight and the end of a month.
        for visit in range(1, 8):
            ago = 60 if visit == 4 else 7200
            # Plausible writes a visit again with every event and cancels the row before.
            self.run_sql(f"INSERT INTO sessions_v2 SELECT {visit}, arrayJoin([1, -1, 1]) AS sign, 1, 100 + {visit}, now() - {ago}, now() - {ago} - 40 * 86400 * ({visit} = 3), 1, 1, 0")
            self.run_sql(f"INSERT INTO events_v2 (timestamp, name, site_id, user_id, session_id, pathname, revenue) SELECT now() - {ago} - number * 40 * 86400 * ({visit} = 3), "
                         f"'pageview', 1, 100 + {visit}, {visit}, '/deck/', NULL FROM numbers(2)")
        self.run_sql("INSERT INTO events_v2 (timestamp, name, site_id, user_id, session_id, pathname) SELECT now() - 7200, 'pageview', 7, 101, 1, '/deck/'")

    def told(self, visits):
        move.remember(self.state, dict.fromkeys(visits, True))

    def left(self, site, table="events_v2"):
        value = "count()" if table == "events_v2" else "sum(sign)"
        return {int(visit): int(rows) for visit, rows in self.run_sql(f"SELECT session_id, {value} FROM {table} WHERE site_id = {site} GROUP BY session_id")}

    def all(self):
        return [self.left(site, table) for table in ("events_v2", "sessions_v2") for site in (1, 8)]

    def go(self, run=None):
        self.told([1, 2, 3, 4])
        move.robots(self.state, run or self.run_sql)

    MOVED = [{4: 2, 5: 2, 6: 2, 7: 2}, {1: 2, 2: 2, 3: 2}, {4: 1, 5: 1, 6: 1, 7: 1}, {1: 1, 2: 1, 3: 1}]

    def test_robots_move_and_come_back(self):
        before = self.all()
        self.told(range(1 << 60, (1 << 60) + 50000))
        self.go()
        self.assertEqual((self.all(), move.waiting(self.state)), (self.MOVED, {4}))
        self.assertEqual(self.run_sql("SELECT sum(long), countIf(revenue IS NULL) FROM events_v2 WHERE site_id = 8"), [["6", "6"]])
        # Every hour the list repeats what has gone already.
        self.go()
        self.assertEqual(self.all(), self.MOVED)
        self.assertEqual(self.run_sql("SELECT count() FROM events_v2 WHERE site_id = 7"), [["1"]])
        move.back(self.state, self.run_sql)
        self.assertEqual(self.all(), before)
        (self.state / move.STAY).unlink()
        move.robots(self.state, self.run_sql)
        self.assertEqual(self.all(), self.MOVED)

    def test_an_event_without_a_new_state_of_the_visit_keeps_it(self):
        # Plausible writes `engagement` only among the events: the visit goes on, though its own row is two hours old.
        self.run_sql("INSERT INTO events_v2 (timestamp, name, site_id, user_id, session_id, pathname) SELECT now() - 2400, 'engagement', 1, 101, 1, '/deck/'")
        self.go()
        self.assertEqual((self.left(8), move.waiting(self.state)), ({2: 2, 3: 2}, {1, 4}))

    def test_a_late_event_is_neither_lost_nor_in_the_way(self):
        late = "INSERT INTO events_v2 (timestamp, name, site_id, user_id, session_id, pathname) SELECT now() - 4000, 'engagement', 1, 101, 1, '/deck/'"

        def between(sql):
            if sql.startswith("DELETE FROM events_v2"):
                self.run_sql(late)
            return self.run_sql(sql)
        with self.assertRaisesRegex(RuntimeError, "1 visits differ"):
            self.go(between)
        self.assertEqual((self.left(1)[1], self.left(8)), (1, {1: 2, 2: 2, 3: 2}))
        move.robots(self.state, self.run_sql)
        self.assertEqual((self.left(1), self.left(8)), ({4: 2, 5: 2, 6: 2, 7: 2}, {1: 3, 2: 2, 3: 2}))

    def test_what_differs_from_its_copy_is_never_deleted(self):
        for column in ("sign", "pageviews", "events", "duration"):
            with self.subTest(column=column):
                self.setUp()
                self.run_sql(f"INSERT INTO sessions_v2 SELECT * REPLACE (toUInt64(8) AS site_id, {column} + 1 AS {column}) FROM sessions_v2 WHERE session_id = 1")
                with self.assertRaisesRegex(RuntimeError, "1 visits differ"):
                    self.go()
                self.assertEqual((self.left(1, "sessions_v2")[1], sorted(self.left(1, "sessions_v2"))), (1, [1, 4, 5, 6, 7]))

    def test_a_visit_in_many_parts_leaves_whole(self):
        # ClickHouse may ask the subquery of a DELETE again after it has changed some parts of the table.
        self.run_sql("TRUNCATE TABLE events_v2; TRUNCATE TABLE sessions_v2; ALTER TABLE sessions_v2 MODIFY SETTING max_bytes_to_merge_at_max_space_in_pool = 1")
        self.addCleanup(self.run_sql, "ALTER TABLE sessions_v2 RESET SETTING max_bytes_to_merge_at_max_space_in_pool")
        self.run_sql("INSERT INTO events_v2 (timestamp, name, site_id, user_id, session_id, pathname) SELECT now() - 7200, 'pageview', 1, number, number, '/' FROM numbers(1, 1500)")
        state = "SELECT number, toInt8({}), 1, number, now() - 7200, now() - 7200, 1, {}, 0 FROM numbers(1, 1500) WHERE number % 15 = {}"
        self.run_sql(";".join(f"INSERT INTO sessions_v2 {state.format(sign, events, part)}" for part in range(15) for sign, events in ((1, 1), (-1, 1), (1, 2))))
        self.assertGreater(int(self.run_sql("SELECT count() FROM system.parts WHERE active AND table = 'sessions_v2'")[0][0]), 40)
        self.told(range(1, 1501))
        move.robots(self.state, self.run_sql)
        self.assertEqual([len(self.left(site, table)) for table in ("events_v2", "sessions_v2") for site in (1, 8)], [0, 1500, 0, 1500])

    def test_a_broken_run_is_finished_by_the_next_one(self):
        for steps in range(6):
            with self.subTest(steps=steps):
                self.setUp()
                done = []

                def breaking(sql):
                    if len(done) == steps:
                        raise RuntimeError("killed")
                    done.append(sql)
                    return self.run_sql(sql)
                with self.assertRaises(RuntimeError):
                    self.go(breaking)
                # Merges fold the rows of a visit in one copy and not in the other.
                self.run_sql("OPTIMIZE TABLE sessions_v2 FINAL")
                if steps == 3:
                    # A copy may end between two months.
                    self.run_sql("ALTER TABLE events_v2 DELETE WHERE site_id = 8 AND session_id = 3 AND timestamp > now() - 86400 SETTINGS mutations_sync = 2")
                move.robots(self.state, self.run_sql)
                self.assertEqual((self.all(), move.waiting(self.state)), (self.MOVED, {4}))


if __name__ == "__main__":
    unittest.main()
