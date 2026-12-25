"""Hourly run: refresh the open days, compare with Metrica, look for alarms, publish the closed panel."""

import argparse
import contextlib
import html
import json
import os
import re
import subprocess
import tempfile
import time
import urllib.parse
import urllib.request
from collections import Counter
from datetime import date, datetime, timedelta
from pathlib import Path

from . import move
from .aggregate import day_report, fold
from .alerts import evaluate
from .classify import AUTOMATED, SUSPICIOUS
from .collect import MSK, Flood, bounds, since
from .digest import candidates, digest, idle
from .networks import CURATED, FAILURES, Networks

# Raise it when the rules change: days whose logs still exist are counted again.
RULES_VERSION = 2
HISTORY_DAYS, ADDRESS_DAYS, BATCH = 200, 14, 60
METRICA = "https://api-metrika.yandex.net/stat/v1/data"
COUNTER = "28175484"
POSTS = "https://hs-manacost.ru/wp-json/wp/v2/posts"
MODES = Path("/etc/nginx/hs-traffic/mode.conf")
EDGES = ("57.129.183.118",)
LISTS = ("countries", "networks", "browsers", "devices", "systems", "sources", "entries", "reasons", "pagesRobots", "pagesHuman")
HTTP_LISTS = ("robots", "networks", "sections", "crawled", "reasons")


def save(path, text, mode=0o640):
    with tempfile.NamedTemporaryFile("w", dir=path.parent, delete=False, encoding="utf-8") as out:
        out.write(text)
        os.fchmod(out.fileno(), mode)
    os.replace(out.name, path)


def encode(data):
    return json.dumps(data, ensure_ascii=False, separators=(",", ":"), allow_nan=False)


def infrastructure(path):
    site = json.loads(path.read_text(encoding="utf-8"))
    return {site["origin"]["ipv4"], *(edge["ipv4"] for edge in site["edges"]), *EDGES}


def metrica(first, last):
    """Visits, visitors, page views and bounce rate per day, people and robots apart.

    The counter's statistics are public, so no key is needed or stored.
    """
    query = urllib.parse.urlencode({
        "ids": COUNTER, "metrics": "ym:s:visits,ym:s:users,ym:s:pageviews,ym:s:bounceRate",
        "dimensions": "ym:s:date,ym:s:isRobot", "date1": first, "date2": last, "accuracy": "full", "limit": 2000})
    with urllib.request.urlopen(f"{METRICA}?{query}", timeout=30) as response:
        payload = json.loads(response.read(4 << 20))
    days = {}
    for row in payload["data"]:
        day = row["dimensions"][0]["name"]
        visits, users, views, bounce = row["metrics"]
        group = "robots" if row["dimensions"][1].get("id") == "yes" else "people"
        days.setdefault(day, {})[group] = {
            "visits": int(visits), "users": int(users), "pageviews": int(views), "bounce": round(bounce, 1)}
    return days


def due(folder, today, now, start):
    """Days to count in this run, newest first: open ones, then ones never counted. Logs are complete from `start`."""
    plan = []
    for back in range(HISTORY_DAYS + 1):
        day = today - timedelta(days=back)
        path = folder / f"{day}.json"
        saved = json.loads(path.read_text(encoding="utf-8")) if path.exists() else None
        logs = bounds(day)[0] >= start
        if saved and saved["final"] and (saved["rules"] == RULES_VERSION or saved["mode"] == "full" and not logs):
            continue
        plan.append((day, logs, back > 0 and (back > 1 or now.hour >= 1)))
    return plan[:BATCH]


def modes():
    """How each protection rule of nginx works now: off, record or on. Empty when the rules are not installed."""
    try:
        return dict(re.findall(r"\$hs_rule_(\w+) *\{ *default (\w+);", MODES.read_text(encoding="utf-8")))
    except OSError:
        return {}


def names(path, wanted):
    """Titles of articles by address, from the site's public API. Each address is asked about once."""
    try:
        known = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        known = {}
    ask = [p for p in dict.fromkeys(wanted) if p not in known][:60]
    try:
        for start in range(0, len(ask), 20):
            part = ask[start:start + 20]
            query = urllib.parse.urlencode({"slug": ",".join(p.strip("/") for p in part), "per_page": 20, "_fields": "slug,title"})
            request = urllib.request.Request(f"{POSTS}?{query}", headers={"User-Agent": "traffic-report"})
            with urllib.request.urlopen(request, timeout=20) as response:
                found = {f"/{urllib.parse.unquote(row['slug'])}/": row["title"]["rendered"] for row in json.loads(response.read(1 << 20))}
            # What is not an article keeps an empty title and is not asked about again.
            known |= {p: html.unescape(re.sub(r"<[^>]*>", "", found.get(p, "")))[:200] for p in part}
        save(path, encode(known))
    except FAILURES as error:
        print("Titles kept:", type(error).__name__, flush=True)
    return known


def slim(report, keep):
    """The panel needs long lists only for recent days."""
    result = {k: v for k, v in report.items() if k not in ("rules", "final")}
    result["plausible"] = {k: fold(v, keep) if k in LISTS else v for k, v in report["plausible"].items() if k != "remote"}
    if "articles" in result["plausible"]:
        result["plausible"]["articles"] = result["plausible"]["articles"][:2 * keep]
    if "http" in report:
        result["http"] = {k: fold(v, keep) if k in HTTP_LISTS else v for k, v in report["http"].items()}
    return result


def summary(day, report):
    """The strip above the Plausible dashboard. An unfinished day says so."""
    when = day if report["final"] else f"{day}, день ещё не закончен"
    data = report["plausible"]
    robots = data["visitors"][AUTOMATED] + data["visitors"][SUSPICIOUS] + data["visitors"]["verified"]
    share = 100 * robots / max(sum(data["visitors"].values()), 1)
    number = lambda value: f"{value:,}".replace(",", " ")
    live = data["live"]
    return f"""<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Живая аудитория</title>
<style>body{{margin:0;font:14px/1.45 system-ui}}a{{box-sizing:border-box;display:flex;align-items:center;justify-content:space-between;margin:auto;max-width:1110px;padding:12px 16px;gap:8px;flex-wrap:wrap;text-decoration:none;background:#eef2ff;color:#232758;border-radius:10px}}a:hover b{{text-decoration:underline}}a:focus-visible{{outline:3px solid #5248bc;outline-offset:-3px}}small{{font-size:13px}}@media(prefers-color-scheme:dark){{a{{background:#262a40;color:#eff0ff}}}}</style>
<a href="/audience-quality" target="_top"><b>Живая аудитория ↗</b><small>{when} · МСК</small>
<span>Живых посетителей <strong>≈{number(live["middle"])}</strong> ({number(live["low"])}–{number(live["high"])})</span>
<span>Роботы и подозрительные <strong>{share:.0f}%</strong></span></a></html>"""


def unmoved(state, begun=False):
    """Moves the robots out of the main statistics. Returns why that failed: the panel must still get its numbers."""
    try:
        move.robots(state, begun=begun)
    except (RuntimeError, OSError, ValueError, subprocess.SubprocessError) as error:
        print("Robots stay in the main statistics:", error, flush=True)
        return ["Robots stay in the main statistics"]
    return []


def refresh(state, web, own, now=None):
    now = now or datetime.now(MSK)
    today = now.date()
    days, started = state / "days", time.process_time()
    days.mkdir(exist_ok=True)
    networks = Networks(state, own=own)
    # What a broken run has copied and not deleted would be counted twice.
    unmoved(state, begun=True)
    # Days that killed the runs before this one are left out once, so the others still get published.
    marker, broken, failed, verdicts = state / "counting", [], 0, {}
    stuck = set(marker.read_text(encoding="utf-8").split()) if marker.exists() else set()
    for day, logs, final in due(days, today, now, since()):
        if failed == 3:
            break
        if str(day) in stuck:
            broken.append(str(day))
            continue
        marker.write_text(" ".join((*stuck, str(day))), encoding="utf-8")
        try:
            report = day_report(day, networks, logs=logs, verdicts=verdicts)
        except Exception as error:  # noqa: BLE001 - any broken day must not stop the rest; the run still fails below.
            print("Day failed:", day, type(error).__name__, flush=True)
            broken.append(str(day))
            failed += 1
            if final and isinstance(error, Flood):
                # Plausible keeps the events, so this day would fail in every run for months.
                save(days / f"{day}.json", encode({"day": str(day), "mode": "empty", "flood": True, "rules": RULES_VERSION, "final": True}))
            continue
        if not report["plausible"]["raw"]["events"]:
            if final:
                save(days / f"{day}.json", encode({"day": str(day), "mode": "empty", "rules": RULES_VERSION, "final": True}))
            continue
        # A list damaged by hand is reported by the move below, and the panel still gets its numbers.
        with contextlib.suppress(ValueError):
            move.remember(state, verdicts)
        save(days / f"{day}.json", encode({**report, "rules": RULES_VERSION, "final": final}))
    marker.unlink(missing_ok=True)
    # Without a count of every open day some verdicts are old, and a reader could leave with them.
    stayed = [] if broken else unmoved(state)
    reports, closed = {}, []
    for path in sorted(days.glob("*.json")):
        report = json.loads(path.read_text(encoding="utf-8"))
        if report["mode"] == "empty":
            if report.get("flood"):
                closed.append(path.stem)
            continue
        # A single address is kept only while someone may still act on it.
        if date.fromisoformat(path.stem) < today - timedelta(days=ADDRESS_DAYS) and report.get("http", {}).get("sources"):
            report["http"]["sources"] = []
            save(path, encode(report))
        reports[path.stem] = report
    if not reports:
        raise RuntimeError("no traffic data")
    counted = state / "metrica.json"
    try:
        other = json.loads(counted.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        other = {}
    try:
        first = date.fromisoformat(min(reports)) if len(other) < len(reports) else today - timedelta(days=4)
        other.update(metrica(str(first), str(today)))
        save(counted, encode(other))
    except FAILURES as error:
        print("Metrica kept:", type(error).__name__, flush=True)
    for day, report in reports.items():
        if day in other:
            report["metrica"] = other[day]
    rules = modes()
    titles = names(state / "titles.json", (path for day in sorted(reports, reverse=True) for path, _ in reports[day]["plausible"].get("articles", ())))
    alarms = evaluate(reports, now, rules)
    save(state / "alerts.json", encode([*digest(reports, now, titles), *alarms]))
    publish(web, reports, now, {
        "networks": networks.updated, "cpu": round(time.process_time() - started, 1), "alerts": alarms, "broken": sorted({*broken, *closed}),
        "rules": rules, "refuse": CURATED["refuse"], "titles": titles, "candidates": candidates(reports, today), "idle": idle(reports, today)})
    kinds = Counter(r["mode"] for r in reports.values())
    print(f"Published {len(reports)} days {dict(kinds)}, alarms {len(alarms)}, cpu {time.process_time() - started:.1f}s", flush=True)
    if broken:
        stayed.append(f"Not counted: {', '.join(broken)}")
    if stayed:
        raise SystemExit("; ".join(stayed))


def publish(web, reports, now, facts):
    recent = str(now.date() - timedelta(days=31))
    save(web / "data.json", encode({
        "asOf": now.isoformat(timespec="minutes"), **facts,
        "days": {day: slim(report, 25 if day > recent else 8) for day, report in reports.items()}}))
    save(web / "index.html", Path(__file__).with_name("panel.html").read_text(encoding="utf-8"))
    day = max((day for day, report in reports.items() if report["final"]), default=max(reports))
    save(web / "summary.html", summary(day, reports[day]))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--state", type=Path, default=Path("/var/lib/hs-traffic-quality"))
    parser.add_argument("--web", type=Path, default=Path("/var/lib/hs-traffic-quality/web"))
    parser.add_argument("--site", type=Path, default=Path(__file__).resolve().parents[2] / "config/network.json")
    args = parser.parse_args()
    args.web.mkdir(exist_ok=True, mode=0o750)
    with move.alone(args.state):
        refresh(args.state, args.web, infrastructure(args.site))


if __name__ == "__main__":
    main()
