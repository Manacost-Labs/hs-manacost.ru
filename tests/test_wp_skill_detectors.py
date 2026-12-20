import json
import re
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SKILLS = ROOT / ".agents/skills"
TRIAGE = SKILLS / "wp-project-triage/scripts/detect_wp_project.mjs"
PLUGINS = SKILLS / "wp-plugin-development/scripts/detect_plugins.mjs"


def detect(script, root):
    result = subprocess.run(
        ["node", script], cwd=root, check=True, capture_output=True, text=True, timeout=30
    )
    return json.loads(result.stdout)


class WordPressSkillDetectors(unittest.TestCase):
    def test_project_source_and_plugin_inventory(self):
        report = detect(TRIAGE, ROOT)
        self.assertEqual("wp-site", report["project"]["primary"])
        self.assertIn("wp-mu-plugin", report["project"]["kind"])
        paths = report["signals"]["paths"]
        for key, directory in (
            ("wpContent", ""),
            ("pluginsDir", "plugins"),
            ("muPluginsDir", "mu-plugins"),
            ("themesDir", "themes"),
        ):
            self.assertEqual(str(ROOT / "wordpress" / directory), paths[key])

        plugins = detect(PLUGINS, ROOT)["plugins"]
        files = {item["pluginFile"] for item in plugins}
        expected_mu = {
            str(path.relative_to(ROOT))
            for path in (ROOT / "wordpress/mu-plugins").glob("*.php")
            if b"Plugin Name:" in path.read_bytes()[:8192]
        }
        self.assertTrue(expected_mu)
        self.assertEqual(expected_mu, {p for p in files if p.startswith("wordpress/mu-plugins/")})
        inventory = json.loads((ROOT / "config/wordpress-plugins.json").read_text())
        self.assertLessEqual(
            {plugin["slug"] for plugin in inventory["plugins"]},
            {p.split("/")[2] for p in files if p.startswith("wordpress/plugins/") and p.count("/") == 3},
        )

    def test_standalone_headers_and_blank_name(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "late.php").write_text(" " * 8192 + "\nPlugin Name: Late")
            (root / "empty.php").write_text("<?php\n/*\nPlugin Name:\nVersion: 1\n*/")
            (root / "sample.php").write_text(
                "<?php\n/**\n * Plugin Name: Пример\n * Version: 2.0\n * Author: Team */"
            )
            report = detect(TRIAGE, root)
            self.assertEqual("wp-plugin", report["project"]["primary"])
            self.assertEqual("Пример", report["signals"]["detectedPluginName"])
            self.assertEqual(
                [{"pluginFile": "sample.php", "name": "Пример", "version": "2.0", "author": "Team"}],
                detect(PLUGINS, root)["plugins"],
            )

    def test_standard_content_takes_precedence_and_unrelated_wordpress_is_ignored(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "wordpress").mkdir()
            self.assertEqual("unknown", detect(TRIAGE, root)["project"]["primary"])
            (root / "wordpress/plugins").mkdir()
            (root / "wp-content/plugins").mkdir(parents=True)
            signals = detect(TRIAGE, root)["signals"]
            self.assertEqual(str(root / "wp-content/plugins"), signals["paths"]["pluginsDir"])

    def test_plugin_fixture_cannot_override_root_config(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            plugin = root / "wp-content/plugins/sample"
            plugin.mkdir(parents=True)
            (plugin / "wp-config.php").touch()
            (root / "wp-config.php").touch()
            hints = detect(TRIAGE, root)["signals"]["performanceHints"]
            self.assertEqual("wp-config.php", hints["wpConfig"])

    def test_broken_wordpress_symlink_does_not_break_scans(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "wordpress").symlink_to("wordpress")
            self.assertEqual("unknown", detect(TRIAGE, root)["project"]["primary"])
            self.assertEqual(0, detect(PLUGINS, root)["count"])

    def test_source_precedes_unrelated_files_within_scan_limits(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            for index in range(5001):
                (root / str(index)).touch()
            mu = root / "wordpress/mu-plugins"
            mu.mkdir(parents=True)
            (mu / "mu.php").write_text("<?php\n/*\nPlugin Name: MU\n*/\nwp_register_ability();")
            plugin = root / "wordpress/plugins/sample"
            plugin.mkdir(parents=True)
            (plugin / "main.php").write_text("<?php\n/*\nPlugin Name: Regular\n*/")
            signals = detect(TRIAGE, root)["signals"]
            self.assertTrue(signals["abilitiesHints"]["scanTruncated"])
            self.assertTrue(signals["usesAbilitiesApi"])
            report = detect(PLUGINS, root)
            self.assertTrue(report["truncated"])
            self.assertCountEqual(["MU", "Regular"], [p["name"] for p in report["plugins"]])

    def test_documented_node_commands_resolve_from_project_root(self):
        for skill in (
            "wordpress-router", "wp-project-triage", "wp-plugin-development",
            "wp-performance", "wp-wpcli-and-ops", "wp-rest-api", "wp-phpstan",
        ):
            with self.subTest(skill=skill):
                commands = re.findall(r"`node (\S+?\.mjs)\b", (SKILLS / skill / "SKILL.md").read_text())
                self.assertTrue(commands)
                for command in commands:
                    self.assertTrue((ROOT / command).is_file(), command)


if __name__ == "__main__":
    unittest.main()
