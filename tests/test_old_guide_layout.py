"""Archive guide layout (.hsog) and 1-click deck copy button [hs_deck_copy]."""
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
CSS = ROOT / "wordpress/mu-plugins/hs-old-guide-layout/guide.css"
JS = ROOT / "wordpress/mu-plugins/hs-old-guide-layout/copy.js"


class OldGuideLayoutTest(unittest.TestCase):
    def test_php_behavior(self):
        result = subprocess.run(
            ["php", "tests/fixtures/old_guide_layout.php"],
            cwd=ROOT,
            capture_output=True,
            text=True,
            timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_styles_are_scoped(self):
        def split_selectors(header: str) -> list[str]:
            parts, buf, depth, quote = [], [], 0, ""
            for ch in header:
                if quote:
                    buf.append(ch)
                    if ch == quote:
                        quote = ""
                elif ch in ('"', "'"):
                    quote = ch
                    buf.append(ch)
                elif ch in "([":
                    depth += 1
                    buf.append(ch)
                elif ch in ")]":
                    depth = max(0, depth - 1)
                    buf.append(ch)
                elif ch == "," and depth == 0:
                    parts.append("".join(buf).strip())
                    buf = []
                else:
                    buf.append(ch)
            if buf:
                parts.append("".join(buf).strip())
            return [p for p in parts if p]

        in_block = False
        for line in CSS.read_text(encoding="utf-8").splitlines():
            rule = line.strip()
            if not rule or rule.startswith(("/*", "*", "@")):
                continue
            if rule == "}":
                in_block = False
                continue
            if not in_block:
                for selector in split_selectors(rule.split("{")[0]):
                    self.assertIn(".hsog", selector, f"Unscoped old-guide CSS rule: {selector}")
                if "{" in rule and "}" not in rule:
                    in_block = True

    def test_layout_regressions_guarded(self):
        css = CSS.read_text(encoding="utf-8")
        # «width: auto» would hide the attributes of hs-image-sizes.php: no place for a floated picture until it loads.
        self.assertNotRegex(css, r"\.hsog-float-(?:left|right)\s*\{[^}]*[^-]width:\s*auto")
        self.assertIn(".hsog p:has(.hsog-float-left)", css)
        self.assertIn("display: flow-root;", css)
        self.assertIn('.hsog p[style*="justify"]', css)
        self.assertIn('.hsog .spoiler > input[type="checkbox"]:checked ~ div', css)
        self.assertIn('.hsog .hsog-float-left[src*="demonhunter.jpg"]', css)
        self.assertIn('.hsog .hsog-sublist .hsog-sublist', css)
        self.assertIn('.hsog li[style*="text-align: right"]', css)
        self.assertIn('.hsog .hsog-list-item > .hsog-list-icon', css)

    def test_js_syntax(self):
        result = subprocess.run(
            ["node", "--check", str(JS)],
            cwd=ROOT,
            capture_output=True,
            text=True,
            timeout=10,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)


if __name__ == "__main__":
    unittest.main()
