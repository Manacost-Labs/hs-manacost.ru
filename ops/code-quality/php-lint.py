#!/usr/bin/env python3
"""Check the syntax of the PHP files named on stdin, separated by NUL.

PHP before 8.3 lints only the first file it is given, so each file needs its
own process. The answer depends on the PHP build, its settings and the bytes of
the file, nothing else. Remember the accepted bytes and lint only the rest.
"""
import argparse
from concurrent.futures import ThreadPoolExecutor
import hashlib
import os
from pathlib import Path
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
STORE = ROOT / ".artifacts/php-lint"
# Extensions matter too: a file may not redeclare what they already define.
BUILD = """$e = get_loaded_extensions(); sort($e);
echo json_encode([PHP_VERSION, PHP_SAPI, ini_get_all(null, false), array_map(fn($x) => [$x, phpversion($x)], $e)],
    JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);"""


def build():
    settings = subprocess.run(["php", "-r", BUILD], stdout=subprocess.PIPE, check=True).stdout
    return hashlib.sha256(settings).hexdigest()


def accepted(current):
    """Read contents this very build has accepted. A damaged store counts as empty."""
    try:
        first, *known = STORE.read_text(encoding="ascii").splitlines()
    except (OSError, ValueError):
        return set()
    return set(known) if first == current else set()


def remember(current, known):
    STORE.parent.mkdir(parents=True, exist_ok=True)
    draft = STORE.with_name(f"{STORE.name}.{os.getpid()}")
    draft.write_text("\n".join([current, *sorted(known)]) + "\n", encoding="ascii")
    draft.replace(STORE)


def lint(path):
    result = subprocess.run(["php", "-l", path], stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
    return result.returncode == 0, result.stdout.decode(errors="replace")


def main(paths, jobs):
    current = build()
    known = accepted(current)
    digests = {path: hashlib.sha256(Path(path).read_bytes()).hexdigest() for path in paths}
    # The same bytes give the same answer. Lint one copy of each.
    pending = {digest: path for path, digest in digests.items() if digest not in known}
    failed = 0
    with ThreadPoolExecutor(jobs) as pool:
        for digest, (passed, output) in zip(pending, pool.map(lint, pending.values())):
            if passed:
                known.add(digest)
            else:
                failed += 1
                print(output.strip(), file=sys.stderr)
    remember(current, known)
    if failed:
        print(f"PHP syntax: {failed} broken file(s)", file=sys.stderr)
        return 1
    print(f"PHP syntax: {len(pending)} new of {len(digests)} files checked")
    return 0


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--jobs", type=int, default=os.cpu_count() or 1)
    names = [os.fsdecode(name) for name in sys.stdin.buffer.read().split(b"\0") if name]
    sys.exit(main(names, max(1, parser.parse_args().jobs)))
