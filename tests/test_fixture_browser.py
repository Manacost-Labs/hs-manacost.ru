"""Keep fixture browsers and exported previews off the live sites."""
import os
from pathlib import Path
import re
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
LIVE = re.compile(r"//(?:test\.)?hs-manacost\.(?:ru|com)/", re.I)


class FixtureBrowserTest(unittest.TestCase):
    def test_only_shared_launcher_can_start_browsers(self):
        for folder in ("tests", "ops/integration"):
            for path in (ROOT / folder).rglob("*"):
                if path.suffix not in {".js", ".cjs", ".mjs", ".ts", ".mts", ".cts"}:
                    continue
                if path == ROOT / "tests/support/fixture-browser.cjs":
                    continue
                source = path.read_text()
                with self.subTest(path=path.relative_to(ROOT)):
                    self.assertIsNone(re.search(r"\.\s*(?:launch|launchServer|launchPersistentContext|connect|connectOverCDP)\s*\(", source))
                    self.assertIsNone(re.search(r"\bproxy\s*:", source))
                    self.assertNotIn("--proxy-server", source)
                    self.assertNotIn("launchStagingBrowser", source)
                    if path.parent == ROOT / "tests/visual" and path.name.endswith(".spec.ts"):
                        continue  # Playwright Test launches the browser via playwright.config.ts.
                    if re.search(r"\.\s*new(?:Page|Context)\s*\(", source):
                        # A part of a split suite takes the browser from the suite's own module next to it.
                        modules = [path, *(path.parent / name for name in re.findall(r"""from ['"](\./[^'"]+)['"]""", source))]
                        self.assertTrue(any("fixture-browser.cjs" in text and "launchFixtureBrowser(" in text
                                            for text in (module.read_text() for module in modules)))
        self.assertIn("launchOptions: { proxy: fixtureProxy }", (ROOT / "playwright.config.ts").read_text())

    def test_a_notice_in_the_address_is_awaited_before_the_click(self):
        # A script in the head of every wp-admin page drops these arguments from the address. A wait that starts
        # after the click may look for an address that is already gone, and then it lasts until the timeout.
        # Right: await Promise.all([page.waitForURL(/message=/), button.click()]).
        wait = r"waitForURL\(/[^/]*\b(?:message|saved|updated|deleted|notice|hs-ad-slots)="
        sources = {path.relative_to(ROOT): path.read_text() for path in sorted((ROOT / "tests").rglob("*"))
                   if path.suffix in {".mjs", ".ts"}}
        self.assertGreater(sum(len(re.findall(wait, text)) for text in sources.values()), 9)
        for path, text in sources.items():
            with self.subTest(path=path):
                self.assertEqual([], re.findall(rf"await\s+[\w.]+\.{wait}.*", text))

    def test_asset_url_stubs_do_not_use_live_hosts(self):
        stub = re.compile(r"function\s+(?:plugin_dir_url|plugins_url|content_url)\s*\([^)]*\)\s*\{[^}]+")
        for path in [*(ROOT / "tests/fixtures").glob("*.php"), *(ROOT / "tests").glob("test_*.py")]:
            with self.subTest(path=path.name):
                for body in stub.findall(path.read_text()):
                    self.assertIsNone(LIVE.search(body), body)

    def test_exported_previews_are_safe_to_open_without_playwright(self):
        tooltips = subprocess.check_output(["php", "tests/fixtures/tooltip-dictionary.php", "render"], cwd=ROOT, text=True)
        self.assertIn("hs_tooltip_img=", tooltips)
        self.assertIsNone(LIVE.search(tooltips))
        header = subprocess.check_output(["php", "tests/fixtures/site_header.php", "--render", "/arena/"], cwd=ROOT, text=True)
        self.assertIn("?ver=", header)
        self.assertIsNone(LIVE.search(header))
        with tempfile.TemporaryDirectory() as directory:
            subprocess.run(["php", "tests/fixtures/arena-card-tiers.php"], cwd=ROOT, check=True,
                           env={**os.environ, "HS_CTL_DUMP": directory}, capture_output=True)
            for name in ("all.html", "mage.html"):
                html = (Path(directory) / name).read_text()
                self.assertIn("hs-arena-card-tiers", html)
                self.assertIsNone(LIVE.search(html))
