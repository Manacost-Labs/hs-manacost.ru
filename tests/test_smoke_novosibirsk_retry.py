from __future__ import annotations

import shlex
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
SMOKE_SH = ROOT / "ops/smoke-check.sh"


class SmokeNovosibirskRetryTest(unittest.TestCase):
    def test_only_the_production_novosibirsk_timeout_retry_gets_a_longer_budget(self) -> None:
        completed = subprocess.run(["bash", "-n", str(SMOKE_SH)], capture_output=True, text=True, check=False)
        self.assertEqual(completed.returncode, 0, completed.stderr)
        source = SMOKE_SH.read_text(encoding="utf-8")
        # Load the real request function without running the live domain checks.
        functions, marker, _ = source.partition('if [[ "$mode" == ci ||')
        self.assertTrue(marker)
        probe = functions + r"""
sleep() { :; }
curl() {
  printf '%q ' "$@" >> "$temporary_directory/calls"
  echo >> "$temporary_directory/calls"
  if [[ ! -e "$temporary_directory/first" ]]; then
    touch "$temporary_directory/first"
    return 28
  fi
  printf 200
}
request "$2" "$3" /_proxy_health 200 >/dev/null
cat "$temporary_directory/calls"
"""
        for domain, ip, retry in (
            ("hs-manacost.ru", "186.246.28.244", ("12", "50")),
            ("hs-manacost.com", "186.246.28.244", ("7", "25")),
            ("hs-manacost.ru", "91.198.220.213", ("7", "25")),
            ("hs-manacost.ru", "151.80.21.140", ("7", "25")),
        ):
            with self.subTest(domain=domain, ip=ip):
                result = subprocess.run(
                    ["bash", "-s", "--", "production", domain, ip],
                    input=probe, capture_output=True, text=True, timeout=5,
                )
                self.assertEqual(result.returncode, 0, result.stderr)
                calls = [shlex.split(line) for line in result.stdout.splitlines()]
                self.assertEqual(len(calls), 2)
                for args, expected in zip(calls, [("7", "25"), retry]):
                    # curl uses the last occurrence of each timeout.
                    options = dict(zip(args, args[1:]))
                    self.assertEqual((options["--connect-timeout"], options["--max-time"]), expected)


if __name__ == "__main__":
    unittest.main()
