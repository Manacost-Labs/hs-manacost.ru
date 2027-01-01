"""Daily Plausible counts. Use --by-host to separate the main site and moved robots.

The legacy raw, clean and conservative series combine both sites and hosts.
Their Direct filters do not remove moved Organic Search visits.
"""

import argparse
import subprocess
from datetime import date, datetime, timedelta
from zoneinfo import ZoneInfo


def report_query(first: date, last: date, *, breakdown: bool = False, by_host: bool = False) -> str:
    # VersionedCollapsingMergeTree cancels a previous session with sign=-1.
    sessions = f"""FROM plausible_events_db.sessions_v2
        WHERE site_id IN (1, 8) AND hostname IN ('hs-manacost.ru', 'hs-manacost.com')
          AND pageviews > 0
          AND toDate(start, 'Europe/Moscow') BETWEEN '{first.isoformat()}' AND '{last.isoformat()}'"""
    if by_host:
        # docs/operations/traffic-quality.md: these are processing periods,
        # not claims that every robot was identified or has already moved.
        return f"""
SELECT day, hostname,
       CASE WHEN day < '2026-12-18' THEN 'unsplit'
            WHEN day < '2026-12-25' THEN 'backfill' ELSE 'hourly' END AS classification,
       sum(CASE WHEN site_id = 1 THEN sign ELSE 0 END) AS main_visits,
       sum(CASE WHEN site_id = 8 THEN sign ELSE 0 END) AS robot_visits,
       sum(sign) AS all_visits,
       sum(CASE WHEN site_id = 1 THEN views ELSE 0 END) AS main_views,
       sum(CASE WHEN site_id = 8 THEN views ELSE 0 END) AS robot_views,
       sum(views) AS all_views,
       sum(CASE WHEN site_id = 1 THEN organic ELSE 0 END) AS main_organic_visits,
       sum(CASE WHEN site_id = 8 THEN organic ELSE 0 END) AS robot_organic_visits,
       sum(organic) AS all_organic_visits
FROM (
    SELECT toDate(start, 'Europe/Moscow') AS day, hostname, site_id, sign, sign * pageviews AS views,
           CASE WHEN acquisition_channel = 'Organic Search' THEN sign ELSE 0 END AS organic
    {sessions}
)
GROUP BY day, hostname
HAVING sum(sign) > 0
ORDER BY day, hostname
"""
    # Each matching visit contributes exactly one pageview.
    extra = """,
       strong_visits, suspicious_visits - strong_visits AS ambiguous_visits,
       catalog_visits - strong_visits AS other_chrome_catalog_visits,
       raw_visits - strong_visits AS conservative_visits,
       raw_views - strong_visits AS conservative_views""" if breakdown else ""
    return f"""
SELECT day, raw_visits, suspicious_visits, raw_visits - suspicious_visits AS clean_visits,
       raw_views, suspicious_visits AS suspicious_views, raw_views - suspicious_visits AS clean_views{extra}
FROM (
    SELECT day, sum(sign) AS raw_visits, sum(sign * pageviews) AS raw_views,
           sum(CASE WHEN candidate AND known_version THEN sign ELSE 0 END) AS suspicious_visits,
           sum(CASE WHEN candidate AND catalog AND known_version THEN sign ELSE 0 END) AS strong_visits,
           sum(CASE WHEN candidate AND catalog THEN sign ELSE 0 END) AS catalog_visits
    FROM (
        SELECT toDate(start, 'Europe/Moscow') AS day, sign, pageviews,
               acquisition_channel = 'Direct' AND referrer_source = ''
                   AND screen_size = 'Desktop' AND browser = 'Chrome'
                   AND is_bounce = 1 AND duration = 0 AND pageviews = 1 AND events = 1 AS candidate,
               browser_version IN ('147.0', '148.0', '149.0', '150.0', '151.0') AS known_version,
               entry_page LIKE '/battleground/_%' OR entry_page LIKE '/library/_%'
                   OR entry_page LIKE '/deck/_%' OR entry_page LIKE '/archetypes/_%'
                   OR entry_page LIKE '/arena/_%' AS catalog
        {sessions}
    )
    GROUP BY day
    HAVING sum(sign) > 0
)
ORDER BY day
"""


def main(argv=None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("first", nargs="?", type=date.fromisoformat, help="YYYY-MM-DD (default today, Moscow)")
    parser.add_argument("last", nargs="?", type=date.fromisoformat, help="inclusive YYYY-MM-DD (default first)")
    parser.add_argument("--recent", type=int, metavar="N", help="last N complete Moscow days (1–366)")
    output = parser.add_mutually_exclusive_group()
    output.add_argument("--breakdown", action="store_true", help="append catalog signals and conservative counts")
    output.add_argument("--by-host", action="store_true", help=(
        "show visits, views and Organic Search visits per host for main (1), robots (8) and all. "
        "One-time backfill from 2026-12-18, hourly classification from 2026-12-25."))
    args = parser.parse_args(argv)
    today = datetime.now(ZoneInfo("Europe/Moscow")).date()
    if args.recent is not None:
        if args.first or not 1 <= args.recent <= 366:
            parser.error("--recent requires 1 to 366 days and no explicit dates.")
        first = today - timedelta(days=args.recent)
        last = today - timedelta(days=1)
    else:
        first = args.first or today
        last = args.last or first
    if not 0 <= (last - first).days < 366:
        parser.error("Choose 1 to 366 consecutive days in ascending order.")
    return subprocess.run([
        "docker", "exec", "plausible-ce-plausible_events_db-1", "clickhouse-client",
        "--readonly=1", "--max_threads=2", "--max_execution_time=30", "--format=TSVWithNames",
        "--query", report_query(first, last, breakdown=args.breakdown, by_host=args.by_host),
    ], check=False).returncode


if __name__ == "__main__":
    raise SystemExit(main())
