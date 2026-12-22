import json
import re
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]


class PluginInventoryTests(unittest.TestCase):
    def test_inventory_matches_active_regular_plugin_directories_only(self) -> None:
        inventory = json.loads(
            (ROOT / "config/wordpress-plugins.json").read_text(encoding="utf-8")
        )
        recorded = {plugin["slug"] for plugin in inventory["plugins"]}
        actual = {
            path.name
            for path in (ROOT / "wordpress/plugins").iterdir()
            if path.is_dir()
        }
        self.assertEqual(actual, recorded)

        for plugin in inventory["plugins"]:
            self.assertEqual("active", plugin["status"])
            self.assertTrue(plugin["version"])
            self.assertIn(
                plugin["origin"],
                {"custom", "legacy", "wordpress.org", "commercial", "tagdiv"},
            )

        inactive_production_plugins = {
            "all-in-one-seo-pack",
            "cackle",
            "hs-deck",
            "hs-deck-manager",
            "imagify",
            "kolodahs-manacost-sync",
            "maintenance",
            "query-monitor",
            "redirection",
            "td-cloud-library",
            "td-mobile-plugin",
        }
        self.assertTrue(inactive_production_plugins.isdisjoint(actual))

    def test_both_inventories_match_installed_versions(self) -> None:
        inventory = json.loads((ROOT / "config/wordpress-plugins.json").read_text())
        groups = json.loads((ROOT / "config/plugins.json").read_text())
        custom = groups["custom_plugins_in_repository"]
        for plugin in custom:
            self.assertEqual("active", plugin["production_status"], plugin["slug"])

        installed = {}
        for directory in (ROOT / "wordpress/plugins").iterdir():
            if not directory.is_dir():
                continue
            versions = []
            for entrypoint in directory.glob("*.php"):
                with entrypoint.open("rb") as source:
                    header = source.read(8192).decode("utf-8", errors="replace")
                if re.search(r"^[ \t/*#@]*Plugin Name:", header, re.I | re.M):
                    version = re.search(r"^[ \t/*#@]*Version:[ \t]*(\S+)", header, re.I | re.M)
                    self.assertIsNotNone(version, entrypoint)
                    versions.append(version.group(1))
            self.assertEqual(1, len(versions), directory)
            installed[directory.name] = versions[0]

        self.assertTrue({"indexpilot", "download-monitor"} <= installed.keys())
        for entries in (inventory["plugins"], custom + groups["active_external_plugins"]):
            self.assertCountEqual(
                [(p.get("installed_slug", p["slug"]), p["version"].partition(" (")[0]) for p in entries],
                installed.items(),
            )

    def test_ad_inserter_security_release_matches_both_inventories(self) -> None:
        entrypoint = ROOT / "wordpress/plugins/ad-inserter/ad-inserter.php"
        header = entrypoint.read_bytes()[:8192].decode("utf-8", errors="replace")
        match = re.search(r"^Version:\s*([0-9.]+)\s*$", header, re.MULTILINE)
        self.assertIsNotNone(match, "Missing Ad Inserter plugin version")
        version = match.group(1)
        self.assertGreaterEqual(tuple(map(int, version.split("."))), (2, 8, 22))
        for filename, key in (
            ("plugins.json", "active_external_plugins"),
            ("wordpress-plugins.json", "plugins"),
        ):
            with self.subTest(filename=filename):
                inventory = json.loads((ROOT / "config" / filename).read_text())
                versions = [p["version"] for p in inventory[key] if p["slug"] == "ad-inserter"]
                self.assertEqual(versions, [version])

    def test_rocket_package_is_patched_and_contains_no_customer_license(self) -> None:
        package = ROOT / "wordpress/plugins/wp-rocket"
        self.assertFalse((package / "licence-data.php").exists())
        header = (package / "wp-rocket.php").read_text(encoding="utf-8")
        match = re.search(r"^\s*\* Version:\s*([0-9.]+)\s*$", header, re.MULTILINE)
        self.assertIsNotNone(match, "WP Rocket plugin version header is missing")
        version = match.group(1)
        inventory = json.loads((ROOT / "config/wordpress-plugins.json").read_text())
        recorded = next(p for p in inventory["plugins"] if p["slug"] == "wp-rocket")
        self.assertEqual(version, recorded["version"])
        # First vendor release fixing CVE-2026-125812.
        self.assertGreaterEqual(tuple(map(int, version.split("."))), (3, 24, 2))

    def test_runtime_and_nested_repository_artifacts_are_excluded(self) -> None:
        forbidden_parts = {".git", ".svn", ".hg", ".claude", ".codegraph"}
        failures = []
        for path in (ROOT / "wordpress/plugins").rglob("*"):
            relative = path.relative_to(ROOT / "wordpress/plugins")
            if path.is_symlink() or forbidden_parts.intersection(relative.parts):
                failures.append(str(relative))
            if path.is_file() and (
                path.name.startswith(".env")
                or ".bak" in path.name
                or path.suffix == ".orig"
                or path.suffix == ".log"
            ):
                failures.append(str(relative))
        self.assertEqual([], sorted(set(failures)))


if __name__ == "__main__":
    unittest.main()
