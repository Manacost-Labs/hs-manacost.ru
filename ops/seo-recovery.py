#!/usr/bin/env python3
"""Aggregate two normalized Search Console exports or a redacted status log, entirely offline."""
import argparse
import csv
import json
import math
import re
import sys
from collections import Counter, defaultdict
from datetime import date

GROUPS = {
    "brand": re.compile(r"манакост|manacost|мана кост|mana cost"),
    "decks": re.compile(r"^(колоды хс|хс колоды|топ колоды хс|колоды хартстоун|хартстоун колоды)$"),
    "meta": re.compile(r"^(мета хс|хс мета)$"),
    "bg": re.compile(r"(сборк|билд).*(сражени|бг)|(сражени|бг).*(сборк|билд)"),
}
PUBLIC = {
    "/", "/0-1/", "/random-v-hearthstone/random-hearthstone-2/", "/hearthstone-top-decks/",
    "/battleground/games/", "/battleground/heroes/", "/battleground-meta/", "/arena/class-tier-list/",
    "/sitemap.xml", "/sitemap_index.xml", "/sitemap-bg-games.xml", "/robots.txt",
}
PUBLIC.update(f"/hearthstone-top-decks/{slug}/" for slug in (
    "death-knight", "oxotnik-na-demonov", "druid", "oxotnik", "mag", "paladin",
    "zhrec", "razbojnik", "shaman", "chernoknizhnik", "voin",
))


def read_search(source):
    metrics = defaultdict(Counter)
    for row in csv.DictReader(source):
        key = tuple(row[name].strip().casefold() for name in ("query", "device", "country"))
        clicks, impressions = int(row["clicks"]), int(row["impressions"])
        if not all(key) or not 0 <= clicks <= impressions:
            raise ValueError
        if not impressions:
            continue
        position = float(row["position"])
        if not math.isfinite(position) or position < 1:
            raise ValueError
        metrics[key].update(clicks=clicks, impressions=impressions, weighted=position * impressions)
    return metrics


def totals(metrics, keys):
    clicks = sum(metrics[k]["clicks"] for k in keys)
    impressions = sum(metrics[k]["impressions"] for k in keys)
    positions = sum(metrics[k]["weighted"] for k in keys)
    return dict(clicks=clicks, impressions=impressions, ctr=clicks / impressions if impressions else None,
                position=positions / impressions if impressions else None)


def compare(before, after, pattern=None):
    a, b = [{key for key in data if not pattern or pattern.search(key[0])} for data in (before, after)]
    ctr_effect = impression_effect = 0.0
    for key in a & b:
        x, y = before[key], after[key]
        i, j = x["impressions"], y["impressions"]
        cx, cy = x["clicks"] / i, y["clicks"] / j
        ctr_effect += (cy - cx) * (i + j) / 2
        impression_effect += (j - i) * (cx + cy) / 2
    first, last = totals(before, a), totals(after, b)
    return dict(before=first, after=last, delta=last["clicks"] - first["clicks"], matched=len(a & b),
                new=len(b - a), lost=len(a - b), new_clicks=totals(after, b - a)["clicks"],
                lost_clicks=totals(before, a - b)["clicks"], ctr_effect=round(ctr_effect, 6),
                impression_effect=round(impression_effect, 6))


def status_report(source):
    counts = Counter()
    for row in csv.DictReader(source):
        path = row["path"].split("?", 1)[0]
        if path not in PUBLIC:
            continue
        day = date.fromisoformat(row["day"]).isoformat()
        status, layer = int(row["status"]), row["layer"]
        if not 100 <= status <= 599 or layer not in {"edge", "proxy", "origin", "unknown"}:
            raise ValueError
        counts[day, path, status, layer] += 1
    return [dict(day=d, path=p, status=s, layer=l, count=count)
            for (d, p, s, l), count in sorted(counts.items())]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest="command", required=True)
    file_type = argparse.FileType("r", encoding="utf-8-sig")
    search = commands.add_parser("search")
    search.add_argument("before", type=file_type)
    search.add_argument("after", type=file_type)
    commands.add_parser("status").add_argument("log", type=file_type)
    try:
        args = parser.parse_args()
        if args.command == "status":
            result = status_report(args.log)
        else:
            before, after = read_search(args.before), read_search(args.after)
            if not before or not after:
                raise ValueError
            result = {"all": compare(before, after)}
            result.update({name: compare(before, after, pattern) for name, pattern in GROUPS.items()})
    except (ValueError, KeyError, TypeError, AttributeError, csv.Error):
        parser.error("Invalid CSV. Check fields and numbers against docs/runbooks/seo-recovery.md.")
    json.dump(result, sys.stdout, ensure_ascii=False, indent=2, allow_nan=False)
    print()


if __name__ == "__main__":
    main()
