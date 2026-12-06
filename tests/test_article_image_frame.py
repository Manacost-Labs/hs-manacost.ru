"""Contract tests for the article image frame (rounded corners, shadow, caption on the picture)."""

from __future__ import annotations

import json
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import textwrap
import unittest


ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-article-image-frame.php"
ASSETS = ROOT / "wordpress/mu-plugins/hs-article-image-frame"
PHP_BINARY = shutil.which("php") or "/usr/bin/php"

# Minimal WordPress surface. WP_HTML_Tag_Processor is reduced to one <img> tag; the real class
# runs in ops/integration/image-frame.sh.
STUBS = r"""
define('ABSPATH', '/fixture/');
$GLOBALS['filters'] = [];
$GLOBALS['actions'] = [];
$GLOBALS['meta'] = [];
$GLOBALS['mime'] = [];
$GLOBALS['files'] = [];
$GLOBALS['styles'] = [];
$GLOBALS['scripts'] = [];
$GLOBALS['singular'] = true;
$GLOBALS['queried'] = null;

class WP_Post { public $post_content = ''; public function __construct($content) { $this->post_content = $content; } }

final class WP_HTML_Tag_Processor {
    private string $html;
    private array $classes = [];
    private bool $found = false;
    public function __construct(string $html) { $this->html = $html; }
    public function next_tag($query = null): bool {
        $this->found = 1 === preg_match('/^<img\b/i', $this->html);
        if ($this->found) {
            $class = $this->get_attribute('class');
            $this->classes = is_string($class) ? preg_split('/\s+/', trim($class), -1, PREG_SPLIT_NO_EMPTY) : [];
        }
        return $this->found;
    }
    public function get_attribute(string $name) {
        return preg_match('/\s' . preg_quote($name, '/') . '="([^"]*)"/i', $this->html, $m) ? html_entity_decode($m[1]) : null;
    }
    public function has_class(string $class): ?bool { return $this->found ? in_array($class, $this->classes, true) : null; }
    public function add_class(string $class): bool { if (!in_array($class, $this->classes, true)) { $this->classes[] = $class; } return true; }
    public function get_updated_html(): string {
        $value = implode(' ', $this->classes);
        if (null === $this->get_attribute('class')) {
            return preg_replace('/^<img\b/i', '<img class="' . $value . '"', $this->html, 1);
        }
        return preg_replace('/\sclass="[^"]*"/i', ' class="' . $value . '"', $this->html, 1);
    }
}

function add_filter($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['filters'][$hook][] = [$callback, $priority, $args]; }
function add_action($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['actions'][$hook][] = [$callback, $priority, $args]; }
function get_post_mime_type($id) { return $GLOBALS['mime'][$id] ?? false; }
function get_post_meta($id, $key, $single) { return $GLOBALS['meta'][$id][$key] ?? ''; }
function update_post_meta($id, $key, $value) { $GLOBALS['meta'][$id][$key] = $value; return true; }
function delete_post_meta($id, $key) { unset($GLOBALS['meta'][$id][$key]); return true; }
function get_attached_file($id) { return $GLOBALS['files'][$id] ?? false; }
function wp_get_registered_image_subsizes() {
    return [
        'thumbnail' => ['width' => 150, 'height' => 150, 'crop' => true],
        'medium' => ['width' => 300, 'height' => 300, 'crop' => false],
        'large' => ['width' => 1024, 'height' => 1024, 'crop' => false],
        'td_80x60' => ['width' => 80, 'height' => 60, 'crop' => true],
    ];
}
function path_join($base, $path) { return rtrim($base, '/') . '/' . ltrim($path, '/'); }
function wp_basename($path) { return basename($path); }
function is_singular() { return $GLOBALS['singular']; }
function get_queried_object() { return $GLOBALS['queried']; }
function plugins_url($path, $file) { return 'https://hs-manacost.ru/wp-content/mu-plugins/' . $path; }
function wp_enqueue_style($handle, $src, $deps, $ver) { $GLOBALS['styles'][$handle] = $src; }
function wp_enqueue_script($handle, $src, $deps, $ver, $args) { $GLOBALS['scripts'][$handle] = [$src, $args]; }
"""


def php_available() -> bool:
    return Path(PHP_BINARY).exists()


class ArticleImageFrameTest(unittest.TestCase):
    def run_php(self, body: str) -> dict[str, object]:
        script = STUBS + f"\nrequire {json.dumps(str(PLUGIN))};\n" + textwrap.dedent(body)
        result = subprocess.run(
            [PHP_BINARY, "-d", "error_reporting=E_ALL", "-d", "display_errors=stderr", "-r", script],
            capture_output=True,
            text=True,
            timeout=60,
            check=False,
        )
        self.assertEqual(result.returncode, 0, result.stderr + result.stdout)
        self.assertEqual(result.stderr.strip(), "", result.stderr)
        return json.loads(result.stdout)

    def mark(self, cases: dict[str, tuple[str, str, int]], mime: dict[int, str], meta: dict[int, str] | None = None) -> dict[str, str]:
        return self.run_php(
            f"""
            $GLOBALS['mime'] = {self.php_array(mime)};
            foreach ({self.php_array(meta or {})} as $id => $value) {{ $GLOBALS['meta'][$id]['_hs_image_opacity'] = $value; }}
            $out = [];
            foreach ({self.php_array({k: list(v) for k, v in cases.items()})} as $name => $case) {{
                $out[$name] = HS_Article_Image_Frame::mark_image($case[0], $case[1], $case[2]);
            }}
            echo json_encode($out);
            """
        )

    @staticmethod
    def php_array(value: object) -> str:
        return "json_decode(" + json.dumps(json.dumps(value)) + ", true)"

    @staticmethod
    def classes(tag: str) -> set[str]:
        match = re.search(r'\sclass="([^"]*)"', tag)
        return set(match.group(1).split()) if match else set()

    def test_registers_render_upload_and_optimizer_hooks(self) -> None:
        result = self.run_php("echo json_encode(['filters' => array_keys($GLOBALS['filters']), 'actions' => array_keys($GLOBALS['actions'])]);")
        self.assertEqual(
            set(result["filters"]),
            {
                "wp_content_img_tag",
                "wp_generate_attachment_metadata",
                "rocket_rucss_external_exclusions",
                "perfmatters_rucss_excluded_stylesheets",
                "rocket_delay_js_exclusions",
                "perfmatters_delay_js_exclusions",
            },
        )
        self.assertEqual(result["actions"], ["wp_enqueue_scripts"])

    def test_full_pictures_get_the_frame_and_unknown_ones_the_probe(self) -> None:
        big = '<img class="aligncenter wp-image-{id} size-full" src="https://hs-manacost.ru/wp-content/uploads/a.{ext}" alt="" width="760" height="380" />'
        out = self.mark(
            {
                "jpeg": (big.format(id=1, ext="jpg"), "the_content", 1),
                "png_opaque": (big.format(id=2, ext="png"), "the_content", 2),
                "png_cutout": (big.format(id=3, ext="png"), "the_content", 3),
                "png_unknown": (big.format(id=4, ext="png"), "the_content", 4),
                "webp_unknown": (big.format(id=5, ext="webp"), "the_content", 5),
                "garbage_meta": (big.format(id=6, ext="png"), "the_content", 6),
            },
            {1: "image/jpeg", 2: "image/png", 3: "image/png", 4: "image/png", 5: "image/webp", 6: "image/png"},
            {2: "opaque", 3: "transparent", 6: "maybe"},
        )
        self.assertIn("hs-img-full", self.classes(out["jpeg"]))
        self.assertIn("hs-img-full", self.classes(out["png_opaque"]))
        self.assertEqual(out["png_cutout"], big.format(id=3, ext="png"), "a cut-out asset must stay untouched")
        for name in ("png_unknown", "webp_unknown", "garbage_meta"):
            self.assertIn("hs-img-probe", self.classes(out[name]), name)
            self.assertNotIn("hs-img-full", self.classes(out[name]), name)
        self.assertTrue({"aligncenter", "size-full", "wp-image-1"} <= self.classes(out["jpeg"]), "existing classes are kept")

    def test_small_opted_out_foreign_and_non_content_pictures_stay_untouched(self) -> None:
        cases = {
            "icon": ('<img class="wp-image-1" src="i.jpg" width="100" height="100" />', "the_content", 1),
            "separator": ('<img class="wp-image-1" src="s.jpg" width="649" height="47" />', "the_content", 1),
            "no_size": ('<img class="wp-image-1" src="n.jpg" />', "the_content", 1),
            "opt_out": ('<img class="wp-image-1 hs-img-noframe" src="o.jpg" width="760" height="380" />', "the_content", 1),
            "smiley": ('<img class="wp-smiley" src="e.png" width="760" height="380" />', "the_content", 1),
            "already": ('<img class="wp-image-1 hs-img-full" src="a.jpg" width="760" height="380" />', "the_content", 1),
            "not_media_library": ('<img src="https://example.com/a.jpg" width="760" height="380" />', "the_content", 0),
            "excerpt": ('<img class="wp-image-1" src="x.jpg" width="760" height="380" />', "the_excerpt", 1),
            "widget": ('<img class="wp-image-1" src="w.jpg" width="760" height="380" />', "widget_text_content", 1),
        }
        out = self.mark(cases, {1: "image/jpeg"})
        for name, case in cases.items():
            self.assertEqual(out[name], case[0], name)

    def test_minimum_size_is_inclusive(self) -> None:
        out = self.mark(
            {"edge": ('<img class="wp-image-1" src="e.jpg" width="120" height="80" />', "the_content", 1)},
            {1: "image/jpeg"},
        )
        self.assertIn("hs-img-full", self.classes(out["edge"]))

    @unittest.skipUnless(php_available(), "php is required")
    def test_upload_classifies_real_files_and_ignores_jpeg(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            result = self.run_php(
                f"""
                $dir = {json.dumps(directory)};
                // Opaque screenshot saved with an alpha channel.
                $shot = imagecreatetruecolor(320, 200); imagesavealpha($shot, true); imagealphablending($shot, false);
                imagefill($shot, 0, 0, imagecolorallocatealpha($shot, 30, 60, 90, 0)); imagepng($shot, "$dir/shot.png");
                // Card on a transparent background: clear corners.
                $card = imagecreatetruecolor(240, 330); imagesavealpha($card, true); imagealphablending($card, false);
                imagefill($card, 0, 0, imagecolorallocatealpha($card, 0, 0, 0, 127));
                imagefilledrectangle($card, 20, 20, 219, 309, imagecolorallocatealpha($card, 200, 150, 60, 0)); imagepng($card, "$dir/card.png");
                // Cropped thumbnail of the card is opaque: the classifier must not trust a crop.
                $thumb = imagecreatetruecolor(150, 150); imagesavealpha($thumb, true); imagealphablending($thumb, false);
                imagefill($thumb, 0, 0, imagecolorallocatealpha($thumb, 200, 150, 60, 0)); imagepng($thumb, "$dir/card-150x150.png");
                imagepng($card, "$dir/card-218x300.png");
                // Palette PNG with a transparent index, and a transparent GIF.
                $pal = imagecreate(200, 120); $bg = imagecolorallocate($pal, 255, 255, 255); imagecolortransparent($pal, $bg);
                imagefilledrectangle($pal, 40, 30, 160, 90, imagecolorallocate($pal, 10, 10, 10)); imagepng($pal, "$dir/pal.png"); imagegif($pal, "$dir/pal.gif");
                // Opaque palette PNG.
                $flat = imagecreate(200, 120); imagecolorallocate($flat, 90, 90, 90); imagepng($flat, "$dir/flat.png");
                // Barely translucent single pixel inside an otherwise opaque picture.
                $dot = imagecreatetruecolor(64, 64); imagesavealpha($dot, true); imagealphablending($dot, false);
                imagefill($dot, 0, 0, imagecolorallocatealpha($dot, 30, 60, 90, 0));
                imagesetpixel($dot, 63, 63, imagecolorallocatealpha($dot, 30, 60, 90, 40)); imagepng($dot, "$dir/dot.png");
                $webp = function_exists('imagewebp');
                if ($webp) {{ imagewebp($card, "$dir/card.webp", 100); imagewebp($shot, "$dir/shot.webp", 90); }}
                imagejpeg($shot, "$dir/photo.jpg");

                $GLOBALS['mime'] = [1 => 'image/png', 2 => 'image/png', 3 => 'image/png', 4 => 'image/gif', 5 => 'image/png', 6 => 'image/png', 7 => 'image/webp', 8 => 'image/webp', 9 => 'image/jpeg', 10 => 'image/png', 11 => 'image/png'];
                $GLOBALS['files'] = [1 => "$dir/shot.png", 2 => "$dir/card.png", 3 => "$dir/pal.png", 4 => "$dir/pal.gif", 5 => "$dir/flat.png", 6 => "$dir/dot.png", 7 => "$dir/card.webp", 8 => "$dir/shot.webp", 9 => "$dir/photo.jpg", 10 => "$dir/missing.png", 11 => "$dir/shot.png"];
                $sizes = ['2' => ['thumbnail' => ['file' => 'card-150x150.png', 'width' => 150, 'height' => 150], 'medium' => ['file' => 'card-218x300.png', 'width' => 218, 'height' => 300]]];
                $out = ['webp' => $webp];
                foreach (array_keys($GLOBALS['files']) as $id) {{
                    // Not $meta: this code runs in global scope, where $meta is the stubbed meta store.
                    $metadata = ['width' => 1, 'height' => 1, 'sizes' => $sizes[(string) $id] ?? []];
                    $returned = HS_Article_Image_Frame::classify_upload($metadata, $id);
                    $out['unchanged'][$id] = $returned === $metadata;
                    $out['opacity'][$id] = $GLOBALS['meta'][$id]['_hs_image_opacity'] ?? null;
                }}
                // A file that can no longer be read clears an old answer instead of keeping it.
                $GLOBALS['meta'][12]['_hs_image_opacity'] = 'opaque';
                $GLOBALS['mime'][12] = 'image/png';
                file_put_contents("$dir/broken.png", 'not a picture');
                $GLOBALS['files'][12] = "$dir/broken.png";
                HS_Article_Image_Frame::classify_upload(['sizes' => []], 12);
                $out['broken'] = $GLOBALS['meta'][12]['_hs_image_opacity'] ?? null;
                $out['passthrough'] = HS_Article_Image_Frame::classify_upload('not-array', 1);
                echo json_encode($out);
                """
            )
        opacity = result["opacity"]
        self.assertEqual(opacity["1"], "opaque", "a screenshot with an opaque alpha channel is a full picture")
        self.assertEqual(opacity["2"], "transparent", "the uncropped copy shows the card's clear corners")
        self.assertEqual(opacity["3"], "transparent")
        self.assertEqual(opacity["4"], "transparent")
        self.assertEqual(opacity["5"], "opaque")
        self.assertEqual(opacity["6"], "transparent", "a translucent edge pixel marks a cut-out")
        if result["webp"]:
            self.assertEqual(opacity["7"], "transparent")
            self.assertEqual(opacity["8"], "opaque")
        self.assertIsNone(opacity["9"], "JPEG is opaque by format and needs no stored answer")
        self.assertIsNone(opacity["10"], "a missing file stays unknown for the browser probe")
        self.assertEqual(opacity["11"], "opaque")
        self.assertTrue(all(result["unchanged"].values()), f"metadata must be returned unchanged: {result['unchanged']}")
        self.assertIsNone(result["broken"])
        self.assertEqual(result["passthrough"], "not-array")

    def test_large_originals_are_left_to_the_browser(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            result = self.run_php(
                f"""
                $dir = {json.dumps(directory)};
                // Header-only check: a 4000x3001 PNG is over the 12 MP decode limit.
                $big = imagecreatetruecolor(4000, 3001); imagepng($big, "$dir/big.png", 9);
                $GLOBALS['mime'][1] = 'image/png';
                $GLOBALS['files'][1] = "$dir/big.png";
                HS_Article_Image_Frame::classify_upload(['sizes' => []], 1);
                echo json_encode(['opacity' => $GLOBALS['meta'][1]['_hs_image_opacity'] ?? null]);
                """
            )
        self.assertIsNone(result["opacity"])

    def test_assets_load_only_on_singular_content_with_media_library_pictures(self) -> None:
        result = self.run_php(
            """
            $out = [];
            foreach (['with' => [true, '<img class="wp-image-5" src="a.png">'], 'without' => [true, '<p>Текст</p>'], 'archive' => [false, '<img class="wp-image-5">']] as $name => $case) {
                $GLOBALS['styles'] = []; $GLOBALS['scripts'] = [];
                $GLOBALS['singular'] = $case[0];
                $GLOBALS['queried'] = new WP_Post($case[1]);
                HS_Article_Image_Frame::enqueue();
                $out[$name] = ['styles' => $GLOBALS['styles'], 'scripts' => $GLOBALS['scripts']];
            }
            echo json_encode($out);
            """
        )
        self.assertEqual(
            result["with"]["styles"],
            {"hs-article-image-frame": "https://hs-manacost.ru/wp-content/mu-plugins/hs-article-image-frame/frame.css"},
        )
        script = result["with"]["scripts"]["hs-article-image-frame"]
        self.assertTrue(script[0].endswith("/hs-article-image-frame/frame.js"))
        self.assertEqual(script[1], {"in_footer": True, "strategy": "defer"})
        self.assertEqual(result["without"], {"styles": [], "scripts": []})
        self.assertEqual(result["archive"], {"styles": [], "scripts": []})

    def test_optimizers_keep_the_stylesheet_and_do_not_delay_the_probe(self) -> None:
        result = self.run_php(
            """
            echo json_encode([
                'css' => HS_Article_Image_Frame::keep_stylesheet(['/a.css']),
                'js' => HS_Article_Image_Frame::keep_script([]),
                'twice' => HS_Article_Image_Frame::keep_script(HS_Article_Image_Frame::keep_script([])),
                'odd' => HS_Article_Image_Frame::keep_script('x'),
            ]);
            """
        )
        self.assertEqual(result["css"], ["/a.css", "/wp-content/mu-plugins/hs-article-image-frame/frame.css"])
        self.assertEqual(result["js"], ["/wp-content/mu-plugins/hs-article-image-frame/frame.js"])
        self.assertEqual(result["twice"], result["js"])
        self.assertEqual(result["odd"], "x")

    def test_stylesheet_keeps_the_reference_geometry(self) -> None:
        css = (ASSETS / "frame.css").read_text(encoding="utf-8")
        self.assertRegex(css, r"\.hs-img-full\s*\{[^}]*border-radius:\s*6px;[^}]*box-shadow:\s*5px 5px 18px rgba\(0, 0, 0, 0\.9\);")
        self.assertIn(".wp-caption:has(> .hs-img-full, > a > .hs-img-full) > .wp-caption-text", css)
        self.assertIn("pointer-events: none;", css, "the caption must not block the lightbox click")
        self.assertIn('html[data-hs-theme="dark"]', css, "the dark theme must not mute the caption on the picture")
        self.assertNotIn("hs-img-probe", css, "an unclassified picture must look exactly as before")

    def test_browser_probe_matches_the_server_rule(self) -> None:
        js = (ASSETS / "frame.js").read_text(encoding="utf-8")
        self.assertIn("var OPAQUE_ALPHA = 250;", js)
        self.assertIn("indexOf('data:') === 0", js, "lazy-load placeholders must not be classified")
        php = (ASSETS / "class-hs-image-opacity.php").read_text(encoding="utf-8")
        self.assertIn("private const ALPHA_TOLERANCE = 2;", php)


if __name__ == "__main__":
    unittest.main()
