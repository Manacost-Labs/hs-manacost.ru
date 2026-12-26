#!/usr/bin/env python3
"""Prevent new dependency cycles and long duplicate PHP or JavaScript blocks."""
from __future__ import annotations

import argparse
import json
import subprocess
import sys
from collections import Counter, defaultdict, deque
from graphlib import CycleError, TopologicalSorter

from source_changes import ROOT, Sources, source_roots

# Count substantive lines, ignoring comment-only lines and indentation.
BLOCK = 20


def blocks(path: str, code: str):
    language = "php" if path.endswith(".php") else "js"
    window = deque(maxlen=BLOCK)
    for number, line in enumerate(code.splitlines(), 1):
        line = line.strip()
        if not line or line.startswith(("//", "/*", "* ", "*/")):
            continue
        window.append((number, line))
        if len(window) == BLOCK:
            text = "\n".join(part for _, part in window)
            if len(text) >= 450:
                yield (language, text), (path, window[0][0])


def duplicates(sources: Sources):
    # Only new or edited blocks can increase the number of copies. Match them
    # against both unchanged and deleted code to allow an ordinary file move.
    locations = defaultdict(list)
    for path in sorted(sources.current & sources.changed):
        for key, location in blocks(path, (ROOT / path).read_text()):
            locations[key].append(location)
    removed = Counter()
    for path in sources.previous & sources.changed:
        for key, _ in blocks(path, sources.before(path).decode()):
            if key in locations:
                removed[key] += 1
    for path in sorted(sources.current - sources.changed):
        for key, location in blocks(path, (ROOT / path).read_text()):
            if key in locations:
                locations[key].append(location)
                removed[key] += 1

    reported = set()
    for key, copies in locations.items():
        if len(copies) <= max(1, removed[key]):
            continue
        (a, first), (b, second) = copies[:2]
        if (a, b) not in reported:
            yield f"{a}:{first}: duplicate {BLOCK}-line block also at {b}:{second}"
            reported.add((a, b))


def module(path: str) -> str:
    parts = path.split("/")
    if parts[1] == "plugins":
        return "plugins/" + parts[2]
    return "mu/" + parts[2].removesuffix(".php")


def references(files):
    records = "".join(json.dumps([path, code], ensure_ascii=False) + "\n" for path, code in files)
    if not records:
        return {}
    output = subprocess.check_output(["php", "ops/code-quality/wordpress-dependencies.php"],
                                     input=records, cwd=ROOT, text=True)
    return {path: (defines, uses, fallbacks)
            for path, defines, uses, fallbacks in map(json.loads, output.splitlines())}


def edges(files):
    owners = defaultdict(set)
    for path, (definitions, _, _) in files.items():
        for symbol in definitions:
            owners[symbol].add(module(path))
    graph = {}
    for path, (_, uses, fallbacks) in files.items():
        caller = module(path)
        for symbol, line in uses.items():
            if symbol not in owners:
                symbol = fallbacks.get(symbol, symbol)
            matches = owners.get(symbol, ())
            if len(matches) == 1 and caller not in matches:
                graph[caller, next(iter(matches))] = f"{path}:{line} ({symbol})"
    return graph


def cycles(sources: Sources):
    if not any(path.endswith(".php") for path in sources.changed):
        return
    files = references((path, (ROOT / path).read_text()) for path in sorted(sources.current)
                       if path.endswith(".php") and path.startswith("wordpress/"))
    links = edges(files)
    print(f"Static PHP dependencies: {len(files)} files, {len(links)} module edges.")
    graph = TopologicalSorter()
    for caller, dependency in links:
        graph.add(dependency, caller)
    try:
        graph.prepare()
    except CycleError as error:
        chain = error.args[1]
        yield "Dependency cycle: " + " → ".join(chain)
        for pair in zip(chain, chain[1:]):
            yield links[pair]


def main(base: str) -> int:
    roots = source_roots() + [ROOT / "services" / name for name in ("reader", "articles-mcp")]
    sources = Sources(base, roots, (".php", ".js", ".mjs"))
    failures = [*cycles(sources), *duplicates(sources)]
    for message in failures:
        print(message, file=sys.stderr)
    return int(bool(failures))


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--base", required=True)
    try:
        sys.exit(main(parser.parse_args().base))
    except (OSError, ValueError, subprocess.CalledProcessError) as error:
        print(f"Architecture analysis incomplete. {error}", file=sys.stderr)
        sys.exit(2)
