import json
import os
import shutil
import subprocess
import unittest
from pathlib import Path

RENDER_CARD = Path(__file__).resolve().parents[1] / "wordpress/mu-plugins/hs-card-library/render-card.php"

CASES = [
    ["TSC_908", 13, True, 71, 58, 3],
    ["VAC_449", 12, True, 108, 92, 3],
    ["TOY_330", 12, True, 73, 113, 3],
    ["EX1_116", 12, False, 73, 29, 2],
    ["BE_013", 11, True, 135, 0, 2],
    ["CS2_029", 11, False, 20, 133, 2],
]

PHP_RUNNER = r"""
define('ABSPATH', __DIR__ . '/');
require $argv[1];
$cases = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
foreach ($cases as [$id, $n, $stats, $text, $flavor, $expected]) {
    $got = HS_Card_Library_Render_Card::facts_columns($n, $stats, $text, $flavor);
    if ($got !== $expected) {
        fwrite(STDERR, "$id: expected $expected, got $got\n");
        exit(1);
    }
}
"""


class TestCardLibraryFactsColumns(unittest.TestCase):
    def test_six_reference_cards(self) -> None:
        if not shutil.which("php"):
            if os.environ.get("CI"):
                self.fail("php is required in CI")
            self.skipTest("php not installed")

        res = subprocess.run(
            ["php", "-r", PHP_RUNNER, str(RENDER_CARD), json.dumps(CASES)],
            capture_output=True,
            text=True,
        )
        self.assertEqual(res.returncode, 0, res.stderr)


if __name__ == "__main__":
    unittest.main()
