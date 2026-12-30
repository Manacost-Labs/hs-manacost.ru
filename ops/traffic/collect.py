"""Read one Moscow day from Plausible and the origin logs. Nothing here writes.

Addresses and browser strings live only in memory: they tie a visit to its
network and are dropped before anything is saved.
"""

import gzip
import json
import re
import subprocess
import sys
import zlib
from bisect import bisect_left
from collections import Counter, defaultdict
from datetime import datetime, timedelta, timezone
from pathlib import Path
from urllib.parse import parse_qsl, unquote, urlsplit

from .classify import ACTIONS, filter_count
from .networks import REMOTE

MSK = timezone(timedelta(hours=3), "MSK")
LOGS = Path("/var/www/httpd-logs")
MAIN, TRACKER, LOAD, GUARD = (f"hs-manacost.ru.{name}log" for name in ("access.", "plausible.access.", "load.", "guard."))
# Longer browser strings are hostile. Cutting them keeps every pattern below fast.
AGENT = 400
CONTAINER = "plausible-ce-plausible_events_db-1"
# hs-manacost.ru and robots.hs-manacost.ru, where move.py keeps proven robots. A day is always both.
MAIN_SITE, ROBOTS_SITE = 1, 8
# Clients and tracker posts beyond this are not studied, so a flood can't exhaust memory. A usual day has
# 130 000 clients and 70 000 posts.
CLIENTS, POSTS = 300_000, 300_000
# Ten times the heaviest day. Beyond it the day is reported as not counted.
VISITORS = 150_000
# So many first events are enough to find the address a visitor came from.
MATCHED = 60
# A page and its event are seconds apart. In two days only Tencent's robots, 91 % of them, had the page
# downloaded by a neighbour that shortly before.
APART, DOWNLOADS = 20, 1_500_000
EVENTS = """
SELECT toString(user_id), toString(session_id), toUInt32(timestamp), name, pathname, browser,
  splitByChar('.',browser_version)[1], operating_system, toString(country_code), screen_size, referrer_source,
  scroll_depth, engagement_time, hostname, toUInt8OrZero(`meta.value`[indexOf(`meta.key`,'depth_bucket')])
FROM events_v2 WHERE site_id IN (1,8) AND hostname IN ('hs-manacost.ru','hs-manacost.com')
  AND timestamp>=toDateTime({lo}) AND timestamp<toDateTime({hi})
ORDER BY timestamp FORMAT JSONCompactEachRow
"""
# Visits that were already going on when the day began. A pause of half an hour ends a visit, so the day before is enough.
CARRIED = """
SELECT DISTINCT toString(session_id) FROM events_v2 WHERE site_id IN (1,8)
  AND timestamp>=toDateTime({lo})-86400 AND timestamp<toDateTime({lo})
  AND session_id IN (SELECT session_id FROM events_v2 WHERE site_id IN (1,8) AND timestamp>=toDateTime({lo}) AND timestamp<toDateTime({hi}))
FORMAT JSONCompactEachRow
"""
INGEST = """
SELECT metric, sum(value) FROM ingest_counters WHERE site_id=1
  AND event_timebucket>=toDateTime({lo}) AND event_timebucket<toDateTime({hi})
GROUP BY metric FORMAT JSONCompactEachRow
"""
LINE = re.compile(
    r'^(\S+) - .*? \[(\d\d/\w{3}/\d{4}:\d\d:\d\d:\d\d [+-]\d{4})\] "(\S+) (\S+)[^"]*" (\d{3}) \d+ "([^"]*)" "([^"]*)"$')


def execute(sql):
    process = subprocess.Popen(
        ["docker", "exec", CONTAINER, "clickhouse-client", "--readonly=1", "--max_threads=2",
         "--max_execution_time=60", "--max_memory_usage=600000000", "--output_format_json_quote_64bit_integers=0",
         "-d", "plausible_events_db", "-q", sql],
        # Plausible keeps a path cut in the middle of a letter as it came, so the bytes may not be text.
        stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, encoding="utf-8", errors="replace")
    with process.stdout:
        yield from map(json.loads, process.stdout)
    if process.wait(timeout=30):
        raise RuntimeError("ClickHouse query failed")


class Flood(OverflowError):
    """More visitors in a day than the service studies."""


def bounds(day):
    start = datetime(day.year, day.month, day.day, tzinfo=MSK)
    return int(start.timestamp()), int((start + timedelta(days=1)).timestamp())


RANK_KEYS = {
    "/leaderboards": {"region", "season", "rank", "player"},
    "/meta": {"class", "min", "period", "rank", "sort", "view", "order", "vs", "coin", "region", "data"},
}
RANK_KEYS["/meta/wild"] = RANK_KEYS["/meta/brawl"] = RANK_KEYS["/meta"]
RANK_AGENT = re.compile(r"Mozilla/5\.0 \(X11; Linux x86_64\) AppleWebKit/537\.36 \(KHTML, like Gecko\) Chrome/([1-9]\d{2,3})\.0\.0\.0 Safari/537\.36")


def rank_filters(path, query):
    """Count different filter sets, ignoring order, repeated keys and tracking parameters."""
    if len(query) > 1024:
        return None
    pairs = [(k, v) for k, v in parse_qsl(query) if k in RANK_KEYS[path]]
    if len(pairs) >= 3 and len(dict(pairs)) == len(pairs):
        return tuple(sorted(pairs))
    return None


def visitors(rows, lo):
    """Fold events, oldest first, into one record per Plausible daily visitor.

    A visitor left with reading time only belongs to the day before: the page was
    opened before midnight. Plausible does not count such a remainder either.
    """
    result = {}
    for (user, session, at, name, path, browser, version, os, country, screen, source, scroll, ms, host, depth) in rows:
        v = result.get(user)
        if v is None:
            if len(result) >= VISITORS:
                raise Flood("too many visitors")
            v = result[user] = {
                "n": 0, "pv": 0, "pages": [], "visits": {}, "events": [], "actions": 0, "read": 0, "seconds": 0,
                "scroll": 0, "repeats": 0, "first": at, "hour": (at - lo) // 3600, "browser": browser,
                "version": version, "os": os, "country": country if country.isalpha() else "", "screen": screen,
                "source": source, "net": None, "robot": None, "filters": 0, "landing": None, "odd": False, "split": False, "finished": set(),
                "rank_only": True, "entry": "", "remainder": True, "mirror": host != "hs-manacost.ru"}
        # A verdict applies to the whole visitor-day. One other page, source or action rules this out.
        v["rank_only"] &= (
            host == "hs-manacost.ru" and not source and browser == "Chrome" and os == "GNU/Linux"
            and screen == "Desktop" and version == v["version"] and path.rstrip("/") in RANK_KEYS
            and (not v["events"] or path == v["events"][0][1])
            and name in ("pageview", "engagement", "Web Vital") and (name != "engagement" or ms <= 5000)
        )
        v["n"] += 1
        v["remainder"] &= name == "engagement"
        if len(v["events"]) < MATCHED:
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
            v["finished"].add(path)
        elif name == "engagement":
            v["seconds"] += ms / 1000
            v["scroll"] = max(v["scroll"], scroll if scroll <= 100 else 0)
        elif name == "Scroll Depth":
            # Sent on leaving any article. A page left at the top reports "0-24", which arrives here as zero.
            v["scroll"] = max(v["scroll"], depth)
    return {user: v for user, v in result.items() if not v["remainder"]}


def files(stem, lo):
    # The folder can't be listed, only its files read. Rotation keeps seven copies.
    for name in [f"{stem}.{i}" for i in range(9, 0, -1)] + [stem]:
        # While rotation compresses a file both copies exist, and the plain one is complete.
        path = next((p for p in (LOGS / name, LOGS / f"{name}.gz") if p.exists()), None)
        if path and path.stat().st_mtime >= lo - 60:
            yield path


def lines(path):
    with (gzip.open if path.suffix == ".gz" else open)(path, "rt", encoding="utf-8", errors="replace") as text:
        try:
            yield from text
        except (EOFError, gzip.BadGzipFile, zlib.error) as error:
            print("Log read partly:", path.name, type(error).__name__, flush=True)


def log_lines(stem, lo, hi):
    """(epoch second, address, method, target, status, referer, agent), oldest file first."""
    stamps = {}
    for path in files(stem, lo):
        for line in lines(path):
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
                yield at, address, method, target, int(status), referer, sys.intern(agent[:AGENT])


def since():
    """The moment from which both logs are complete. A day that began earlier has lost its first hours."""
    starts = [next(log_lines(stem, 0, 1 << 40), None) for stem in (MAIN, TRACKER)]
    return max(first[0] for first in starts) if all(starts) else 1 << 40


MODERN = re.compile(r"(?:Chrome|Firefox)/(?:9[5-9]|\d{3})\.")


def dynamic(lo, hi):
    """Time PHP spent per client and whether its headers fit the browser it claims to be.

    Empty until the separate log from ops/nginx/traffic-load-http.conf is installed.
    """
    result = {}
    for path in files(LOAD, lo):
        for line in lines(path):
            parts = line.rstrip("\n").split("\t")
            if len(parts) != 6:
                continue
            at, address, _, spent, flags, agent = parts
            try:
                at = float(at)
            except ValueError:
                continue
            if not lo <= at < hi:
                continue
            client = address, sys.intern(agent[:AGENT])
            if client not in result:
                if len(result) >= CLIENTS:
                    continue
                result[client] = {"seconds": 0.0, "count": 0, "odd": 0, "hours": {}}
            c = result[client]
            seconds = sum(map(float, re.findall(r"\d+\.\d+", spent)))
            c["seconds"] += seconds
            c["count"] += 1
            hour = int(at - lo) // 3600
            c["hours"][hour] = c["hours"].get(hour, 0) + seconds
            # Every current browser names a language and, over HTTPS, the kind of request.
            c["odd"] += flags[:1] == "0" or bool(MODERN.search(agent[:AGENT])) and flags[1:2] == "0"
    return result


def guarded(lo, hi):
    """Requests nginx itself matched with a refusal rule: {client: {network, "catalog", "headers", "door" or "chrome": [all, refused, appeals]}}.

    An appeal is a press of the button on the refusal page. A refused reader leaves no other trace: the page
    has no counter. Empty until the rules from ops/nginx/traffic-networks-http.conf are installed.
    """
    result = {}
    for path in files(GUARD, lo):
        for line in lines(path):
            parts = line.rstrip("\n").split("\t")
            if len(parts) != 6 or not re.fullmatch(r"\d+\.\d+", parts[0]) or not lo <= float(parts[0]) < hi:
                continue
            _, address, mode, network, _, agent = parts
            client = address, sys.intern(agent[:AGENT])
            if client not in result and len(result) >= CLIENTS * (1 + (mode == "appeal")):
                continue
            row = result.setdefault(client, {}).setdefault(network, [0, 0, 0])
            row[0] += 1
            row[1] += mode == "on"  # Mode "door" only asks for a click, so it refuses nobody.
            row[2] += mode == "appeal"
    return result


def clean(path):
    return unquote(path).rstrip("/")


def folder(path):
    return path.split("/", 2)[1] if "/" in path else ""


def page(referer):
    """(path, query) of the page that sent an event. The header is the sender's own word and may be anything."""
    try:
        url = urlsplit(referer)
    except ValueError:
        return "", ""
    return clean(url.path), url.query


class Clients:
    """Who sent each tracker event: an address and a browser string, in memory only."""

    def __init__(self, lines):
        self.exact, self.blind, self.queries = defaultdict(list), defaultdict(list), defaultdict(list)
        self.rank_posts = {}
        self.posts = 0
        for at, address, method, target, status, referer, agent in lines:
            if method != "POST" or not target.startswith("/mca/event") or status != 202:
                continue
            self.posts += 1
            if self.posts > POSTS:
                break
            client = address, agent
            if referer == "-":
                self.blind[at].append(client)
                continue
            path, query = page(referer)
            path = sys.intern(path)
            self.exact[at, path].append(client)
            self.exact[at, sys.intern(folder(path))].append(client)
            if path in RANK_KEYS and RANK_AGENT.fullmatch(agent):
                key = at, path, client
                filters = rank_filters(path, query)
                # Several different addresses in the same second cannot be assigned safely.
                self.rank_posts[key] = filters if self.rank_posts.get(key, filters) == filters else None
            # Ranking filters must never trigger the less restrictive library wave.
            count = 0 if path in RANK_KEYS else filter_count(query)
            if count:
                self.queries[client, path].append((at, count, query))

    def landing(self, client, v):
        """(filters, query) in the address a visitor arrived at. Filters chosen on the page come later and don't count."""
        if not v["pages"]:
            return 0, None  # The page was opened before Plausible changed its key.
        at = v["pages"][0][0]
        found = [(count, query) for then, count, query in self.queries.get((client, clean(v["entry"])), ()) if -1 <= then - at <= 2]
        return found[0] if found else (0, None)

    def owners(self, v):
        """Clients whose posts line up best with this visitor's events. One is an answer, several a tie."""
        votes = Counter()
        mark = re.compile(rf"/{re.escape(v['version'])}(?!\d)" if v["version"] else "")
        for at, path in v["events"]:
            path = clean(path)
            for keys, index in ((path, self.exact), (folder(path), self.exact), (None, self.blind)):
                found = set()
                for shift in (0, 1, 2, -1):
                    found.update(index.get(at + shift if keys is None else (at + shift, keys), ()))
                found = {c for c in found if mark.search(c[1])}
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
        # The mirror's visitors are counted, but its log is separate and closed.
        found = [] if v["mirror"] else clients.owners(v)
        if not found:
            continue
        if len(found) == 1 and v.get("rank_only") and v["pages"] and v["seconds"] <= 5 * v["pv"] and clients.posts <= POSTS:
            matches = [clients.rank_posts.get((at, clean(path), found[0])) for at, path in v["pages"]]
            if all(matches):
                v["rank_landing"] = matches[0]
        v["filters"], v["landing"] = min((clients.landing(c, v) for c in found), key=lambda x: x[0])
        nets = {networks.lookup(c[0]) for c in found}
        if len(nets) == 1:
            v["net"] = nets.pop()
        if len(found) == 1:
            v["robot"] = networks.robot(*found[0])
            owners[found[0]].append(v)
    return owners


class Downloads:
    """Who downloaded the pages that visitors from data centres say they opened. Addresses stay in memory only."""

    def __init__(self, owners):
        self.visitors = [(v, address, (clean(v["entry"]), v["landing"] or "")) for (address, _), group in owners.items()
                         for v in group if v["pages"] and v["net"] and v["net"][2] in REMOTE]
        self.wanted = {key: [] for _, _, key in self.visitors}
        self.stored = 0

    def add(self, at, address, target):
        path, _, query = target.partition("?")
        rows = self.wanted.get((clean(path), query if query and filter_count(query) else ""))
        if rows is not None and self.stored < DOWNLOADS:
            self.stored += 1
            rows.append((at, address))

    def mark(self, networks):
        """The page went to one address and its event came from another of the same network. Readers never look like that."""
        waiting = defaultdict(list)
        for v, address, key in self.visitors:
            waiting[key].append((v, address))
        for key, group in waiting.items():
            seen = {address for _, address in self.wanted[key]}
            if not (group := [v for v, address in group if address not in seen]):
                continue
            times = defaultdict(list)
            for at, address in sorted(self.wanted[key]):
                times[(networks.lookup(address) or (None,))[0]].append(at)
            for v in group:
                rows, opened = times.get(v["net"][0], ()), v["pages"][0][0]
                near = bisect_left(rows, opened - APART)
                v["split"] = near < len(rows) and rows[near] <= opened + 5
