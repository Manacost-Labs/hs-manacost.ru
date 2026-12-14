"""VIP lock 4.1: the reader-facing lock in the site's language, retired themes mapped, and an editor
preview that is a static page the VIP dialog can fit. The browser suite is ops/integration/vip-locker.sh."""

from __future__ import annotations

import json
import re
import shutil
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
LOCKER = ROOT / "wordpress/plugins/koloda-vip-locker"
MAIN = LOCKER / "simple-vip-locker.php"
PRO = LOCKER / "svl-pro.php"
DIALOG = LOCKER / "svl-tinymce.js"
CSS = LOCKER / "assets/css/vip-lock.css"
PHP_BINARY = shutil.which("php") or "/usr/bin/php"


def php_function(source: str, name: str) -> str:
    """The source of one top-level PHP function (closing brace at column 0)."""
    match = re.search(rf"^function {name}\(.*?^}}$", source, re.S | re.M)
    assert match, name
    return match.group(0)


def between(source: str, start: str, end: str) -> str:
    return source[source.index(start):source.index(end, source.index(start))]


class VipLockThemesTest(unittest.TestCase):
    def run_php(self, body: str) -> str:
        pro = PRO.read_text(encoding="utf-8")
        main = MAIN.read_text(encoding="utf-8")
        functions = "\n".join([
            php_function(pro, "svl_pro_themes"),
            php_function(pro, "svl_pro_theme_key"),
            php_function(main, "svl_people_word"),
            php_function(main, "svl_lock_icon"),
        ])
        script = f"""
        function esc_attr($v) {{ return htmlspecialchars((string) $v, ENT_QUOTES); }}
        {functions}
        {body}
        """
        done = subprocess.run([PHP_BINARY, "-r", script], capture_output=True, text=True, check=False)
        self.assertEqual(done.returncode, 0, done.stderr)
        return done.stdout.strip()

    def test_every_theme_value_maps_to_a_drawn_theme(self) -> None:
        out = json.loads(self.run_php("""
        $keys = array();
        foreach (array('cream', 'dark', 'minimal', 'gaming', 'sunset', '', 'neon', '"><x', null) as $v) $keys[] = svl_pro_theme_key($v);
        echo json_encode(array('themes' => array_keys(svl_pro_themes()), 'keys' => $keys));
        """))
        self.assertEqual(out["themes"], ["cream", "dark", "minimal"])
        self.assertEqual(out["keys"], ["cream", "dark", "minimal", "dark", "cream", "cream", "cream", "cream", "cream"])
        css = CSS.read_text(encoding="utf-8")
        for theme in ("minimal", "dark"):
            self.assertIn(f".svl-wrapper.svl-theme-{theme}", css)

    def test_icons_have_their_size_and_plural_follows_russian(self) -> None:
        out = self.run_php("""
        echo svl_lock_icon('lock', 14), "\\n", svl_lock_icon('nope', 14), "|\\n";
        foreach (array(1, 2, 5, 11, 21, 22, 28, 112, 104) as $n) echo $n, ' ', svl_people_word($n), "\\n";
        """)
        icon, missing, *plural = out.splitlines()
        self.assertIn('width="14" height="14" viewBox="0 0 24 24" aria-hidden="true" focusable="false"', icon)
        self.assertEqual(missing, "|")
        self.assertEqual(plural, ["1 человек", "2 человека", "5 человек", "11 человек", "21 человек", "22 человека", "28 человек", "112 человек", "104 человека"])


class VipLockMarkupTest(unittest.TestCase):
    def setUp(self) -> None:
        main = MAIN.read_text(encoding="utf-8")
        self.main = main
        self.render = between(main, "function svl_render_locker(", "function svl_footer_scripts()")

    def test_lock_says_what_why_and_how_in_order(self) -> None:
        template = self.render[self.render.index('<div class="svl-wrapper svl-theme-'):]
        order = ['class="svl-paywall-kicker"', 'class="svl-message"', 'class="svl-paywall-note"', 'class="svl-subscribe-cta', 'class="svl-bot-login"', 'svl-code-panel"', 'svl-btn-submit"', 'class="svl-error"', 'class="svl-success"', 'class="svl-why"', 'class="svl-content-protector"']
        positions = [template.index(marker) for marker in order]
        self.assertEqual(positions, sorted(positions))
        self.assertIn('<section class="svl-form-container svl-card" aria-labelledby=', self.render)
        self.assertIn('<label class="svl-access-label" for="<?php echo esc_attr($code_id); ?>">Есть код доступа?</label>', self.render)
        self.assertIn('(откроется в новой вкладке)', self.render)

    def test_locked_text_is_still_discarded_and_flows_keep_their_hooks(self) -> None:
        # Presentation only: the shortcode content is rendered for its assets and thrown away.
        self.assertIn("while (ob_get_level() > $svl_ob_level)", self.render)
        self.assertNotIn("$content;", self.render.split("// --- КОНЕЦ БУФЕРИЗАЦИИ ---", 1)[1])
        self.assertNotIn("$correct_code ?>", self.render)
        # The footer script and svl-magic.php find the lock by these class names.
        for name in ("svl-form-container", "svl-body", "svl-input-wrap", 'class="svl-input"', "svl-btn-submit", "svl-btn-label", "svl-btn-loader", "svl-error", "svl-success", "svl-content-protector", "svl-inner-content", 'name="vip_check"', "data-nonce", "data-post-id", "data-index"):
            self.assertIn(name, self.render, name)
        # The shortcode keeps every attribute it accepted.
        for attribute in ("'code'", "'image'", "'message'", "'teaser'", "'seo_title'", "'seo_desc'", "'keywords'", "'theme'", "'garland'", "'garland_url'"):
            self.assertIn(attribute, self.render, attribute)
        self.assertIn("$theme = svl_pro_theme_key($atts['theme']);", self.render)

    def test_lock_carries_no_template_decoration(self) -> None:
        for retired in ("<img", "svl-garland", "svl-sparkles", "⚠️", "✨", "subscribe-cta.png"):
            self.assertNotIn(retired, self.render, retired)
        footer = between(self.main, "function svl_footer_scripts()", "function svl_track_stat_handler(")
        self.assertNotIn("⚠️", footer)
        self.assertIn("matchMedia('(prefers-reduced-motion: reduce)')", footer)

    def test_styles_come_from_one_file_with_a_new_path(self) -> None:
        enqueue = php_function(self.main, "svl_enqueue_front_styles")
        self.assertIn("plugin_dir_url(__FILE__) . SVL_LOCK_CSS, array(), SVL_VERSION", enqueue)
        self.assertNotIn("svl-front", self.main)
        self.assertNotIn("wp_add_inline_style", enqueue)
        self.assertFalse((LOCKER / "assets/css/locker.css").exists())
        self.assertNotIn("function svl_pro_theme_css", PRO.read_text(encoding="utf-8"))


class VipLockStylesheetTest(unittest.TestCase):
    def setUp(self) -> None:
        self.css = CSS.read_text(encoding="utf-8")

    def test_site_tokens_and_no_template_look(self) -> None:
        css = self.css
        for token in ("--svl-head-bg: #072035;", "--svl-gold: #e2ac40;", "--svl-navy-bar: #0b3a52;", "border-radius: 4px;", "height: 4px;"):
            self.assertIn(token, css)
        self.assertNotIn("body.single-post", css)  # the preview page and pages are not single posts
        self.assertNotIn("radial-gradient", css)
        self.assertNotIn("url(", css)  # inlined into the preview page
        for value in re.findall(r"box-shadow:\s*([^;]+);", css):
            self.assertTrue(value == "none" or value.startswith("inset 0 -1px 0"), value)
        for value in re.findall(r"border-radius:\s*([^;]+);", css):
            self.assertIn(value, ("0", "4px", "6px", "50%"))
        # Gold fills carry a flat gradient so the site's dark theme does not repaint them.
        self.assertIn("background-image: linear-gradient(var(--svl-gold), var(--svl-gold));", css)

    def test_dark_scheme_reduced_motion_and_narrow_column(self) -> None:
        css = self.css
        self.assertIn('html[data-hs-theme="dark"] .svl-wrapper {', css)
        dark = between(css, 'html[data-hs-theme="dark"] .svl-wrapper {', "}")
        for value in re.findall(r":\s*(#[0-9a-f]{3,6}|rgba?\([^)]*\))", dark):
            if value.startswith("rgba(255, 255, 255"):
                self.assertLessEqual(float(value.rsplit(",", 1)[1].strip(" )")), .5, value)
        self.assertIn("@media (prefers-reduced-motion: reduce)", css)
        self.assertIn("transition: none !important;", css)
        self.assertIn("@container (max-width: 459.98px)", css)
        self.assertIn("container-type: inline-size;", css)
        # Article text inserted after unlock keeps the article font: the wrapper sets none.
        wrapper = between(css, ".svl-wrapper {\n\t--svl-navy", "}")
        self.assertNotIn("font-family", wrapper)


class VipLockPreviewTest(unittest.TestCase):
    def test_preview_is_a_static_page_with_the_lock_stylesheet(self) -> None:
        pro = PRO.read_text(encoding="utf-8")
        handler = php_function(pro, "svl_pro_preview_handler")
        self.assertIn("check_ajax_referer('svl_preview', 'nonce');", handler)
        self.assertIn("current_user_can('edit_posts')", handler)
        self.assertIn("file_get_contents(__DIR__ . '/' . SVL_LOCK_CSS)", handler)
        self.assertNotIn("<script", handler)
        self.assertNotIn("svl_footer_scripts", handler)
        self.assertIn("overflow: hidden", handler)
        modal = php_function(pro, "svl_pro_preview_button_js")
        self.assertIn('<iframe id="svl-preview-iframe" sandbox=""', modal)
        self.assertNotIn("allow-scripts", pro)

    def test_dialog_fits_the_whole_lock_into_its_pane(self) -> None:
        script = DIALOG.read_text(encoding="utf-8")
        fit = between(script, "function fit()", "function schedule()")
        self.assertIn("var width = (pane >= 400 ? READER_WIDTH : PHONE_WIDTH) + FRAME_PADDING;", fit)
        self.assertIn("doc.documentElement.getBoundingClientRect().height", fit)
        self.assertIn("ui.stage.style.height = Math.ceil(height * scale) + 'px';", fit)
        self.assertIn("frame.addEventListener('load', fit);", script)
        self.assertIn("new ResizeObserver(", script)
        self.assertIn("var READER_WIDTH = 662;", script)
        self.assertIn("var ok = html.indexOf('class=\"svl-wrapper') !== -1;", script)
        self.assertIn("if (ok) ui.frame.srcdoc = html;", script)


class VipLockVersionTest(unittest.TestCase):
    def test_version_is_one_value_everywhere(self) -> None:
        main = MAIN.read_text(encoding="utf-8")
        inventory = json.loads((ROOT / "config/wordpress-plugins.json").read_text(encoding="utf-8"))
        entry = next(plugin for plugin in inventory["plugins"] if plugin["slug"] == "koloda-vip-locker")
        self.assertIn("\nVersion: 4.1.0\n", main)
        self.assertIn("define('SVL_VERSION', '4.1.0');", main)
        self.assertEqual(entry["version"], "4.1.0")

    def test_legacy_panelvip_shortcode_is_locked(self) -> None:
        main = MAIN.read_text(encoding="utf-8")
        unlock = (LOCKER / "svl-unlock.php").read_text(encoding="utf-8")
        public_api = (LOCKER / "svl-public-api.php").read_text(encoding="utf-8")
        self.assertIn("add_shortcode('panelVIP', 'svl_render_locker');", main)
        self.assertIn("has_shortcode($content, 'panelVIP')", main)
        self.assertIn("get_shortcode_regex(array('vip_locker', 'panelVIP'))", unlock)
        self.assertIn("has_shortcode($content, 'panelVIP')", public_api)


if __name__ == "__main__":
    unittest.main()
