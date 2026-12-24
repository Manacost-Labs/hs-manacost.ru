"""Read one Moscow day from Plausible and the origin logs. Nothing here writes.

Addresses and browser strings live only in memory: they tie a visit to its
network and are dropped before anything is saved.
"""

import gzip
import json
import re
import subprocess
import sys
from collections import Counter, defaultdict
from datetime import datetime, timedelta, timezone
from pathlib import Path
from urllib.parse import unquote, urlsplit

from .classify import ACTIONS, filter_count

MSK = timezone(timedelta(hours=3), "MSK")
LOGS = Path("/var/www/httpd-logs")
CONTAINER = "plausible-ce-plausible_events_db-1"
EVENTS = """
SELECT toString(user_id), toString(session_id), toUInt32(timestamp), name, pathname, browser,
  splitByChar('.',browser_version)[1], operating_system, toString(country_code), screen_size, referrer_source,
  scroll_depth, engagement_time
FROM events_v2 WHERE site_id=1 AND hostname IN ('hs-manacost.ru','hs-manacost.com')
  AND timestamp>=toDateTime({lo}) AND timestamp<toDateTime({hi})
ORDER BY timestamp FORMAT JSONCompactEachRow
"""
INGEST = """
SELECT metric, sum(value) FROM ingest_counters WHERE site_id=1
  AND event_timebucket>=toDateTime({lo}) AND event_timebucket<toDateTime({hi})
GROUP BY metric FORMAT JSONCompactEachRow
"""
LINE = re.compile(
    r'^(\S+) - \S+ \[(\d\d/\w{3}/\d{4}:\d\d:\d\d:\d\d [+-]\d{4})\] "(\S+) (\S+)[^"]*" (\d{3}) \d+ "([^"]*)" "([^"]*)"$')


def execute(sql):
    process = subprocess.Popen(
        ["docker", "exec", CONTAINER, "clickhouse-client", "--readonly=1", "--max_threads=2",
         "--max_execution_time=60", "--max_memory_usage=600000000", "--output_format_json_quote_64bit_integers=0",
         "-d", "plausible_events_db", "-q", sql],
        stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)
    with process.stdout:
        yield from map(json.loads, process.stdout)
    if process.wait(timeout=30):
        raise RuntimeError("ClickHouse query failed")


def bounds(day):
    start = datetime(day.year, day.month, day.day, tzinfo=MSK)
    return int(start.timestamp()), int((start + timedelta(days=1)).timestamp())


def visitors(rows, lo):
    """Fold events, oldest first, into one record per Plausible daily visitor."""
    result = {}
    for (user, session, at, name, path, browser, version, os, country, screen, source, scroll, ms) in rows:
        v = result.get(user)
        if v is None:
            v = result[user] = {
                "n": 0, "pv": 0, "pages": [], "visits": {}, "events": [], "actions": 0, "read": 0, "seconds": 0,
                "scroll": 0, "repeats": 0, "first": at, "hour": (at - lo) // 3600, "browser": browser,
                "version": version, "os": os, "country": country if country.isalpha() else "", "screen": screen,
                "source": source, "net": None, "robot": None, "filters": 0, "odd": False,
                "entry": ""}
        v["n"] += 1
        v["events"].append((at, path))
        visit = v["visits"].setdefault(session, [0, 0])
        visit[1] += 1
        if name == "pageview":
            if v["pages"] and v["pages"][-1][1] == path and at - v["pages"][-1][0] <= 2:
                v["repeats"] += 1
            v["pv"] += 1
            visit[0] += 1
            v["pages"].append((at, path))
            v["entry"] = v["entry"] or path
        elif name in ACTIONS:
            v["actions"] += 1
        elif name == "Article Read":
            v["read"] += 1
        elif name == "engagement":
            v["seconds"] += ms / 1000
            v["scroll"] = max(v["scroll"], scroll if scroll <= 100 else 0)
        elif name == "Scroll Depth":
            v["scroll"] = max(v["scroll"], 25)
    return result


def files(stem, lo):
    # The folder can't be listed, only its files read. Rotation keeps seven copies.
    names = [f"{stem}.{i}{end}" for i in range(9, 0, -1) for end in (".gz", "")] + [stem]
    for path in map(LOGS.joinpath, names):
        if path.exists() and path.stat().st_mtime >= lo - 60:
            yield path


def log_lines(stem, lo, hi):
    """(epoch second, address, method, target, status, referer, agent), oldest file first."""
    stamps = {}
    for path in files(stem, lo):
        with (gzip.open if path.suffix == ".gz" else open)(path, "rt", encoding="utf-8", errors="replace") as lines:
            for line in lines:
                match = LINE.match(line.rstrip("\n"))
                if not match:
                    continue
                address, stamp, method, target, status, referer, agent = match.groups()
                minute = stamp[:17] + stamp[20:]
                if minute not in stamps:
                    stamps[minute] = int(datetime.strptime(minute, "%d/%b/%Y:%H:%M %z").timestamp())
                at = stamps[minute] + int(stamp[18:20])
                if at >= hi + 120:
                    break
                if at >= lo - 5:
                    yield at, address, method, target, int(status), referer, sys.intern(agent)


MODERN = re.compile(r"(?:Chrome|Firefox)/(?:9[5-9]|\d{3})\.")


def dynamic(lo, hi):
    """Time PHP spent per client and whether its headers fit the browser it claims to be.

    Empty until the separate log from ops/nginx/traffic-load-http.conf is installed.
    """
    result = {}
    for path in files("hs-manacost.ru.load.log", lo):
        with (gzip.open if path.suffix == ".gz" else open)(path, "rt", encoding="utf-8", errors="replace") as lines:
            for line in lines:
                parts = line.rstrip("\n").split("\t")
                if len(parts) != 6:
                    continue
                at, address, _, spent, flags, agent = parts
                try:
                    at = float(at)
                    seconds = sum(float(x) for x in re.findall(r"\d+\.\d+", spent))
                except ValueError:
                    continue
                if not lo <= at < hi:
                    continue
                c = result.setdefault((address, sys.intern(agent)), {"seconds": 0.0, "count": 0, "odd": 0, "hours": Counter()})
                c["seconds"] += seconds
                c["count"] += 1
                c["hours"][int(at - lo) // 3600] += seconds
                # Every current browser names a language and, over HTTPS, the kind of request.
                c["odd"] += flags[:1] == "0" or bool(MODERN.search(agent)) and flags[1:2] == "0"
    return result


def clean(path):
    return unquote(path).rstrip("/")


class Clients:
    """Who sent each tracker event: an address and a browser string, in memory only."""

    def __init__(self, lines):
        self.exact, self.blind, self.queries = defaultdict(set), defaultdict(set), {}
        self.posts = 0
        for at, address, method, target, status, referer, agent in lines:
            if method != "POST" or not target.startswith("/mca/event") or status != 202:
                continue
            self.posts += 1
            client = address, agent
            if referer == "-":
                self.blind[at].add(client)
                continue
            url = urlsplit(referer)
            path = clean(url.path)
            self.exact[at, path].add(client)
            self.exact[at, path.split("/")[1] if path else ""].add(client)
            if url.query:
                count = filter_count(url.query)
                if count:
                    self.queries[client, path] = max(count, self.queries.get((client, path), 0))

    def owners(self, v):
        """Clients whose posts line up best with this visitor's events. One is an answer, several a tie."""
        votes = Counter()
        mark = "/" + v["version"] if v["version"] else ""
        for at, path in v["events"][:60]:
            path = clean(path)
            for keys, index in ((path, self.exact), (path.split("/")[1] if path else "", self.exact), (None, self.blind)):
                found = set()
                for shift in (0, 1, 2, -1):
                    found |= index.get(at + shift if keys is None else (at + shift, keys), set())
                found = {c for c in found if mark in c[1]}
                if found:
                    for client in found:
                        votes[client] += 1 / len(found)
                    break
        best = max(votes.values(), default=0)
        return [client for client, vote in votes.items() if vote >= best - 1e-9]


def attach(people, clients, networks):
    """Give each visitor a network. Returns the client -> visitors map for the HTTP side."""
    owners = defaultdict(list)
    for v in people.values():
        found = clients.owners(v)
        if not found:
            continue
        v["filters"] = min(clients.queries.get((c, clean(v["entry"])), 0) for c in found)
        nets = {networks.lookup(c[0]) for c in found}
        if len(nets) == 1:
            v["net"] = nets.pop()
        if len(found) == 1:
            v["robot"] = networks.robot(*found[0])
            owners[found[0]].append(v)
    return owners
