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
        self.assertIn("w(?:25|33|50|75|100)|m-(?:keep|stack)|row)", self.php)

    def test_stylesheet_never_touches_pictures_without_the_classes(self):
        for selector, _ in rules(self.css):
            for part in parts(selector):
                self.assertIn("hs-img-", part, f"Rule reaches pictures outside the contract: {part}")

    def test_every_rule_targets_a_picture_a_caption_or_a_row(self):
        # The one exception styles the article's own top-level headings, gated on a sized picture and at
        # low specificity so components (post lists with floated thumbnails, tabs) keep their rules.
        heading = ":where(.td-post-content, .mce-content-body):has(img:is(.hs-img-w25, .hs-img-w33, .hs-img-w50, .hs-img-w75, .hs-img-w100)) > :is(h2, h3, h4, hr)"
        seen = 0
        for selector, body in rules(self.css):
            for part in parts(selector):
                depth, last = 0, 0
                for index, char in enumerate(part):
                    depth += char == "("
                    depth -= char == ")"
                    if depth == 0 and char in " >+~":
                        last = index + 1
                target = part[last:].strip()
                if part == heading:
                    seen += 1
                    self.assertEqual("clear: both;", body.strip())
                    continue
                self.assertTrue(target.startswith(("img", ".wp-caption", "p.hs-img-row")), f"Rule styles something else: {part}")
        self.assertEqual(1, seen)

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
    '<p class="hs-img-row" style="text-align: center;"><img src="a.png"></p>' => true,
    '[caption align="alignleft"]<img class="wp-image-2 hs-img-w100" src="b.png"> Подпись[/caption]' => true,
    '<p>Класс hs-img-w33 упомянут в тексте.</p>' => false,
    '<img class="hs-img-w30" src="a.png">' => false,
    '<img class="alignleft" src="a.png">' => false,
);
foreach ($cases as $html => $expected) {
    if (HS_Article_Images::uses_classes($html) !== $expected) { echo "FAIL $html\n"; exit(1); }
}
$sized = HS_Article_Images::image_sizes('<img class="alignleft hs-img-w33 wp-image-5" src="a.png" srcset="a.png 400w, b.png 214w" sizes="(max-width: 400px) 100vw, 400px" />');
if (!str_contains($sized, 'sizes="(max-width: 767px) 67vw, 356px"')) { echo "FAIL sizes $sized\n"; exit(1); }
$lazy = HS_Article_Images::image_sizes('<img class="hs-img-w100" srcset="x" sizes="auto, (max-width: 300px) 100vw, 300px" loading="lazy">');
if (!str_contains($lazy, 'sizes="auto, (max-width: 767px) 100vw, 1068px"')) { echo "FAIL lazy sizes $lazy\n"; exit(1); }
foreach (array('<img class="alignleft wp-image-5" srcset="x" sizes="(max-width: 400px) 100vw, 400px">', '<img class="hs-img-w25" src="a.png">', '<img alt="hs-img-w25" srcset="x" sizes="100vw">') as $same) {
    if (HS_Article_Images::image_sizes($same) !== $same) { echo "FAIL untouched $same\n"; exit(1); }
}
if (HS_Article_Images::keep_stylesheet(array('/a.css')) !== array('/a.css', '/wp-content/mu-plugins/hs-article-images/images.css')) { echo "FAIL exclusions\n"; exit(1); }
foreach (array('wp_enqueue_scripts', 'mce_external_plugins', 'mce_css', 'wp_content_img_tag', 'admin_enqueue_scripts', 'rocket_rucss_external_exclusions', 'perfmatters_rucss_excluded_stylesheets') as $hook) {
    if (!in_array($hook, $GLOBALS['hooks'], true)) { echo "FAIL hook $hook\n"; exit(1); }
}
echo "PASS\n";
"""
        result = subprocess.run(["php", "-r", script, "--", str(PHP)], capture_output=True, text=True, timeout=60)
        self.assertEqual("PASS", result.stdout.strip(), result.stdout + result.stderr)
        self.assertNotIn("Warning", result.stderr)

    def test_panel_decisions(self):
        # image-toolbar.js against a fake TinyMCE: place, size, phone defaults, captions, corner drag.
        result = subprocess.run(["node", "tests/article-images/toolbar-logic.mjs"], cwd=ROOT, capture_output=True, text=True, timeout=60)
        self.assertEqual("PASS", result.stdout.strip(), result.stdout + result.stderr)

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
        # Only contents items (links to #anchors); a card beside its description keeps its own row.
        self.assertRegex(phone, r'\.hsog li:has\(a\[href\^="#"\]\) \.hsog-float-right\s*\{[^}]*float:\s*right')
        self.assertRegex(phone, r'\.hsog li:has\(a\[href\^="#"\]\) \.hsog-float-left\s*\{[^}]*float:\s*left')
        self.assertNotRegex(phone, r"\.hsog li \.hsog-float-")

    def test_integration_suite_is_wired(self):
        self.assertIn("bash ops/integration/article-images.sh", (ROOT / "Makefile").read_text(encoding="utf-8"))
        workflow = (ROOT / ".github/workflows/quality.yml").read_text(encoding="utf-8")
        self.assertIn("article-images", re.search(r"suite: \[(.+)\]", workflow).group(1).split(", "))
        self.assertIn("if: matrix.suite == 'article-images'", workflow)
        self.assertIn(".artifacts/article-images/screenshots/", workflow)


if __name__ == "__main__":
    unittest.main()
