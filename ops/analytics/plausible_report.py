"""Daily Plausible visit and pageview counts for the two Manacost hosts."""

import argparse
import subprocess
from datetime import date, datetime
from zoneinfo import ZoneInfo


def report_query(first: date, last: date) -> str:
    # VersionedCollapsingMergeTree cancels a previous session with sign=-1.
    # Each matching visit contributes exactly one pageview.
    return f"""
SELECT day, raw_visits, suspicious_visits, raw_visits - suspicious_visits AS clean_visits,
       raw_views, suspicious_visits AS suspicious_views, raw_views - suspicious_visits AS clean_views
FROM (
    SELECT toDate(start, 'Europe/Moscow') AS day,
           sum(sign) AS raw_visits,
           sum(CASE WHEN acquisition_channel = 'Direct' AND referrer_source = ''
                         AND screen_size = 'Desktop' AND browser = 'Chrome'
                         AND browser_version IN ('147.0', '148.0', '149.0', '150.0', '151.0')
                         AND is_bounce = 1 AND duration = 0 AND pageviews = 1 AND events = 1
                    THEN sign ELSE 0 END) AS suspicious_visits,
           sum(sign * pageviews) AS raw_views
    FROM plausible_events_db.sessions_v2
    WHERE site_id = 1 AND hostname IN ('hs-manacost.ru', 'hs-manacost.com')
      AND pageviews > 0
      AND toDate(start, 'Europe/Moscow') BETWEEN '{first.isoformat()}' AND '{last.isoformat()}'
    GROUP BY day
    HAVING sum(sign) > 0
)
ORDER BY day
"""


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("first", nargs="?", type=date.fromisoformat,
                        default=datetime.now(ZoneInfo("Europe/Moscow")).date(), help="YYYY-MM-DD (default today, Moscow)")
    parser.add_argument("last", nargs="?", type=date.fromisoformat, help="inclusive YYYY-MM-DD (default first)")
    args = parser.parse_args()
    last = args.last or args.first
    if not 0 <= (last - args.first).days < 366:
        parser.error("Choose 1 to 366 consecutive days in ascending order.")
    return subprocess.run([
        "docker", "exec", "plausible-ce-plausible_events_db-1", "clickhouse-client",
        "--readonly=1", "--max_threads=2", "--max_execution_time=30", "--format=TSVWithNames",
        "--query", report_query(args.first, last),
    ], check=False).returncode


if __name__ == "__main__":
    raise SystemExit(main())
