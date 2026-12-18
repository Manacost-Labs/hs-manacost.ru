import math
import re
import shutil
import subprocess
import unittest
from pathlib import Path

RENDER_CARD = Path(__file__).resolve().parents[1] / "wordpress/mu-plugins/hs-card-library/render-card.php"

CASES = [
    ("TSC_908", 13, True, 71, 58, 3),
    ("VAC_449", 12, True, 108, 92, 3),
    ("TOY_330", 12, True, 73, 113, 3),
    ("EX1_116", 12, False, 73, 29, 2),
    ("BE_013", 11, True, 135, 0, 2),
    ("CS2_029", 11, False, 20, 133, 2),
]

PHP_RUNNER = r"""
define('ABSPATH', __DIR__ . '/');
require $argv[1];
$cases = [
    ['TSC_908', 13, true,  71,  58, 3],
    ['VAC_449', 12, true, 108,  92, 3],
    ['TOY_330', 12, true,  73, 113, 3],
    ['EX1_116', 12, false, 73,  29, 2],
    ['BE_013',  11, true, 135,   0, 2],
    ['CS2_029', 11, false, 20, 133, 2],
];
foreach ($cases as [$id, $n, $stats, $text, $flavor, $expected]) {
    $got = HS_Card_Library_Render_Card::facts_columns($n, $stats, $text, $flavor);
    if ($got !== $expected) {
        fwrite(STDERR, "$id: expected $expected, got $got\n");
        exit(1);
    }
}
"""


def _read_php_const(src: str, name: str) -> int:
    m = re.search(rf"\${name}\s*=\s*(-?\d+)\s*;", src)
    assert m, f"Missing ${name} in render-card.php"
    return int(m.group(1))


class TestCardLibraryFactsColumns(unittest.TestCase):
    def test_six_reference_cards(self) -> None:
        if shutil.which("php"):
            res = subprocess.run(
                ["php", "-r", PHP_RUNNER, str(RENDER_CARD)],
                capture_output=True,
                text=True,
            )
            self.assertEqual(res.returncode, 0, res.stderr)
            return

        src = RENDER_CARD.read_text(encoding="utf-8")
        base_offset = _read_php_const(src, "base_offset")
        fact_row_height = _read_php_const(src, "fact_row_height")
        key_stats_height = _read_php_const(src, "key_stats_height")
        text_line_height = _read_php_const(src, "text_line_height")
        text_line_chars = _read_php_const(src, "text_line_chars")
        flavor_gap = _read_php_const(src, "flavor_gap")
        flavor_line_h = _read_php_const(src, "flavor_line_h")
        flavor_chars = _read_php_const(src, "flavor_chars")

        for card_id, n, has_stats, text_len, flavor_len, expected in CASES:
            text_lines = math.ceil(text_len / text_line_chars) if text_len > 0 else 0
            flavor_lines = math.ceil(flavor_len / flavor_chars) if flavor_len > 0 else 0
            rows_2 = math.ceil(n / 2)
            rows_3 = math.ceil(n / 3)
            d2 = (
                base_offset
                + fact_row_height * rows_2
                + (key_stats_height if has_stats else 0)
                + text_line_height * max(0, text_lines - 1)
                + (flavor_gap + flavor_line_h * flavor_lines if flavor_lines > 0 else 0)
            )
            d3 = d2 - fact_row_height * (rows_2 - rows_3)
            got = 3 if abs(d3) < abs(d2) else 2
            self.assertEqual(got, expected, f"{card_id}: d2={d2}, d3={d3}")


if __name__ == "__main__":
    unittest.main()
