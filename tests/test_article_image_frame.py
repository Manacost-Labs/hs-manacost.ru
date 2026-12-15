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

# Minimal WordPress surface. WP_HTML_Tag_Processor is reduced to start tags, class edits and
# bookmarks; the real class runs in ops/integration/image-frame.sh.
STUBS = r"""
define('ABSPATH', '/fixture/');
$GLOBALS['filters'] = [];
$GLOBALS['actions'] = [];
$GLOBALS['meta'] = [];
$GLOBALS['mime'] = [];
$GLOBALS['basedir'] = '/fixture/uploads';
$GLOBALS['styles'] = [];
$GLOBALS['scripts'] = [];
$GLOBALS['singular'] = true;
$GLOBALS['queried'] = null;

class WP_Post { public $post_content = ''; public function __construct($content) { $this->post_content = $content; } }

final class WP_HTML_Tag_Processor {
    private string $html;
    private array $tags = [];
    private int $cursor = -1;
    private array $bookmarks = [];
    public function __construct(string $html) {
        $this->html = $html;
        preg_match_all('/<([a-zA-Z][a-zA-Z0-9]*)\b([^>]*)>/', $html, $found, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        foreach ($found as $tag) {
            $this->tags[] = ['name' => strtoupper($tag[1][0]), 'attrs' => $tag[2][0], 'offset' => $tag[2][1], 'add' => [], 'set' => []];
        }
    }
    public function next_tag($query = null): bool {
        $name = is_array($query) ? ($query['tag_name'] ?? null) : $query;
        $class = is_array($query) ? ($query['class_name'] ?? null) : null;
        for ($i = $this->cursor + 1; $i < count($this->tags); $i++) {
            if ((null === $name || strtoupper($name) === $this->tags[$i]['name']) && (null === $class || in_array($class, $this->classes($i), true))) {
                $this->cursor = $i;
                return true;
            }
        }
        $this->cursor = count($this->tags);
        return false;
    }
    private function attribute(int $i, string $name) {
        // Double-quoted, single-quoted or unquoted values, like the real HTML API.
        if (!preg_match('/\s' . preg_quote($name, '/') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $this->tags[$i]['attrs'], $m)) {
            return null;
        }
        $value = isset($m[3]) && '' !== $m[3] ? $m[3] : (isset($m[2]) && '' !== $m[2] ? $m[2] : $m[1]);
        return html_entity_decode($value);
    }
    private function classes(int $i): array {
        $class = $this->attribute($i, 'class');
        $list = is_string($class) ? preg_split('/\s+/', trim($class), -1, PREG_SPLIT_NO_EMPTY) : [];
        return array_values(array_unique(array_merge($list, $this->tags[$i]['add'])));
    }
    public function get_attribute(string $name) {
        if (!isset($this->tags[$this->cursor])) { return null; }
        return $this->tags[$this->cursor]['set'][$name] ?? $this->attribute($this->cursor, $name);
    }
    public function get_tag(): ?string { return $this->tags[$this->cursor]['name'] ?? null; }
    public function set_attribute(string $name, string $value): bool {
        if (!isset($this->tags[$this->cursor])) { return false; }
        $this->tags[$this->cursor]['set'][$name] = $value;
        return true;
    }
    public function has_class(string $class): ?bool { return isset($this->tags[$this->cursor]) ? in_array($class, $this->classes($this->cursor), true) : null; }
    public function add_class(string $class): bool {
        if (!isset($this->tags[$this->cursor])) { return false; }
        $this->tags[$this->cursor]['add'][] = $class;
        return true;
    }
    public function set_bookmark(string $name): bool {
        if (!isset($this->tags[$this->cursor])) { return false; }
        $this->bookmarks[$name] = $this->cursor;
        return true;
    }
    public function seek(string $name): bool {
        if (!isset($this->bookmarks[$name])) { return false; }
        $this->cursor = $this->bookmarks[$name];
        return true;
    }
    public function get_updated_html(): string {
        $html = $this->html;
        for ($i = count($this->tags) - 1; $i >= 0; $i--) {
            if (!$this->tags[$i]['add'] && !$this->tags[$i]['set']) { continue; }
            $attrs = $this->tags[$i]['attrs'];
            $new = $attrs;
            if ($this->tags[$i]['add']) {
                $value = implode(' ', $this->classes($i));
                $new = null === $this->attribute($i, 'class') ? ' class="' . $value . '"' . $new : preg_replace('/\sclass="[^"]*"/i', ' class="' . $value . '"', $new, 1);
            }
            foreach ($this->tags[$i]['set'] as $name => $value) {
                $new = null === $this->attribute($i, $name) ? ' ' . $name . '="' . $value . '"' . $new : preg_replace('/\s' . preg_quote($name, '/') . '="[^"]*"/i', ' ' . $name . '="' . $value . '"', $new, 1);
            }
            $html = substr_replace($html, $new, $this->tags[$i]['offset'], strlen($attrs));
        }
        return $html;
    }
}

function add_filter($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['filters'][$hook][] = [$callback, $priority, $args]; }
function add_action($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['actions'][$hook][] = [$callback, $priority, $args]; }
function get_post_mime_type($id) { return $GLOBALS['mime'][$id] ?? false; }
function get_post_meta($id, $key, $single) { return $GLOBALS['meta'][$id][$key] ?? ''; }
function update_post_meta($id, $key, $value) { $GLOBALS['meta'][$id][$key] = $value; return true; }
function delete_post_meta($id, $key) { unset($GLOBALS['meta'][$id][$key]); return true; }
function wp_get_upload_dir() { return ['basedir' => $GLOBALS['basedir'], 'baseurl' => 'https://hs-manacost.ru/wp-content/uploads']; }
function wp_get_registered_image_subsizes() {
    return [
        'thumbnail' => ['width' => 150, 'height' => 150, 'crop' => true],
        'tiny' => ['width' => 40, 'height' => 0, 'crop' => false],
        'medium' => ['width' => 300, 'height' => 300, 'crop' => false],
        'large' => ['width' => 1024, 'height' => 1024, 'crop' => false],
        'td_80x60' => ['width' => 80, 'height' => 60, 'crop' => true],
    ];
}
function path_join($base, $path) { return rtrim($base, '/') . '/' . ltrim($path, '/'); }
function wp_basename($path) { return basename($path); }
function wp_strip_all_tags($text) { return strip_tags($text); }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_script_is($handle, $list = 'enqueued') { return $GLOBALS['script_enqueued'] ?? true; }
function shortcode_exists($tag) { return in_array($tag, $GLOBALS['shortcodes'] ?? ['spoiler', 'caption', 'hs_card', 'su_spoiler'], true); }
// WordPress 6.9.7 core get_shortcode_regex(), unchanged apart from layout.
function get_shortcode_regex($tagnames = null) {
    $tagregexp = implode('|', array_map('preg_quote', $tagnames));
    return '\\[' . '(\\[?)' . "($tagregexp)" . '(?![\\w-])' . '(' . '[^\\]\\/]*' . '(?:' . '\\/(?!\\])' . '[^\\]\\/]*' . ')*?' . ')'
        . '(?:' . '(\\/)' . '\\]' . '|' . '\\]' . '(?:' . '(' . '[^\\[]*+' . '(?:' . '\\[(?!\\/\\2\\])' . '[^\\[]*+' . ')*+' . ')' . '\\[\\/\\2\\]' . ')?' . ')' . '(\\]?)';
}
function is_singular() { return $GLOBALS['singular']; }
function get_queried_object() { return $GLOBALS['queried']; }
function plugins_url($path, $file) { return 'https://fixture.invalid/wp-content/mu-plugins/' . $path; }
function wp_enqueue_style($handle, $src, $deps, $ver) { $GLOBALS['styles'][$handle] = $src; }
function wp_enqueue_script($handle, $src, $deps, $ver, $args) { $GLOBALS['scripts'][$handle] = [$src, $args]; }

// RGB PNG with a tRNS colour key, written byte by byte (GD cannot produce one on demand).
function rgb_key_png(string $path, int $w, int $h, callable $pixel, array $key): void {
    $chunk = function (string $type, string $data): string { return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data)); };
    $rows = '';
    for ($y = 0; $y < $h; $y++) { $rows .= "\0"; for ($x = 0; $x < $w; $x++) { $rows .= implode('', array_map('chr', $pixel($x, $y))); } }
    file_put_contents($path, "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0))
        . $chunk('tRNS', pack('nnn', $key[0], $key[1], $key[2])) . $chunk('IDAT', gzcompress($rows)) . $chunk('IEND', ''));
}
"""


def php_available() -> bool:
    return Path(PHP_BINARY).exists()


@unittest.skipUnless(php_available(), "php is required")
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

    @staticmethod
    def php_value(value: object) -> str:
        return "json_decode(" + json.dumps(json.dumps(value)) + ", true)"

    def mark(self, cases: dict[str, tuple[str, str, int]], mime: dict[int, str], meta: dict[int, str] | None = None) -> dict[str, str]:
        return self.run_php(
            f"""
            $GLOBALS['mime'] = {self.php_value(mime)};
            foreach ({self.php_value(meta or {})} as $id => $value) {{ $GLOBALS['meta'][$id]['_hs_image_opacity'] = $value; }}
            $out = [];
            foreach ({self.php_value({k: list(v) for k, v in cases.items()})} as $name => $case) {{
                $out[$name] = HS_Article_Image_Frame::mark_image($case[0], $case[1], $case[2]);
            }}
            echo json_encode($out);
            """
        )

    def captions(self, cases: dict[str, tuple[str, str]], mime: dict[int, str], meta: dict[int, str] | None = None) -> dict[str, str]:
        return self.run_php(
            f"""
            $GLOBALS['mime'] = {self.php_value(mime)};
            foreach ({self.php_value(meta or {})} as $id => $value) {{ $GLOBALS['meta'][$id]['_hs_image_opacity'] = $value; }}
            $out = [];
            foreach ({self.php_value({k: list(v) for k, v in cases.items()})} as $name => $case) {{
                $out[$name] = HS_Article_Image_Frame::mark_caption($case[0], $case[1]);
            }}
            echo json_encode($out);
            """
        )

    @staticmethod
    def classes(tag: str) -> set[str]:
        match = re.search(r'\sclass="([^"]*)"', tag)
        return set(match.group(1).split()) if match else set()

    @staticmethod
    def figure(image_id: int, width: int, height: int, caption: str, extra: str = "", html5: bool = True, align: str = "aligncenter") -> str:
        image = f'<a href="/a.png"><img class="wp-image-{image_id} size-full{extra}" src="/a.png" alt="" width="{width}" height="{height}" /></a>'
        if html5:
            return f'<figure id="attachment_{image_id}" style="width: {width}px" class="wp-caption {align}">{image}<figcaption id="caption-attachment-{image_id}" class="wp-caption-text">{caption}</figcaption></figure>'
        return f'<div id="attachment_{image_id}" style="width: {width + 10}px" class="wp-caption {align}">{image}<p id="caption-attachment-{image_id}" class="wp-caption-text">{caption}</p></div>'

    def test_registers_render_upload_and_optimizer_hooks(self) -> None:
        result = self.run_php("echo json_encode(['filters' => array_keys($GLOBALS['filters']), 'actions' => array_keys($GLOBALS['actions'])]);")
        self.assertEqual(
            set(result["filters"]),
            {
                "the_content",
                "wp_content_img_tag",
                "svl_inner_content",
                "do_shortcode_tag",
                "wp_generate_attachment_metadata",
                "rocket_rucss_external_exclusions",
                "perfmatters_rucss_excluded_stylesheets",
                "rocket_delay_js_exclusions",
                "perfmatters_delay_js_exclusions",
            },
        )
        self.assertEqual(result["actions"], ["wp_enqueue_scripts"])

    def test_author_media_runs_before_shortcodes(self) -> None:
        result = self.run_php("echo json_encode(array_map(fn ($f) => $f[1], $GLOBALS['filters']['the_content']));")
        self.assertEqual(result, [9], "after autoembed (8), before do_shortcode (11): shortcode markup is never marked")

    def test_unlocked_vip_illustrations_get_the_frame(self) -> None:
        locker = ROOT / "wordpress/plugins/koloda-vip-locker/svl-unlock.php"
        result = self.run_php(
            f"require {json.dumps(str(locker))};\n"
            + """
            function setup_postdata($post) {}
            function wp_reset_postdata() {}
            function wpautop($content) { return '<p>' . $content . '</p>'; }
            function shortcode_unautop($content) { return $content; }
            function do_shortcode($content) { return $content; }
            function apply_filters($hook, $content) {
                foreach ($GLOBALS['filters'][$hook] ?? [] as [$callback]) { $content = $callback($content); }
                return $content;
            }
            $GLOBALS['script_enqueued'] = false; // This render runs in the unlock REST request.
            $GLOBALS['mime'] = [1 => 'image/jpeg', 2 => 'image/png', 3 => 'image/webp'];
            $GLOBALS['meta'][2]['_hs_image_opacity'] = 'transparent';
            $body = <<<'HTML'
            <img class="aligncenter size-full wp-image-1" src="/picture.jpg" width="1195" height="423" alt="Art" />
            <img class="wp-image-2" src="/card.png" width="640" height="360" alt="" />
            <img class="wp-image-3" src="/old.webp" width="640" height="360" alt="" />
            <img src="https://bnetcmsus-a.akamaihd.net/example.gif" alt="" />
            <img class="wp-image-1 hs-img-noframe" src="/picture.jpg" width="1195" height="423" alt="" />
            <img class="hs-article-card__image wp-image-1" src="/picture.jpg" width="640" height="360" alt="" />
            <img class="wp-image-1" src="/separator.jpg" width="640" height="47" alt="" />
            HTML;
            $post = new WP_Post($body);
            echo json_encode(['html' => svl_unlock_render($post, $body), 'stored' => $post->post_content]);
            """
        )
        original = re.findall(r"<img\b[^>]+>", result["stored"])
        rendered = re.findall(r"<img\b[^>]+>", result["html"])
        self.assertEqual(len(rendered), 7)
        self.assertIn("hs-img-full", self.classes(rendered[0]))
        self.assertIn('alt="Art"', rendered[0])
        self.assertIn("hs-img-probe", self.classes(rendered[2]))
        self.assertIn("hs-img-probe", self.classes(rendered[3]))
        self.assertIn('crossorigin="anonymous"', rendered[3])
        for index in (1, 4, 5, 6):
            self.assertEqual(rendered[index], original[index])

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
            # Components stored as HTML and pictures authors opted out keep their own look.
            "card": ('<img class="hs-article-card__image wp-image-1" src="c.jpg" width="640" height="360" />', "the_content", 1),
            "guide_separator": ('<img class="hsog-sep wp-image-1" src="s.jpg" width="696" height="120" />', "the_content", 1),
            "no_shadow": ('<img class="aligncenter wp-image-1 no-shadow" src="n.jpg" width="760" height="380" />', "the_content", 1),
            "emoji": ('<img class="emoji wp-image-1" src="e.jpg" width="760" height="380" />', "the_content", 1),
            "unknown_panel_class": ('<img class="hs-img-avatar wp-image-1" src="a.jpg" width="760" height="380" />', "the_content", 1),
            "unknown_phone_class": ('<img class="hs-img-m-foo wp-image-1" src="a.jpg" width="760" height="380" />', "the_content", 1),
            "bare_animation_class": ('<img class="td-animation-stack wp-image-1" src="a.jpg" width="760" height="380" />', "the_content", 1),
        }
        out = self.mark(cases, {1: "image/jpeg"})
        for name, case in cases.items():
            self.assertEqual(out[name], case[0], name)

    def test_authors_classes_keep_the_frame(self) -> None:
        cases = {
            "modal": ('<img class="td-modal-image aligncenter wp-image-1 size-full" src="m.jpg" width="760" height="380" />', "the_content", 1),
            "guide_picture": ('<img class="hsog-center-img hsog-clear wp-image-1" src="g.jpg" width="696" height="392" />', "the_content", 1),
            "panel_share": ('<img class="alignleft wp-image-1 size-full hs-img-w50 hs-img-m-keep" src="p.jpg" width="760" height="380" />', "the_content", 1),
            # Newspaper's animation class, saved into old articles from copied page HTML.
            "copied_newspaper": ('<img class="td-animation-stack-type0-2 aligncenter wp-image-1 td-modal-image" src="o.jpg" width="760" height="380" />', "the_content", 1),
        }
        out = self.mark(cases, {1: "image/jpeg"})
        for name in cases:
            self.assertIn("hs-img-full", self.classes(out[name]), name)

    def test_minimum_size_is_inclusive(self) -> None:
        out = self.mark(
            {"edge": ('<img class="wp-image-1" src="e.jpg" width="120" height="80" />', "the_content", 1)},
            {1: "image/jpeg"},
        )
        self.assertIn("hs-img-full", self.classes(out["edge"]))

    def test_caption_goes_over_known_full_pictures_only_when_it_fits(self) -> None:
        long_caption = "Очень длинная подпись к картинке, которая не поместится поверх неё на узком экране телефона"
        cases = {
            "jpeg": (self.figure(1, 760, 380, "Ученица ведьмы, полный арт"), "caption"),
            "old_shortcode": (self.figure(1, 760, 380, "Подпись"), "wp_caption"),
            "html4": (self.figure(1, 760, 380, "Подпись", html5=False), "caption"),
            "png_opaque": (self.figure(2, 760, 380, "Стандартное поле: Классика"), "caption"),
            "with_link": (self.figure(1, 760, 380, 'Источник: <a href="https://example.com/">Blizzard</a>'), "caption"),
            "png_unknown": (self.figure(3, 760, 380, "Пока неизвестно"), "caption"),
            "png_cutout": (self.figure(4, 480, 660, "Карта"), "caption"),
            "long": (self.figure(1, 760, 380, long_caption), "caption"),
            "narrow": (self.figure(1, 200, 300, "Подпись"), "caption"),
            "banner": (self.figure(1, 760, 250, "Подпись"), "caption"),
            "empty": (self.figure(1, 760, 380, " "), "caption"),
            "opt_out": (self.figure(1, 760, 380, "Подпись", " hs-img-noframe"), "caption"),
            # Sized as a share of the column (hs-article-images): judged at that share of a phone column.
            "quarter": (self.figure(1, 760, 380, "Подпись", " hs-img-w25"), "caption"),
            "three_quarters": (self.figure(1, 760, 380, "Подпись", " hs-img-w75"), "caption"),
            "full_width": (self.figure(1, 760, 380, "Подпись", " hs-img-w100"), "caption"),
            # Newspaper draws floated caption boxes 220 px wide on tablets.
            "float_left": (self.figure(1, 760, 380, "Подпись", align="alignleft"), "caption"),
            "float_right": (self.figure(1, 760, 380, "Подпись", align="alignright"), "caption"),
            "align_none": (self.figure(1, 760, 380, "Подпись", align="alignnone"), "caption"),
            "other_shortcode": (self.figure(1, 760, 380, "Подпись"), "gallery"),
        }
        out = self.captions(cases, {1: "image/jpeg", 2: "image/png", 3: "image/png", 4: "image/png"}, {2: "opaque", 4: "transparent"})
        over = {name for name, html in out.items() if "hs-caption-over" in self.classes(re.search(r"<(?:figure|div)\b[^>]*>", html).group(0))}
        self.assertEqual(over, {"jpeg", "old_shortcode", "html4", "png_opaque", "with_link", "full_width", "align_none"})
        for name in set(cases) - over:
            self.assertEqual(out[name], cases[name][0], f"{name} must stay untouched")
        self.assertNotIn("hs-caption-over", out["jpeg"].split("<a", 1)[1], "only the caption box gets the class")

    def test_caption_fit_boundaries(self) -> None:
        result = self.run_php(
            """
            $f = fn ($w, $h, $text) => HS_Article_Image_Frame::caption_fits($w, $h, $text);
            echo json_encode([
                'edge' => $f(240, 120, 'x'),
                'too_narrow' => $f(239, 400, 'x'),
                'phone_height' => $f(560, 240, 'x'),
                'phone_too_low' => $f(560, 239, 'x'),
                'cyrillic_80' => $f(760, 380, str_repeat('ж', 80)),
                // A 240 px picture shows the caption at its own width on a computer: 60 characters
                // take three lines there and need 123 px, 44 take two.
                'computer_too_low' => $f(240, 120, str_repeat('ж', 60)),
                'computer_two_lines' => $f(240, 160, str_repeat('ж', 44)),
                // 70 characters at 240 px wrap to four lines in the real bold font.
                'computer_wrap' => $f(240, 400, str_repeat('ж', 70)),
                'computer_four_lines' => $f(240, 400, str_repeat('ж', 80)),
                'cyrillic_81' => $f(760, 380, str_repeat('ж', 81)),
                'empty' => $f(760, 380, ''),
            ]);
            """
        )
        self.assertEqual(
            result,
            {
                "edge": True,
                "too_narrow": False,
                "phone_height": True,
                "phone_too_low": False,
                "cyrillic_80": True,
                "computer_too_low": False,
                "computer_two_lines": True,
                "computer_wrap": False,
                "computer_four_lines": False,
                "cyrillic_81": False,
                "empty": False,
            },
        )

    def test_upload_classifies_real_files_and_ignores_jpeg(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            result = self.run_php(
                f"""
                $dir = {json.dumps(directory)};
                $GLOBALS['basedir'] = $dir;
                mkdir("$dir/2026/12", 0777, true);
                $opaque = fn ($w, $h) => (function () use ($w, $h) {{ $i = imagecreatetruecolor($w, $h); imagesavealpha($i, true); imagealphablending($i, false); imagefill($i, 0, 0, imagecolorallocatealpha($i, 30, 60, 90, 0)); return $i; }})();
                // Opaque screenshot saved with an alpha channel.
                imagepng($opaque(320, 200), "$dir/2026/12/shot.png");
                // Card on a transparent background: clear corners.
                $card = imagecreatetruecolor(240, 330); imagesavealpha($card, true); imagealphablending($card, false);
                imagefill($card, 0, 0, imagecolorallocatealpha($card, 0, 0, 0, 127));
                imagefilledrectangle($card, 20, 20, 219, 309, imagecolorallocatealpha($card, 200, 150, 60, 0)); imagepng($card, "$dir/2026/12/card.png");
                // Its cropped thumbnail, a crop of a theme size no longer registered and a 40 px copy
                // are opaque: none of them may decide.
                imagepng($opaque(150, 150), "$dir/2026/12/card-150x150.png");
                imagepng($opaque(100, 100), "$dir/2026/12/card-100x100.png");
                // A proportional copy of a theme size no longer registered is a valid sample.
                $scaled = imagecreatetruecolor(120, 165); imagesavealpha($scaled, true); imagealphablending($scaled, false);
                imagefill($scaled, 0, 0, imagecolorallocatealpha($scaled, 0, 0, 0, 127));
                imagefilledrectangle($scaled, 10, 10, 109, 154, imagecolorallocatealpha($scaled, 200, 150, 60, 0)); imagepng($scaled, "$dir/2026/12/card-120x165.png");
                imagepng($opaque(40, 55), "$dir/2026/12/card-40x55.png");
                imagepng($card, "$dir/2026/12/card-218x300.png");
                // Palette PNG with a transparent index, and a transparent GIF.
                $pal = imagecreate(200, 120); $bg = imagecolorallocate($pal, 255, 255, 255); imagecolortransparent($pal, $bg);
                imagefilledrectangle($pal, 40, 30, 160, 90, imagecolorallocate($pal, 10, 10, 10)); imagepng($pal, "$dir/2026/12/pal.png"); imagegif($pal, "$dir/2026/12/pal.gif");
                // Opaque palette PNG.
                $flat = imagecreate(200, 120); imagecolorallocate($flat, 90, 90, 90); imagepng($flat, "$dir/2026/12/flat.png");
                // An edge pixel about two-thirds opaque: soft edge of a full picture, not a cut-out.
                $dot = $opaque(64, 64); imagesetpixel($dot, 63, 63, imagecolorallocatealpha($dot, 30, 60, 90, 40)); imagepng($dot, "$dir/2026/12/dot.png");
                // An edge pixel more than half transparent: a cut-out.
                $half = $opaque(64, 64); imagesetpixel($half, 0, 32, imagecolorallocatealpha($half, 30, 60, 90, 70)); imagepng($half, "$dir/2026/12/half.png");
                // Exported art whose one-pixel border is 90 % opaque (seen on a live article, alpha 230).
                $soft = $opaque(160, 90); imagerectangle($soft, 0, 0, 159, 89, imagecolorallocatealpha($soft, 30, 60, 90, 12)); imagepng($soft, "$dir/2026/12/soft.png");
                // RGB PNG whose white background is see-through by colour key, and one whose key colour is unused.
                rgb_key_png("$dir/2026/12/keyed.png", 120, 90, fn ($x, $y) => ($x > 20 && $x < 100 && $y > 15 && $y < 75) ? [200, 150, 60] : [255, 255, 255], [255, 255, 255]);
                rgb_key_png("$dir/2026/12/unkeyed.png", 120, 90, fn ($x, $y) => [30, 60, 90], [255, 255, 255]);
                $webp = function_exists('imagewebp');
                if ($webp) {{ imagewebp($card, "$dir/2026/12/card.webp", 100); imagewebp($opaque(320, 200), "$dir/2026/12/shot.webp", 90); }}
                imagejpeg($opaque(320, 200), "$dir/2026/12/photo.jpg");

                $files = [1 => 'shot.png', 2 => 'card.png', 3 => 'pal.png', 4 => 'pal.gif', 5 => 'flat.png', 6 => 'dot.png', 7 => 'card.webp', 8 => 'shot.webp', 9 => 'photo.jpg', 10 => 'missing.png', 11 => 'keyed.png', 12 => 'unkeyed.png', 14 => 'half.png', 15 => 'soft.png'];
                $mimes = ['png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', 'jpg' => 'image/jpeg'];
                foreach ($files as $id => $file) {{
                    $GLOBALS['mime'][$id] = $mimes[pathinfo($file, PATHINFO_EXTENSION)];
                    $GLOBALS['meta'][$id]['_wp_attached_file'] = "2026/12/$file";
                }}
                $sizes = ['2' => [
                    'thumbnail' => ['file' => 'card-150x150.png', 'width' => 150, 'height' => 150],
                    'td_100x100' => ['file' => 'card-100x100.png', 'width' => 100, 'height' => 100],
                    'td_120x0' => ['file' => 'card-120x165.png', 'width' => 120, 'height' => 165],
                    'tiny' => ['file' => 'card-40x55.png', 'width' => 40, 'height' => 55],
                    'medium' => ['file' => 'card-218x300.png', 'width' => 218, 'height' => 300],
                ]];
                $out = [
                    'webp' => $webp,
                    'order' => HS_Article_Image_Frame::sample_files(2, ['width' => 240, 'height' => 330, 'sizes' => $sizes['2']]),
                    // Without the original's size only registered uncropped sizes count.
                    'order_unsized' => HS_Article_Image_Frame::sample_files(2, ['sizes' => $sizes['2']]),
                ];
                foreach (array_keys($files) as $id) {{
                    // Not $meta: this code runs in global scope, where $meta is the stubbed meta store.
                    $metadata = '2' === (string) $id ? ['width' => 240, 'height' => 330, 'sizes' => $sizes['2']] : ['width' => 1, 'height' => 1, 'sizes' => []];
                    $returned = HS_Article_Image_Frame::classify_upload($metadata, $id);
                    $out['unchanged'][$id] = $returned === $metadata;
                    $out['opacity'][$id] = $GLOBALS['meta'][$id]['_hs_image_opacity'] ?? null;
                }}
                // A file that can no longer be read clears an old answer instead of keeping it.
                $GLOBALS['meta'][13] = ['_hs_image_opacity' => 'opaque', '_wp_attached_file' => '2026/12/broken.png'];
                $GLOBALS['mime'][13] = 'image/png';
                file_put_contents("$dir/2026/12/broken.png", 'not a picture');
                HS_Article_Image_Frame::classify_upload(['sizes' => []], 13);
                $out['broken'] = $GLOBALS['meta'][13]['_hs_image_opacity'] ?? null;
                $out['passthrough'] = HS_Article_Image_Frame::classify_upload('not-array', 1);
                echo json_encode($out);
                """
            )
        self.assertEqual(
            result["order"],
            ["2026/12/card-120x165.png", "2026/12/card-218x300.png", "2026/12/card.png"],
            "uncropped copies of at least 64 px first, then the original; crops and tiny copies never",
        )
        self.assertEqual(result["order_unsized"], ["2026/12/card-218x300.png", "2026/12/card.png"])
        opacity = result["opacity"]
        self.assertEqual(opacity["1"], "opaque", "a screenshot with an opaque alpha channel is a full picture")
        self.assertEqual(opacity["2"], "transparent", "the uncropped copy shows the card's clear corners")
        self.assertEqual(opacity["3"], "transparent")
        self.assertEqual(opacity["4"], "transparent")
        self.assertEqual(opacity["5"], "opaque")
        self.assertEqual(opacity["6"], "opaque", "a slightly translucent edge pixel does not make a cut-out")
        self.assertEqual(opacity["14"], "transparent", "a pixel more than half transparent marks a cut-out")
        self.assertEqual(opacity["15"], "opaque", "a 90 % opaque border is still a full picture")
        if result["webp"]:
            self.assertEqual(opacity["7"], "transparent")
            self.assertEqual(opacity["8"], "opaque")
        self.assertIsNone(opacity["9"], "JPEG is opaque by format and needs no stored answer")
        self.assertIsNone(opacity["10"], "a missing file stays unknown for the browser probe")
        self.assertEqual(opacity["11"], "transparent", "an RGB PNG with a colour key is a cut-out")
        self.assertEqual(opacity["12"], "opaque", "a colour key no pixel uses changes nothing")
        self.assertTrue(all(result["unchanged"].values()), f"metadata must be returned unchanged: {result['unchanged']}")
        self.assertIsNone(result["broken"])
        self.assertEqual(result["passthrough"], "not-array")

    def test_large_originals_are_left_to_the_browser(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            result = self.run_php(
                f"""
                $dir = {json.dumps(directory)};
                $GLOBALS['basedir'] = $dir;
                // 2001x2000 is just over the 4 MP decode limit.
                imagepng(imagecreatetruecolor(2001, 2000), "$dir/big.png", 9);
                imagepng(imagecreatetruecolor(2000, 2000), "$dir/edge.png", 9);
                $GLOBALS['mime'] = [1 => 'image/png', 2 => 'image/png'];
                $GLOBALS['meta'][1]['_wp_attached_file'] = 'big.png';
                $GLOBALS['meta'][2]['_wp_attached_file'] = 'edge.png';
                HS_Article_Image_Frame::classify_upload(['sizes' => []], 1);
                HS_Article_Image_Frame::classify_upload(['sizes' => []], 2);
                echo json_encode(['big' => $GLOBALS['meta'][1]['_hs_image_opacity'] ?? null, 'edge' => $GLOBALS['meta'][2]['_hs_image_opacity'] ?? null]);
                """
            )
        self.assertIsNone(result["big"])
        self.assertEqual(result["edge"], "opaque")

    def test_assets_load_only_on_singular_content_with_media_library_pictures(self) -> None:
        result = self.run_php(
            """
            $out = [];
            foreach (['with' => [true, '<img class="wp-image-5" src="a.png">'], 'without' => [true, '<p>Текст</p>'], 'archive' => [false, '<img class="wp-image-5">'], 'video' => [true, '[video mp4="a.mp4"]']] as $name => $case) {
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
            {"hs-article-image-frame": "https://fixture.invalid/wp-content/mu-plugins/hs-article-image-frame/frame.css"},
        )
        script = result["with"]["scripts"]["hs-article-image-frame"]
        self.assertTrue(script[0].endswith("/hs-article-image-frame/frame.js"))
        self.assertEqual(script[1], {"in_footer": True, "strategy": "defer"})
        self.assertEqual(result["without"], {"styles": [], "scripts": []})
        self.assertIn("hs-article-image-frame", result["video"]["styles"], "an article with only a video gets the frame too")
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

    def test_author_media_marks_linked_pictures_and_video_players(self) -> None:
        content = "\n".join(
            [
                '<img class="aligncenter" src="https://bnetcmsus-a.akamaihd.net/cms/content_entry_media/A.gif" alt="GIF" data-id="1" />',
                '<img src="https://art.hearthstonejson.com/v1/512x/X.jpg" width="512" height="512" alt="" />',
                '<img src="https://example.com/icon.png" width="40" height="40" alt="" />',
                '<img class="aligncenter wp-image-5 size-full" src="https://hs-manacost.ru/wp-content/uploads/a.png" width="760" height="380" />',
                '<img src="data:image/gif;base64,R0lGOD" alt="" />',
                '<img src="/wp-content/uploads/relative.png" alt="" />',
                '<img class="wp-smiley" src="https://s.w.org/images/core/emoji/x.png" alt="" />',
                '<img class="hs-img-noframe" src="https://example.com/keep.jpg" alt="" />',
                '<img src="https://bnetcmsus-a.akamaihd.net/B.gif" crossorigin="use-credentials" alt="" />',
                '<iframe src="//www.youtube.com/embed/k4iTRXKT26I" width="676" height="380"></iframe>',
                '<iframe style="background-color: #000;" src="//vk.com/video_ext.php?oid=1" width="853" height="480"></iframe>',
                '<iframe src="https://vkvideo.ru/video_ext.php?oid=2" width="800" height="450"></iframe>',
                '<iframe src="https://player.twitch.tv/?channel=x" width="800" height="450"></iframe>',
                '[hs_card id="CORE_001"]',
                '<img class="hs-article-card__image" src="https://hs-manacost.ru/wp-content/uploads/card.jpg" width="640" height="360" alt="" />',
                '<img class="hs-inline-image" src="https://hs-manacost.ru/wp-content/uploads/card-300x200.png" alt="" />',
                '<img class="hs-page-promo__art" src="https://hs-manacost.ru/wp-content/uploads/promo.jpg" width="1200" height="400" alt="" />',
                '<img class="td-modal-image" src="https://example.com/modal.jpg" alt="" />',
                '<IMG SRC="https://example.com/upper.gif" ALT="">',
                '<iframe src="https://vk.com/widget_community.php?gid=1" width="300" height="400"></iframe>',
                '<iframe src="https://www.youtube.com/watch?v=k4iTRXKT26I" width="676" height="380"></iframe>',
                '<iframe src="https://rutube.ru/play/embed/abc" width="676" height="380"></iframe>',
                '<iframe src="https://rutube.ru/video/embed/123" width="676" height="380"></iframe>',
            ]
        )
        result = self.run_php(
            f"""
            $out = HS_Article_Image_Frame::mark_author_media({json.dumps(content)});
            echo json_encode([
                'lines' => explode("\n", $out),
                'plain' => HS_Article_Image_Frame::mark_author_media('<p>Без картинок</p>'),
                'odd' => HS_Article_Image_Frame::mark_author_media(42),
                'media' => array_map(fn ($c) => HS_Article_Image_Frame::has_media($c), ['<p>x</p>', '<img src="a.png">', '[video mp4="a.mp4"]', 'https://youtu.be/abc', '<iframe src="x">', '<P><IMG SRC="a.png"></P>']),
            ]);
            """
        )
        lines = result["lines"]
        gif, jpg, icon, library, data, relative, smiley, kept, credentials, youtube, vk, vkvideo, twitch, shortcode, card, inline, promo, modal, upper, vk_widget, youtube_page, rutube, rutube_old = lines
        self.assertIn("hs-img-probe", self.classes(gif))
        self.assertIn('crossorigin="anonymous"', gif, "Blizzard's CDN is read in CORS mode")
        self.assertIn("hs-img-probe", self.classes(jpg))
        self.assertNotIn("crossorigin", jpg, "other hosts load as before")
        for name, line in (("icon", icon), ("library", library), ("data", data), ("relative", relative), ("smiley", smiley), ("kept", kept)):
            self.assertNotIn("hs-img-probe", line, name)
        self.assertEqual(library, content.split("\n")[3], "media-library pictures are left to mark_image")
        self.assertIn('crossorigin="use-credentials"', credentials)
        self.assertNotIn('crossorigin="anonymous"', credentials, "an author's crossorigin is kept")
        for name, line in (("youtube", youtube), ("vk", vk), ("vkvideo", vkvideo)):
            self.assertIn("hs-video-frame", self.classes(line), name)
        self.assertNotIn("hs-video-frame", twitch)
        self.assertEqual(shortcode, '[hs_card id="CORE_001"]', "shortcodes are not expanded yet and stay untouched")
        for name, line in (("card", card), ("inline", inline), ("promo", promo)):
            self.assertEqual(line, content.split("\n")[lines.index(line)], f"{name}: a component stored as HTML is never marked")
        self.assertIn("hs-img-probe", self.classes(modal))
        self.assertIn("hs-img-probe", upper.lower(), "upper-case tags are pictures too")
        self.assertNotIn("hs-video-frame", vk_widget, "a VK widget is not a video")
        self.assertNotIn("hs-video-frame", youtube_page, "a YouTube page is not the player")
        self.assertIn("hs-video-frame", rutube)
        self.assertIn("hs-video-frame", rutube_old, "old Rutube embed addresses are players too")
        self.assertEqual(result["plain"], "<p>Без картинок</p>")
        self.assertEqual(result["odd"], 42)
        self.assertEqual(result["media"], [False, True, True, True, True, True], "upper-case markup loads the frame too")

    def test_cors_only_where_the_probe_runs_and_quoted_tags_are_left_alone(self) -> None:
        gif = '<img src="https://bnetcmsus-a.akamaihd.net/cms/content_entry_media/A.gif" alt="" />'
        quoted = '[spoiler title="<img src=\'https://bnetcmsus-a.akamaihd.net/a.gif\'>"]' + gif + '[/spoiler]'
        unquoted = '[spoiler title=<img src=https://bnetcmsus-a.akamaihd.net/a.gif>]' + gif + '[/spoiler]'
        player = '[spoiler title="<iframe src=https://www.youtube.com/embed/x>"]' + gif + '[/spoiler]'
        # Bracketed text that is not a shortcode must not switch the frame off for the article,
        # also when a real shortcode follows it, or when it closes after a picture.
        note = '<p>[UPD 2026: колода обновлена</p><p><a href="https://example.com/">' + gif + '</a></p><p>[hs_card id="1"]</p>'
        closed_note = '<p>[UPD 2026: ' + gif + ']</p>'
        # ...and must not hide a real shortcode with a tag in its attributes (ASCII: compared as is).
        swallowed = '<p>[UPD 2026: deck updated</p>' + quoted
        # A «[» inside the attribute itself, and a shortcode nested in another one's content.
        bracketed = '[spoiler title="<img src=\'https://bnetcmsus-a.akamaihd.net/t.gif\'> Deck [Wild"]' + gif + '[/spoiler]'
        nested = '[su_spoiler title="Decks"]' + quoted + '[/su_spoiler]'
        # A «]» inside an HTML tag earlier in the attribute (WordPress escapes it before parsing).
        tagged = '[spoiler title="<span data-t=\'[Wild]\'>Deck</span> <img src=\'https://bnetcmsus-a.akamaihd.net/t.gif\'>"]' + gif + '[/spoiler]'
        # A clean registered shortcode around a picture keeps the frame.
        clean = '[su_spoiler title="Deck"]' + gif + '[/su_spoiler]'
        result = self.run_php(
            f"""
            $GLOBALS['script_enqueued'] = false;
            $feed = HS_Article_Image_Frame::mark_author_media({json.dumps(gif)});
            $GLOBALS['script_enqueued'] = true;
            echo json_encode([
                'feed' => $feed,
                'quoted' => HS_Article_Image_Frame::mark_author_media({json.dumps(quoted)}),
                'unquoted' => HS_Article_Image_Frame::mark_author_media({json.dumps(unquoted)}),
                'note' => HS_Article_Image_Frame::mark_author_media({json.dumps(note)}),
                'closed_note' => HS_Article_Image_Frame::mark_author_media({json.dumps(closed_note)}),
                'swallowed' => HS_Article_Image_Frame::mark_author_media({json.dumps(swallowed)}),
                'player' => HS_Article_Image_Frame::mark_author_media({json.dumps(player)}),
                'bracketed' => HS_Article_Image_Frame::mark_author_media({json.dumps(bracketed)}),
                'nested' => HS_Article_Image_Frame::mark_author_media({json.dumps(nested)}),
                'tagged' => HS_Article_Image_Frame::mark_author_media({json.dumps(tagged)}),
                'clean' => HS_Article_Image_Frame::mark_author_media({json.dumps(clean)}),
            ]);
            """
        )
        self.assertIn("hs-img-probe", result["feed"])
        self.assertNotIn("crossorigin", result["feed"], "no CORS where frame.js cannot fall back (feeds, REST, PDFs)")
        self.assertEqual(result["quoted"], quoted, "a tag inside a quoted shortcode attribute is not rewritten")
        self.assertEqual(result["unquoted"], unquoted, "nor inside an unquoted one")
        self.assertIn("hs-img-probe", result["note"], "an unclosed bracket in text is not a shortcode")
        self.assertIn("hs-img-probe", result["closed_note"], "bracketed text with a picture is not a registered shortcode")
        self.assertEqual(result["swallowed"], swallowed, "unclosed text before a real shortcode must not hide its attributes")
        self.assertEqual(result["player"], player, "an iframe in an attribute counts too")
        self.assertEqual(result["bracketed"], bracketed, "a «[» inside the attribute does not hide the tag")
        self.assertEqual(result["nested"], nested, "a nested shortcode's attributes count too")
        self.assertEqual(result["tagged"], tagged, "a «]» inside a tag in the attribute does not hide the picture")
        self.assertIn("hs-img-probe", result["clean"], "a picture inside a clean shortcode keeps the frame")

    def test_guard_assumes_the_worst_when_it_cannot_finish(self) -> None:
        gif = '<img src="https://bnetcmsus-a.akamaihd.net/cms/content_entry_media/A.gif" alt="" />'
        names = [f"s{i}" for i in range(10)]
        inner = '[s9 title="<img src=x>"]' + gif + '[/s9]'
        nested = inner
        for name in reversed(names[:-1]):
            nested = f'[{name}]{nested}[/{name}]'
        result = self.run_php(
            f"""
            $GLOBALS['shortcodes'] = {self.php_value(names + ['spoiler'])};
            $deep = HS_Article_Image_Frame::mark_author_media({json.dumps(nested)});
            $guard = new ReflectionMethod('HS_Article_Image_Frame', 'has_tag_in_shortcode_attributes');
            ini_set('pcre.jit', '0');
            ini_set('pcre.backtrack_limit', '5');
            $failed = $guard->invoke(null, '[spoiler title="' . str_repeat('ab/', 200) . '"]x[/spoiler]');
            $error = preg_last_error();
            echo json_encode(['deep' => $deep, 'failed' => $failed, 'error' => $error]);
            """
        )
        self.assertEqual(result["deep"], nested, "deeper than the limit, a tag in the text counts as risky")
        self.assertNotEqual(result["error"], 0, "the regex error path must really be reached")
        self.assertTrue(result["failed"], "a regex error counts as risky")

    def test_stylesheet_keeps_the_reference_geometry(self) -> None:
        css = (ASSETS / "frame.css").read_text(encoding="utf-8")
        self.assertRegex(css, r"\.hs-img-full\s*\{[^}]*border-radius:\s*6px;[^}]*box-shadow:\s*5px 5px 18px rgba\(0, 0, 0, 0\.9\);")
        self.assertIn(".wp-caption.hs-caption-over:has(> .hs-img-full, > a > .hs-img-full) > .wp-caption-text", css)
        self.assertRegex(css, r"> \.wp-caption-text a \{[^}]*pointer-events: auto;", "links in the caption stay clickable")
        self.assertIn('html[data-hs-theme="dark"]', css, "the dark theme must not mute the caption on the picture")
        self.assertNotIn("hs-img-probe", css, "an unclassified picture must look exactly as before")
        self.assertNotRegex(css, r"\.wp-caption:has\(", "only the server may put a caption over a picture")
        self.assertIn(".td-post-content :is(.wp-video, .rll-youtube-player, iframe.hs-video-frame)", css, "videos get the same frame")


if __name__ == "__main__":
    unittest.main()
