"""Proven robots leave the main Plausible statistics, and nothing is ever lost on the way."""
import subprocess
import time
import unittest
from functools import partial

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


class OrderTest(unittest.TestCase):
    def test_nothing_is_deleted_until_the_copy_is_equal(self):
        def store(events, visits, log):
            def run(sql):
                log.append(sql.split()[0])
                return (events if "FROM events_v2" in sql else visits) if sql.startswith("SELECT") else []
            return run
        equal, short = [["1", "5", "9"], ["8", "5", "9"]], [["1", "5", "9"], ["8", "4", "9"]]
        log = []
        self.assertEqual(move.robots([1, 2], store(equal, equal, log)), ["events_v2", "sessions_v2"])
        self.assertEqual(log, ["INSERT", "INSERT", "SELECT", "SELECT", "DELETE", "DELETE"])
        for events, visits in ((short, equal), (equal, short), (equal[:1], equal)):
            log.clear()
            with self.assertRaises(RuntimeError):
                move.robots([1], store(events, visits, log))
            self.assertNotIn("DELETE", log)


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
        for table in move.SAME:
            self.run_sql(f"TRUNCATE TABLE {table}")
        # Visits 1-4 are robots, 5-7 readers. Visit 4 goes on, visit 3 has crossed midnight and the end of a month.
        for visit in range(1, 8):
            ago = 60 if visit == 4 else 7200
            # Plausible writes a visit again with every event and cancels the row before.
            self.run_sql(f"INSERT INTO sessions_v2 SELECT {visit}, arrayJoin([1, -1, 1]) AS sign, 1, 100 + {visit}, now() - {ago}, now() - {ago} - 40 * 86400 * ({visit} = 3), 1, 1, 0")
            self.run_sql(f"INSERT INTO events_v2 (timestamp, name, site_id, user_id, session_id, pathname, revenue) SELECT now() - {ago} - number * 40 * 86400 * ({visit} = 3), "
                         f"'pageview', 1, 100 + {visit}, {visit}, '/deck/', NULL FROM numbers(2)")

    def left(self, site, table="events_v2"):
        value = "count()" if table == "events_v2" else "sum(sign)"
        return {int(visit): int(rows) for visit, rows in self.run_sql(f"SELECT session_id, {value} FROM {table} WHERE site_id = {site} GROUP BY session_id")}

    def state(self):
        return [self.left(site, table) for table in move.SAME for site in (1, 8)]

    MOVED = [{4: 2, 5: 2, 6: 2, 7: 2}, {1: 2, 2: 2, 3: 2}, {4: 1, 5: 1, 6: 1, 7: 1}, {1: 1, 2: 1, 3: 1}]

    def test_robots_move_and_come_back(self):
        before = self.state()
        many = [*range(1, 5), *range(1 << 60, (1 << 60) + 60000)]
        self.assertEqual(move.robots(many, self.run_sql), ["events_v2", "sessions_v2"])
        self.assertEqual(self.state(), self.MOVED)
        self.assertEqual(self.run_sql("SELECT sum(long), countIf(revenue IS NULL) FROM events_v2 WHERE site_id = 8"), [["6", "6"]])
        # Every hour the list repeats what has gone already.
        self.assertEqual(move.robots(many, self.run_sql), [])
        self.assertEqual(move.robots([], self.run_sql), [])
        self.assertEqual(self.state(), self.MOVED)
        self.assertEqual(move.shift(8, 1, "SELECT session_id FROM sessions_v2 WHERE site_id = 8", self.run_sql), ["events_v2", "sessions_v2"])
        self.assertEqual(self.state(), before)

    def test_a_broken_run_is_finished_by_the_next_one(self):
        for steps in range(7):
            with self.subTest(steps=steps):
                self.setUp()
                done = []

                def breaking(sql):
                    if len(done) == steps:
                        raise RuntimeError("killed")
                    done.append(sql)
                    return self.run_sql(sql)
                if steps < 6:
                    with self.assertRaises(RuntimeError):
                        move.robots([1, 2, 3, 4], breaking)
                    # Merges fold the rows of a visit in one copy and not in the other.
                    self.run_sql("OPTIMIZE TABLE sessions_v2 FINAL")
                # Even an empty list is enough to finish what has begun; the rest comes with the next list.
                move.robots([], self.run_sql)
                move.robots([1, 2, 3, 4], self.run_sql)
                self.assertEqual(self.state(), self.MOVED)


if __name__ == "__main__":
    unittest.main()
