from __future__ import annotations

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
        timeout_branch = source.split('elif [[ "$curl_exit" == 28 ]]; then', 1)[1].split("elif", 1)[0]
        self.assertIn('if [[ "$domain" == hs-manacost.ru && "$ip" == 186.246.28.244 ]]; then', timeout_branch)
        self.assertIn("curl_args+=(--connect-timeout 12 --max-time 50)", timeout_branch)


if __name__ == "__main__":
    unittest.main()
