#!/usr/bin/env python3
"""Build the reviewable contract inventory for project-owned WordPress code."""

from __future__ import annotations

import argparse
import json
import subprocess
import sys
from typing import Any

from wordpress_sources import ROOT, php_files, source_roots

INVENTORY = ROOT / "config/wordpress-contracts.json"


def build_inventory() -> dict[str, Any]:
    contracts: dict[str, list[dict[str, Any]]] = {
        key: []
        for key in (
            "post_meta",
            "options",
            "shortcodes",
            "ajax_actions",
            "rest_routes",
            "cron_hooks",
            "capabilities",
        )
    }
    roots = source_roots()
    extracted = subprocess.run(
        ["php", "ops/contracts/wordpress-calls.php"],
        input=json.dumps(list(php_files(roots))),
        cwd=ROOT, text=True, stdout=subprocess.PIPE, check=True,
    )
    for line in extracted.stdout.splitlines():
        kind, entry = json.loads(line)
        contracts[kind].append(entry)

    for entries in contracts.values():
        unique = {
            (entry["name"], entry["api"], entry["file"], entry["line"]): entry
            for entry in entries
        }
        entries[:] = sorted(
            unique.values(),
            key=lambda item: (item["name"], item["file"], item["line"], item["api"]),
        )

    return {
        "schema_version": 1,
        "scope": {
            "description": "Project-owned MU plugins and active custom/legacy plugins only",
            "source_roots": sorted(root.relative_to(ROOT).as_posix() for root in roots),
            "dynamic_contracts": "Expressions that cannot be resolved statically require an explicit integration test.",
        },
        "contracts": contracts,
    }


def main() -> int:
    parser = argparse.ArgumentParser()
    group = parser.add_mutually_exclusive_group(required=True)
    group.add_argument("--write", action="store_true")
    group.add_argument("--check", action="store_true")
    args = parser.parse_args()
    rendered = json.dumps(build_inventory(), ensure_ascii=False, indent=2) + "\n"
    if args.write:
        INVENTORY.write_text(rendered, encoding="utf-8")
        return 0
    if not INVENTORY.is_file() or INVENTORY.read_text(encoding="utf-8") != rendered:
        print("WordPress contract inventory is stale. Run: make contracts", file=sys.stderr)
        return 1
    print("WordPress contracts: current")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
