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

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "contracts"))
from wordpress_sources import ROOT, is_source, php_files, source_roots

HERE = Path(__file__).resolve().parent


def git_paths(*args: str) -> set[str]:
    return set(subprocess.check_output(["git", *args], cwd=ROOT, text=True).split("\0")) - {""}


def report(tool: str, flags: list[str], paths: list[Path]) -> dict:
    process = subprocess.run([ROOT / "vendor/bin" / tool, *flags, *paths], cwd=ROOT, capture_output=True, text=True)
    try:
        data = json.loads(process.stdout)
    except ValueError as exc:
        raise ValueError(f"{tool} did not return JSON. {process.stderr[:500]}") from exc
    if data.get("errors"):
        raise ValueError(f"{tool} failed. {data['errors']}")
    messages = data["files"]
    allowed = (0, 1) if tool == "phpstan" else (0, 1, 2, 3)
    if process.returncode not in allowed or (process.returncode and not any(m["messages"] for m in messages.values())):
        raise ValueError(f"{tool} failed with status {process.returncode}. {process.stderr[:500]}")
    return messages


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
        for filename, entry in report(tool, flags, paths).items():
            if not entry["messages"]:
                continue
            path = directory / filename
            lines = path.read_text().splitlines()
            for item in entry["messages"]:
                code = item["identifier"] if tool == "phpstan" else item["source"]
                line = item.get("line") or 0
                message = item["message"].replace(str(directory) + "/", "")
                # Moving a method within its plugin should not create fresh debt.
                source = lines[line - 1].strip() if 0 < line <= len(lines) else ""
                yield (code, message, source), f"{path.relative_to(directory)}:{line}: {code} {message}"


def compare(base: str, plugin: Path, changed: set[str]) -> int:
    current = list(php_files([plugin]))
    relative = plugin.relative_to(ROOT)
    previous = sorted(name for name in git_paths("ls-tree", "-r", "--name-only", "-z", base, "--", str(relative))
                      if is_source(Path(name), relative))
    # Hydrate old blobs together on partial clones. An unreadable base must fail.
    subprocess.run(["git", "diff", "--shortstat", "--no-renames", base, "--", *sorted(changed)],
                   cwd=ROOT, check=True, stdout=subprocess.DEVNULL)
    changed_files = sorted(changed.intersection(current))
    if changed_files:
        check = subprocess.run([HERE / "check-php-structure.py", "--base", base, *changed_files], cwd=ROOT)
        if check.returncode:
            return check.returncode

    print(f"Checking {plugin.name} ({len(current)} PHP files)", flush=True)
    with tempfile.TemporaryDirectory() as work:
        old = Path(work)
        for name in previous:
            before = old / name
            before.parent.mkdir(parents=True, exist_ok=True)
            data = (subprocess.check_output(["git", "show", f"{base}:{name}"], cwd=ROOT)
                    if name in changed else (ROOT / name).read_bytes())
            before.write_bytes(data)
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
    files = git_paths("diff", "--no-renames", "--name-only", "-z", base, "--", "wordpress/plugins")
    files |= git_paths("ls-files", "--others", "--exclude-standard", "-z", "--", "wordpress/plugins")
    result = 0
    for plugin in source_roots()[1:]:
        relative = plugin.relative_to(ROOT)
        changed = {name for name in files if is_source(Path(name), relative)}
        if changed:
            result = max(result, compare(base, plugin, changed))
    return result


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--base", required=True)
    try:
        sys.exit(main(parser.parse_args().base))
    except (OSError, ValueError, KeyError, subprocess.CalledProcessError) as error:
        print(f"Plugin analysis incomplete. {error}", file=sys.stderr)
        sys.exit(2)
