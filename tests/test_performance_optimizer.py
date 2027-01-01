from __future__ import annotations

import unittest
import json
import subprocess
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
OPTIMIZER = ROOT / "wordpress/mu-plugins/manacost-performance-optimizer.php"


class PerformanceOptimizerTest(unittest.TestCase):
    def test_absent_widgets_do_not_block_reading(self):
        script = r'''
        define('ABSPATH', '/');
        function add_action(...$args) {}
        function add_filter(...$args) {}
        require $argv[1];
        echo Manacost_Performance_Optimizer::first_screen_assets(stream_get_contents(STDIN));
        '''
        for handle, widget in [('khs-poll-style', 'khs-poll-wrapper'), ('dlm-frontend', 'dlm-download')]:
            link = f'<link rel="stylesheet" id="{handle}-css" href="/widget.css" media="all">'
            for body in ['', f'<div class="{widget}"></div>']:
                scripts = '<script id="khs-poll-script-js"></script><script id="dlm-xhr-js"></script>'
                html = f'<html><head>{link}</head><body>{body}{scripts}</body></html>'
                result = subprocess.check_output(['php', '-r', script, OPTIMIZER], input=html, text=True)
                if body:
                    self.assertEqual(html, result)
                else:
                    self.assertIn('media="print"', result)
                    self.assertIn('<noscript>', result)

    def test_guest_feed_skips_rocket_copies_only_for_card_strips(self):
        script = r'''
        define('ABSPATH', '/');
        function add_action(...$args) {}
        function add_filter($hook, $callback) { $GLOBALS['filters'][$hook][] = $callback; }
        function apply_filters($hook, $value) {
            foreach ($GLOBALS['filters'][$hook] ?? [] as $callback) $value = $callback($value);
            return $value;
        }
        function wpm_apply_filters_typed($type, $hook, $value) { return $value; }
        function is_page($slug) { return $slug === $GLOBALS['argv'][3]; }
        function is_admin() { return false; }
        function is_user_logged_in() { return 'editor' === $GLOBALS['argv'][4]; }
        function wp_doing_ajax() { return false; }
        function is_feed() { return false; }
        function is_preview() { return false; }
        function is_robots() { return false; }
        function is_trackback() { return false; }
        function is_front_page() { return false; }
        function is_home() { return false; }
        function home_url() { return 'https://hs-manacost.ru'; }
        function wp_parse_url($url, $part) { return parse_url($url, $part); }
        function esc_url($v) { return $v; }
        function absint($v) { return abs((int) $v); }
        require $argv[1];
        require $argv[2];
        Manacost_Performance_Optimizer::start();
        if (ob_get_level()) ob_end_clean();
        $rocket = new WP_Rocket\Dependencies\RocketLazyload\Image();
        $tile = '<img class="hs-alg-tile__art" src="card.webp" loading="lazy" data-fallback="backup.webp">';
        $other = '<img class="deck-img-clickable" src="preview.jpg" loading="lazy">';
        echo json_encode([$rocket->lazyloadImages($tile, $tile, false), $rocket->lazyloadImages($other, $other, false)]);
        '''
        rocket = ROOT / "wordpress/plugins/wp-rocket/inc/Dependencies/RocketLazyload/Image.php"
        for page, user in [('hearthstone-top-decks', 'guest'), ('library', 'guest'), ('hearthstone-top-decks', 'editor')]:
            with self.subTest(page=page, user=user):
                tile, preview = json.loads(subprocess.check_output(['php', '-r', script, OPTIMIZER, rocket, page, user]))
                self.assertIn('data-lazy-src="preview.jpg"', preview)
                if page == 'hearthstone-top-decks' and user == 'guest':
                    self.assertNotIn('<noscript>', tile)
                    self.assertNotIn('data-lazy-src', tile)
                    self.assertIn('src="card.webp"', tile)
                    self.assertIn('data-fallback="backup.webp"', tile)
                else:
                    self.assertIn('data-lazy-src="card.webp"', tile)

    def test_guest_first_screen_assets(self):
        script = r'''
        define('ABSPATH', '/');
        function add_action(...$args) {}
        function add_filter(...$args) {}
        require $argv[1];
        $html = '<html><head><link rel="stylesheet" id="td-theme-css" href="/critical.css">'
          . '<link id="td-plugin-multi-purpose-css" rel="stylesheet" href="/widget.css" media="all">'
          . '<link id="hs-smart-tooltip-css" rel="stylesheet" href="/tip.css">'
          . '<link id="thickbox-css" rel="stylesheet" media="screen" href="/custom.css">'
          . '</head><body><img src="https://api.hs-manacost.ru/v1/renders/A/normal_256.webp"></body></html>';
        $first = Manacost_Performance_Optimizer::first_screen_assets($html);
        $second = Manacost_Performance_Optimizer::first_screen_assets($first);
        $widget = Manacost_Performance_Optimizer::first_screen_assets(str_replace('<body>', '<body class="tdm-block">', $html));
        echo json_encode([$first, $second, $widget]);
        '''
        first, second, widget = json.loads(subprocess.check_output(['php','-r',script,str(OPTIMIZER)]))
        self.assertEqual(first, second)
        self.assertEqual(first.count('rel="preconnect"'), 1)
        self.assertEqual(first.count('<noscript>'), 2)
        self.assertEqual(widget.count('<noscript>'), 1)
        self.assertIn('media="screen" href="/custom.css">', first)
        self.assertIn('id="td-theme-css" href="/critical.css">', first)
        self.assertIn('media="print" data-manacost-async="1"', first)

    def test_rocket_keeps_stable_script_urls_across_minify_purges(self) -> None:
        script = r'''
        define('ABSPATH', '/');
        function add_action(...$args) {}
        function add_filter($hook, $callback) { $GLOBALS['filters'][$hook][] = $callback; }
        require $argv[1];
        $patterns = ['^/existing.js$'];
        foreach ($filters['rocket_exclude_js'] ?? [] as $callback) {
            $patterns = $callback($patterns);
        }
        $regex = '#(' . implode('|', $patterns) . ')#';
        echo json_encode(array_map(static fn($url) => preg_match($regex, parse_url($url, PHP_URL_PATH)), [
            '/existing.js',
            'https://hs-manacost.ru/mca/script.js',
            '/wp-content/mu-plugins/manacost-site-navigation.js?ver=1.1.0',
            '/wp-content/plugins/manacost-shortcodes/includes/js/shortcodes/index.js?ver=2',
            '/wp-content/plugins/other/includes/js/shortcodes/index.js',
            '/other/mca/script.js',
            '/wp-content/plugins/td-composer/legacy/Newspaper/js/tdPostImages.js?ver=1',
            '/wp-content/plugins/td-composer/legacy/Newspaper/js/tdLogin.js?ver=1',
            '/wp-content/plugins/wp-manacost-decks_old/assets/js/hs-deck-picture.js?ver=1',
            '/wp-content/plugins/wp-manacost-decks_old/assets/js/hs-decks-front.js?ver=1',
            '/wp-content/mu-plugins/hs-card-library/library.js?ver=abcdef0123456789',
            '/wp-content/mu-plugins/hs-card-library/versions.js?ver=abcdef0123456789',
            '/wp-content/plugins/other/tdLogin.js',
            '/wp-content/plugins/wp-manacost-decks_old/assets/js/hs-decks-front.js.bak',
        ]));
        '''
        result = subprocess.run(["php", "-r", script, str(OPTIMIZER)], capture_output=True, text=True, check=True)
        self.assertEqual(json.loads(result.stdout), [1, 1, 1, 1, 0, 0, 1, 1, 1, 1, 1, 1, 0, 0])

    def test_perfmatters_preserves_the_cover_script_after_rocket_excludes_it(self) -> None:
        script = r'''
        define('ABSPATH', '/');
        function add_action(...$args) {}
        function add_filter($hook, $callback) { $GLOBALS['filters'][$hook][] = $callback; }
        require $argv[1];
        $excluded = ['/existing.js'];
        foreach ($filters['perfmatters_minify_js_exclusions'] ?? [] as $callback) {
            $excluded = $callback($excluded);
        }
        echo json_encode($excluded);
        '''
        result = subprocess.run(["php", "-r", script, str(OPTIMIZER)], capture_output=True, text=True, check=True)
        self.assertEqual(json.loads(result.stdout), [
            "/existing.js", "/wp-content/mu-plugins/manacost-site-navigation.js",
            "/wp-content/plugins/td-composer/legacy/Newspaper/js/tdPostImages.js",
            "/wp-content/plugins/td-composer/legacy/Newspaper/js/tdLogin.js",
            "/wp-content/plugins/wp-manacost-decks_old/assets/js/hs-deck-picture.js",
            "/wp-content/plugins/wp-manacost-decks_old/assets/js/hs-decks-front.js",
            "/wp-content/mu-plugins/hs-card-library/library.js",
            "/wp-content/mu-plugins/hs-card-library/versions.js",
        ])

    def test_guest_newspaper_home_places_responsive_hints_at_the_head_hook(self) -> None:
        script = r'''
        define('ABSPATH', '/');
        define('MANACOST_MOBILE_LITE_ENABLED', 'disabled' !== $argv[2]);
        define('MANACOST_DEFER_THIRD_PARTY_ENABLED', false);
        define('MANACOST_NATIVE_THUMBNAILS_ENABLED', false);
        define('MANACOST_BACKGROUND_PLACEHOLDER_ENABLED', false);
        function add_action($hook, $callback, $priority = 10) { $GLOBALS['hooks'][$hook][$priority][] = $callback; }
        function add_filter(...$args) {}
        function is_admin() { return false; }
        function is_user_logged_in() { return 'signed-in' === $GLOBALS['argv'][2]; }
        function wp_doing_ajax() { return false; }
        function is_feed() { return false; }
        function is_preview() { return false; }
        function is_robots() { return false; }
        function is_trackback() { return false; }
        function is_page($slug) { return false; }
        function is_front_page() { return 'blog' !== $GLOBALS['argv'][2]; }
        function is_home() { return true; }
        function is_paged() { return 'paged' === $GLOBALS['argv'][2]; }
        function get_template() { return 'other-theme' === $GLOBALS['argv'][2] ? 'other' : 'Newspaper_new'; }
        function home_url() { return 'https://hs-manacost.ru'; }
        function wp_parse_url($url, $part = -1) { return parse_url($url, $part); }
        function esc_url($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
        function esc_attr($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
        function wp_generate_uuid4() { return '00000000-0000-4000-8000-000000000000'; }
        require $argv[1];
        $decoys = <<<'HTML'
        <noscript><!-- </noscript><script>window.reviewProbe = '--></noscript><meta name=viewport content=width=980>';</script>
        HTML;
        $viewport = '<meta name="viewport" content="width=device-width, initial-scale=1.0">';
        ob_start();
        Manacost_Performance_Optimizer::start();
        echo '<html><head>', $decoys, $viewport;
        $head = $GLOBALS['hooks']['wp_head'] ?? [];
        ksort($head);
        if ('missing-hook' !== $argv[2]) {
            foreach ($head as $callbacks) {
                foreach ($callbacks as $callback) {
                    $callback();
                }
            }
        }
        echo '</head><body>';
        if ('no-grid' !== $argv[2]) {
            echo '<div class="td-big-grid-flex"><a class="td-image-wrap" href="/article/">'
               . '<span class="entry-thumb" data-bg="https://hs-manacost.ru/wp-content/uploads/cover-1068x542.jpg">'
               . '</span></a></div>';
        }
        echo '</body></html>';
        if (ob_get_level() > 1) ob_end_flush();
        echo json_encode([ob_get_clean(), $decoys, $viewport, count($head)]);
        '''
        modes = ("guest", "signed-in", "paged", "blog", "other-theme", "missing-hook", "no-grid", "disabled")
        for mode in modes:
            with self.subTest(mode=mode):
                result = subprocess.run(
                    ["php", "-r", script, str(OPTIMIZER), mode],
                    text=True, capture_output=True, check=True,
                )
                html, decoys, viewport, hook_count = json.loads(result.stdout)
                self.assertIn(decoys + viewport, html)
                self.assertNotIn("manacost-home-preload-anchor", html)
                self.assertEqual(int(mode in {"guest", "missing-hook", "no-grid"}), hook_count)
                for hint_id, source in (
                    ("manacost-lcp-preload-mobile", "cover-696x353.jpg"),
                    ("manacost-lcp-preload", "cover-1068x542.jpg"),
                ):
                    hint = f'<link id="{hint_id}"'
                    if mode in {"no-grid", "disabled"}:
                        self.assertNotIn(hint, html)
                        continue
                    self.assertEqual(1, html.count(hint))
                    tag = html[html.index(hint):].split(">", 1)[0]
                    self.assertIn(source + '"', tag)
                    self.assertEqual(mode == "guest", html.index(hint) > html.index(viewport))

    def test_authenticated_home_promotes_covers_without_public_optimizations(self) -> None:
        script = r'''
        define('ABSPATH', '/');
        function add_action(...$args) {}
        function add_filter(...$args) {}
        function is_admin() { return false; }
        function is_user_logged_in() { return true; }
        function wp_doing_ajax() { return false; }
        function is_feed() { return false; }
        function is_preview() { return false; }
        function is_robots() { return false; }
        function is_trackback() { return false; }
        function is_front_page() { return true; }
        function is_home() { return true; }
        function wp_is_mobile() { return false; }
        function home_url() { return 'https://hs-manacost.ru'; }
        function wp_parse_url($url, $part = -1) { return parse_url($url, $part); }
        function sanitize_text_field($value) { return $value; }
        function wp_unslash($value) { return $value; }
        function esc_url($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
        function esc_attr($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
        require $argv[1];
        $html = '<html><head></head><body><div id="wpadminbar">Editor</div>'
          . '<div class="td-big-grid-flex"><a class="td-image-wrap" title="Cover">'
          . '<span class="entry-thumb td-thumb-css" data-bg="https://hs-manacost.ru/wp-content/uploads/cover-1068x542.jpg"></span>'
          . '</a></div><script src="https://mc.yandex.ru/metrika/tag.js"></script></body></html>';
        ob_start();
        Manacost_Performance_Optimizer::start();
        echo $html;
        if (ob_get_level() > 1) ob_end_flush();
        $home = ob_get_clean();
        $_SERVER['REQUEST_URI'] = '/account/';
        ob_start();
        Manacost_Performance_Optimizer::start();
        echo $html;
        if (ob_get_level() > 1) ob_end_flush();
        echo json_encode([$home, ob_get_clean()]);
        '''
        home, account = json.loads(subprocess.run(
            ["php", "-r", script, str(OPTIMIZER)], text=True,
            capture_output=True, check=True).stdout)
        self.assertIn('class="manacost-lcp-picture"', home)
        self.assertIn('loading="eager"', home)
        self.assertIn('fetchpriority="high"', home)
        self.assertIn('id="manacost-grid-critical"', home)
        self.assertIn('id="wpadminbar">Editor', home)
        self.assertIn('<script src="https://mc.yandex.ru/metrika/tag.js"></script>', home)
        self.assertNotIn('manacost-perf-active', home)
        self.assertNotIn('manacost-lcp-picture', account)

    def test_both_critical_grid_images_are_high_without_changing_sources(self) -> None:
        script = r'''
        define('ABSPATH', '/');
        define('MANACOST_DEFER_THIRD_PARTY_ENABLED', false);
        define('MANACOST_NATIVE_THUMBNAILS_ENABLED', false);
        function add_action(...$args) {}
        function add_filter(...$args) {}
        function is_front_page() { return true; }
        function is_home() { return true; }
        function wp_is_mobile() { return $GLOBALS['mobile']; }
        function esc_url($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
        function esc_attr($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
        require $argv[1];
        $style = '<style>@font-face{font-family:Test;src:url(font.woff2)}h1{font-family:Test}</style>';
        $html = '<html><head>' . $style . '</head><body><div class="td-big-grid-flex">';
        for ($index = 1; $index <= 3; ++$index) {
          $extension = 1 === $index ? 'png.webp?ver=fixture' : 'jpg';
          $html .= '<a class="td-image-wrap" title="Статья &amp; ' . $index . '"><span class="entry-thumb td-thumb-css" data-bg="https://hs-manacost.ru/wp-content/uploads/grid-' . $index . '-1068x542.' . $extension . '"></span></a>';
        }
        $html .= '</div></body></html>';
        $outputs = [];
        foreach ([false, true] as $mobile) {
          $GLOBALS['mobile'] = $mobile;
          $outputs[] = Manacost_Performance_Optimizer::optimize_html($html);
        }
        echo json_encode($outputs);
        '''
        result = subprocess.run(["php", "-r", script, str(OPTIMIZER)],
                                text=True, capture_output=True, check=True)
        from html.parser import HTMLParser

        class Tags(HTMLParser):
            def __init__(self):
                super().__init__()
                self.rows = []
            def handle_starttag(self, tag, attributes):
                self.rows.append((tag, dict(attributes)))

        for mobile, html in zip([False, True], json.loads(result.stdout)):
            tags = Tags()
            tags.feed(html)
            images = [attributes for tag, attributes in tags.rows if tag == "img"]
            self.assertEqual(2, len(images))
            self.assertEqual(["high", "high"], [image.get("fetchpriority") for image in images])
            for index, image in enumerate(images, 1):
                extension = "png.webp?ver=fixture" if index == 1 else "jpg"
                self.assertEqual(f"https://hs-manacost.ru/wp-content/uploads/grid-{index}-1068x542.{extension}", image["src"])
                self.assertEqual("1068", image["width"])
                self.assertEqual("542", image["height"])
                self.assertEqual("eager", image["loading"])
                self.assertEqual("Статья & " + str(index), image["alt"])
                self.assertEqual("(max-width: 767px) 100vw, 50vw", image["sizes"])
            sources = [attributes for tag, attributes in tags.rows if tag == "source"]
            self.assertEqual(["https://hs-manacost.ru/wp-content/uploads/grid-1-696x353.png?ver=fixture", "https://hs-manacost.ru/wp-content/uploads/grid-2-696x353.jpg"], [source["srcset"] for source in sources])
            preloads = [attrs for tag, attrs in tags.rows if tag == "link" and attrs.get("as") == "image"]
            self.assertEqual(2, len(preloads))
            by_media = {attrs["media"]: attrs["href"] for attrs in preloads}
            self.assertEqual(sources[0]["srcset"], by_media[sources[0]["media"]])
            self.assertEqual(images[0]["src"], by_media["not all and " + sources[0]["media"]])
            self.assertIn('<style>@font-face{font-family:Test;src:url(font.woff2)}h1{font-family:Test}</style>', html)
            self.assertIn('data-bg="https://hs-manacost.ru/wp-content/uploads/grid-3-1068x542.jpg"', html)

    def test_only_the_optimized_background_gets_a_new_delivery_cache_key(self) -> None:
        script = r'''
        define('ABSPATH', '/');
        $filters = [];
        function add_action(...$args) {}
        function add_filter($hook, $callback, ...$args) { $GLOBALS['filters'][$hook] = $callback; }
        function is_admin() { return $GLOBALS['admin'] ?? false; }
        function get_template() { return 'Newspaper_new'; }
        function wp_parse_url($url, $part) { return parse_url($url, $part); }
        function add_query_arg($name, $value, $url) { return $url . (str_contains($url, '?') ? '&' : '?') . $name . '=' . $value; }
        require $argv[1];
        $urls = [
            'https://hs-manacost.ru/wp-content/uploads/2026/09/temnaya-versiya-v2.png',
            'https://hs-manacost.com/wp-content/uploads/2026/09/temnaya-versiya-v2.png',
            'https://test.hs-manacost.ru/wp-content/uploads/2026/09/temnaya-versiya-v2.png',
            'https://hs-manacost.ru/wp-content/uploads/another-background.png',
            'https://outside.example/wp-content/uploads/2026/09/temnaya-versiya-v2.png',
            false,
        ];
        $callback = $filters['option_td_011'] ?? null;
        if (!$callback) { echo json_encode(['missing' => true]); exit; }
        $options = array_map(fn($url) => ['tds_site_background_image' => $url, 'unrelated' => 'keep'], $urls);
        $public = array_map($callback, $options);
        $GLOBALS['admin'] = true;
        echo json_encode(['public' => $public, 'admin' => array_map($callback, $options), 'original' => $options, 'invalid' => $callback(false)]);
        '''
        result = subprocess.run(["php", "-r", script, str(OPTIMIZER)], text=True, capture_output=True, check=True)
        data = json.loads(result.stdout)
        self.assertNotIn("missing", data)
        for value in data["public"][:3]:
            self.assertIn("mc_background=opaque-20261012", value["tds_site_background_image"])
            self.assertEqual("keep", value["unrelated"])
        self.assertEqual(data["original"][3:], data["public"][3:])
        self.assertEqual(data["original"], data["admin"])
        self.assertFalse(data["invalid"])

    def test_a_phone_knows_its_width_before_the_cover_preload(self) -> None:
        """WP Rocket inserts the preload after </title>; read before the viewport, it takes the 980 px file."""
        script = r'''
        define('ABSPATH', '/');
        define('MANACOST_DEFER_THIRD_PARTY_ENABLED', false);
        define('MANACOST_NATIVE_THUMBNAILS_ENABLED', false);
        define('MANACOST_MOBILE_LITE_ENABLED', false);
        function add_action(...$args) {}
        function add_filter(...$args) {}
        require $argv[1];
        $html = Manacost_Performance_Optimizer::optimize_html(
            '<!doctype html ><html lang="ru-RU"><head>' . stream_get_contents(STDIN) . '</head><body></body></html>'
        );
        echo str_replace('</title>', '</title><link rel="preload" data-rocket-preload as="image">', $html);
        '''
        charset = '<meta charset="UTF-8" />'
        viewport = '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
        title = "<title>Гайд</title>"
        for name, head in {
            "article header": f"\n    {title}\n    {charset}\n    {viewport}\n    <link rel=\"pingback\" href=\"/x\" />",
            "Composer header": f"\n    {charset}\n    {title}\n    {viewport}\n    <link rel=\"pingback\" href=\"/x\" />",
        }.items():
            with self.subTest(name):
                html = subprocess.run(
                    ["php", "-r", script, str(OPTIMIZER)], input=head, text=True, capture_output=True, check=True,
                ).stdout
                self.assertEqual((1, 1, 1), (html.count(charset), html.count(viewport), html.count(title)))
                self.assertLess(html.index(viewport), html.index('as="image"'))
                # Browsers look for the encoding in the first 1024 bytes only.
                self.assertLess(len(html[:html.index(charset) + len(charset)].encode()), 1024)
                self.assertIn('rel="pingback"', html)

    def test_backdrop_keeps_a_placeholder_layer_until_it_decodes(self) -> None:
        script = r'''
        define('ABSPATH', '/');
        define('MANACOST_DEFER_THIRD_PARTY_ENABLED', false);
        define('MANACOST_NATIVE_THUMBNAILS_ENABLED', false);
        define('MANACOST_MOBILE_LITE_ENABLED', false);
        function add_action(...$args) {}
        function add_filter(...$args) {}
        require $argv[1];
        $rule = "body {\n\tbackground-color:#010101;\n\tbackground-image:url(\"https://hs-manacost.ru/wp-content/uploads/2026/09/temnaya-versiya-v2.png?mc_background=opaque-20261012\");\n\tbackground-attachment:fixed;\n}";
        $other = "body {\n\tbackground-image:url(\"https://hs-manacost.ru/wp-content/uploads/2026/09/other.png\");\n}";
        $page = fn($css) => '<html><head><style>' . $css . '</style></head><body></body></html>';
        echo json_encode([
          'backdrop' => Manacost_Performance_Optimizer::optimize_html($page($rule . $rule)),
          'other' => Manacost_Performance_Optimizer::optimize_html($page($other)),
        ]);
        '''
        result = json.loads(subprocess.run(["php", "-r", script, str(OPTIMIZER)],
                                           text=True, capture_output=True, check=True).stdout)
        backdrop = result["backdrop"]
        self.assertEqual(1, backdrop.count(",url(data:image/webp;base64,"))
        self.assertIn('temnaya-versiya-v2.png?mc_background=opaque-20261012"),url(data:image/webp;base64,', backdrop)
        # The placeholder must cover exactly the area of the 2400x1500 original.
        self.assertIn(");background-size:auto,2400px 1500px;", backdrop)
        self.assertIn("background-attachment:fixed;", backdrop)
        self.assertNotIn("data:image", result["other"])

    def test_jquery_leaves_the_head_only_for_anonymous_public_pages(self) -> None:
        script = r'''
        define('ABSPATH', '/');
        class Scripts { public $registered = ['jquery' => 1, 'jquery-core' => 1, 'td-site-min' => 1, 'tdSmartSidebar' => 1, 'manacost-smart-sidebar' => 1]; public $data = [];
          function add_data($handle, $key, $value) { $this->data[$handle][$key] = $value; } }
        function wp_script_add_data($handle, $key, $value) {
            if (isset(wp_scripts()->registered[$handle])) wp_scripts()->add_data($handle, $key, $value);
        }
        function add_action(...$args) {}
        function add_filter(...$args) {}
        function is_admin() { return false; }
        function is_user_logged_in() { return $GLOBALS['logged_in']; }
        function wp_doing_ajax() { return false; }
        function is_feed() { return false; }
        function is_preview() { return false; }
        function is_robots() { return false; }
        function is_trackback() { return false; }
        function home_url() { return 'https://hs-manacost.ru'; }
        function wp_parse_url($url, $part = -1) { return parse_url($url, $part); }
        function sanitize_text_field($value) { return $value; }
        function wp_unslash($value) { return $value; }
        function wp_scripts() { return $GLOBALS['scripts']; }
        require $argv[1];
        $out = [];
        foreach ([false, true] as $logged_in) {
          $GLOBALS['logged_in'] = $logged_in;
          $GLOBALS['scripts'] = new Scripts();
          $_SERVER['REQUEST_URI'] = '/some-article/';
          Manacost_Performance_Optimizer::move_jquery_to_footer();
          $out[] = $GLOBALS['scripts']->data;
        }
        $GLOBALS['logged_in'] = false;
        $GLOBALS['scripts'] = new Scripts();
        $_SERVER['REQUEST_URI'] = '/account/';
        Manacost_Performance_Optimizer::move_jquery_to_footer();
        $out[] = $GLOBALS['scripts']->data;
        echo json_encode($out);
        '''
        anonymous, logged_in, account = json.loads(subprocess.run(["php", "-r", script, str(OPTIMIZER)],
                                                                 text=True, capture_output=True, check=True).stdout)
        for handle in ("jquery", "jquery-core"):
            self.assertEqual(1, anonymous[handle]["group"])
        # A blocking controller also forces its native dependency to block in WordPress.
        for handle in ("td-site-min", "tdSmartSidebar", "manacost-smart-sidebar"):
            self.assertEqual("defer", anonymous.get(handle, {}).get("strategy"), handle)
        self.assertEqual([], logged_in)
        self.assertEqual([], account)

    def test_responsive_page_does_not_have_a_user_agent_typography_variant(self) -> None:
        source = OPTIMIZER.read_text(encoding="utf-8")

        self.assertNotIn("remove_mobile_webfonts", source)
        self.assertNotIn("manacost-mobile-font-budget", source)
        self.assertNotIn('font-family:Arial,"Helvetica Neue",sans-serif!important', source)

if __name__ == "__main__":
    unittest.main()
