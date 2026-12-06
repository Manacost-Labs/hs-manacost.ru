"""Hearthstone expansions page: data and files, markup, routing, SEO, scoped styles and motion rules."""
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-expansions"
SCOPE = "#hs-expansions"


def css_rules(css):
    """(selector, body) pairs of the stylesheet without comments, at-rule headers skipped."""
    css = re.sub(r"/\*.*?\*/", "", css, flags=re.S)
    return [(m.group(1).strip(), m.group(2)) for m in re.finditer(r"([^{}]+)\{([^{}]*)\}", css)]


class ExpansionsTest(unittest.TestCase):
    def test_behaviour(self):
        result = subprocess.run(
            ["php", "tests/fixtures/expansions.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=60,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")
        self.assertNotIn("Warning", result.stderr)
        self.assertNotIn("Deprecated", result.stderr)

    def test_css_is_scoped(self):
        css = (PLUGIN / "expansions.css").read_text(encoding="utf-8")
        for selector, _ in css_rules(css):
            if selector.startswith("@"):
                continue
            for part in re.split(r",(?![^()]*\))", selector):
                part = part.strip()
                self.assertTrue(
                    part.startswith((SCOPE, f'html[data-hs-theme="dark"] {SCOPE}')),
                    f"Unscoped rule: {part[:80]}",
                )
        self.assertNotRegex(css, r":is\([^)]*::", "Pseudo-elements are invalid inside :is()")

    def test_motion_moves_only_cheap_properties(self):
        css = (PLUGIN / "expansions.css").read_text(encoding="utf-8")
        for selector, body in css_rules(css):
            for value in re.findall(r"transition:\s*([^;]+);", body):
                if value.strip() == "none":
                    continue
                for part in value.split(","):
                    prop = part.split()[0]
                    self.assertIn(prop, ("transform", "opacity", "box-shadow"), f"{selector}: transition of {prop}")
        self.assertIn("@media (prefers-reduced-motion: reduce)", css)
        reduced = css.split("@media (prefers-reduced-motion: reduce)", 1)[1]
        still = re.search(r":is\(([^)]*)\) \{\s*transition: none;", reduced)
        self.assertIsNotNone(still, "One rule stops every transition")
        moving = {part.strip() for part in still.group(1).split(",")}
        self.assertEqual(moving, {".hs-exp-card__in", ".hs-exp-card__logo", ".hs-exp-card__shade", ".hs-exp-mini", ".hs-exp-mini__badge", ".hs-exp-mini__shade"})
        # Everything that moves on hover or focus stays put.
        for selector in (
            "a.hs-exp-card__in:is(:hover, :focus-visible)",
            "a.hs-exp-card__in:is(:hover, :focus-visible) .hs-exp-card__logo",
            "a.hs-exp-mini:is(:hover, :focus-visible)",
            "a.hs-exp-mini:is(:hover, :focus-visible) .hs-exp-mini__badge",
        ):
            self.assertRegex(reduced, re.escape(selector) + r"[^{]*\{\s*transform: none;", selector)

    def test_hover_has_a_keyboard_twin(self):
        # Pointing at a card or a mini-card and focusing it from the keyboard look the same; touch
        # screens get no sticky hover.
        css = (PLUGIN / "expansions.css").read_text(encoding="utf-8")
        hovers = re.findall(r"@media \(hover: hover\) \{(.*?)\n\}\n", css, re.S)
        self.assertEqual(len(hovers), 2, "One hover block for cards, one for mini-cards")
        rest = css
        for block in hovers:
            rest = rest.replace(block, "")
        for card, part, value in (
            ("hs-exp-card__in", "hs-exp-card__shade", "opacity: 1"),
            ("hs-exp-card__in", "hs-exp-card__logo", "transform: scale(1.12)"),
            ("hs-exp-mini", "hs-exp-mini__shade", "opacity: 1"),
            ("hs-exp-mini", "hs-exp-mini__badge", "transform: scale(1.1)"),
        ):
            hover = rf"a\.{card}:hover \.{part} \{{\s*{re.escape(value)}"
            focus = rf"a\.{card}:focus-visible \.{part}(?:,[^{{]*)? \{{\s*{re.escape(value)}"
            self.assertTrue(any(re.search(hover, block) for block in hovers), f"hover {card} {part}")
            self.assertIsNotNone(re.search(focus, rest), f"focus twin of {card} {part}")
        self.assertIsNotNone(re.search(r":is\(a, \.hs-exp-card__in, \.hs-exp-mini\):focus-visible \{\s*outline: 3px solid var\(--exp-focus\)", css), "Visible focus ring")
        # Focus lifts a card or a mini-card like the pointer does.
        for card, lift in (("hs-exp-card__in", "translateY(-3px) scale(1.02)"), ("hs-exp-mini", "translateY(-2px) scale(1.02)")):
            self.assertIsNotNone(re.search(rf"a\.{card}:focus-visible \{{[^}}]*transform: {re.escape(lift)};", rest), f"focus lift of {card}")
            self.assertTrue(any(re.search(rf"a\.{card}:hover \{{[^}}]*transform: {re.escape(lift)};", block) for block in hovers), f"hover lift of {card}")
        # The light-theme ring must stand out on white (3:1); the dark theme uses the site's gold.
        light = re.search(r"#hs-expansions \{(.*?)\n\}", css, re.S).group(1)
        self.assertIn("--exp-focus: #0b6e99;", light)

    def test_logo_is_large_and_shadowed(self):
        css = (PLUGIN / "expansions.css").read_text(encoding="utf-8")
        name = re.search(r"#hs-expansions \.hs-exp-card__name \{(.*?)\}", css, re.S).group(1)
        # The box runs from 6% to just above the two text lines, so it is large and never covers them.
        self.assertIn("top: 6%;", name)
        self.assertIn("bottom: calc(6% + 46px);", name)
        self.assertIn("left: 5%;", name)
        logo = re.search(r"#hs-expansions \.hs-exp-card__logo \{(.*?)\}", css, re.S).group(1)
        self.assertIn("object-fit: contain", logo)
        self.assertGreaterEqual(logo.count("drop-shadow("), 2)
        mini = re.search(r"#hs-expansions \.hs-exp-mini__logo \{(.*?)\}", css, re.S).group(1)
        self.assertGreaterEqual(mini.count("drop-shadow("), 2)

    def test_mini_card_text_grows_instead_of_clipping(self):
        css = (PLUGIN / "expansions.css").read_text(encoding="utf-8")
        mini = re.search(r"#hs-expansions \.hs-exp-mini \{(.*?)\}", css, re.S).group(1)
        self.assertNotIn("overflow: hidden", mini)
        self.assertIn("container-type: inline-size", mini)
        text = re.search(r"#hs-expansions \.hs-exp-mini__text \{(.*?)\}", css, re.S).group(1)
        self.assertNotIn("position: absolute", text)
        name = re.search(r"#hs-expansions \.hs-exp-mini__name \{(.*?)\}", css, re.S).group(1)
        self.assertIn("hyphens: auto", name)
        self.assertRegex(name, r"font-size: clamp\(13px, [0-9.]+cqi, 16px\)")

    def test_template_and_loader(self):
        loader = (ROOT / "wordpress/mu-plugins/hs-expansions.php").read_text(encoding="utf-8")
        for part in ("data", "seasons", "band", "render", "page", "seo"):
            self.assertIn(f"/hs-expansions/{part}.php", loader)
        self.assertIn("HS_Expansions_Page::register();", loader)
        # Tag pages get their art even while the galleries are switched off.
        self.assertIn("HS_Expansions_Band::register();", loader)
        template = (PLUGIN / "template.php").read_text(encoding="utf-8")
        self.assertIn("get_header();", template)
        self.assertIn("get_footer();", template)

    def test_no_script_and_no_remote_assets(self):
        self.assertEqual(sorted(p.suffix for p in PLUGIN.glob("*.js")), [])
        for source in PLUGIN.glob("*.php"):
            text = source.read_text(encoding="utf-8")
            self.assertNotRegex(text, r"wp_remote_|curl_|file_get_contents\(\s*['\"]https?:", source.name)
            # Art and logos are served from the plugin folder: no request leaves for a game CDN.
            found = re.search(r"akamaized|cloudfront|blizzard\.com|hearthstonejson", text)
            self.assertIsNone(found, f"{source.name}: remote asset host {found and found.group(0)}")
        css = (PLUGIN / "expansions.css").read_text(encoding="utf-8")
        self.assertNotIn("url(", css)


if __name__ == "__main__":
    unittest.main()
