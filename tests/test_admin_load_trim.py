from __future__ import annotations

import shutil
import subprocess
import unittest
import tempfile
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
FIXTURE = ROOT / "tests/fixtures/admin-load-trim.php"
PLUGIN = ROOT / "wordpress/mu-plugins/hs-admin-load-trim.php"


class AdminLoadTrimTest(unittest.TestCase):
    def test_editor_caches_only_the_exact_public_translation_dictionary(self):
        with tempfile.TemporaryDirectory() as directory:
            result = subprocess.run(
                [shutil.which("php") or "/usr/bin/php", str(FIXTURE.with_name("admin-editor-dictionary.php")), str(PLUGIN), directory],
                text=True, capture_output=True, timeout=10,
            )
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertEqual(result.stdout.strip(), "PASS")

    def test_wordfence_dictionary_and_editorial_update_checks(self):
        php = shutil.which("php") or "/usr/bin/php"
        fixture = str(FIXTURE.with_name("admin-wordfence-dictionary.php"))
        with tempfile.TemporaryDirectory() as directory:
            result = subprocess.run(
                [php, fixture, str(PLUGIN), directory],
                text=True, capture_output=True, timeout=10,
            )
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertEqual(result.stdout.strip(), "PASS")
            cli_result = subprocess.run(
                [php, fixture, str(PLUGIN), directory, "wp-cli"],
                text=True, capture_output=True, timeout=10,
            )
            self.assertEqual(cli_result.returncode, 0, cli_result.stderr)
            self.assertEqual(cli_result.stdout.strip(), "PASS")

    def test_expensive_optional_post_list_columns_are_disabled(self):
        result = subprocess.run(
            [shutil.which("php") or "/usr/bin/php", str(FIXTURE), str(PLUGIN)],
            text=True,
            capture_output=True,
            timeout=10,
            check=False,
        )

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_admin_bar_trim_targets_exact_clutter_nodes(self):
        source = PLUGIN.read_text(encoding="utf-8")
        for node_id in (
            "'manacost-cache-purge'",
            "'perfmatters'",
            "'our_support_item'",
            "'ai-toolbar'",
            "'ai-toolbar-settings'",
            "'td_live_css_css_writer'",
            "'wp-rocket'",
        ):
            self.assertIn(node_id, source)
        self.assertIn("add_action( 'admin_bar_menu', 'hs_admin_load_trim_clean_admin_bar', PHP_INT_MAX );", source)
        self.assertIn("'wp_before_admin_bar_render'", source)


if __name__ == "__main__":
    unittest.main()
