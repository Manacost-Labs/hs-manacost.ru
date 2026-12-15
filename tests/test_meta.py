"""Public meta pages use the cached, validated rank slices and native site assets."""
from pathlib import Path
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[1]


class MetaPageTest(unittest.TestCase):
    def test_routes_render_and_seo(self):
        result = subprocess.run(
            ["php", "tests/fixtures/meta.php"], cwd=ROOT, timeout=15,
            capture_output=True, text=True,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stderr, "")
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_class_art_is_shipped_for_every_class(self):
        assets = ROOT / "wordpress/mu-plugins/hs-manacost-category-archive"
        for key in ("deathknight", "demonhunter", "druid", "hunter", "mage", "paladin",
                    "priest", "rogue", "shaman", "warlock", "warrior"):
            for name in (f"art/card-{key}.webp", f"crests/{key}.webp"):
                self.assertEqual((assets / name).read_bytes()[8:12], b"WEBP", name)
