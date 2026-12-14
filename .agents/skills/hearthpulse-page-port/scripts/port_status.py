#!/usr/bin/env python3
"""Show what is left to port from HearthPulse and check the backlog against the code.

Read-only: reads the backlog JSON, the HearthPulse route inventory and repository files.
Exit status 1 means the backlog is inconsistent (a ported route without evidence in code,
an unknown status, or an indexable HearthPulse route missing from the backlog).
"""

from __future__ import annotations

import argparse
import json
import sys
from pathlib import Path

SKILL_DIR = Path(__file__).resolve().parents[1]
REPO_ROOT = SKILL_DIR.parents[2]
DEFAULT_BACKLOG = SKILL_DIR / "references/port-backlog.json"
DEFAULT_INVENTORY = Path("/srv/projects/web/HeartPulse/config/public-route-inventory.json")
STATUSES = ("ported", "candidate", "needs-owner", "skip")


def normalize(route: str) -> str:
    route = route.strip()
    return route if route == "/" else route.rstrip("/")


def load_inventory(path: Path) -> list[dict]:
    data = json.loads(path.read_text(encoding="utf-8"))
    routes = data.get("routes")
    if not isinstance(routes, list):
        raise ValueError(f"{path}: routes must be a list")
    return routes


def check(backlog: dict, inventory: list[dict] | None, repo_root: Path) -> tuple[list[str], list[dict]]:
    """Return (errors, rows) for the backlog."""
    errors: list[str] = []
    rows: list[dict] = []
    seen: set[str] = set()
    for entry in backlog.get("routes", []):
        hp = normalize(str(entry.get("hp", "")))
        status = entry.get("status")
        if not hp:
            errors.append("backlog entry without hp route")
            continue
        if hp in seen:
            errors.append(f"{hp}: duplicate backlog entry")
        seen.add(hp)
        if status not in STATUSES:
            errors.append(f"{hp}: unknown status {status!r}")
            continue
        if status == "candidate" and not isinstance(entry.get("priority"), int):
            errors.append(f"{hp}: candidate needs an integer priority")
        if status == "needs-owner" and not entry.get("note"):
            errors.append(f"{hp}: needs-owner needs a note with the open decision")
        if status == "ported":
            evidence = entry.get("evidence") or {}
            file = repo_root / str(evidence.get("file", ""))
            needle = str(evidence.get("contains", ""))
            if not evidence.get("file") or not needle:
                errors.append(f"{hp}: ported without evidence file/contains")
            elif not file.is_file():
                errors.append(f"{hp}: evidence file missing: {evidence['file']}")
            elif needle not in file.read_text(encoding="utf-8", errors="replace"):
                errors.append(f"{hp}: {evidence['file']} does not contain {needle}")
        rows.append({**entry, "hp": hp})

    if inventory is not None:
        for route in inventory:
            pattern = normalize(str(route.get("pattern", "")))
            if pattern and pattern not in seen:
                policy = str(route.get("indexPolicy", ""))
                level = "missing indexable route" if policy == "index" else "missing route"
                errors.append(f"{pattern}: {level} in backlog ({policy})")
    return errors, rows


def render(rows: list[dict]) -> str:
    order = {status: index for index, status in enumerate(("candidate", "needs-owner", "ported", "skip"))}
    rows = sorted(rows, key=lambda row: (order[row["status"]], row.get("priority", 99), row["hp"]))
    lines = []
    for row in rows:
        priority = str(row.get("priority", "")).rjust(2)
        target = row.get("target", "")
        note = row.get("note", "")
        lines.append(f"{row['status']:<11} {priority}  {row['hp']:<44} {target:<34} {note}".rstrip())
    return "\n".join(lines)


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--backlog", type=Path, default=DEFAULT_BACKLOG)
    parser.add_argument("--inventory", type=Path, default=DEFAULT_INVENTORY,
                        help="HearthPulse config/public-route-inventory.json")
    parser.add_argument("--repo", type=Path, default=REPO_ROOT)
    parser.add_argument("--status", choices=STATUSES, help="show only this status")
    parser.add_argument("--json", action="store_true", help="machine-readable output")
    args = parser.parse_args(argv)

    backlog = json.loads(args.backlog.read_text(encoding="utf-8"))
    inventory = None
    if args.inventory.is_file():
        inventory = load_inventory(args.inventory)
    else:
        print(f"warning: inventory not found, coverage not checked: {args.inventory}", file=sys.stderr)

    errors, rows = check(backlog, inventory, args.repo)
    if args.status:
        rows = [row for row in rows if row["status"] == args.status]
    if args.json:
        print(json.dumps({"errors": errors, "routes": rows}, ensure_ascii=False, indent=2))
    else:
        print(render(rows))
        counts = {status: sum(1 for row in rows if row["status"] == status) for status in STATUSES}
        print("\n" + ", ".join(f"{status}: {count}" for status, count in counts.items()))
        for error in errors:
            print(f"ERROR {error}", file=sys.stderr)
    return 1 if errors else 0


if __name__ == "__main__":
    sys.exit(main())
