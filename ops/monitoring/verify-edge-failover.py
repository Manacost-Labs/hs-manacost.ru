#!/usr/bin/env python3
"""Exercise the reviewed edge controller in isolation, without credentials or network."""
import hashlib
from pathlib import Path
import sys
import types
from unittest.mock import patch

EXPECTED = "14b82cfc8947a8e1a6733c8b202597cbb89564f7de04e162bbd2e47744131947"
APEX = "hs-manacost.ru"
DIRECT = "direct.hs-manacost.ru"
MOSCOW = "91.198.220.213"
NOVOSIBIRSK = "186.246.28.244"


def verify(path):
    source = path.read_bytes()
    if hashlib.sha256(source).hexdigest() != EXPECTED:
        raise SystemExit("Unexpected controller digest. Review the host version before testing.")
    controller = types.ModuleType("edge_controller")
    exec(compile(source, str(path), "exec"), vars(controller))
    records = [
        {"type": "A", "name": name, "content": ip, "ttl": 60, "proxied": False}
        for name, ip in [(APEX, MOSCOW), (APEX, NOVOSIBIRSK), (DIRECT, NOVOSIBIRSK)]
    ]
    cases = [
        ([MOSCOW, NOVOSIBIRSK], []),
        ([NOVOSIBIRSK], [f"delete unhealthy {APEX} {MOSCOW}"]),
        ([MOSCOW], [f"delete unhealthy {APEX} {NOVOSIBIRSK}"]),
    ]
    with patch.object(controller, "list_dns_records", return_value=records), \
            patch.object(controller, "cf_request", side_effect=AssertionError("unexpected network call")):
        for healthy, expected in cases:
            changes = controller.ensure_dns(healthy, {}, dry_run=True)
            if changes != expected:
                raise SystemExit(f"Unexpected DNS operations for {healthy}: {changes}")
    print("PASS: apex failover preserved and direct remains separate")


if __name__ == "__main__":
    if len(sys.argv) != 2:
        raise SystemExit("Pass a private copy of the edge controller")
    verify(Path(sys.argv[1]))
