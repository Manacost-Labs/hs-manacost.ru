"""Keep proven robots out of the main Plausible statistics.

Plausible counts a robot that runs the counter as a visitor. The hourly report knows better, so the visits of its class
"automated" move from the site hs-manacost.ru to robots.hs-manacost.ru of the same Plausible. Every row is kept, and the
report reads both sites, so its numbers don't change. Suspicious visitors stay where they are.

    cd /usr/local/lib/hs-traffic && python3 -B -s -m ops.traffic.move back

returns everything and stops moving until the file `robots-stay` is removed. Never delete the second site in Plausible: it
erases the events of a site it does not know.
"""

import subprocess
import sys
from pathlib import Path

from .collect import CONTAINER, MAIN_SITE, ROBOTS_SITE

STATE = Path("/var/lib/hs-traffic-quality")
STAY = "robots-stay"
# A visit ends after half an hour without events. Until then Plausible goes on writing it.
IDLE = 3600
# What must be equal before anything is deleted. ClickHouse folds two rows of a visit into none whenever it likes, so rows
# of visits are not counted one by one.
SAME = {"events_v2": "count(), sum(cityHash64(session_id, user_id, timestamp, name, pathname))",
        "sessions_v2": "sum(sign), sum(sign * events), sum(sign * pageviews)"}


def write(sql, container=CONTAINER):
    done = subprocess.run(
        ["docker", "exec", "-i", container, "clickhouse-client", "--max_threads=2", "--max_execution_time=120",
         "--max_memory_usage=1000000000", "--max_query_size=50000000", "--optimize_on_insert=0", "-d", "plausible_events_db"],
        input=sql, capture_output=True, text=True, timeout=600)
    if done.returncode:
        raise RuntimeError("ClickHouse refused: " + done.stderr[:300])
    return [line.split("\t") for line in done.stdout.splitlines()]


def shift(source, target, chosen, run=write):
    """Copy the chosen visits, compare, delete the originals. After a break at any point the next call finishes the work."""
    there = f"SELECT session_id FROM sessions_v2 WHERE site_id = {target}"
    for table, visits in (("sessions_v2", chosen), ("events_v2", there)):
        run(f"INSERT INTO {table} SELECT * REPLACE (toUInt64({target}) AS site_id) FROM {table} WHERE site_id = {source} "
            f"AND session_id IN ({visits}) AND session_id NOT IN (SELECT session_id FROM {table} WHERE site_id = {target})")
    ready = []
    for table, same in SAME.items():
        twice = f"SELECT session_id FROM {table} WHERE site_id = {source} AND session_id IN ({there})"
        found = run(f"SELECT site_id, {same} FROM {table} WHERE site_id IN ({source}, {target}) AND session_id IN ({twice}) GROUP BY site_id")
        if found:
            if len(found) != 2 or found[0][1:] != found[1][1:]:
                raise RuntimeError(f"The copy in {table} differs, nothing is deleted")
            ready.append(table)
    for table in ready:
        run(f"DELETE FROM {table} WHERE site_id = {source} AND session_id IN ({there})")
    return ready


def robots(visits, run=write):
    """Take these visits out of the main site, except those that may still go on."""
    ids = ",".join(str(int(v)) for v in visits) or "0"
    return shift(MAIN_SITE, ROBOTS_SITE, f"SELECT session_id FROM sessions_v2 WHERE site_id = {MAIN_SITE} AND session_id IN ({ids}) "
                                         f"GROUP BY session_id HAVING max(timestamp) < now() - {IDLE}", run)


def main():
    if sys.argv[1:] != ["back"]:
        raise SystemExit(__doc__)
    (STATE / STAY).touch()
    shift(ROBOTS_SITE, MAIN_SITE, f"SELECT session_id FROM sessions_v2 WHERE site_id = {ROBOTS_SITE}")
    print("Everything is back in the main statistics. To move robots again remove", STATE / STAY)


if __name__ == "__main__":
    main()
