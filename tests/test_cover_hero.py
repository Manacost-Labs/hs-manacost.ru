"""Offline checks of the article header on the cover (mc-cover-hero)."""
import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
MODULE = ROOT / "wordpress/mu-plugins/mc-cover-hero"
VENDOR = ROOT / "wordpress/plugins/td-standard-pack/Newspaper/parts/single"
HOLDER = '        <div class="td-post-header-holder td-image-gradient">\n'
HERO = """        <?php $mc_hero = function_exists( 'mc_cover_hero_active' ) && mc_cover_hero_active(); ?>
        <div class="td-post-header-holder td-image-gradient<?php echo $mc_hero ? ' ' . esc_attr( mc_cover_hero_class( get_the_ID() ) ) : ''; ?>"<?php if ( $mc_hero ) : ?> style="<?php echo esc_attr( mc_cover_hero_style( get_the_ID() ) ); ?>"<?php endif; ?>>
"""
FRAME = "            <?php if ( $mc_hero ) { mc_cover_hero_frame( get_the_ID() ); } ?>\n"


class CoverHeroTest(unittest.TestCase):
    def test_templates_are_the_theme_ones_with_three_edits(self):
        """An update of td-standard-pack that changes a template must reach its copy too."""
        for number in (3, 4):
            name = f"single_template_{number}.php"
            text = (VENDOR / name).read_text(encoding="utf-8").replace("\r\n", "\n")
            self.assertEqual(text.count(HOLDER), 1, name)
            text = text.replace(HOLDER, HERO)
            start = text.index(HERO)
            end = text.index("            </header>\n", start) + len("            </header>\n")
            text = text[:end] + FRAME + text[end:]
            text = text.replace(f"require_once('loop-single-{number}.php')",
                                f"require_once(TDSP_THEME_PATH . '/parts/single/loop-single-{number}.php')")
            self.assertEqual((MODULE / "vendor" / name).read_text(encoding="utf-8"), text, name)

    def test_styles_touch_only_the_new_header(self):
        css = re.sub(r"/\*.*?\*/", "", (MODULE / "mc-cover-hero.css").read_text(encoding="utf-8"), flags=re.S)
        for file in re.findall(r'url\("([^"]+)"\)', css):
            self.assertTrue((MODULE / file).is_file(), file)
        css = re.sub(r"@font-face\s*{[^}]*}", "", css)
        for selectors in re.findall(r"([^{}]+){", css):
            if selectors.strip().startswith("@"):
                continue
            for selector in re.split(r",(?![^(]*\))", selectors):
                self.assertIn(".mc-cover-hero", selector, "A rule for the whole site")


if __name__ == "__main__":
    unittest.main()
