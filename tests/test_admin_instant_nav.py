"""Admin instant navigation: only side-effect-free admin screens are prefetched on hover."""
from __future__ import annotations

import json
import shutil
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PHP_BINARY = shutil.which("php") or "/usr/bin/php"


class AdminInstantNavTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        completed = subprocess.run(
            [PHP_BINARY, "tests/fixtures/admin-instant-nav.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=30, check=False,
        )
        assert completed.returncode == 0, completed.stdout + completed.stderr
        cls.result = json.loads(completed.stdout)

    def rule(self) -> dict:
        (rule,) = self.result["rules"]["prefetch"]
        return rule

    def test_prefetch_on_hover_only(self) -> None:
        self.assertEqual(["prefetch"], list(self.result["rules"]))
        self.assertEqual("moderate", self.rule()["eagerness"])
        self.assertEqual("document", self.rule()["source"])

    def test_only_side_effect_free_screens(self) -> None:
        safe, unsafe = self.rule()["where"]["and"]
        patterns = [item["href_matches"] for item in safe["or"]]
        self.assertIn("/wp-admin/edit.php*", patterns)
        self.assertIn("/wp-admin/upload.php*", patterns)
        # post.php locks the article for others and could show stale text; post-new.php creates a draft.
        for pattern in patterns:
            self.assertNotRegex(pattern, r"post(-new)?\.php|admin\.php|admin-ajax|admin-post|customize|update")
        selector = unsafe["not"]["selector_matches"]
        for part in ('a[href*="_wpnonce"]', 'a[href*="action="]', 'a[href*="logout"]', "a[target]", "a[download]", ".submitdelete"):
            self.assertIn(part, selector)

    def test_printed_as_speculation_rules_for_logged_in_users(self) -> None:
        printed = self.result["printed"]
        self.assertTrue(printed.startswith('<script type="speculationrules">{"prefetch"'), printed[:80])
        self.assertIn('"/wp-admin/edit.php*"', printed)
        self.assertEqual("", self.result["anonymous"])


if __name__ == "__main__":
    unittest.main()
