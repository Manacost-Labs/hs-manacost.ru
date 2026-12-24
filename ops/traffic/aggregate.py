"""Turn one Moscow day into counts that can be stored and shown. No visitor survives this file."""

import re
import sys
from collections import Counter, defaultdict

from .classify import AUTOMATED, CLASSES, HUMAN, SUSPICIOUS, UNKNOWN, VERIFIED, classify, filter_count, silent, verdict
from .collect import CLIENTS, EVENTS, INGEST, MAIN, TRACKER, Clients, attach, bounds, dynamic, execute, log_lines, visitors

ASSET = re.compile(r"\.(?!php$)[a-z0-9]{2,5}$", re.IGNORECASE)
SERVICE = ("/wp-content/", "/wp-includes/", "/wp-admin/", "/wp-login.php", "/wp-cron.php", "/mca/", "/umami", "/cdn-cgi/",
           "/fpm-status", "/ad-go/", "/xmlrpc.php")
API = ("/wp-json/", "/api/")
CATALOG = ("/library/", "/battleground/", "/meta/", "/archetypes/", "/deck-archetype/", "/deck/", "/decks/",
           "/hearthstone-top-decks/", "/arena/", "/matchups/")
SECTIONS = (
    ("/library/", "Библиотека карт"), ("/battleground/", "Поля сражений"), ("/meta/", "Мета"),
    ("/archetypes/", "Архетипы"), ("/deck-archetype/", "Колоды архетипов"), ("/deck/", "Страницы колод"),
    ("/decks/", "Каталог колод"), ("/hearthstone-top-decks/", "Каталог колод"), ("/arena/", "Арена"),
    ("/category/", "Архивы"), ("/tag/", "Архивы"), ("/page/", "Архивы"), ("/lenta-sajta-hearthstone/", "Архивы"),
)
PRIVATE = re.compile(r"[0-9]{7}|^/(?:author|user|wp-|profile|account|search|login|preview)|[@?&=%]")
SLOT = 600
# More page requests than this are only counted, so a flood can't exhaust memory.
HITS = 3_000_000
REMOTE = ("hosting", "proxy")
RULES = {
    "address": "Больше 60 страниц за 10 минут с одного адреса",
    "network": "Больше 300 страниц за 10 минут из одной сети дата-центра",
    "filters": "Больше 20 сочетаний фильтров за 10 минут с одного адреса",
    "api": "Больше 120 запросов к API за 10 минут с одного адреса",
    "check": "Проверка браузера в каталогах для сетей дата-центров",
}


def section(path):
    if path in ("", "/"):
        return "Главная"
    path = path.rstrip("/") + "/"
    return next((name for prefix, name in SECTIONS if path.startswith(prefix)), "Статьи и другие страницы")


def public_path(path):
    """A page address safe to store, or its section when the address could name a person."""
    path = path.split("?", 1)[0]
    return path if len(path) <= 120 and not PRIVATE.search(path) else f"… {section(path)}"


def classes(counter=None):
    counter = counter or {}
    return {name: counter.get(name, 0) for name in CLASSES}


def ranked(table, limit, weight=None):
    """[[name, {class: count}]], largest first, the tail folded into one row."""
    weight = weight or (lambda c: sum(c.values()))
    rows = sorted(table.items(), key=lambda x: (-weight(x[1]), str(x[0])))
    result = [[name, {k: v for k, v in c.items() if v}] for name, c in rows[:limit]]
    rest = Counter()
    for _, c in rows[limit:]:
        rest.update(c)
    if rest.total():
        result.append(["Остальные", {k: v for k, v in rest.items() if v}])
    return result


# Without logs a visitor's network is unknown and part of the robots looks alive.
# Six whole days counted both ways, 18-23 December 2026, give the correction (median).
BLIND_LOW, BLIND_MIDDLE = 0.93, 1.01


def audience(people, blind):
    """Low, central and high estimate of people, with the reasoning spelled out in the docs."""
    if blind:
        count = Counter(v["class"] for v in people)
        # Without networks whole crowds of robots stay suspicious, so they are not added here.
        high = count[HUMAN] + count[UNKNOWN]
        return {"low": round(count[HUMAN] * BLIND_LOW), "middle": min(round(count[HUMAN] * BLIND_MIDDLE), high), "high": high}
    strata = defaultdict(Counter)
    for v in people:
        strata[v["net"][2] if v["net"] else "none"][v["class"]] += 1
    low = sum(c[HUMAN] for c in strata.values())
    middle = low
    for c in strata.values():
        decided = c[HUMAN] + c[AUTOMATED] + c[SUSPICIOUS]
        middle += c[UNKNOWN] * (c[HUMAN] / decided if decided else 0)
    high = low + sum(c[UNKNOWN] + c[SUSPICIOUS] for c in strata.values())
    return {"low": low, "middle": round(middle), "high": high}


def mistakes(people, flagged, waves, newest):
    """How often a real person would be called a robot.

    Visitors who acted on the page are certainly people. Judge them again as if
    each had opened one page and left, which is what a robot looks like. The
    share that turns into robots is the error of the rules, and the usual share
    of such quiet people tells how many are affected.
    """
    usual = [v for v in people if v["pv"] and v["class"] in (HUMAN, UNKNOWN) and not (v["net"] and v["net"][2] in REMOTE)]
    quiet = min(sum(map(silent, usual)) / len(usual), 0.5) if usual else 0.05
    proven = [v for v in people if v["actions"] and v["pv"] and not v["robot"]]
    again = Counter(verdict({**v, "n": 1, "pv": 1, "pages": v["pages"][:1], "actions": 0, "read": 0, "seconds": 0, "scroll": 0},
                            flagged, waves, newest)[0] for v in proven)
    wrong = again[AUTOMATED] + again[SUSPICIOUS]
    humans = sum(v["class"] == HUMAN for v in people)
    return {
        "quietShare": round(quiet, 4), "tested": len(proven), "acting": sum(v["class"] != HUMAN for v in proven), "automated": again[AUTOMATED], "suspicious": again[SUSPICIOUS],
        "hidden": round(humans * quiet / (1 - quiet) * wrong / max(len(proven), 1)),
    }


def audience_report(people, rules, lo, blind):
    seen = [v for v in people if v["pv"]]
    totals = {name: Counter() for name in ("visitors", "visits", "pageviews", "bounces")}
    hours = {name: [0] * 24 for name in CLASSES}
    tables = {name: defaultdict(Counter) for name in ("countries", "networks", "browsers", "devices", "systems", "sources", "pages", "entries", "reasons")}
    for v in people:
        name = v["class"]
        totals["visitors"][name] += 1
        totals["pageviews"][name] += v["pv"]
        for views, events in v["visits"].values():
            totals["visits"][name] += 1
            totals["bounces"][name] += views == 1 and events == 1
        hours[name][min(v["hour"], 23)] += 1
        tables["countries"][v["country"] or "—"][name] += 1
        if v["net"]:
            tables["networks"][f"{v['net'][1]}|AS{v['net'][0]}|{v['net'][2]}"][name] += 1
        tables["browsers"][f"{v['browser'] or 'Прочие'} {v['version']}".strip()][name] += 1
        tables["devices"][v["screen"] or "—"][name] += 1
        tables["systems"][v["os"] or "—"][name] += 1
        tables["sources"][v["source"] if re.fullmatch(r"[\w .-]{1,40}", v["source"]) else "Прочие" if v["source"] else "Прямой заход"][name] += 1
        for reason in v["reasons"][:4]:
            tables["reasons"][reason][name] += 1
        for _, path in v["pages"]:
            tables["pages"][public_path(path)][name] += 1
        if v["entry"]:
            tables["entries"][section(v["entry"])][name] += 1
    robots = lambda c: c[AUTOMATED] + c[SUSPICIOUS]
    human = lambda c: c[HUMAN]
    limits = {"countries": 25, "networks": 25, "browsers": 20, "devices": 6, "systems": 8, "sources": 12, "entries": 12, "reasons": 25}
    return {
        **{name: classes(c) for name, c in totals.items()},
        "live": audience(people, blind),
        "mistakes": mistakes(people, *rules),
        "hours": hours,
        **{name: ranked(tables[name], limit) for name, limit in limits.items()},
        "pagesRobots": ranked(tables["pages"], 20, robots)[:20],
        "pagesHuman": ranked(tables["pages"], 20, human)[:20],
        "raw": {
            "events": sum(v["n"] for v in people), "withoutPageview": len(people) - len(seen),
            "repeats": sum(v["repeats"] for v in people), "silent": sum(map(silent, people)),
            "beforeThree": sum(v["first"] < lo + 3 * 3600 for v in people),
        },
    }


def twice(owners, lo):
    """Browsers counted twice because Plausible changes its daily key at 03:00 Moscow time."""
    edge = lo + 3 * 3600
    return sum(any(v["first"] < edge for v in group) and any(v["first"] >= edge for v in group)
               for group in owners.values() if len(group) > 1 and any(v["class"] == HUMAN for v in group))


class Client:
    """Requests of one address and browser string. Most of a day's 130 000 clients ask once."""

    __slots__ = ("total", "hits", "status", "api", "filters", "net", "robot", "odd", "group", "why")

    def __init__(self):
        self.total, self.hits, self.status, self.api, self.filters = 0, (), None, (), ()

    def note(self, name, value):
        """Most clients never need these lists, so an empty one takes no memory."""
        kept = getattr(self, name)
        if kept:
            kept.append(value)
        else:
            setattr(self, name, [value])

    def paths(self):
        return Counter(path for _, path in self.hits)


class Requests:
    """HTTP requests that reached the origin, grouped by client in memory."""

    def __init__(self, lo, spent):
        self.lo, self.spent, self.clients = lo, spent, {}
        self.stored, self.beyond, self.missed = 0, 0, [0] * 24

    def add(self, at, address, method, target, status, agent):
        path, _, query = target.partition("?")
        slot, api = (at - self.lo) // SLOT, path.startswith(API)
        page = not api and method in ("GET", "HEAD") and not path.startswith(SERVICE) and not ASSET.search(path[-6:])
        client = self.clients.get((address, agent))
        if client is None:
            if len(self.clients) >= CLIENTS:
                self.beyond += 1
                self.missed[min(slot // 6, 23)] += page
                return
            client = self.clients[address, agent] = Client()
        client.total += 1
        if status in (403, 429, 503):
            client.status = client.status or {}
            client.status[status] = client.status.get(status, 0) + 1
        if api:
            client.note("api", slot)
        elif page:
            if self.stored >= HITS:
                self.missed[min(slot // 6, 23)] += 1
                return
            self.stored += 1
            client.note("hits", (slot, sys.intern(path[:200])))
            if query and filter_count(query) >= 2:
                client.note("filters", (slot, hash(query)))

    def classify(self, owners, networks):
        by_client = {client: agreed(v["class"] for v in group) for client, group in owners.items()}
        neighbours = defaultdict(set)
        for client, group in owners.items():
            neighbours[client[0]].update(v["class"] for v in group)
        by_address = {address: agreed(names) for address, names in neighbours.items()}
        silent_networks = self.silent_networks(owners, networks)
        for client, c in self.clients.items():
            address, agent = client
            c.net = networks.lookup(address)
            c.odd = odd(self.spent.get(client))
            c.robot = networks.robot(address, agent)
            c.group, c.why = self.verdict(client, c, by_client, by_address, silent_networks)

    def silent_networks(self, owners, networks):
        """Networks that download pages but almost never run the page's own script."""
        seen = defaultdict(Counter)
        for client, c in self.clients.items():
            if c.hits and not networks.robot(*client):
                net = networks.lookup(client[0])
                if net:
                    seen[net[0]]["all"] += 1
                    seen[net[0]]["silent"] += client not in owners
        return {asn for asn, c in seen.items() if c["all"] >= 40 and c["silent"] >= 0.9 * c["all"]}

    @staticmethod
    def verdict(client, c, by_client, by_address, silent_networks):
        if c.robot:
            return (VERIFIED if c.robot[2] else AUTOMATED), "Называет себя роботом"
        if client in by_client:
            return by_client[client], "Посетитель из Plausible"
        remote = c.net and c.net[2] in REMOTE
        crowd = c.net and c.net[0] in silent_networks
        if len(c.hits) >= 60 and len(c.paths()) >= 60 or len(c.filters) >= 60 and len({f for _, f in c.filters}) >= 60:
            return AUTOMATED, "Обход страниц без счётчика"
        # The network alone proves nothing: this client also asked for pages and for nothing a browser needs with them.
        if remote and c.hits and (crowd and c.total == len(c.hits) or c.odd):
            return AUTOMATED, "Дата-центр и чужие заголовки браузера" if c.odd else "Сеть, которая качает страницы без счётчика"
        if c.hits and (crowd or remote or c.odd):
            return SUSPICIOUS, "Чужие заголовки браузера" if c.odd else "Страницы без счётчика"
        if client[0] in by_address:
            return by_address[client[0]], "Тот же адрес, что у посетителя"
        return UNKNOWN, "Мало сигналов"

    def report(self):
        total, pages, status, whys = Counter(), Counter(), defaultdict(Counter), defaultdict(Counter)
        hours = {name: [0] * 24 for name in CLASSES}
        robots, nets, areas, sections = (defaultdict(Counter) for _ in range(4))
        for c in self.clients.values():
            name, count = c.group, len(c.hits)
            total[name] += c.total
            pages[name] += count
            for code, times in (c.status or {}).items():
                status[str(code)][name] += times
            if not count:
                continue
            whys[c.why][name] += count
            if c.robot:
                robots[f"{c.robot[0]}|{c.robot[1]}"][name] += count
            if c.net:
                nets[f"{c.net[1]}|AS{c.net[0]}|{c.net[2]}"][name] += count
            for slot, path in c.hits:
                hours[name][min(slot // 6, 23)] += 1
                areas[path][name] += 1
        internal = sum(len(c.hits) for c in self.clients.values() if c.robot and c.robot[1] == "internal")
        if self.beyond or any(self.missed):
            total[UNKNOWN] += self.beyond
            pages[UNKNOWN] += sum(self.missed)
            hours[UNKNOWN] = [a + b for a, b in zip(hours[UNKNOWN], self.missed)]
        crawl = lambda c: c[AUTOMATED] + c[SUSPICIOUS]
        top = defaultdict(Counter)
        for path, counter in areas.items():
            sections[section(path)].update(counter)
        for path, counter in sorted(areas.items(), key=lambda x: -crawl(x[1]))[:60]:
            top[public_path(path)].update(counter)
        return {
            "requests": classes(total), "pages": classes(pages), "internal": internal, "hours": hours,
            "beyond": max(self.beyond, sum(self.missed)),
            "status": {code: classes(c) for code, c in status.items()},
            "robots": ranked(robots, 25), "networks": ranked(nets, 25, lambda c: crawl(c) or c.total() / 1e6),
            "sections": ranked(sections, 12), "crawled": ranked(top, 25, crawl)[:25], "reasons": ranked(whys, 12),
        }

    def load(self):
        """Seconds of PHP work by class. Cached answers cost nothing and are not here."""
        seconds, count, hours = Counter(), Counter(), {name: [0] * 24 for name in CLASSES}
        nets, robots = defaultdict(Counter), defaultdict(Counter)
        for client, spent in self.spent.items():
            c = self.clients.get(client)
            if not c:
                continue
            name = c.group
            seconds[name] += spent["seconds"]
            count[name] += spent["count"]
            for hour, value in spent["hours"].items():
                hours[name][hour] += value
            if c.robot:
                robots[f"{c.robot[0]}|{c.robot[1]}"][name] += spent["seconds"]
            if c.net:
                nets[f"{c.net[1]}|AS{c.net[0]}|{c.net[2]}"][name] += spent["seconds"]
        whole = lambda rows: [[name, {k: round(v) for k, v in c.items()}] for name, c in rows]
        return {
            "seconds": {k: round(v) for k, v in classes(seconds).items()}, "requests": classes(count),
            "hours": {name: [round(v) for v in row] for name, row in hours.items()},
            "networks": whole(ranked(nets, 15)), "robots": whole(ranked(robots, 15)),
        }

    def sources(self):
        """Single data-centre addresses behind heavy crawling. Provider addresses are never listed."""
        found = {}
        for (address, _), c in self.clients.items():
            if c.group == AUTOMATED and c.net and c.net[2] in REMOTE and c.hits:
                row = found.setdefault(address, {"pages": 0, "limited": 0, "paths": set(), "network": c.net[1], "robot": ""})
                row["pages"] += len(c.hits)
                row["limited"] += sum((c.status or {}).values())
                row["paths"] |= c.paths().keys()
                row["robot"] = c.robot[0] if c.robot else row["robot"]
        rows = sorted(found.items(), key=lambda x: (-x[1]["pages"], x[0]))[:15]
        return [{"address": a, **row, "paths": len(row["paths"])} for a, row in rows if row["pages"] >= 300]

    def rehearsal(self):
        """What each proposed limit would have touched. Nothing is blocked by this."""
        result = {rule: {"requests": Counter(), "clients": Counter()} for rule in RULES}
        groups = {rule: defaultdict(Counter) for rule in RULES}
        for client, c in self.clients.items():
            if c.group == VERIFIED:
                continue
            for slot, _ in c.hits:
                groups["address"][client[0], slot][client] += 1
                if c.net and c.net[2] in REMOTE:
                    groups["network"][c.net[0], slot][client] += 1
            for slot, _ in c.filters:
                groups["filters"][client[0], slot][client] += 1
            for slot in c.api:
                groups["api"][client[0], slot][client] += 1
            if c.net and c.net[2] in REMOTE:
                count = sum(path.startswith(CATALOG) for _, path in c.hits)
                if count:
                    result["check"]["requests"][c.group] += count
                    result["check"]["clients"][c.group] += 1
        for rule, limit in (("address", 60), ("network", 300), ("filters", 20), ("api", 120)):
            touched = set()
            for members in groups[rule].values():
                extra = members.total() - limit
                if extra > 0:
                    touched |= members.keys()
                    for client, count in members.items():
                        result[rule]["requests"][self.clients[client].group] += extra * count / members.total()
            result[rule]["clients"].update(self.clients[c].group for c in touched)
        return {rule: {k: {n: round(x) for n, x in c.items() if round(x)} for k, c in data.items()} for rule, data in result.items()}


def agreed(names):
    """One class for requests that several visitors may have sent. Contradicting visitors leave it open."""
    names = set(names) - {UNKNOWN, VERIFIED}
    if names == {HUMAN}:
        return HUMAN
    if names and HUMAN not in names:
        return SUSPICIOUS if SUSPICIOUS in names else AUTOMATED
    return UNKNOWN


def odd(spent):
    return bool(spent and spent["odd"] >= 0.5 * spent["count"])


def trustworthy(owners, spent):
    """Drop the header signal when it also marks people who act on the page, e.g. after a proxy change."""
    acting = [odd(spent.get(client)) for client, group in owners.items()
              if client in spent and any(v["actions"] for v in group)]
    return len(acting) >= 50 and sum(acting) <= 0.02 * len(acting)


def day_report(day, networks, logs=True):
    """Everything saved about one day. Without logs the network is unknown, so nothing is called automated."""
    lo, hi = bounds(day)
    people = visitors(execute(EVENTS.format(lo=lo, hi=hi)), lo)
    owners, posts, spent, headers = {}, 0, {}, False
    if logs:
        clients = Clients(log_lines(TRACKER, lo, hi))
        posts = clients.posts
        owners = attach(people, clients, networks)
        spent = dynamic(lo, hi)
        headers = trustworthy(owners, spent)
        if not headers:
            for row in spent.values():
                row["odd"] = 0
        for client, group in owners.items():
            for v in group:
                v["odd"] = odd(spent.get(client))
    everyone = list(people.values())
    rules = classify(everyone)
    report = {"day": str(day), "mode": "full" if posts else "plausible", "plausible": audience_report(everyone, rules, lo, not posts)}
    report["plausible"]["ingest"] = dict(execute(INGEST.format(lo=lo, hi=hi)))
    report["quality"] = {
        "networkKnown": round(sum(v["net"] is not None for v in everyone) / max(len(everyone), 1), 4),
        "twice": twice(owners, lo), "newestChrome": rules[2], "headers": headers,
    }
    if posts:
        requests = Requests(lo, spent)
        for at, address, method, target, status, _, agent in log_lines(MAIN, lo, hi):
            if lo <= at < hi:
                requests.add(at, address, method, target, status, agent)
        requests.classify(owners, networks)
        report["http"] = requests.report()
        report["http"]["sources"] = requests.sources()
        report["http"]["rehearsal"] = requests.rehearsal()
        if spent:
            report["load"] = requests.load()
    return report
