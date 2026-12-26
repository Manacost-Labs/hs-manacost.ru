#!/usr/bin/env python3
"""Reject new findings in active custom and legacy plugins, one plugin at a time."""
from __future__ import annotations

import argparse
import json
import subprocess
import sys
import tempfile
from collections import Counter
from pathlib import Path

from source_changes import ROOT, Sources, source_roots

HERE = Path(__file__).resolve().parent


def check_counts(summary: dict, **expected: int) -> None:
    for key, count in expected.items():
        if type(summary.get(key)) is not int or summary[key] != count:
            raise ValueError(f"Inconsistent {key} count, expected {count}")


def verify_report(tool: str, data: dict) -> int:
    """A truncated diagnostic list cannot be used as either side of the comparison."""
    if not isinstance(data, dict) or not isinstance(data.get("files"), dict) or not isinstance(data.get("totals"), dict):
        raise ValueError(f"Malformed {tool} report")
    # PHPStan always includes a list for errors not associated with a file.
    if tool == "phpstan" and not isinstance(data.get("errors"), list):
        raise ValueError("Malformed PHPStan error list")
    if data.get("errors"):
        raise ValueError(f"{tool} failed. {data['errors']}")
    errors = warnings = fixable = 0
    for entry in data["files"].values():
        if not isinstance(entry, dict) or not isinstance(entry.get("messages"), list):
            raise ValueError(f"Malformed {tool} file diagnostics")
        messages = entry["messages"]
        if tool == "phpstan":
            check_counts(entry, errors=len(messages))
            errors += len(messages)
        else:
            types = Counter(item["type"] for item in messages)
            if types.keys() - {"ERROR", "WARNING"}:
                raise ValueError("Unknown PHPCS diagnostic type")
            check_counts(entry, errors=types["ERROR"], warnings=types["WARNING"])
            errors += types["ERROR"]
            warnings += types["WARNING"]
            fixable += sum(item.get("fixable") is True for item in messages)
    if tool == "phpstan":
        check_counts(data["totals"], errors=0, file_errors=errors)
    else:
        check_counts(data["totals"], errors=errors, warnings=warnings, fixable=fixable)
    return errors + warnings


def report(tool: str, flags: list[str], paths: list[Path], directory: Path) -> dict:
    process = subprocess.run([ROOT / "vendor/bin" / tool, *flags, *paths], cwd=ROOT, capture_output=True, text=True)
    try:
        data = json.loads(process.stdout)
    except ValueError as exc:
        raise ValueError(f"{tool} did not return JSON. {process.stderr[:500]}") from exc
    count = verify_report(tool, data)
    allowed = (0, 1) if tool == "phpstan" else (0, 1, 2, 3)
    if process.returncode not in allowed or bool(process.returncode) != bool(count):
        raise ValueError(f"{tool} failed with status {process.returncode}. {process.stderr[:500]}")
    # PHPCS includes every requested file, even one with no diagnostics.
    # PHPStan only lists files with findings and can add a trait context.
    if tool == "phpcs":
        reported = {directory / name for name in data["files"]}
        difference = set(paths) ^ reported
        if difference or len(data["files"]) != len(paths):
            example = min(difference) if difference else "duplicate path"
            raise ValueError(f"PHPCS file list differs from the requested sources. Check {example}")
    return data["files"]


def findings(directory: Path, files: list[str]):
    if not files:
        return
    paths = [directory / name for name in files]
    for tool, flags in (
        ("phpstan", ["analyse", "--no-progress", "--memory-limit=2G", "--error-format=json",
                     f"--configuration={HERE / 'phpstan-plugins.neon'}"]),
        ("phpcs", ["-q", "--report=json", "--no-colors", f"--basepath={directory}",
                   f"--standard={HERE / 'phpcs-plugins.xml'}"]),
    ):
        for filename, entry in report(tool, flags, paths, directory).items():
            if not entry["messages"]:
                continue
            # PHPStan reports the consuming class after the source path for trait methods.
            if tool == "phpstan" and filename.endswith(")"):
                filename = filename.rpartition(" (in context of class ")[0] or filename
            path = directory / filename
            lines = path.read_text().splitlines()
            for item in entry["messages"]:
                code = item["identifier"] if tool == "phpstan" else item["source"]
                line = item.get("line") or 0
                message = item["message"].replace(str(directory) + "/", "")
                # Moving a method within its plugin should not create fresh debt.
                source = lines[line - 1].strip() if 0 < line <= len(lines) else ""
                yield (code, message, source), f"{path.relative_to(directory)}:{line}: {code} {message}"


def compare(sources: Sources, plugin: str) -> int:
    current = sorted(name for name in sources.current if name.startswith(plugin + "/"))
    previous = sorted(name for name in sources.previous if name.startswith(plugin + "/"))
    changed_files = sorted(sources.changed.intersection(current))
    if changed_files:
        check = subprocess.run([HERE / "check-php-structure.py", "--base", sources.base, *changed_files], cwd=ROOT)
        if check.returncode < 0:
            raise ValueError(f"{plugin} structure check interrupted by signal {-check.returncode}")
        if check.returncode:
            return check.returncode

    print(f"Checking {plugin} ({len(current)} PHP files)", flush=True)
    with tempfile.TemporaryDirectory() as work:
        old = Path(work)
        for name in previous:
            before = old / name
            before.parent.mkdir(parents=True, exist_ok=True)
            before.write_bytes(sources.before(name))
        known = Counter(key for key, _ in findings(old, previous))
    new = []
    for key, detail in findings(ROOT, current):
        if known[key]:
            known[key] -= 1
        else:
            new.append(detail)
    for detail in new:
        print(detail, file=sys.stderr)
    return int(bool(new))


def main(base: str) -> int:
    sources = Sources(base, source_roots()[1:], (".php",))
    result = 0
    for plugin in sources.roots:
        if any(name.startswith(plugin + "/") for name in sources.changed):
            result = max(result, compare(sources, plugin))
    return result


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--base", required=True)
    try:
        sys.exit(main(parser.parse_args().base))
    except (OSError, ValueError, KeyError, TypeError, subprocess.CalledProcessError) as error:
        print(f"Plugin analysis incomplete. {error}", file=sys.stderr)
        sys.exit(2)
