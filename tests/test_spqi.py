"""Separator & Placeholder Quick Insert: sections, lightbox button and release metadata."""

from __future__ import annotations

import json
import re
import shutil
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/plugins/separator-placeholder-quick-insert"
LIGHTBOX = ROOT / "wordpress/mu-plugins/hs-manacost-lightbox"
PHP = shutil.which("php") or "/usr/bin/php"
NODE = shutil.which("node") or "node"


class SpqiContractTest(unittest.TestCase):
    def test_sections_rest_and_admin_only_button(self) -> None:
        result = subprocess.run(
            [PHP, "tests/fixtures/spqi.php"], cwd=ROOT, capture_output=True, text=True, timeout=30
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_scripts_parse(self) -> None:
        for name in ("admin.js", "classic.js", "editor.js", "mce-plugin.js", "lightbox-tools.js"):
            with self.subTest(name=name):
                result = subprocess.run(
                    [NODE, "--check", str(PLUGIN / "assets" / name)], capture_output=True, text=True
                )
                self.assertEqual(result.returncode, 0, result.stderr)

    def test_version_is_bumped_everywhere(self) -> None:
        main = (PLUGIN / "separator-placeholder-quick-insert.php").read_text(encoding="utf-8")
        header = re.search(r"^\s*\*\s*Version:\s*(\S+)", main, re.M).group(1)
        constant = re.search(r"define\( 'SPQI_VERSION', '([^']+)' \)", main).group(1)
        self.assertEqual(header, constant)
        inventory = json.loads((ROOT / "config/wordpress-plugins.json").read_text(encoding="utf-8"))
        entries = inventory["plugins"] if isinstance(inventory, dict) else inventory
        entry = next(item for item in entries if item["slug"] == "separator-placeholder-quick-insert")
        self.assertEqual(entry["version"], header)
        legacy = (ROOT / "config/plugins.json").read_text(encoding="utf-8")
        self.assertIn(f'"slug": "separator-placeholder-quick-insert", "version": "{header}"', legacy)

    def test_lightbox_stays_generic_and_visitor_markup_has_no_admin_code(self) -> None:
        viewer = (LIGHTBOX / "lightbox.js").read_text(encoding="utf-8")
        viewer_php = (ROOT / "wordpress/mu-plugins/hs-manacost-lightbox.php").read_text(encoding="utf-8")
        for source in (viewer, viewer_php):
            self.assertNotIn("spqi", source.lower(), "the viewer knows nothing about SPQI")
            self.assertNotIn("nonce", source.lower())
        # Extension points: a tool slot created at runtime, show/close events, key ownership.
        self.assertIn('<span class="hs-lightbox__tools"></span>', viewer)
        self.assertIn("hs-lightbox:${type}", viewer)
        self.assertIn("[data-hs-lightbox-own-keys]", viewer)
        tools = (PLUGIN / "assets/lightbox-tools.js").read_text(encoding="utf-8")
        self.assertIn("config.nonceUrl", tools, "the REST nonce is fetched when the panel opens")
        self.assertNotIn("localStorage", tools)
        php = (PLUGIN / "includes/class-spqi-lightbox.php").read_text(encoding="utf-8")
        self.assertIn("is_user_logged_in()", php)
        self.assertIn("current_user_can( SPQI_Store::CAPABILITY )", php)
        self.assertNotIn("wp_create_nonce", php)

    def test_settings_and_rest_writes_require_the_settings_capability(self) -> None:
        store = (PLUGIN / "includes/class-spqi-store.php").read_text(encoding="utf-8")
        admin = (PLUGIN / "includes/class-spqi-admin.php").read_text(encoding="utf-8")
        self.assertIn("const CAPABILITY = 'manage_options';", store)
        for handler in ("public function handle_save()", "public function handle_section()"):
            body = admin.split(handler, 1)[1][:900]
            self.assertIn("current_user_can( SPQI_Store::CAPABILITY )", body, handler)
            self.assertIn("check_admin_referer(", body, handler)
        self.assertIn("update_option( self::OPT_SECTIONS, array_values( $sections ), false )", store)


if __name__ == "__main__":
    unittest.main()
