"""Explainable class of one visitor for one Moscow day.

Every visitor gets points with a written reason. A robot verdict needs two
independent kinds of evidence: country, a short visit, a missing click, a VPN,
Linux or a single page never add up to one on their own.
"""

import re
from collections import Counter, defaultdict

HUMAN, VERIFIED, AUTOMATED, SUSPICIOUS, UNKNOWN = "human", "verified", "automated", "suspicious", "unknown"
CLASSES = (HUMAN, VERIFIED, AUTOMATED, SUSPICIOUS, UNKNOWN)
ACTIONS = frozenset((
    "deck_copy_success", "deck_copy_error", "bg_filter_apply", "meta_to_deck", "archive_tool_click",
    "cover_click", "vip_cta_click", "Outbound Link: Click", "Job Apply",
))
AUTOMATED_AT, SUSPICIOUS_AT = 70, 40
# A group is judged only when it is large and almost nobody in it does anything
# but open one page. Among Russian providers 3-6 % of visitors look like that.
GROUP_MIN, GROUP_SILENT = 40, 0.90
# Whole networks can be judged harder: a hundred visitors, and all but three
# in a hundred behave as one.
CROWD_MIN, CROWD_SILENT = 100, 0.97
# One or two people a day arrive straight at a page with three filters. Many
# different ones within an hour from one browser version are a script. A link
# shared by an editor is one address, however many readers follow it.
WAVE_MIN, WAVE_SURE, WAVE_SHARE = 10, 30, 0.6
# The scripts seen so far pretend to read for less than fifty seconds.
PATIENT = 60
BROWSERS = frozenset(("Chrome", "Microsoft Edge", "Opera", "Firefox", "Safari", "Mobile App"))


def silent(v):
    """Opened pages and sent nothing else: no reading time, scroll or action."""
    return v["pv"] > 0 and v["n"] == v["pv"]


def version(v):
    return int(v["version"]) if v["version"].isdigit() else 0


def groups(visitors):
    """Points for groups whose members almost all behave as one, and the waves of one hour."""
    keys = defaultdict(Counter)
    waves = defaultdict(Counter)
    landings = defaultdict(set)
    for v in visitors:
        if not v["pv"]:
            continue
        for name in memberships(v):
            keys[name]["all"] += 1
            keys[name]["silent"] += silent(v)
        waves[wave(v)]["all"] += v["net"] is not None
        if v["filters"] >= 3:
            waves[wave(v)]["deep"] += 1
            landings[wave(v)].add(v["landing"])
    flagged = {}
    for k, c in keys.items():
        share = c["silent"] / c["all"]
        if k[0] in ("net", "netprofile") and c["all"] >= CROWD_MIN and share >= CROWD_SILENT:
            flagged[k] = 45
        elif c["all"] >= GROUP_MIN and share >= GROUP_SILENT:
            flagged[k] = 35
    return flagged, {k: (len(landings[k]), c["deep"] >= WAVE_SHARE * c["all"])
                     for k, c in waves.items() if len(landings[k]) >= WAVE_MIN}


def memberships(v):
    if v["net"]:
        yield "net", v["net"][0]
        yield "netprofile", v["net"][0], v["os"], v["browser"]
    yield "profile", v["country"], v["os"], v["browser"], v["version"]
    yield "country", v["country"], v["os"], v["browser"]


def wave(v):
    return v["os"], v["browser"], v["version"], v["hour"]


def rush(pages):
    """Twelve different pages within thirty seconds: nobody reads like that."""
    return any(b[0] - a[0] <= 30 and len({p for _, p in pages[i:i + 12]}) >= 10
               for i, (a, b) in enumerate(zip(pages, pages[11:])))


def metronome(pages):
    """Eight or more page views at nearly equal intervals."""
    gaps = [b[0] - a[0] for a, b in zip(pages, pages[1:])]
    if len(gaps) < 8 or len({p for _, p in pages}) < 8:
        return False
    mean = sum(gaps) / len(gaps)
    return mean >= 2 and (sum((g - mean) ** 2 for g in gaps) / len(gaps)) ** 0.5 < 0.15 * mean


def score(v, flagged, waves, newest):
    """[(points, kind of evidence, reason)]; a kind of "" never counts as proof."""
    found = []
    add = lambda points, family, reason: found.append((points, family, reason))
    quiet = silent(v)
    net = v["net"]
    if net and net[2] in ("hosting", "proxy"):
        add(25, "network", "Сеть дата-центра или прокси")
    crowd = {k[0]: flagged[k] for k in memberships(v) if k in flagged}
    alike = max((points for name, points in crowd.items() if name != "net"), default=0)
    if alike and quiet:
        # Sharing a provider is the same fact as the provider itself. Only a crowd with the
        # same country, system and browser is separate evidence.
        add(alike, "group" if crowd.keys() & {"profile", "country"} else "network", "Группа одинаковых визитов без действий")
    elif "net" in crowd:
        add(20, "network", "Сеть, откуда идут одинаковые визиты")
    different, mostly = waves.get(wave(v), (0, False))
    surge = different and (v["filters"] >= 3 or mostly and v["entry"].startswith("/library/"))
    if v["filters"] >= 3:
        add(20, "landing", "Вход сразу на редкое сочетание фильтров")
    if surge:
        add(50 if different >= WAVE_SURE else 35, "group", "Волна разных редких входов за час")
    if v["split"]:
        add(30, "split", "Страницу скачал один адрес, а счётчик отправил другой")
    if rush(v["pages"]):
        add(45, "pace", "Больше 10 разных страниц за 30 секунд")
    if metronome(v["pages"]):
        add(30, "pace", "Просмотры через равные промежутки")
    if v["pv"] >= 20 and quiet:
        add(35, "pace", "Больше 20 страниц и ни одного действия")
    if "Headless" in v["browser"]:
        add(40, "browser", "Браузер без окна")
    elif v["browser"] == "Chrome" and v["os"] in ("Windows", "Mac", "GNU/Linux") and quiet:
        if version(v) > newest + 1:
            add(30, "browser", "Несуществующая версия браузера")
        elif 0 < version(v) <= newest - 8:
            add(15, "browser", "Давно не обновлявшийся браузер")
    if v["odd"]:
        add(25, "browser", "Заголовки не подходят заявленному браузеру")
    if quiet:
        add(5, "", "Только просмотр, без других событий")
    if v["actions"]:
        add(-60, "", "Действие на странице")
    elif v["read"] or v["seconds"] >= PATIENT:
        add(-25, "", "Чтение")
    elif surge and different >= WAVE_SURE:
        pass  # The wave of 21 December scrolled and waited up to 48 seconds.
    elif v["seconds"] >= 10 or v["scroll"] >= 25:
        add(-15, "", "Время на странице или прокрутка")
    return found


def verdict(v, flagged, waves, newest):
    """(class, score, reasons)."""
    if v["robot"]:
        name, _, genuine = v["robot"]
        return (VERIFIED, 100, [name]) if genuine else (AUTOMATED, 100, ["Сам называет себя программой: " + name])
    found = score(v, flagged, waves, newest)
    points = max(0, min(100, sum(p for p, _, _ in found)))
    proof = {family for p, family, _ in found if p > 0 and family}
    reasons = [reason for p, _, reason in sorted(found, key=lambda x: -x[0]) if p > 0]
    if points >= AUTOMATED_AT and len(proof) >= 2:
        return AUTOMATED, points, reasons
    if points >= SUSPICIOUS_AT:
        return SUSPICIOUS, points, reasons
    if v["actions"]:
        return HUMAN, points, ["Действие на странице"]
    # Reading time alone convinces only outside data centres: scripts imitate it.
    if (v["read"] or v["seconds"] >= 5) and "network" not in proof:
        return HUMAN, points, ["Чтение от 5 секунд"]
    return UNKNOWN, points, reasons or ["Мало сигналов"]


def newest_chrome(visitors):
    """Current stable release, taken from visitors who do something on the page."""
    seen = Counter(version(v) for v in visitors
                   if v["browser"] == "Chrome" and not silent(v) and version(v))
    return seen.most_common(1)[0][0] if seen else 0


def classify(visitors):
    flagged, waves = groups(v for v in visitors if not v["robot"])
    # Keep these waves separate from library traffic, even with the same browser and hour.
    rankings = defaultdict(set)
    for v in visitors:
        if v.get("rank_landing") and not v["robot"]:
            rankings[wave(v), v["entry"]].add(v["rank_landing"])
    newest = newest_chrome(visitors)
    for v in visitors:
        if v.get("rank_landing") and not v["robot"] and len(rankings[wave(v), v["entry"]]) >= WAVE_SURE:
            v["class"], v["score"], v["reasons"] = AUTOMATED, 70, [
                "Массовый перебор фильтров рейтингов или меты за час", "Только короткие прямые просмотры с фильтрами"]
        else:
            v["class"], v["score"], v["reasons"] = verdict(v, flagged, waves, newest)
    return flagged, waves, newest


FILTERS = re.compile(r"(?:^|&)(?:class|cost|rarity|set|type|race|spell|keyword|format|rank|sort|page|tier)(?:\[\]|%5[Bb]%5[Dd])?=[^&]")


def filter_count(query):
    return len(FILTERS.findall(query))
