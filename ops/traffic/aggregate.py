"""Turn one Moscow day into counts that can be stored and shown. No visitor survives this file."""

import re
from array import array
from collections import Counter, defaultdict
from heapq import nlargest

from .classify import AUTOMATED, CLASSES, HUMAN, SUSPICIOUS, UNKNOWN, VERIFIED, classify, filter_count, silent, verdict
from .collect import (CARRIED, CLIENTS, EVENTS, INGEST, MAIN, POSTS, TRACKER, Clients, Downloads, attach, bounds, dynamic, execute, guarded,
                      log_lines, visitors)
from .networks import REMOTE, TRUSTED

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
ARTICLE = re.compile(r"/[^/]+/")
PRIVATE = re.compile(r"[0-9]{7}|^/(?:author|user|wp-|profile|account|search|login|preview)|[@?&=%]")
DAY = 86400
# More page requests than this are only counted, so a flood can't exhaust memory. The heaviest day had 720 000.
HITS = 1_500_000
ARTICLES = 40


def section(path):
    if path in ("", "/"):
        return "Главная"
    path = path.rstrip("/") + "/"
    return next((name for prefix, name in SECTIONS if path.startswith(prefix)), "Статьи и другие страницы")


def public_path(path):
    """A page address safe to store, or its section when the address could name a person."""
    path = path.split("?", 1)[0]
    return path if len(path) <= 120 and not PRIVATE.search(path) else f"… {section(path)}"


def article(path):
    """A page of the site's root, where articles live."""
    return ARTICLE.fullmatch(path) and section(path) == "Статьи и другие страницы" and public_path(path) == path


def classes(counter=None):
    counter = counter or {}
    return {name: counter.get(name, 0) for name in CLASSES}


def ranked(table, limit, weight=None):
    """[[name, {class: count}]], largest first, the tail folded into one row."""
    weight = weight or (lambda c: sum(c.values()))
    rows = sorted(table.items(), key=lambda x: (-weight(x[1]), str(x[0])))
    return fold([[name, {k: v for k, v in c.items() if v}] for name, c in rows], limit)


def fold(rows, keep):
    """The first rows, the ones with most people and the rest in one, so that the sum stays the same."""
    people = {id(row) for row in nlargest(keep, rows, key=lambda row: row[1].get(HUMAN, 0)) if row[1].get(HUMAN)}
    result, rest = [], Counter()
    for i, row in enumerate(rows):
        if row[0] != "Остальные" and (i < keep or id(row) in people):
            result.append(row)
        else:
            rest.update(row[1])
    return result + ([["Остальные", dict(rest)]] if rest.total() else [])


# Without logs a visitor's network is unknown and part of the robots looks alive.
# Six whole days counted both ways, 18-23 December 2026, give the correction (median).
BLIND_LOW, BLIND_MIDDLE = 0.93, 1.12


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
    articles = defaultdict(lambda: [0, 0, 0, 0])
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
        for path, views in Counter(path for _, path in v["pages"] if article(path)).items():
            # Live visitors, their views, how many of them reached the end, everybody.
            articles[path] = [a + b for a, b in zip(articles[path], (1, views, path in v["finished"], 1) if name == HUMAN else (0, 0, 0, 1))]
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
        "articles": sorted(([path, row] for path, row in articles.items() if row[0]), key=lambda x: (-x[1][0], x[0]))[:ARTICLES],
        # Every data-centre network, not only the largest: the list of refused networks grows from here.
        "remote": [[name, dict(c)] for name, c in sorted(tables["networks"].items()) if name.endswith(tuple(f"|{kind}" for kind in REMOTE))],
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

    def note(self, name, second, what=0):
        """Second of the day and a page or query number packed into one integer. Unused lists take no memory."""
        kept = getattr(self, name)
        if kept:
            kept.append(what * DAY + second)
        else:
            setattr(self, name, array("Q", (what * DAY + second,)))

    def pages(self):
        return {hit // DAY for hit in self.hits}


class Requests:
    """HTTP requests that reached the origin, grouped by client in memory."""

    def __init__(self, lo, spent):
        self.lo, self.spent, self.clients, self.numbers = lo, spent, {}, {}
        self.stored, self.beyond, self.missed = 0, 0, [0] * 24

    def add(self, at, address, method, target, status, agent):
        path, _, query = target.partition("?")
        second, api = min(int(at - self.lo), DAY - 1), path.startswith(API)
        page = not api and method in ("GET", "HEAD") and not path.startswith(SERVICE) and not ASSET.search(path[-6:])
        client = self.clients.get((address, agent))
        if client is None:
            if len(self.clients) >= CLIENTS:
                self.beyond += 1
                self.missed[second // 3600] += page
                return
            client = self.clients[address, agent] = Client()
        client.total += 1
        if status in (403, 429, 503):
            client.status = client.status or {}
            client.status[status] = client.status.get(status, 0) + 1
        if api:
            client.note("api", second)
        elif page:
            if self.stored >= HITS:
                self.missed[second // 3600] += 1
                return
            self.stored += 1
            client.note("hits", second, self.numbers.setdefault(path[:200], len(self.numbers)))
            if query and filter_count(query) >= 2:
                client.note("filters", second, hash(query) & 0xFFFFFFFFFFF)

    def classify(self, owners, networks):
        by_client = {client: agreed(v["class"] for v in group) for client, group in owners.items()}
        by_address = defaultdict(set)
        for client, group in owners.items():
            by_address[client[0]].update(v["class"] for v in group)
        for (address, agent), c in self.clients.items():
            c.net = networks.lookup(address)
            c.robot = networks.robot(address, agent)
            c.odd = odd(self.spent.get((address, agent)))
        silent_groups = self.silent_groups(owners)
        for client, c in self.clients.items():
            c.group, c.why = self.verdict(client, c, by_client, by_address, silent_groups)

    def silent_groups(self, owners):
        """Networks and browser strings whose clients download pages but almost never run the page's own script."""
        seen, quiet = Counter(), Counter()
        for client, c in self.clients.items():
            if c.hits and not c.robot:
                for key in (c.net and c.net[0], client[1]):
                    seen[key] += 1
                    quiet[key] += client not in owners
        return {key for key, count in seen.items() if key is not None and count >= 40 and quiet[key] >= 0.9 * count}

    @staticmethod
    def verdict(client, c, by_client, by_address, silent_groups):
        address, agent = client
        if c.robot:
            return (VERIFIED if c.robot[2] else AUTOMATED), "Называет себя роботом"
        if client in by_client:
            return by_client[client], "Посетитель из Plausible"
        remote = c.net and c.net[2] in REMOTE
        crowd = c.net and c.net[0] in silent_groups
        if len(c.hits) >= 60 and len(c.pages()) >= 60 or len(c.filters) >= 60 and len({f // DAY for f in c.filters}) >= 60:
            return AUTOMATED, "Обход страниц без счётчика"
        # A provider is one fact. The second is its own: headers that don't fit the browser, or a browser
        # string whose clients everywhere skip the page's script.
        if remote and c.hits and c.odd:
            return AUTOMATED, "Дата-центр и чужие заголовки браузера"
        if remote and c.hits and crowd and agent in silent_groups:
            return AUTOMATED, "Сеть и браузер, которые качают страницы без счётчика"
        if c.hits and (crowd or remote or c.odd):
            return SUSPICIOUS, "Чужие заголовки браузера" if c.odd else "Страницы без счётчика"
        if address in by_address:
            return beside(by_address[address]), "Тот же адрес, что у посетителя"
        return UNKNOWN, "Мало сигналов"

    def report(self):
        total, pages, status, whys = Counter(), Counter(), defaultdict(Counter), defaultdict(Counter)
        hours = {name: [0] * 24 for name in CLASSES}
        robots, nets, sections, top = (defaultdict(Counter) for _ in range(4))
        views = {name: array("I", bytes(4 * len(self.numbers))) for name in CLASSES}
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
            for hit in c.hits:
                hours[name][hit % DAY // 3600] += 1
                views[name][hit // DAY] += 1
        internal = sum(len(c.hits) for c in self.clients.values() if c.robot and c.robot[1] == "internal")
        search = sum((c.status or {}).get(429, 0) for c in self.clients.values() if c.robot and c.robot[2] and c.robot[1] in ("search", "answers"))
        if self.beyond or any(self.missed):
            total[UNKNOWN] += self.beyond
            pages[UNKNOWN] += sum(self.missed)
            hours[UNKNOWN] = [a + b for a, b in zip(hours[UNKNOWN], self.missed)]
        crawl = lambda c: c[AUTOMATED] + c[SUSPICIOUS]
        most = set(nlargest(60, range(len(self.numbers)), key=lambda i: (views[AUTOMATED][i] + views[SUSPICIOUS][i], -i)))
        for path, i in self.numbers.items():
            counts = {name: views[name][i] for name in CLASSES}
            sections[section(path)].update(counts)
            if i in most:
                top[public_path(path)].update(counts)
        return {
            "requests": classes(total), "pages": classes(pages), "internal": internal, "searchLimited": search, "hours": hours,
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
            name = c.group if c else UNKNOWN
            seconds[name] += spent["seconds"]
            count[name] += spent["count"]
            for hour, value in spent["hours"].items():
                hours[name][hour] += value
            if c and c.robot:
                robots[f"{c.robot[0]}|{c.robot[1]}"][name] += spent["seconds"]
            if c and c.net:
                nets[f"{c.net[1]}|AS{c.net[0]}|{c.net[2]}"][name] += spent["seconds"]
        whole = lambda rows: [[name, {k: round(v) for k, v in c.items()}] for name, c in rows]
        return {
            "seconds": {k: round(v) for k, v in classes(seconds).items()}, "requests": classes(count),
            "hours": {name: [round(v) for v in row] for name, row in hours.items()},
            "networks": whole(ranked(nets, 15)), "robots": whole(ranked(robots, 15)),
        }

    def sources(self):
        """Single data-centre addresses behind heavy crawling. Provider addresses are never listed."""
        heavy = lambda c: c.group == AUTOMATED and c.net and c.net[2] in REMOTE and c.hits
        count = Counter()
        for (address, _), c in self.clients.items():
            if heavy(c):
                count[address] += len(c.hits)
        rows = {address: {"address": address, "pages": pages, "limited": 0, "paths": set(), "network": "", "robot": ""}
                for address, pages in sorted(count.items(), key=lambda x: (-x[1], x[0]))[:15] if pages >= 300}
        for (address, _), c in self.clients.items():
            if address in rows and heavy(c):
                row = rows[address]
                row["limited"] += sum((c.status or {}).values())
                row["paths"] |= c.pages()
                row["network"], row["robot"] = c.net[1], c.robot[0] if c.robot else row["robot"]
        return [{**row, "paths": len(row["paths"])} for row in rows.values()]

    def guard(self, rows):
        """Whom the refusal rules have met, by class."""
        requests, refused, clients, nets, readers, appeals, trusted = Counter(), Counter(), Counter(), defaultdict(Counter), Counter(), 0, 0
        for client, rules in rows.items():
            c = self.clients.get(client)
            name = c.group if c else UNKNOWN
            clients[name] += 1
            appeals += any(appealed for _, _, appealed in rules.values())
            for network, (count, denied, _) in rules.items():
                # These are never to be refused. Robots that train models are verified too, but not exempt.
                trusted += denied if c and c.robot and c.robot[2] and c.robot[1] in TRUSTED else 0
                requests[name] += count
                refused[name] += denied
                nets[network][name] += count
                readers[network] += name == HUMAN
        return {"requests": classes(requests), "refused": classes(refused), "clients": classes(clients), "networks": nets,
                "readers": {k: v for k, v in readers.items() if v}, "appeals": appeals, "trusted": trusted}

    def rehearsal(self):
        """What each proposed limit would have touched. Nothing is blocked by this."""
        # The rules know these robots by address. Robots that train models get no exemption.
        judged = [(client[0], c) for client, c in self.clients.items() if not (c.robot and c.robot[2] and c.robot[1] in (*TRUSTED, "internal"))]
        remote = lambda c: c.net and c.net[2] in REMOTE
        catalog = {i for path, i in self.numbers.items() if path.startswith(CATALOG)}
        check = {"requests": Counter(), "clients": Counter()}
        for _, c in judged:
            count = sum(hit // DAY in catalog for hit in c.hits) if remote(c) else 0
            if count:
                check["requests"][c.group] += count
                check["clients"][c.group] += 1
        rules = {
            "address": self.limited(((address, c, c.hits) for address, c in judged), 60),
            "network": self.limited(((c.net[0], c, c.hits) for _, c in judged if remote(c)), 300),
            "filters": self.limited(((address, c, c.filters) for address, c in judged), 20),
            "api": self.limited(((address, c, c.api) for address, c in judged), 120),
            "check": check}
        return {rule: {k: dict(c) for k, c in data.items()} for rule, data in rules.items()}

    @staticmethod
    def limited(rows, limit):
        """Requests nginx would refuse to one address or network, by the formula of its limit_req.

        Nine tenths of the limit may come at once, as in ops/nginx. The rest is spread over ten minutes.
        """
        groups, burst, rate = defaultdict(list), 0.9 * limit, limit / 600
        for key, c, hits in rows:
            if hits:
                groups[key].append((c.group, hits))
        requests, clients = Counter(), Counter()
        for members in groups.values():
            if sum(len(hits) for _, hits in members) <= burst:
                continue
            excess, last, touched = -1, 0, set()
            for second, i in sorted((hit % DAY, i) for i, (_, hits) in enumerate(members) for hit in hits):
                now = max(excess - rate * (second - last), -1) + 1
                if now > burst:
                    requests[members[i][0]] += 1
                    touched.add(i)
                else:
                    excess, last = now, second
            clients.update(members[i][0] for i in touched)
        return {"requests": requests, "clients": clients}


def agreed(names):
    """One class for requests that several visitors may have sent. Contradicting visitors leave it open."""
    names = set(names) - {UNKNOWN, VERIFIED}
    if names == {HUMAN}:
        return HUMAN
    if names and HUMAN not in names:
        return SUSPICIOUS if SUSPICIOUS in names else AUTOMATED
    return UNKNOWN


def beside(names):
    """A neighbour behind one address is not proof: at most a doubt, and only when everyone there is a robot."""
    if HUMAN in names and names <= {HUMAN, UNKNOWN}:
        return HUMAN
    return SUSPICIOUS if names <= {AUTOMATED, SUSPICIOUS} else UNKNOWN


def odd(spent):
    return bool(spent and spent["odd"] >= 0.5 * spent["count"])


def trustworthy(owners, spent):
    """Drop the header signal when it also marks people who act on the page, e.g. after a proxy change."""
    acting = [odd(spent.get(client)) for client, group in owners.items()
              if client in spent and any(v["actions"] for v in group)]
    return len(acting) >= 50 and sum(acting) <= 0.02 * len(acting)


def day_report(day, networks, logs=True, verdicts=None):
    """Everything saved about one day. Without logs the network is unknown, so nothing is called automated.

    `verdicts` learns of every visit whether it is a proven robot's: move.py takes those out of the main statistics."""
    lo, hi = bounds(day)
    people = visitors(execute(EVENTS.format(lo=lo, hi=hi)), lo)
    owners, posts, spent, headers = {}, 0, {}, False
    if logs:
        clients = Clients(log_lines(TRACKER, lo, hi))
        posts = clients.posts
        owners = attach(people, clients, networks)
        del clients  # The largest table of the join is not needed for the requests.
        spent = dynamic(lo, hi)
        headers = trustworthy(owners, spent)
        if not headers:
            for row in spent.values():
                row["odd"] = 0
        for client, group in owners.items():
            for v in group:
                v["odd"] = odd(spent.get(client))
    if posts:
        requests, downloads = Requests(lo, spent), Downloads(owners)
        for at, address, method, target, status, _, agent in log_lines(MAIN, lo, hi):
            if lo <= at < hi:
                requests.add(at, address, method, target, status, agent)
                if method == "GET" and status < 400:
                    downloads.add(at, address, target)
        downloads.mark(networks)
        del downloads
    everyone = list(people.values())
    rules = classify(everyone)
    if verdicts is not None and posts:
        # A visit over midnight is called a robot's by the day it began in. The next day may only take that back: it sees
        # less, and goes on counting after the first one is closed.
        carried = {visit for visit, in execute(CARRIED.format(lo=lo, hi=hi))}
        for v in everyone:
            robot = v["class"] in (AUTOMATED, VERIFIED)
            verdicts.update((visit, robot and verdicts.get(visit, True)) for visit in v["visits"] if not robot or visit not in carried)
    report = {"day": str(day), "mode": "full" if posts else "plausible", "plausible": audience_report(everyone, rules, lo, not posts)}
    report["plausible"]["ingest"] = dict(execute(INGEST.format(lo=lo, hi=hi)))
    report["quality"] = {
        "networkKnown": round(sum(v["net"] is not None for v in everyone) / max(len(everyone), 1), 4),
        "twice": twice(owners, lo), "newestChrome": rules[2], "headers": headers, "trackerCut": posts > POSTS,
    }
    if posts:
        requests.classify(owners, networks)
        report["http"] = requests.report()
        report["http"]["sources"] = requests.sources()
        report["http"]["rehearsal"] = requests.rehearsal()
        if spent:
            report["load"] = requests.load()
        if rule := guarded(lo, hi):
            report["guard"] = requests.guard(rule)
    return report
