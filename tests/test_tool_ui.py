"""Game tools must consume the shared controls, including when a mode is missing."""
import json
from pathlib import Path
import re
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[1]
MU = ROOT / "wordpress/mu-plugins"
UI = MU / "hs-soft-nav"


class ToolUiTest(unittest.TestCase):
    def test_components(self):
        result = subprocess.run(["php", "tests/fixtures/tool-ui.php"], cwd=ROOT, timeout=10,
                                capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stderr, "")
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_catalogue_uses_only_embedded_assets(self):
        html = subprocess.run(["php", "tests/fixtures/tool-ui.php", "--catalog"], cwd=ROOT, timeout=10,
                              capture_output=True, check=True, text=True).stdout
        self.assertIn("data:image/webp;base64,", html)
        self.assertNotRegex(html, r"""url\((?!["']?data:)""")

    def test_game_tools_share_one_switch(self):
        for tool in ("hs-archetypes", "hs-card-library", "hs-assemble", "hs-meta", "hs-matchups"):
            with self.subTest(tool=tool):
                source = (MU / tool / "render.php").read_text()
                self.assertIn("HS_Tool_Controls::modes(", source)
                if tool in ("hs-meta", "hs-matchups"):
                    self.assertIn("HS_Tool_Controls::filter(", source)
        # New copies of an existing switch must not silently bypass its shared renderer.
        for path in MU.glob("hs-*/render*.php"):
            self.assertNotIn('data-hs-mode=', path.read_text(), str(path))

    def test_feed_and_embeds_use_the_same_controls(self):
        deck = ROOT / "wordpress/plugins/wp-manacost-decks_old"
        feed = (deck / "hs-deck-manager/hs-decks-manager.php").read_text()
        embed = (MU / "hs-archetypes/render-sections.php").read_text()
        self.assertIn('data-hs-modes', feed)
        for source in (feed, embed):
            self.assertIn("hs_deck_view_switch(", source)
            self.assertIn("hs_deck_tiles(", source)
            self.assertNotIn('class="hs-view-btn"', source)
        self.assertNotIn('hscl-modes li:nth-child', (MU / "hs-card-library/library.css").read_text())
        for path in ("hs-card-library/library.css", "hs-archetypes/archetypes.css"):
            self.assertIn("var(--hs-motion-control)", (MU / path).read_text())

    def test_card_rows_share_the_motion_of_the_controls(self):
        tile = (MU / "hs-card-tile/tile.css").read_text()
        self.assertIn("var(--hs-motion-control,", tile)
        self.assertIn("var(--hs-motion-ease,", tile)
        self.assertIn("transition: none", tile.split("prefers-reduced-motion: reduce")[-1])

    def test_a_slow_answer_draws_nothing_over_the_text(self):
        css = (UI / "tools.css").read_text()
        self.assertNotIn("repeating-linear-gradient", css)
        self.assertNotRegex(css, r"is-loading[^{]*::after")

    def test_a_choice_left_for_another_one_keeps_its_button(self):
        # Soft navigation takes is-active off at once; the old page with its <span> stays until the answer.
        for tool in ("hs-bg-heroes/heroes.css", "hs-bg-timewarp/timewarp.css"):
            css = (MU / tool).read_text()
            self.assertNotIn(":is(a, span.is-active, button)", css)
            self.assertEqual(css.count(":is(a, span.is-active, li > span, button)"), 3)

    def test_sprite_is_keyed_by_mode(self):
        css = (UI / "tools.css").read_text()
        self.assertFalse(re.search(r"(?:hscl-modes|hs-arch-formats|data-hs-swap-nav=.format.).*nth-child", css))
        self.assertNotIn("play-icon-battlegrounds.png", css)
        self.assertEqual(css.count("modes.webp"), 1)
        for key in ("standard", "wild", "bg"):
            self.assertIn(f'[data-hs-mode="{key}"]', css)
        sprite = (UI / "modes.webp").read_bytes()
        self.assertEqual(sprite[8:12], b"WEBP")
        self.assertLessEqual(len(sprite), 16384)

    def test_design_context_finds_the_real_components(self):
        design = json.loads((ROOT / "config/quality-guard.json").read_text())["design"]
        self.assertIn("wordpress/mu-plugins/hs-soft-nav/tools.css", design["tokens"]["from_css"])
        components = {item["source"]: item for item in design["registry"]}
        for owner, keyword in (("hs-soft-nav/controls.php", "фильтры"),
                               ("hs-soft-nav/tools.css", "анимации"),
                               ("hs-card-tile/deck.php", "колоды"),
                               ("hs-card-tile/tile.php", "плитки")):
            item = components["wordpress/mu-plugins/" + owner]
            self.assertIn(keyword, item["keywords"])
            self.assertIn("tests/fixtures/tool-ui.php", item["stories"])

    def test_system_contract(self):
        contract = ROOT / "config/tool-ui-design-contract.json"
        checker = ROOT / ".agents/skills/wordpress-site-ui/scripts/validate_redesign_contract.py"
        subprocess.run(["python3", str(checker), str(contract)], capture_output=True, check=True, timeout=10)
        tokens = json.loads(contract.read_text())["tokens"]
        css = (UI / "tools.css").read_text()
        for color in tokens["colors"].values():
            self.assertIn(color, css)
        self.assertIn(f'--hs-motion-control: {tokens["motion"]["control_ms"]}ms', css)
        self.assertIn('--hs-motion-control: 0s', css)
        self.assertIn('prefers-reduced-motion: reduce', css)
        self.assertIn('forced-colors: active', css)
        self.assertIn('input:checked + [data-hs-mode]', css.split('forced-colors: active')[-1])


if __name__ == "__main__":
    unittest.main()
