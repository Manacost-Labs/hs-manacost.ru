"""Keep proven robots out of the main Plausible statistics.

Plausible counts a robot that runs the counter as a visitor. The hourly report knows better, so the visits it calls robots
move from the site hs-manacost.ru to robots.hs-manacost.ru of the same Plausible. Every row is kept, and the report reads
both sites, so its numbers don't change. Suspicious visitors stay where they are.

    cd /usr/local/lib/hs-traffic && python3 -B -s -m ops.traffic.move back

returns everything and stops moving. After the file `robots-stay` is removed, all of them move again. Never delete the
second site in Plausible: it erases the events of a site it does not know.
"""

import fcntl
import json
import os
import subprocess
import sys
from contextlib import contextmanager
from pathlib import Path

from .collect import CONTAINER, MAIN_SITE, ROBOTS_SITE

STATE = Path("/var/lib/hs-traffic-quality")
STAY, WAITING = "robots-stay", "robots-waiting.json"
# Plausible forgets a visit half an hour after its last event and writes nothing about it any more.
IDLE = 3600
# ClickHouse parses the list again for every part of the table it deletes from.
BATCH = 5_000
EVENT = "session_id, user_id, timestamp, name, pathname"
# ClickHouse folds two rows of a visit into none whenever it likes, so visits are compared by their sums, not rows.
SUMS = ("sign", "sign * events", "sign * pageviews", "sign * duration")


def write(sql, container=CONTAINER):
    done = subprocess.run(
        ["docker", "exec", "-i", container, "clickhouse-client", "--max_threads=2", "--max_execution_time=120",
         "--max_memory_usage=1000000000", "--max_query_size=50000000", "--optimize_on_insert=0", "-d", "plausible_events_db"],
        input=sql, capture_output=True, text=True, timeout=600)
    if done.returncode:
        raise RuntimeError("ClickHouse refused: " + done.stderr[:300])
    return [line.split("\t") for line in done.stdout.splitlines()]


def batches(visits):
    return (visits[start:start + BATCH] for start in range(0, len(visits), BATCH))


def present(site, run, visits=None, idle=0):
    """Visits that have rows in this site, all or some of them, without an event for so many seconds."""
    if visits is not None:
        return [visit for part in batches(visits) for visit in found(site, run, f" AND session_id IN ({','.join(map(str, part))})", idle)]
    return found(site, run, "", idle)


def found(site, run, some, idle):
    rows = " UNION ALL ".join(f"SELECT session_id, timestamp FROM {table} WHERE site_id = {site}{some}" for table in ("events_v2", "sessions_v2"))
    return [int(visit) for visit, in run(f"SELECT session_id FROM ({rows}) GROUP BY session_id HAVING max(timestamp) <= now() - {idle}")]


def shift(source, target, visits, run=write):
    """Copy these visits, then delete exactly what has a copy. A broken call is finished by the next one."""
    ids = ",".join(map(str, visits))
    there = f"site_id = {target} AND session_id IN ({ids})"
    for table, key in (("sessions_v2", "session_id"), ("events_v2", EVENT)):
        run(f"INSERT INTO {table} SELECT * REPLACE (toUInt64({target}) AS site_id) FROM {table} "
            f"WHERE site_id = {source} AND session_id IN ({ids}) AND ({key}) NOT IN (SELECT {key} FROM {table} WHERE {there})")
    both = f"site_id IN ({source}, {target}) AND session_id IN ({ids})"
    run(f"DELETE FROM events_v2 WHERE site_id = {source} AND ({EVENT}) IN (SELECT {EVENT} FROM events_v2 WHERE {both} "
        f"GROUP BY {EVENT} HAVING countIf(site_id = {source}) <= countIf(site_id = {target}))")
    # Asked for apart from the DELETE: that would ask again after some rows of a visit are gone, and keep the rest of them.
    same = " AND ".join(f"sumIf({value}, site_id = {source}) = sumIf({value}, site_id = {target})" for value in SUMS)
    equal = run(f"SELECT session_id FROM sessions_v2 WHERE {both} GROUP BY session_id HAVING countIf(site_id = {target}) > 0 AND {same}")
    if equal:
        run(f"DELETE FROM sessions_v2 WHERE site_id = {source} AND session_id IN ({','.join(visit for visit, in equal)})")


@contextmanager
def alone(state=STATE):
    """The report counts and moves, `back` returns. At the same time each would delete what the other has just copied."""
    with (state / "robots.lock").open("w") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        yield


def waiting(state):
    path = state / WAITING
    return set(map(int, json.loads(path.read_text(encoding="utf-8")))) if path.exists() else set()


def keep(state, visits):
    draft = state / f"{WAITING}.new"
    draft.write_text(json.dumps(sorted(visits)), encoding="utf-8")
    os.replace(draft, state / WAITING)


def remember(state, verdicts):
    """The list of visits to move outlives a failure, a stop by the owner and the end of the day, but not a better verdict."""
    known = waiting(state).difference(int(visit) for visit in verdicts)
    keep(state, known.union(int(visit) for visit, robot in verdicts.items() if robot))


def robots(state=STATE, run=write, begun=False):
    """Take the remembered visits out of the main site. One that may still go on waits for the next hour.

    With `begun` only what an interrupted run has already copied: the others may get another verdict in this hour."""
    if (state / STAY).exists():
        return
    known = waiting(state)
    visits = present(ROBOTS_SITE, run, sorted(known)) if begun else sorted(known)
    ready = present(MAIN_SITE, run, visits, IDLE)
    for part in batches(ready):
        shift(MAIN_SITE, ROBOTS_SITE, part, run)
    left = present(MAIN_SITE, run, visits)
    keep(state, known.difference(visits).union(left))
    differ(set(left).intersection(ready))


def differ(visits):
    if visits:
        raise RuntimeError(f"{len(visits)} visits differ from their copies and are kept in both sites: {sorted(visits)[:5]}")


def back(state=STATE, run=write):
    (state / STAY).touch()
    visits = present(ROBOTS_SITE, run)
    remember(state, dict.fromkeys(visits, True))
    for part in batches(visits):
        shift(ROBOTS_SITE, MAIN_SITE, part, run)
    differ(present(ROBOTS_SITE, run))


def main():
    if sys.argv[1:] != ["back"]:
        raise SystemExit(__doc__)
    with alone():
        back()
    print("Everything is back in the main statistics. To move robots again remove", STATE / STAY)


if __name__ == "__main__":
    main()
