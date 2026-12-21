"""Poll the public Hearthstone News feed. Only --run may start a local T3 thread."""
import argparse
import json
import os
import re
import sqlite3
import subprocess
import sys
import time
import uuid
from contextlib import closing
from pathlib import Path
from urllib.error import HTTPError
from urllib.request import HTTPRedirectHandler, build_opener

PROJECT = "/srv/projects/wordpress/hs-manacost.ru"
FEED = "https://hearthstone.blizzard.com/en-us/api/blog/articleList/?page=1&pageSize=12"
TITLE = re.compile(
    r"(?:\[Updated [0-9/.-]{3,12}\] )?(?:Hearthstone )?"
    r"([0-9]{1,3}(?:\.[0-9]{1,3}){1,3}) Patch Notes", re.ASCII | re.I
)
MAX_BYTES = 8 * 1024 * 1024


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def fetch():
    with build_opener(NoRedirect).open(FEED, timeout=15) as response:
        body = response.read(MAX_BYTES + 1)
        if response.status != 200 or len(body) > MAX_BYTES:
            raise ValueError("unexpected response")
        return parse(json.loads(body))


def parse(rows):
    if not isinstance(rows, list) or not 1 <= len(rows) <= 12:
        raise ValueError("invalid feed")
    patches = []
    for row in rows:
        if not isinstance(row, dict) or not isinstance(row.get("title"), str):
            raise ValueError("invalid article")
        if row.get("draft") is not False or row.get("locale") != "en-us":
            continue
        match = TITLE.fullmatch(row["title"].strip())
        communities = row.get("communities")
        if not match or not isinstance(communities, list) or "HEARTHSTONE" not in communities:
            continue
        number, published = row.get("id"), row.get("publish")
        if (type(number) is not int or not 1000000 <= number < 1000000000
                or number != row.get("blogId") or type(published) is not int
                or not 10**12 <= published < 10**13):
            raise ValueError("invalid patch metadata")
        patches.append((published, number, match[1]))
    return sorted(patches)


def preflight(t3):
    subprocess.run([t3, "thread", "list", "--project", PROJECT, "--json"],
                   check=True, timeout=20, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)


def launch(t3, number, version):
    prompt = Path(__file__).with_name("task.md").read_text(encoding="utf-8")
    result = subprocess.run(
        [t3, "thread", "start", "--title", f"Hearthstone {version} · Blizzard {number}",
         "--worktree", "origin/main", PROJECT, "-"],
        input=prompt.format(number=number, version=version), capture_output=True,
        encoding="utf-8", timeout=90, check=True,
    )
    return str(uuid.UUID(result.stdout.strip()))


def process(patches, now, path, t3):
    # Commit the reservation before crossing the non-idempotent process boundary.
    with closing(sqlite3.connect(path, isolation_level=None)) as db:
        db.execute("BEGIN IMMEDIATE")
        db.execute("CREATE TABLE IF NOT EXISTS baseline (started INTEGER NOT NULL)")
        db.execute("""CREATE TABLE IF NOT EXISTS events (
            article INTEGER PRIMARY KEY, version TEXT UNIQUE, status TEXT, thread TEXT)""")
        baseline = db.execute("SELECT started FROM baseline").fetchone()
        if not baseline:
            db.execute("INSERT INTO baseline VALUES (?)", (now,))
            db.executemany("INSERT OR IGNORE INTO events VALUES (?, ?, 'baseline', NULL)",
                           [(n, v) for when, n, v in patches if when <= now])
            db.commit()
            print("baseline established")
            return
        if db.execute("SELECT 1 FROM events WHERE status='unknown'").fetchone():
            raise RuntimeError("check T3 before resuming")
        for when, number, version in patches:
            if not max(baseline[0], now - 86400000) < when <= now:
                continue
            if db.execute("SELECT 1 FROM events WHERE article=? OR version=?",
                          (number, version)).fetchone():
                continue
            preflight(t3)
            db.execute("INSERT INTO events VALUES (?, ?, 'unknown', NULL)", (number, version))
            db.commit()
            thread = launch(t3, number, version)
            db.execute("UPDATE events SET status='started', thread=? WHERE article=?",
                       (thread, number))
            print(f"started Blizzard {number} patch {version} thread {thread}")
            return  # At most one launch per timer tick.
        print("no new patch")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--run", action="store_true")
    parser.add_argument("--t3", type=Path)
    parser.add_argument("--state", type=Path, default=Path.home()/".local/state/hs-patch-news")
    args = parser.parse_args()
    if args.run and not args.t3:
        parser.error("--run requires --t3")
    os.umask(0o077)
    now = time.time_ns() // 1000000
    patches = fetch()
    if not args.run:
        if args.t3:
            preflight(args.t3)
        print(json.dumps(patches))
        return
    args.state.mkdir(parents=True, exist_ok=True)
    process(patches, now, args.state / "journal.db", args.t3)


if __name__ == "__main__":
    try:
        main()
    except HTTPError as exc:
        sys.exit(f"Blizzard HTTP {exc.code}")
    except Exception as exc:
        sys.exit(f"Patch watch failed ({type(exc).__name__}). Check feed, T3 and journal.")
