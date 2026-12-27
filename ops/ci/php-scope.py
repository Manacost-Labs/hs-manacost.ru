#!/usr/bin/env python3
"""Tell a pull request to main how much PHP analysis its own changes need.

The base commit already passed the full analysis: main, the nightly run and
every pull request that changes PHP run it on the exact tree they merge.
Files the PHP tools never read therefore cannot change their verdict.

none     nothing the PHP tools read has changed
changed  analyse the code, check the syntax of the changed files only
full     anything unknown: tool settings, workflows, removed or renamed files
"""
from pathlib import PurePosixPath
import subprocess
import sys

UNREAD = {".avif", ".conf", ".css", ".gif", ".jpeg", ".jpg", ".js", ".md", ".mjs", ".png", ".py", ".sh",
          ".svg", ".webp", ".woff2"}
# Snapshots for other checks. The rest of config/ includes tool settings.
UNREAD_CONFIG = {"config/change-impact-map.json", "config/wordpress-contracts.json"}


def javascript(path):
    return (path.endswith((".js", ".mjs")) and
            path.startswith(("wordpress/mu-plugins/", "wordpress/plugins/", "services/reader/", "services/articles-mcp/")))


def unread(path):
    if path in UNREAD_CONFIG:
        return True
    if javascript(path) or path in {
        "ops/ci/php-scope.py", "ops/contracts/wordpress_sources.py",
        "tests/test_project_architecture.py",  # Includes the installed-tool check run only by quality-changed.
    }:
        return False
    if path.startswith(("ops/code-quality/", "tests/phpunit/")):
        return False
    suffix = PurePosixPath(path).suffix
    return suffix in UNREAD or suffix == ".json" and path.startswith(("tests/", "wordpress/mu-plugins/"))


def scope(changes):
    if not changes or any(status not in ("A", "M") for status, _ in changes):
        return "full"
    analysed = [path for _, path in changes if not unread(path)]
    if not analysed:
        return "none"
    if all(javascript(path) or path.endswith(".php") and path.startswith(("tests/", "wordpress/")) for path in analysed):
        return "changed"
    return "full"


def main(base):
    fields = subprocess.check_output(
        ["git", "diff", "--name-status", "--no-renames", "-z", base, "HEAD", "--"], text=True).split("\0")[:-1]
    return scope(list(zip(fields[::2], fields[1::2])))


if __name__ == "__main__":
    print(main(sys.argv[1]))
