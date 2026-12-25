#!/usr/bin/env python3
"""Run `npm audit --audit-level=high` where it has something to say.

npm first asks the registry which locked versions have advisories. Their severity alone
decides its exit code. Then it downloads the history of every affected package to suggest
updates, which took 40 seconds for services/web-v2. Ask the same question directly. A severe
advisory, an unusual lock file or a doubtful answer leaves the verdict to npm itself.
"""

import http.client
import json
import subprocess
import sys
import urllib.request
from pathlib import Path

ADVISORIES = "https://registry.npmjs.org/-/npm/v1/security/advisories/bulk"
BELOW_HIGH = {"info", "low", "moderate"}


def locked_versions(service):
    lock = json.loads((Path(service) / "package-lock.json").read_text(encoding="utf-8"))
    if lock["lockfileVersion"] not in (2, 3):
        raise ValueError("unknown lock file version")
    packages = {}
    for path, entry in lock["packages"].items():
        if not path:
            continue  # The service itself.
        _, folder, name = path.rpartition("node_modules/")
        if not folder or entry.get("link") or not isinstance(entry["version"], str):
            raise ValueError(f"{path} is not a package from the registry")
        packages.setdefault(entry.get("name", name), set()).add(entry["version"])
    if not packages:
        raise ValueError("no locked packages")
    return {name: sorted(versions) for name, versions in packages.items()}


def advisories(packages):
    request = urllib.request.Request(ADVISORIES, json.dumps(packages).encode(),
                                     {"Content-Type": "application/json", "Accept": "application/json"})
    with urllib.request.urlopen(request, timeout=10) as response:
        found = json.load(response)
    if not isinstance(found, dict) or not found.keys() <= packages.keys():
        raise ValueError("unknown answer of the registry")
    return [(name, item["severity"], item["url"]) for name, items in found.items() for item in items]


def audit(service):
    try:
        found = advisories(locked_versions(service))
        severe = [name for name, severity, _ in found if severity not in BELOW_HIGH]
        reason = f"severe advisories for {', '.join(sorted(set(severe)))}" if severe else ""
    except (OSError, http.client.HTTPException, ValueError, KeyError, TypeError, AttributeError) as error:
        reason = f"no clear answer ({type(error).__name__}: {error})"
    if not reason:
        for name, severity, url in found:
            print(f"{service}: {severity} {name} {url}")
        print(f"{service}: no high or critical advisories.", flush=True)
        return 0
    print(f"{service}: {reason}. Asking npm.", flush=True)
    return subprocess.run(["npm", "audit", "--prefix", service, "--package-lock-only", "--audit-level=high"]).returncode


if __name__ == "__main__":
    if not sys.argv[1:]:
        sys.exit("Usage: npm-audit.py <service directory>...")
    # Every service, also after a failure. The exit code of a killed npm is negative.
    sys.exit(any([audit(service) for service in sys.argv[1:]]))
