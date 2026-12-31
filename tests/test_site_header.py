"""Site header: markup and link coverage (PHP fixture), scoped stylesheet, script syntax and the integration suite."""
import importlib.util
import re
import shutil
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-manacost-site-header"
CSS = (PLUGIN / "site-header.css").read_text(encoding="utf-8")
JS = (PLUGIN / "site-header.js").read_text(encoding="utf-8")
SCOPES = (".hs-hdr ", "body.hs-hdr2 ", "body.hs-hdr2:", "body.hs-hdr-open ", "html.hs-hdr-open", 'html[data-hs-theme="dark"] .hs-hdr ', ".hs-hdr[",
          "html:not(.hs-home-new) .hs-hdr ", "html.hs-home-new .hs-hdr ")


class SiteHeaderTest(unittest.TestCase):
    def test_markup_and_old_addresses(self):
        result = subprocess.run(["php", "tests/fixtures/site_header.php"], cwd=ROOT, capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_every_rule_is_scoped_to_the_header(self):
        css = re.sub(r"/\*.*?\*/", "", CSS, flags=re.S)
        for selector in re.findall(r"([^{}]+)\{", css):
            selector = selector.strip()
            if not selector or selector.startswith("@"):
                continue
            for part in selector.split(","):
                part = part.strip()
                self.assertTrue((part + " ").startswith(SCOPES) or part == ".hs-hdr", f"Unscoped rule: {part}")

    def test_colour_icons_refuse_anything_but_drawings(self):
        spec = importlib.util.spec_from_file_location("build_color_icons", ROOT / "ops/site-header/build-color-icons.py")
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        box = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32">%s</svg>'
        shape = '<path d="M0 0h9z" fill="%s"/>'
        good = box % ('<defs><radialGradient id="ga" r=".7"><stop stop-color="#fff"/></radialGradient></defs>' + shape % 'url(#ga)" opacity=".5')
        bad = [box % (shape % paint) for paint in ("url(#gb)", '#fff" opacity="var(--x)', "url(http://x.test/a)", "URL(http://x.test/a)", r"u\72l(http://x.test/a)")]
        bad += [box % body for body in ("<script/>", '<path onload="a"/>', '<path style="fill:red"/>', '<use href="#a"/>', "text", "\n", '<g xmlns:x="http://x.test/a"/>', '<path d="M0 0\\"/>')]
        bad += [good.replace('xmlns="http://www.w3.org/2000/svg"', space) for space in ("xmlns='http://www.w3.org/2000/svg\" onload=\"a'", 'xmlns="http://x.test/a"')]
        bad += ['<?xml-stylesheet href="http://x.test/a.css"?>' + good]
        with tempfile.TemporaryDirectory() as folder:
            file = Path(folder) / "icon.svg"
            file.write_text(good, encoding="utf-8")
            self.assertIn("--icon", module.rule(file))
            for source in bad:
                file.write_text(source, encoding="utf-8")
                with self.subTest(source=source), self.assertRaises(SystemExit):
                    module.rule(file)

    def test_colour_icons_match_their_drawings(self):
        result = subprocess.run([sys.executable, "ops/site-header/build-color-icons.py", "--check"], cwd=ROOT, capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)

    def test_figures_match_their_list_and_stay_small(self):
        result = subprocess.run([sys.executable, "ops/site-header/build-tile-figures.py", "--check"], cwd=ROOT, capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)

    def test_braces_balance(self):
        self.assertEqual(CSS.count("{"), CSS.count("}"))

    def test_motion_respects_reduced_motion(self):
        self.assertIn("prefers-reduced-motion: reduce", CSS)
        for match in re.finditer(r"transition:\s*([^;]+);", CSS):
            for seconds in re.findall(r"([\d.]+)s\b", match.group(1)):
                self.assertLessEqual(float(seconds), 0.2)

    @unittest.skipUnless(shutil.which("node"), "node is not installed")
    def test_script_parses(self):
        result = subprocess.run(["node", "--check", str(PLUGIN / "site-header.js")], capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_script_has_no_tracker_and_listens_on_the_document(self):
        self.assertNotIn("Трекер", JS)
        # Inlined in <head> before the header exists: listeners must sit on the document or window.
        for target in re.findall(r"(\w+)\.addEventListener\(", JS):
            self.assertIn(target, ("d", "w"))

    def test_header_is_off_unless_switched_on(self):
        php = (ROOT / "wordpress/mu-plugins/hs-manacost-site-header.php").read_text(encoding="utf-8")
        self.assertIn("is_admin() || ! self::enabled()", php)
        self.assertIn("get_option( self::OPTION, false )", php)

    def test_integration_suite_is_classified(self):
        impact = (ROOT / "config/change-impact-map.json").read_text(encoding="utf-8")
        self.assertIn("wordpress/mu-plugins/hs-manacost-site-header/**", impact)
        self.assertIn("bash ops/integration/site-header.sh", impact)


if __name__ == "__main__":
    unittest.main()
