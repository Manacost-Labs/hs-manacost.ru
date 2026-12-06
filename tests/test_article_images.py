"""«Картинка в тексте»: one class contract across the editor panel, the site stylesheet and the PHP loader."""
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-article-images"
PHP = ROOT / "wordpress/mu-plugins/hs-article-images.php"
SIZES = {"25", "33", "50", "75", "100"}
PHONE = {"keep", "stack"}


def rules(css):
    """(selector, body) pairs, @media bodies flattened."""
    css = re.sub(r"/\*.*?\*/", "", css, flags=re.S)
    css = re.sub(r"@media[^{]*\{((?:[^{}]*\{[^{}]*\})*)\s*\}", r"\1", css)
    return [(m.group(1).strip(), m.group(2)) for m in re.finditer(r"([^{}]+)\{([^{}]*)\}", css)]


def parts(selector):
    return [part.strip() for part in re.split(r",(?![^()]*\))", selector)]


class ArticleImagesTest(unittest.TestCase):
    css = (PLUGIN / "images.css").read_text(encoding="utf-8")
    js = (PLUGIN / "image-toolbar.js").read_text(encoding="utf-8")
    php = PHP.read_text(encoding="utf-8")

    def test_class_lists_agree(self):
        self.assertEqual(SIZES, set(re.findall(r"hs-img-w(\d+)", self.css)))
        self.assertEqual(PHONE, set(re.findall(r"hs-img-m-([a-z]+)", self.css)))
        # The panel offers exactly these sizes (plus «px», no class) and phone choices.
        self.assertEqual(SIZES, set(re.findall(r"\['(\d+)', '[^']+', '[^']+'\]", self.js)))
        self.assertIn("hs-img-w(25|33|50|75|100)", self.js)
        self.assertIn("hs-img-m-(keep|stack)", self.js)
        self.assertIn("w(?:25|33|50|75|100)|m-(?:keep|stack)", self.php)

    def test_stylesheet_never_touches_pictures_without_the_classes(self):
        for selector, _ in rules(self.css):
            for part in parts(selector):
                self.assertIn("hs-img-", part, f"Rule reaches pictures outside the contract: {part}")

    def test_width_is_only_set_for_a_sized_picture(self):
        # A width on a pixel-sized picture would replace its width attribute with the file's own size.
        for selector, body in rules(self.css):
            if not re.search(r"(^|;)\s*width\s*:", body):
                continue
            for part in parts(selector):
                self.assertRegex(part, r"hs-img-w(25|33|50|75|100)", f"Width without a size class: {part}")

    def test_row_rules_leave_caption_pictures_to_their_caption(self):
        for selector, _ in rules(self.css):
            for part in parts(selector):
                if part.startswith("img") and ":not(.alignleft):not(.alignright)" in part:
                    self.assertIn(":not(.wp-caption img)", part, part)

    def test_phone_rules_use_the_newspaper_breakpoint(self):
        self.assertEqual(["(max-width: 767px)"], re.findall(r"@media\s*([^{]+?)\s*\{", self.css))

    def test_panel_styles_are_scoped(self):
        for selector, _ in rules((PLUGIN / "toolbar.css").read_text(encoding="utf-8")):
            for part in parts(selector):
                self.assertTrue(part.startswith(".mce-inline-toolbar-grp.hs-image-toolbar"), part)

    def test_panel_replaces_the_core_toolbar_only_for_article_pictures(self):
        self.assertIn("editor.on('wptoolbar'", self.js)
        self.assertIn("hs-inline-image", self.js)
        self.assertIn("data-mce-placeholder", self.js)
        self.assertIn("'wp_img_edit', 'wp_img_remove'", self.js)
        # Every change is one undo step, and a corner drag gives pixels back.
        self.assertIn("editor.undoManager.transact", self.js)
        self.assertIn("ObjectResized", self.js)

    def test_loader_and_detection(self):
        script = r"""
define('ABSPATH', '/');
$GLOBALS['hooks'] = array();
function add_action($h, $c, $p = 10, $a = 1) { $GLOBALS['hooks'][] = $h; }
function add_filter($h, $c, $p = 10, $a = 1) { $GLOBALS['hooks'][] = $h; }
require $argv[1];
$cases = array(
    '<p><img class="alignleft hs-img-w33 wp-image-1" src="a.png"></p>' => true,
    "<img class='hs-img-m-keep alignright' src='a.png'>" => true,
    '[caption align="alignleft"]<img class="wp-image-2 hs-img-w100" src="b.png"> Подпись[/caption]' => true,
    '<p>Класс hs-img-w33 упомянут в тексте.</p>' => false,
    '<img class="hs-img-w30" src="a.png">' => false,
    '<img class="alignleft" src="a.png">' => false,
);
foreach ($cases as $html => $expected) {
    if (HS_Article_Images::uses_classes($html) !== $expected) { echo "FAIL $html\n"; exit(1); }
}
if (HS_Article_Images::keep_stylesheet(array('/a.css')) !== array('/a.css', '/wp-content/mu-plugins/hs-article-images/images.css')) { echo "FAIL exclusions\n"; exit(1); }
foreach (array('wp_enqueue_scripts', 'mce_external_plugins', 'mce_css', 'admin_enqueue_scripts', 'rocket_rucss_external_exclusions', 'perfmatters_rucss_excluded_stylesheets') as $hook) {
    if (!in_array($hook, $GLOBALS['hooks'], true)) { echo "FAIL hook $hook\n"; exit(1); }
}
echo "PASS\n";
"""
        result = subprocess.run(["php", "-r", script, "--", str(PHP)], capture_output=True, text=True, timeout=60)
        self.assertEqual("PASS", result.stdout.strip(), result.stdout + result.stderr)
        self.assertNotIn("Warning", result.stderr)

    def test_editor_assets_stay_on_the_article_screens(self):
        self.assertIn("self::EDITOR_ID !== $editor_id", self.php)
        self.assertGreaterEqual(self.php.count("self::is_article_screen()"), 3)
        self.assertIn("array( 'post.php', 'post-new.php' )", self.php)

    def test_final_tab_offers_a_phone_width(self):
        final = (ROOT / "wordpress/mu-plugins/hs-editor-toolbar/final.js").read_text(encoding="utf-8")
        self.assertIn("const PHONE = 390;", final)
        self.assertIn("aria-pressed", final)
        # Storage may be blocked (private mode): every access is guarded.
        self.assertEqual(2, final.count("window.localStorage"))
        for match in re.finditer(r"window\.localStorage", final):
            self.assertIn("try {", final[max(0, match.start() - 60):match.start()])

    def test_archive_guide_contents_picture_stays_beside_the_list(self):
        guide = (ROOT / "wordpress/mu-plugins/hs-old-guide-layout/guide.css").read_text(encoding="utf-8")
        phone = guide[guide.index("@media (max-width: 560px)"):]
        self.assertRegex(phone, r"\.hsog li \.hsog-float-right\s*\{[^}]*float:\s*right")
        self.assertRegex(phone, r"\.hsog li \.hsog-float-left\s*\{[^}]*float:\s*left")

    def test_integration_suite_is_wired(self):
        self.assertIn("bash ops/integration/article-images.sh", (ROOT / "Makefile").read_text(encoding="utf-8"))
        workflow = (ROOT / ".github/workflows/quality.yml").read_text(encoding="utf-8")
        self.assertIn("article-images", re.search(r"suite: \[(.+)\]", workflow).group(1).split(", "))
        self.assertIn("if: matrix.suite == 'article-images'", workflow)
        self.assertIn(".artifacts/article-images/screenshots/", workflow)


if __name__ == "__main__":
    unittest.main()
