"""Which network an address belongs to, and whether a robot is who it says it is.

The lookup is a local file rebuilt weekly from two free public datasets. No
address ever leaves the host.
"""

import gzip
import http.client
import ipaddress
import json
import re
import sqlite3
import time
from pathlib import Path
from urllib.request import Request, urlopen

CURATED = json.loads(Path(__file__).with_name("networks.json").read_text(encoding="utf-8"))
ROUTES = "https://iptoasn.com/data/ip2asn-combined.tsv.gz"
OWNERS = "https://raw.githubusercontent.com/ipverse/as-metadata/master/as.json"
WEEK = 7 * 86400
# Kinds of networks where readers are rare. Home and mobile providers are never among them.
REMOTE = ("hosting", "proxy")
# Robots that the protection rules of nginx let through by address. Collectors for AI services are not among them.
TRUSTED = ("search", "answers", "service")
# The full lists hold about 585 000 routes and 127 000 owners.
ROUTES_MIN, OWNERS_MIN = 400_000, 100_000
ROBOTS = [(r, re.compile(rf"(?:{r['token']})", re.IGNORECASE)) for r in CURATED["robots"]]
# A program that names itself. Browsers never send any of these words.
DECLARED = re.compile(
    r"(?<!\bcu)bot\b|crawl|spider|slurp|indexer|externalagent|scrap|headlesschrome|phantomjs|python|curl/|wget|"
    r"go-http|okhttp|java/|libwww|axios|node-fetch|^node$|httpclient|aiohttp|feedfetcher|monitor|uptime",
    re.IGNORECASE,
)
BROWSER = re.compile(r"Mozilla/5\.0 \((?!compatible)")
# Everything a remote file can do wrong: vanish, stop halfway or change its shape.
FAILURES = (OSError, ValueError, EOFError, LookupError, TypeError, AttributeError, http.client.HTTPException, sqlite3.Error)


def download(url, target, limit):
    with urlopen(Request(url, headers={"User-Agent": "traffic-report"}), timeout=60) as response:
        with target.open("wb") as out:
            size = 0
            while chunk := response.read(1 << 20):
                size += len(chunk)
                if size > limit:
                    raise ValueError("unexpected download size")
                out.write(chunk)


def key(address):
    """Sixteen bytes that sort like the address itself, for both versions."""
    ip = ipaddress.ip_address(address)
    return (b"\0" * 10 + b"\xff\xff" + ip.packed) if ip.version == 4 else ip.packed


def kind(asn, name, category):
    if re.search(CURATED["proxyNames"], name or "", re.IGNORECASE):
        return "proxy"
    for name in ("proxy", "relay", "access"):
        if str(asn) in CURATED[name]:
            return name
    return {"hosting": "hosting", "isp": "access"}.get(category, "other")


def build(folder):
    """Write networks.sqlite aside and swap it in, so a reader never sees half a file."""
    routes, owners, draft = (folder / name for name in ("routes.tmp", "owners.tmp", "networks.tmp"))
    try:
        download(ROUTES, routes, 60 << 20)
        download(OWNERS, owners, 300 << 20)
        draft.unlink(missing_ok=True)
        with sqlite3.connect(draft) as db:
            db.execute("CREATE TABLE owner(asn INTEGER PRIMARY KEY, name TEXT, category TEXT)")
            db.execute("CREATE TABLE route(start BLOB PRIMARY KEY, stop BLOB, asn INTEGER) WITHOUT ROWID")
            db.executemany("INSERT OR REPLACE INTO owner VALUES(?,?,?)", read_owners(owners))
            db.executemany("INSERT OR REPLACE INTO route VALUES(?,?,?)", read_routes(routes))
            routes_found, owners_found = (db.execute(f"SELECT count(*) FROM {t}").fetchone()[0] for t in ("route", "owner"))
        db.close()
        if routes_found < ROUTES_MIN or owners_found < OWNERS_MIN:
            raise ValueError("incomplete network list")
        draft.replace(folder / "networks.sqlite")
    finally:
        for path in (routes, owners, draft):
            path.unlink(missing_ok=True)


def read_routes(path):
    with gzip.open(path, "rt", encoding="utf-8") as lines:
        for line in lines:
            start, stop, asn, _, _ = line.rstrip("\n").split("\t", 4)
            if asn != "0":
                yield key(start), key(stop), int(asn)


def read_owners(path):
    # The published file keeps each record's metadata on one line. Reading it as
    # one document would need several hundred megabytes.
    asn = line = None
    with path.open(encoding="utf-8") as lines:
        for line in lines:
            line = line.strip().rstrip(",")
            if line.startswith('"asn":'):
                asn = int(line[6:])
            elif line.startswith('"metadata":') and asn is not None:
                data = json.loads("{" + line + "}")["metadata"]
                yield asn, (data.get("description") or data.get("handle") or "")[:60], data.get("category")
    if not line or not line.endswith("]"):
        raise ValueError("the owner list stops halfway")


def load_ranges(folder, fetch=None):
    """Published robot addresses. A failed feed keeps its last good copy."""
    path = folder / "robots.json"
    try:
        saved = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        saved = {}
    for url in {u for r in CURATED["robots"] for u in r.get("ranges", ())}:
        if saved.get(url, {}).get("at", 0) > time.time() - 86400:
            continue
        try:
            if fetch:
                payload = fetch(url)
            else:
                with urlopen(Request(url, headers={"User-Agent": "traffic-report"}), timeout=15) as response:
                    payload = json.loads(response.read(2 << 20))
            nets = [p.get("ipv4Prefix") or p["ipv6Prefix"] for p in payload["prefixes"]]
            if not nets or any(ipaddress.ip_network(n).prefixlen < 12 for n in nets):
                raise ValueError("unexpected ranges")
            saved[url] = {"at": int(time.time()), "nets": nets}
        except FAILURES as error:
            print("Robot ranges kept:", url.split("/")[2], type(error).__name__, flush=True)
    draft = path.with_suffix(".tmp")
    draft.write_text(json.dumps(saved), encoding="utf-8")
    draft.replace(path)
    return saved


class Networks:
    def __init__(self, folder, own=(), fetch=None):
        path = folder / "networks.sqlite"
        if not path.exists() or path.stat().st_mtime < time.time() - WEEK:
            try:
                build(folder)
            except FAILURES as error:
                if not path.exists():
                    raise
                print("Network list kept:", type(error).__name__, flush=True)
        self.updated = int(path.stat().st_mtime)
        self.db = sqlite3.connect(f"file:{path}?mode=ro", uri=True)
        self.own = set(own)
        self.known, self.owners = {}, {}
        feeds = load_ranges(folder, fetch)
        self.ranges = {
            robot["name"]: self.index(n for u in robot.get("ranges", ()) for n in feeds.get(u, {}).get("nets", ()))
            for robot in CURATED["robots"]
        }

    @staticmethod
    def index(nets):
        result = {}
        for net in map(ipaddress.ip_network, nets):
            result.setdefault((net.version, net.max_prefixlen - net.prefixlen), set()).add(
                int(net.network_address) >> (net.max_prefixlen - net.prefixlen)
            )
        return result

    def lookup(self, address):
        """(asn, name, kind), or None when nobody announces the address."""
        if address not in self.known:
            found = None
            try:
                packed = key(address)
                row = self.db.execute(
                    "SELECT stop, route.asn, name, category FROM route LEFT JOIN owner USING(asn) "
                    "WHERE start<=? ORDER BY start DESC LIMIT 1", (packed,)).fetchone()
                if row and packed <= row[0]:
                    found = self.owners.get(row[1]) or self.owner(*row[1:])
            except ValueError:
                pass
            self.known[address] = found
        return self.known[address]

    def owner(self, asn, name, category):
        name = next((CURATED[k][str(asn)] for k in ("proxy", "relay", "access") if str(asn) in CURATED[k]), name or f"AS{asn}")
        self.owners[asn] = asn, name, kind(asn, name, category)
        return self.owners[asn]

    def robot(self, address, agent):
        """(name, group, verified) for anything that names itself a program, else None.

        The name alone proves nothing: the address has to belong to the operator.
        """
        # A browser behind our own address means an edge stopped passing its visitors' addresses.
        if address in self.own and not BROWSER.match(agent):
            return "Свои сервисы", "internal", True
        for robot, token in ROBOTS:
            if token.search(agent):
                network = self.lookup(address)
                genuine = bool(network and network[0] in robot.get("asn", ())) or self.within(robot["name"], address)
                return robot["name"], robot["group"] if genuine else "fake", genuine
        if not agent or agent == "-":
            return "Без названия", "declared", False
        match = DECLARED.search(agent)
        return (label(agent), "declared", False) if match else None

    def within(self, name, address):
        try:
            ip = ipaddress.ip_address(address)
        except ValueError:
            return False
        return any(version == ip.version and int(ip) >> shift in values
                   for (version, shift), values in self.ranges[name].items())


# The lookbehind lets a match begin only where a word begins, so a long word is scanned once.
NAME = re.compile(r"(?<![\w.-])[\w.-]*(?:bot|crawler|spider|indexer|externalagent|scraper)[\w-]*", re.IGNORECASE)


def label(agent):
    """A robot's own short name, safe to print: letters, digits, dot, dash."""
    match = NAME.search(agent)
    name = match[0] if match else re.split(r"[/ (;]", agent, maxsplit=1)[0]
    return re.sub(r"[^\w.-]", "", name)[:32] or "Без названия"
