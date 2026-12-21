#!/usr/bin/env python3
"""Validate a redacted pre-publication evidence manifest."""

from __future__ import annotations

import argparse
import json
from pathlib import Path
from typing import Any

BASELINE_CHECKS = {
    "editor_save_revision",
    "rendered_content",
    "media_s3",
    "seo_hosts",
    "mobile_accessibility",
    "ads_analytics",
    "cache_delivery",
    "rollback",
}
VALID_STATES = {"pass", "fail", "not_applicable"}


def has_text(value: object) -> bool:
    return isinstance(value, str) and bool(value.strip())


def evaluate(manifest: object) -> dict[str, Any]:
    if not isinstance(manifest, dict):
        return {"result": "BLOCKED", "errors": ["manifest must be an object"]}
    errors: list[str] = []
    checks = manifest.get("checks")
    if not has_text(manifest.get("subject")):
        errors.append("subject is required")
    if not has_text(manifest.get("target")):
        errors.append("target is required")
    if not isinstance(checks, dict):
        return {"result": "BLOCKED", "errors": [*errors, "checks must be an object"]}

    for check_id in sorted(BASELINE_CHECKS - checks.keys()):
        errors.append(f"missing baseline check: {check_id}")

    blocking_failure = False
    notes = False
    for check_id, check in checks.items():
        if not isinstance(check, dict):
            errors.append(f"{check_id}: check must be an object")
            blocking_failure = True
            continue
        status = check.get("status")
        blocking = check.get("blocking", True)
        if not isinstance(blocking, bool) or (check_id in BASELINE_CHECKS and not blocking):
            errors.append(f"{check_id}: blocking must be boolean and true for baseline checks")
        if not isinstance(status, str) or status not in VALID_STATES:
            errors.append(f"{check_id}: invalid status")
            blocking_failure = True
        if not has_text(check.get("evidence")):
            errors.append(f"{check_id}: evidence is required")
            blocking_failure = True
        if status == "not_applicable" and not has_text(check.get("reason")):
            errors.append(f"{check_id}: not_applicable requires reason")
            blocking_failure = True
        if status == "fail":
            if blocking:
                blocking_failure = True
            else:
                notes = True

    rollback = manifest.get("rollback")
    if not isinstance(rollback, dict):
        errors.append("rollback must be an object")
        blocking_failure = True
    else:
        revision = rollback.get("revision")
        if not has_text(revision) and not (type(revision) is int and revision > 0):
            errors.append("rollback.revision is required")
            blocking_failure = True
        commit = rollback.get("commit")
        if not isinstance(commit, str) or len(commit) != 40 or any(char not in "0123456789abcdef" for char in commit.lower()):
            errors.append("rollback.commit must be a full 40-character Git SHA")
            blocking_failure = True

    if errors or blocking_failure:
        result = "BLOCKED"
    elif notes:
        result = "READY_WITH_NOTES"
    else:
        result = "READY"
    return {"result": result, "errors": errors}


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("manifest", type=Path)
    args = parser.parse_args()
    try:
        result = evaluate(json.loads(args.manifest.read_text(encoding="utf-8")))
    except (OSError, ValueError):
        result = {"result": "BLOCKED", "errors": ["cannot read JSON evidence"]}
    print(json.dumps(result, ensure_ascii=False, indent=2))
    return 0 if result["result"] != "BLOCKED" else 1


if __name__ == "__main__":
    raise SystemExit(main())
